<?php

namespace Tests\Feature;

use App\Actions\BeverageLocations;
use App\Actions\BeverageStockLedger;
use App\Models\Beverage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class BeverageLocationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_transfer_adjustment_and_daily_report(): void
    {
        $admin = User::factory()->create(['role' => 'manager_offline']);
        $this->actingAs($admin);
        $p = Beverage::factory()->create(['stok_sekarang' => 60]);
        $today = now('Asia/Jakarta')->toDateString();
        $p->forceFill(['ledger_start' => $today, 'opening_balance' => 60])->save();
        $this->assertSame(60, $p->stok_gudang);
        $this->assertSame(0, $p->stok_kulkas);
        $locations = new BeverageLocations;
        $token = (string) Str::uuid();
        for ($i = 0; $i < 2; $i++) {
            $locations->submit($admin, $p->id, 'transfer', 'gudang', 12, '', $token, 60, 0);
        }
        $this->assertDatabaseCount('beverage_location_movements', 1);
        $this->assertDatabaseCount('beverage_stock_movements', 0);
        $form = Livewire::test('pages::dashboard.admin.beverages.index')
            ->call('openLocation', $p->id, 'adjustment')->assertSee('Stok aktual')
            ->set('stockLocation', 'kulkas')->set('stockAmount', 10)->set('stockReason', 'Rusak')
            ->call('saveLocation')->assertHasNoErrors()->assertDispatched('stock-updated')
            ->set('showHistory', true)->set('historyKind', 'adjustment')->assertSee('Rusak');
        $this->assertSame(58, $p->refresh()->stok_sekarang);
        $this->assertSame(48, $p->stok_gudang);
        $locations->submit($admin, $p->id, 'transfer', 'kulkas', 3, '', (string) Str::uuid(), 48, 10);
        $row = (new BeverageStockLedger)->report(collect([$p->refresh()]), $today, $today)->current()[$p->id];
        $this->assertSame([51, 7, -2, 58], [$row['warehouse'], $row['fridge'], $row['adjustment'], $row['close']]);
        $locations->submit($admin, $p->id, 'adjustment', 'gudang', 0, 'Rusak', (string) Str::uuid(), 51, 7);
        $this->assertSame(7, $p->refresh()->stok_sekarang);
        $this->assertSame(7, $p->stok_kulkas);
    }

    public function test_cashiers_can_transfer_both_ways_but_cannot_adjust(): void
    {
        $p = Beverage::factory()->create(['stok_sekarang' => 10]);
        foreach (['kasir_gym', 'kasir_minum'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]));
            Livewire::test('pages::dashboard.admin.beverages.pos')->call('openLocation', $p->id, 'transfer', 2)
                ->assertSet('stockAmount', 2)->call('saveLocation')->assertHasNoErrors();
            $this->assertSame(2, $p->refresh()->stok_kulkas);
            Livewire::test('pages::dashboard.admin.beverages.index')->call('openLocation', $p->id)
                ->set('stockLocation', 'kulkas')->set('stockAmount', 2)->call('saveLocation')->assertHasNoErrors();
            $this->assertSame(0, $p->refresh()->stok_kulkas);
            Livewire::test('pages::dashboard.admin.beverages.index')->call('openLocation', $p->id, 'adjustment')->assertForbidden();
        }
    }

    public function test_invalid_amounts_and_stale_previews_are_rejected(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $p = Beverage::factory()->create(['stok_sekarang' => 10]);
        $locations = new BeverageLocations;
        foreach ([['transfer', 0, 10], ['transfer', 11, 10], ['adjustment', 10, 10], ['adjustment', -1, 10], ['adjustment', 8, 9]] as [$kind,$amount,$before]) {
            try {
                $locations->submit($admin, $p->id, $kind, 'gudang', $amount, 'Koreksi', (string) Str::uuid(), $before, 0);
                $this->fail('Perubahan tidak valid diterima');
            } catch (ValidationException) {
                $this->assertSame(10, $p->refresh()->stok_sekarang);
            }
        }
        $this->assertDatabaseCount('beverage_location_movements', 0);
    }

    public function test_checkout_cannot_use_warehouse_stock_even_for_duplicate_lines(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $p = Beverage::factory()->create(['stok_sekarang' => 10]);
        $item = ['beverage_id' => $p->id, 'nama_produk' => $p->nama_produk, 'harga_satuan' => 1000, 'jumlah_beli' => 1];
        $sale = ['keterangan_bayar' => 'tf_bca_qris', 'nama_staff' => 'Admin', 'checkout_id' => (string) Str::uuid(), 'selected_products' => json_encode([$item, $item])];
        foreach ([0, 1] as $fridge) {
            $this->post(route('admin.beverages.pos.process'), $sale)->assertSessionHasErrors('stock');
            $this->assertDatabaseCount('beverage_sales', 0);
            (new BeverageLocations)->submit($admin, $p->id, 'transfer', 'gudang', 1, '', (string) Str::uuid(), 10 - $fridge, $fridge);
        }
        $this->post(route('admin.beverages.pos.process'), $sale)->assertSessionHas('success');
        $this->assertSame(8, $p->refresh()->stok_gudang);
        $this->assertSame(0, $p->stok_kulkas);
    }
}
