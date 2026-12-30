<?php

namespace Tests\Feature;

use App\Actions\BeverageDailyCard;
use App\Actions\BeverageLocations;
use App\Actions\BeverageOperationalApproval;
use App\Actions\CancelBeverageInvoice;
use App\Actions\DeleteBeverageSale;
use App\Actions\SaveBeverageInvoice;
use App\Exports\BeverageDailyCardExport;
use App\Models\Beverage;
use App\Models\BeverageRestock;
use App\Models\BeverageSale;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Maatwebsite\Excel\Excel as Format;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class BeverageDailyCardTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-23 12:00', 'Asia/Jakarta'));
        $this->actingAs($this->admin = User::factory()->create(['role' => 'admin']));
    }

    public function test_master_validates_box_size_and_allows_clearing_without_changing_stock(): void
    {
        Livewire::test('pages::dashboard.admin.beverages.create')->set('nama_produk', 'Air mineral')
            ->set('harga_jual', 5000)->set('harga_modal', 2000)->set('stok_awal', 48)
            ->set('isi_per_dus', 0)->call('store')->assertHasErrors('isi_per_dus')
            ->set('isi_per_dus', 24)->call('store')->assertHasNoErrors();
        $product = Beverage::sole();
        $this->assertSame(24, $product->isi_per_dus);
        Livewire::test('pages::dashboard.admin.beverages.edit', ['beverage' => $product])
            ->assertSet('isi_per_dus', 24)->set('isi_per_dus', 1.5)->call('update')->assertHasErrors('isi_per_dus')
            ->set('isi_per_dus', '')->call('update')->assertHasNoErrors();
        $this->assertNull($product->refresh()->isi_per_dus);
        $this->assertSame(48, $product->stok_gudang);
        $this->assertDatabaseCount('beverage_location_movements', 1);
    }

    public function test_daily_card_and_excel_follow_the_example_and_carry_forward_on_idle_days(): void
    {
        $product = Beverage::factory()->create(['nama_produk' => 'Air mineral', 'stok_sekarang' => 880, 'harga_jual' => 5000, 'isi_per_dus' => 24]);
        $locations = new BeverageLocations;
        $locations->record($product, '2026-12-23', 0, 'opening', 'opening');
        $locations->submit($this->admin, $product->id, 'transfer', 'gudang', 40, '', (string) Str::uuid(), 880, 0);
        $this->travel(1)->days();
        $locations->submit($this->admin, $product->id, 'transfer', 'gudang', 48, '', (string) Str::uuid(), 840, 40);
        $this->post(route('admin.beverages.pos.process'), ['keterangan_bayar' => 'tf_bca_qris', 'nama_staff' => 'Admin',
            'selected_products' => json_encode([['beverage_id' => $product->id, 'nama_produk' => $product->nama_produk, 'harga_satuan' => 5000, 'jumlah_beli' => 53]])])->assertSessionHasNoErrors();
        $this->travel(1)->days();
        $card = (new BeverageDailyCard)->build($product, '2026-12-01', '2026-12-25');
        $this->assertCount(25, $card['rows']);
        $this->assertNull($card['rows'][21]['warehouse']);
        $day = $card['rows'][23];
        $this->assertSame([40, 48, 88, 53, 265000, 35, 792, 33], array_map(fn ($key) => $day[$key], ['fridgeOpen', 'taken', 'available', 'sold', 'revenue', 'fridge', 'warehouse', 'boxes']));
        $single = (new BeverageDailyCard)->build($product, '2026-12-24', '2026-12-24');
        $this->assertSame([$day], $single['rows']);
        $this->assertSame(48, $single['totals']['taken']);
        $this->assertSame(35, $card['rows'][24]['fridgeOpen']);
        $this->assertSame(792, $card['rows'][24]['warehouse']);
        $this->get(route('admin.beverages.daily-card', ['produk' => $product->id, 'bulan' => '2026-12']))->assertOk()->assertSee('265.000');
        Livewire::test('pages::dashboard.admin.beverages.daily-card')->set('productId', $product->id)
            ->assertSee('Dus utuh')->assertDontSee('Sisa pcs')
            ->set('details', true)->assertSee('Koreksi gudang')->assertDontSee('Beda tgl.')->assertDontSee('Sisa pcs')->call('exportExcel')
            ->assertFileDownloaded('kartu-stok-'.$product->id.'-2026-12-01-sd-2026-12-25.xlsx')->set('endDate', '2027-01-01')->assertSee('Tanggal akhir tidak boleh melebihi hari ini.');
        $file = tempnam(sys_get_temp_dir(), 'daily-card');
        try {
            file_put_contents($file, Excel::raw(new BeverageDailyCardExport($product, $card), Format::XLSX));
            $sheet = IOFactory::load($file)->getActiveSheet();
            $this->assertEquals([40, 48, 88, 53, 265000, 35, 792, 33], array_map(fn ($key) => $sheet->getCell($key.'28')->getValue(), ['G', 'H', 'I', 'J', 'K', 'O', 'R', 'S']));
            $this->assertSame('S', $sheet->getHighestColumn());
            $this->assertSame('Dus utuh', $sheet->getCell('S4')->getValue());
            $this->assertSame('A4:S29', $sheet->getAutoFilter()->getRange());
            $this->assertSame('Air mineral', $sheet->getCell('B28')->getValue());
            $this->assertEquals(265000, $sheet->getCell('K30')->getValue());
            $this->assertNull($sheet->getCell('O26')->getValue());
        } finally {
            unlink($file);
        }
    }

    public function test_invoice_returns_and_corrections_are_separate_and_carry_across_months(): void
    {
        $product = Beverage::factory()->create(['stok_sekarang' => 0, 'isi_per_dus' => 12]);
        $product->forceFill(['ledger_start' => '2026-12-23', 'opening_balance' => 0])->save();
        $locations = new BeverageLocations;
        $locations->record($product, '2026-12-23', 0, 'opening', 'opening');
        app(SaveBeverageInvoice::class)->execute(['no_faktur' => 'DAILY-1', 'tanggal_order' => '2026-12-23', 'tanggal_menerima' => '2026-12-23', 'status' => 'lunas', 'metode_pembayaran' => 'cash',
            'items' => [['beverage_id' => $product->id, 'qty' => 3, 'harga_perdus' => 20000, 'total_pcs' => 36]]]);
        $locations->submit($this->admin, $product->id, 'transfer', 'gudang', 15, '', (string) Str::uuid(), 36, 0);
        $locations->submit($this->admin, $product->id, 'transfer', 'kulkas', 5, '', (string) Str::uuid(), 21, 15);
        $locations->submit($this->admin, $product->id, 'adjustment', 'kulkas', 8, 'Rusak', (string) Str::uuid(), 26, 10);
        $locations->submit($this->admin, $product->id, 'adjustment', 'gudang', 27, 'Koreksi', (string) Str::uuid(), 26, 8);
        $service = new BeverageDailyCard;
        $day = $service->build($product, '2026-12-01', '2026-12-23')['rows'][22];
        $this->assertSame([3, 36, 15, 5, -2, 1, 8, 27, 2], array_map(fn ($key) => $day[$key], ['invoiceBoxes', 'invoice', 'taken', 'returned', 'fridgeAdjustment', 'warehouseAdjustment', 'fridge', 'warehouse', 'boxes']));
        $this->travelTo(CarbonImmutable::parse('2027-01-01 12:00', 'Asia/Jakarta'));
        $next = $service->build($product, '2027-01-01', '2027-01-01')['rows'][0];
        $this->assertSame(8, $next['fridgeOpen']);
        $this->assertSame(27, $next['warehouseOpen']);
        $range = $service->build($product, '2026-12-31', '2027-01-01');
        $this->assertSame(['2026-12-31', '2027-01-01'], array_column($range['rows'], 'date'));
        $this->assertSame(27, $range['rows'][0]['warehouseOpen']);
        $this->assertSame(0, $range['totals']['invoice']);
        Livewire::withQueryParams(['mulai' => '2026-12-31', 'sampai' => '2027-01-01', 'produk' => $product->id])
            ->test('pages::dashboard.admin.beverages.daily-card')
            ->assertSee('Tanggal Awal')->assertSee('Tanggal Akhir')
            ->assertSee('31 Des 2026')->assertSee('01 Jan 2027')
            ->call('exportExcel')->assertFileDownloaded('kartu-stok-'.$product->id.'-2026-12-31-sd-2027-01-01.xlsx')
            ->set('endDate', '2026-12-30')->assertSee('Tanggal akhir tidak boleh sebelum tanggal awal.')
            ->set('startDate', '2026-02-30')->assertSee('Lengkapi tanggal awal')
            ->set('startDate', '')->assertSee('Lengkapi tanggal awal');
    }

    public function test_late_invoice_edit_and_cancellation_recalculate_from_receipt_date(): void
    {
        $product = Beverage::factory()->create(['stok_sekarang' => 0, 'isi_per_dus' => 24]);
        $product->forceFill(['ledger_start' => '2026-12-23', 'opening_balance' => 0])->save();
        $locations = new BeverageLocations;
        $locations->record($product, '2026-12-23', 0, 'opening', 'opening');
        $this->travel(1)->days();
        $save = app(SaveBeverageInvoice::class);
        $data = ['no_faktur' => 'LATE-1', 'tanggal_order' => '2026-12-23', 'tanggal_menerima' => '2026-12-23',
            'status' => 'lunas', 'metode_pembayaran' => 'cash',
            'items' => [['beverage_id' => $product->id, 'qty' => 1, 'harga_perdus' => 20000, 'total_pcs' => 24]]];
        $invoice = $save->execute($data);
        $service = new BeverageDailyCard;
        $card = $service->build($product, '2026-12-23', '2026-12-24');
        $this->assertSame([24, 0], array_column($card['rows'], 'invoice'));
        $this->assertSame([0, 24], array_column($card['rows'], 'warehouseOpen'));
        $this->assertSame([24, 24], array_column($card['rows'], 'warehouse'));
        $this->assertSame(24, (new BeverageDailyCardExport($product, $card))->array()[4][17]);

        $this->travel(1)->days();
        $data['items'][0] += ['id' => $invoice->items()->sole()->id, 'nama_barang' => $product->nama_produk];
        $data['items'][0]['total_pcs'] = 30;
        $preview = $save->previewCorrection($invoice->id, $data);
        $save->execute($data, null, $invoice->id, $preview['fingerprint']);
        $locations->submit($this->admin, $product->id, 'transfer', 'gudang', 10, '', (string) Str::uuid(), 30, 0);
        $past = $service->build($product, '2026-12-23', '2026-12-24');
        $this->assertSame([30, 30], array_column($past['rows'], 'warehouse'));
        $this->assertSame([0, 0], array_column($past['rows'], 'fridge'));
        $this->assertSame(30, $service->build($product, '2026-12-25', '2026-12-25')['rows'][0]['warehouseOpen']);

        $locations->submit($this->admin, $product->id, 'transfer', 'kulkas', 10, '', (string) Str::uuid(), 20, 10);
        $cancel = app(CancelBeverageInvoice::class);
        $cancel->execute($invoice->id, $cancel->preview($invoice->id)['fingerprint']);
        $voided = $service->build($product, '2026-12-23', '2026-12-25');
        $this->assertSame([0, 0, 0], array_column($voided['rows'], 'warehouse'));
        $this->assertSame(0, $voided['totals']['invoice']);
    }

    public function test_rescheduled_manual_restock_and_deleted_sale_update_historical_ranges(): void
    {
        $product = Beverage::factory()->create(['stok_sekarang' => 0, 'harga_jual' => 5000]);
        $product->forceFill(['ledger_start' => '2026-12-23', 'opening_balance' => 0])->save();
        $locations = new BeverageLocations;
        $locations->record($product, '2026-12-23', 0, 'opening', 'opening');
        $this->travel(1)->days();
        $restock = Livewire::test('pages::dashboard.admin.beverages.restock')
            ->call('selectProduct', $product->id)->set('tanggal', '2026-12-24')
            ->set('jumlah_tambah', 12)->call('store')->assertHasNoErrors();
        $service = new BeverageDailyCard;
        $this->assertSame(0, $service->build($product, '2026-12-23', '2026-12-23')['rows'][0]['warehouse']);
        $restock->call('edit', BeverageRestock::sole()->id)->set('edit_tanggal', '2026-12-23')->call('update')->assertHasNoErrors();
        $locations->submit($this->admin, $product->id, 'transfer', 'gudang', 10, '', (string) Str::uuid(), 12, 0);
        $this->post(route('admin.beverages.pos.process'), ['keterangan_bayar' => 'tf_bca_qris', 'nama_staff' => 'Admin',
            'selected_products' => json_encode([['beverage_id' => $product->id, 'nama_produk' => $product->nama_produk, 'harga_satuan' => 5000, 'jumlah_beli' => 2]])])->assertSessionHasNoErrors();
        $this->travel(1)->days();
        $past = $service->build($product, '2026-12-23', '2026-12-23')['rows'][0];
        $this->assertSame([12, 12, 0], [$past['manual'], $past['warehouse'], $past['fridge']]);
        $this->assertSame(8, $service->build($product, '2026-12-24', '2026-12-24')['rows'][0]['fridge']);
        $sale = BeverageSale::sole();
        $delete = app(DeleteBeverageSale::class);
        $delete->execute($sale->id, $delete->preview($sale->id)['fingerprint']);
        $card = $service->build($product, '2026-12-23', '2026-12-25');
        $this->assertSame([12, 0, 0], array_column($card['rows'], 'manual'));
        $this->assertSame([0, 10, 10], array_column($card['rows'], 'fridge'));
        $this->assertSame(0, $card['totals']['sold']);
    }

    public function test_backdated_usage_before_location_tracking_preserves_opening_and_closing_stock(): void
    {
        $product = Beverage::factory()->create(['stok_sekarang' => 50]);
        $locations = new BeverageLocations;
        $locations->record($product, '2026-12-23', 0, 'opening', 'opening');
        $locations->submit($this->admin, $product->id, 'transfer', 'gudang', 30, '', (string) Str::uuid(), 50, 0);
        $locations->record($product->refresh(), '2026-12-22', -1, 'operational', 'sale:4876');
        $this->travel(1)->days();

        $service = new BeverageDailyCard;
        $rows = $service->build($product, '2026-12-22', '2026-12-24')['rows'];
        $this->assertNull($rows[0]['fridgeOpen']);
        $this->assertSame(0, $rows[1]['fridgeOpen']);
        $this->assertSame(30, $rows[1]['available']);
        $this->assertSame(-1, $rows[1]['fridgeAdjustment']);
        $this->assertSame(29, $rows[1]['fridge']);
        $this->assertSame(29, $rows[2]['fridgeOpen']);
        $this->assertSame(0, $rows[2]['fridgeAdjustment']);
        $this->assertSame([$rows[1]], $service->build($product, '2026-12-23', '2026-12-23')['rows']);
    }

    public function test_prior_history_and_late_operational_approval_do_not_invent_or_double_count_stock(): void
    {
        $p = Beverage::factory()->create(['stok_sekarang' => 50]);
        $p->forceFill(['ledger_start' => '2026-12-01', 'opening_balance' => 50])->save();
        $locations = new BeverageLocations;
        $locations->record($p, '2026-12-23', 0, 'opening', 'opening');
        $locations->submit($this->admin, $p->id, 'transfer', 'gudang', 10, '', (string) Str::uuid(), 50, 0);
        $staff = User::factory()->create(['role' => 'kasir_minum']);
        $approval = app(BeverageOperationalApproval::class);
        $request = $approval->submit($staff, ['selected_products' => [['beverage_id' => $p->id, 'jumlah_beli' => 3]], 'reason' => 'Rapat', 'keterangan_bayar' => 'operasional']);
        $this->travel(1)->days();
        $approval->approve($this->admin, $request->id);
        $service = new BeverageDailyCard;
        $history = $service->build($p, '2026-11-01', '2026-11-30');
        $this->assertNull($history['totals']['taken']);
        $this->assertNull($history['rows'][0]['fridge']);
        $card = $service->build($p, '2026-12-01', '2026-12-24');
        $this->assertSame(3, $card['totals']['operational']);
        $this->assertSame(0, $card['totals']['sold']);
        $this->assertSame(0, $card['totals']['revenue']);
        $this->assertSame(3, $card['rows'][22]['operational']);
        $this->assertSame(7, $card['rows'][22]['fridge']);
        $this->assertSame(7, $card['rows'][23]['fridgeOpen']);
        $this->assertSame(0, $card['rows'][23]['operational']);
        $this->assertSame([$card['rows'][22]], $service->build($p, '2026-12-23', '2026-12-23')['rows']);
        $this->assertSame(7, $card['rows'][23]['fridge']);
        $this->assertNull($card['rows'][23]['boxes']);
        $this->assertArrayNotHasKey('loose', $card['rows'][23]);
    }
}
