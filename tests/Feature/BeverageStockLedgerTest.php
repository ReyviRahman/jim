<?php

namespace Tests\Feature;

use App\Actions\BeverageLocations;
use App\Actions\BeverageOperationalApproval;
use App\Actions\BeverageStockLedger;
use App\Actions\CancelBeverageInvoice;
use App\Actions\DeleteBeverageSale;
use App\Actions\SaveBeverageInvoice;
use App\Actions\SettleBeverageDebt;
use App\Exports\BeverageInvoiceExport;
use App\Models\Beverage;
use App\Models\BeverageRestock;
use App\Models\BeverageSale;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class BeverageStockLedgerTest extends TestCase
{
    use RefreshDatabase;

    public function test_late_invoice_sale_retry_and_reversals_reconcile_without_snapshots(): void
    {
        $this->travelTo(CarbonImmutable::parse('2030-03-04 00:00:01', 'Asia/Jakarta'));
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $product = Beverage::factory()->create(['stok_sekarang' => 20, 'stok_kulkas' => 5]);
        $this->artisan('beverages:open-ledger --confirm-balances')->assertSuccessful();
        $this->travelTo(CarbonImmutable::parse('2030-03-06 12:00', 'Asia/Jakarta'));
        $invoice = app(SaveBeverageInvoice::class)->execute([
            'no_faktur' => 'F-2030', 'tanggal_order' => '2030-03-04', 'tanggal_menerima' => '2030-03-04',
            'status' => 'lunas', 'metode_pembayaran' => 'cash',
            'items' => [['beverage_id' => $product->id, 'qty' => 1, 'harga_perdus' => 5000, 'total_pcs' => 10]],
        ]);
        $sale = ['checkout_id' => (string) Str::uuid(), 'nama_staff' => 'Admin', 'keterangan_bayar' => 'hutang', 'nama_penghutang' => 'Uji',
            'tanggal' => '2030-03-04 23:59:59', 'cash_received' => '15000',
            'selected_products' => json_encode([['beverage_id' => $product->id, 'nama_produk' => $product->nama_produk, 'jumlah_beli' => 3, 'harga_satuan' => 5000]])];
        foreach ([1, 2] as $attempt) {
            $this->post(route('admin.beverages.pos.process'), $sale)->assertSessionHasNoErrors();
        }
        $this->assertDatabaseCount('beverage_stock_movements', 2);
        $this->assertDatabaseCount('beverage_stok_snapshots', 0);
        $report = iterator_to_array((new BeverageStockLedger)->report(collect([$product->refresh()]), '2030-03-04', '2030-03-06'));
        $this->assertSame(20, $report['2030-03-04'][$product->id]['open']);
        $this->assertSame(27, $report['2030-03-05'][$product->id]['open']);
        $this->assertSame(27, $report['2030-03-06'][$product->id]['close']);
        $this->assertSame(27, $product->stok_sekarang);
        $summary = (new BeverageInvoiceExport('2030-03-04', '2030-03-06'))->view()->getData()['stockSummary']['rows'][0];
        $this->assertSame([20, 10, 3, 27], [$summary['opening'], $summary['added'], $summary['sold'], $summary['closing']]);
        Livewire::test('pages::dashboard.admin.beverages.index')->set('start_date', '2030-03-05')
            ->assertSee($product->nama_produk)->assertDontSee('Kartu stok')->assertDontSee('Catat penyesuaian');
        $id = BeverageSale::sole()->id;
        $this->assertTrue(app(SettleBeverageDebt::class)->execute($id, 'deposit_hutang_cash'));
        $this->assertDatabaseCount('beverage_stock_movements', 2);
        $this->artisan('beverages:open-ledger --confirm-balances')->assertSuccessful();
        $this->assertSame(20, $product->refresh()->opening_balance);
        $sales = BeverageSale::orderBy('id')->get()->toArray();
        Livewire::test('pages::dashboard.admin.beverages.invoice-edit', ['invoice' => $invoice->id])
            ->set('items.0.total_pcs', 6)->call('update')->assertSee('27 → 23 pcs')
            ->call('confirmCorrection')->assertHasNoErrors();
        $corrected = iterator_to_array((new BeverageStockLedger)->report(collect([$product->refresh()]), '2030-03-04', '2030-03-06'));
        $this->assertSame(23, $corrected['2030-03-04'][$product->id]['close']);
        $this->assertSame(23, $corrected['2030-03-05'][$product->id]['open']);
        $this->assertSame(23, $product->stok_sekarang);
        $this->assertSame($sales, BeverageSale::orderBy('id')->get()->toArray());
        $delete = app(DeleteBeverageSale::class);
        $delete->execute($id, $delete->preview($id)['fingerprint']);
        $cancel = app(CancelBeverageInvoice::class);
        $cancel->execute($invoice->id, $cancel->preview($invoice->id)['fingerprint']);
        $this->assertSame(20, $product->refresh()->stok_sekarang);
        $this->assertDatabaseCount('beverage_stock_movements', 5);
        $this->assertDatabaseHas('beverage_stock_movements', ['effective_date' => '2030-03-04', 'created_at' => '2030-03-06 12:00:00', 'reference' => 'sale:'.$id.':cancel']);
    }

    public function test_next_day_cutover_keeps_the_last_sale_before_midnight_in_the_opening_balance(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->travelTo(CarbonImmutable::parse('2030-03-04 23:59:58', 'Asia/Jakarta'));
        $product = Beverage::factory()->create(['stok_sekarang' => 20, 'stok_kulkas' => 5]);
        $this->artisan('beverages:open-ledger --next-day')->assertSuccessful();
        $sale = ['nama_staff' => 'Admin', 'keterangan_bayar' => 'cash', 'cash_received' => '10000',
            'selected_products' => json_encode([['beverage_id' => $product->id, 'nama_produk' => $product->nama_produk, 'jumlah_beli' => 2, 'harga_satuan' => 5000]])];
        $this->post(route('admin.beverages.pos.process'), $sale)->assertSessionHasNoErrors();
        $this->travelTo(CarbonImmutable::parse('2030-03-05 00:00:01', 'Asia/Jakarta'));
        $this->post(route('admin.beverages.pos.process'), $sale)->assertSessionHasNoErrors();
        $rows = iterator_to_array((new BeverageStockLedger)->report(collect([$product->refresh()]), '2030-03-04', '2030-03-05'));
        $this->assertSame(18, $rows['2030-03-04'][$product->id]['close']);
        $this->assertSame(18, $rows['2030-03-05'][$product->id]['open']);
        $this->assertSame(16, $rows['2030-03-05'][$product->id]['close']);
        $this->assertDatabaseCount('beverage_stock_movements', 1);
    }

    public function test_restock_correction_and_operational_approval_preserve_history(): void
    {
        $this->travelTo(CarbonImmutable::parse('2030-03-06 12:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $product = Beverage::factory()->create(['stok_sekarang' => 4]);
        $product->forceFill(['ledger_start' => '2030-03-04', 'opening_balance' => 4])->save();
        $form = Livewire::test('pages::dashboard.admin.beverages.restock')
            ->set('beverage_id', $product->id)->set('tanggal', '2030-03-04')->set('jumlah_tambah', 8)
            ->call('store')->assertHasNoErrors();
        $restock = BeverageRestock::sole();
        $form->call('edit', $restock->id)->set('edit_tanggal', '2030-03-05')->set('edit_jumlah_tambah', 5)
            ->call('update')->assertHasNoErrors();
        app(BeverageLocations::class)->submit($admin, $product->id, 'transfer', 'gudang', 7, '', (string) Str::uuid(), 9, 0);
        $action = app(BeverageOperationalApproval::class);
        $request = $action->submit($admin, ['selected_products' => [['beverage_id' => $product->id, 'jumlah_beli' => 7]],
            'reason' => 'Rapat', 'keterangan_bayar' => 'operasional']);
        $action->approve($admin, $request->id);
        $this->assertSame(2, $product->refresh()->stok_sekarang);
        $form->set('deleteId', $restock->id)->call('executeDelete')->assertHasErrors('stock');
        $this->assertDatabaseCount('beverage_stock_movements', 4);
        $rows = iterator_to_array((new BeverageStockLedger)->report(collect([$product]), '2030-03-04', '2030-03-06'));
        $this->assertSame(4, $rows['2030-03-04'][$product->id]['close']);
        $this->assertSame(9, $rows['2030-03-05'][$product->id]['close']);
        $last = $rows['2030-03-06'][$product->id];
        $this->assertSame(2, $last['close']);
        $this->assertSame([0, 7, 0], [$last['sold'], $last['operational'], $last['revenue']]);
    }

    public function test_range_reads_multi_year_history_in_a_fixed_number_of_queries(): void
    {
        $product = Beverage::factory()->create(['stok_sekarang' => 0]);
        $product->forceFill(['ledger_start' => '2026-01-01', 'opening_balance' => 0])->save();
        $start = CarbonImmutable::parse('2026-01-01');
        for ($year = 0; $year < 5; $year++) {
            $entries = [];
            for ($day = 0; $day < 365; $day++) {
                $date = $start->addYears($year)->addDays($day)->toDateString();
                $entries[] = ['beverage_id' => $product->id, 'effective_date' => $date, 'created_at' => $date,
                    'quantity' => 1, 'kind' => 'restock', 'reference' => 'restock:'.$date];
            }
            DB::table('beverage_stock_movements')->insert($entries);
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $report = iterator_to_array((new BeverageStockLedger)->report(collect([$product]), '2030-01-01', '2030-01-31'));
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }
        $this->assertSame(1460, $report['2030-01-01'][$product->id]['open']);
        $this->assertSame(1491, $report['2030-01-31'][$product->id]['close']);
        $this->assertCount(2, array_filter($queries, fn ($q) => str_contains($q['query'], 'beverage_stock_movements')));
    }
}
