<?php

namespace Tests\Feature;

use App\Exports\BeverageStockExport;
use App\Models\Beverage;
use App\Models\BeverageSale;
use App\Models\DepositBeverage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class BeverageWorkflowRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
    }

    private function product(string $name, int $stock): Beverage
    {
        $product = Beverage::factory()->create(['nama_produk' => $name, 'harga_jual' => 5000, 'stok_sekarang' => $stock]);
        $product->forceFill(['ledger_start' => now()->toDateString(), 'opening_balance' => $stock])->save();

        return $product;
    }

    private function checkout(Beverage $product, string $method): array
    {
        return ['checkout_id' => (string) Str::uuid(), 'keterangan_bayar' => $method, 'nama_staff' => 'Kasir',
            'selected_products' => json_encode([['beverage_id' => $product->id, 'nama_produk' => $product->nama_produk,
                'jumlah_beli' => 2, 'harga_satuan' => 5000]])];
    }

    public function test_product_pages_lifecycle_and_search_preserve_stock(): void
    {
        Livewire::test('pages::dashboard.admin.beverages.create')->set('nama_produk', 'Teh uji')->set('harga_modal', 2000)
            ->set('harga_jual', 5000)->set('stok_awal', 8)->call('store')->assertHasNoErrors();
        $product = Beverage::sole();
        foreach (['index', 'create', 'pos', 'restock', 'sales', 'hutang', 'deposit', 'invoice', 'invoice.create'] as $page) {
            $this->get(route('admin.beverages.'.$page))->assertOk();
        }
        $this->get(route('admin.beverages.edit', $product))->assertOk();
        Livewire::test('pages::dashboard.admin.beverages.edit', ['beverage' => $product])
            ->set('nama_produk', 'Teh dingin')->call('update')->assertHasNoErrors();
        $index = Livewire::test('pages::dashboard.admin.beverages.index');
        $index->call('delete', $product->id);
        $this->getJson('/api/beverages/search?q=dingin')->assertOk()->assertJsonCount(0);
        $index->call('restore', $product->id);
        $this->getJson('/api/beverages/search?q=dingin')->assertOk()->assertJsonPath('0.stok_sekarang', 8);
        $this->assertDatabaseCount('beverage_stock_movements', 0);
    }

    public function test_retry_of_a_consumed_deposit_returns_success_and_posts_only_once(): void
    {
        $product = $this->product('Kopi', 5);
        $deposit = DepositBeverage::create(['nama_pelanggan' => 'Rina', 'nominal' => 8000, 'sisa_nominal' => 8000]);
        $this->getJson('/api/beverages/deposits?q=Rina')->assertOk()->assertJsonPath('0.id', $deposit->id);
        $payload = $this->checkout($product, 'deposit') + ['selected_deposit_id' => $deposit->id, 'secondary_payment_method' => 'tf_bca_qris'];
        $this->post(route('admin.beverages.pos.process'), $payload)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->post(route('admin.beverages.pos.process'), $payload)->assertSessionMissing('error')->assertSessionHas('success');
        $this->assertSame(3, $product->refresh()->stok_sekarang);
        $this->assertSame(0, $deposit->refresh()->sisa_nominal);
        $this->assertSame(2000, BeverageSale::sole()->total_harga);
        $this->assertDatabaseCount('beverage_stock_movements', 1);
    }

    public function test_insufficient_second_item_rolls_back_the_whole_checkout_and_can_be_retried(): void
    {
        $first = $this->product('Air', 4);
        $second = $this->product('Susu', 1);
        $payload = $this->checkout($first, 'tf_bca_qris');
        $payload['selected_products'] = json_encode(array_merge(json_decode($payload['selected_products'], true),
            json_decode($this->checkout($second, 'tf_bca_qris')['selected_products'], true)));
        $this->post(route('admin.beverages.pos.process'), $payload)->assertSessionHasErrors('stock');
        $this->assertDatabaseCount('beverage_sales', 0);
        $this->assertDatabaseCount('beverage_stock_movements', 0);
        $this->assertDatabaseCount('beverage_checkout_requests', 0);
        $this->assertSame(4, $first->refresh()->stok_sekarang);
        $payload['selected_products'] = $this->checkout($first, 'tf_bca_qris')['selected_products'];
        $this->post(route('admin.beverages.pos.process'), $payload)->assertSessionHasNoErrors();
        $this->assertSame(2, $first->refresh()->stok_sekarang);
    }

    public function test_downloaded_stock_workbook_reconciles_checkout_and_next_day_without_activity(): void
    {
        $product = $this->product('Teh uji', 8);
        $this->post(route('admin.beverages.pos.process'), $this->checkout($product, 'cash') + [
            'cash_received' => 15000, 'save_change_as_deposit' => true, 'deposit_customer_name' => 'Rina',
        ])->assertSessionHasNoErrors();
        $this->assertSame(5000, DepositBeverage::sole()->sisa_nominal);
        $start = now()->toDateString();
        $this->travel(1)->days();
        $end = now()->toDateString();
        $sales = Livewire::test('pages::dashboard.admin.beverages.sales')->set('dateStart', $start)->set('dateEnd', $end);
        $sales->call('exportExcel')->assertFileDownloaded();
        $sales->call('exportExcelDetail')->assertFileDownloaded();
        $path = tempnam(sys_get_temp_dir(), 'beverage-stock');
        try {
            file_put_contents($path, Excel::raw(new BeverageStockExport(null, $start, $end, true), ExcelFormat::XLSX));
            $sheet = IOFactory::load($path)->getActiveSheet();
            $results = [];
            foreach ($sheet->toArray() as $row) {
                if ($row[0] === $product->nama_produk && is_numeric($row[3]) && is_numeric($row[8])) {
                    $results[] = [(int) $row[3], (int) $row[6], (int) $row[8]];
                }
            }
            $this->assertSame([[8, 2, 6], [6, 0, 6]], $results);
        } finally {
            unlink($path);
        }
    }
}
