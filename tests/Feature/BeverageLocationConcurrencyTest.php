<?php

namespace Tests\Feature;

use App\Actions\BeverageLocations;
use App\Actions\BeverageOperationalApproval;
use App\Models\Beverage;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class BeverageLocationConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    protected function beforeTruncatingDatabase(): void
    {
        RefreshDatabaseState::$migrated = false;
    }

    public static function operations(): array
    {
        return ['dua kasir' => [false], 'transfer dan persetujuan' => [true]];
    }

    #[DataProvider('operations')]
    public function test_waiting_transaction_rechecks_the_last_fridge_item(bool $operational): void
    {
        $actor = User::factory()->create(['role' => 'kasir_minum']);
        $second = User::factory()->create(['role' => 'admin']);
        $product = Beverage::factory()->create(['stok_sekarang' => 10, 'stok_kulkas' => 1]);
        $items = [['beverage_id' => $product->id, 'jumlah_beli' => 1, 'harga_satuan' => 5000, 'nama_produk' => $product->nama_produk]];
        $sale = ['keterangan_bayar' => 'tf_bca_qris', 'nama_staff' => 'Kasir', 'selected_products' => json_encode($items)];
        $pending = $operational ? app(BeverageOperationalApproval::class)->submit($actor, ['selected_products' => $items, 'reason' => 'Rapat', 'keterangan_bayar' => 'operasional']) : null;
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        $app=require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        config(['database.default'=>'mysql','database.connections.mysql'=>json_decode(getenv('LOCATION_DB'),true),'session.driver'=>'array']);
        Illuminate\Support\Facades\DB::purge('mysql');
        $user=auth()->loginUsingId((int)getenv('LOCATION_USER'));
        echo "ready\n";
        flush();
        try{
            if(getenv('LOCATION_REQUEST')){
                app(App\Actions\BeverageOperationalApproval::class)->approve($user,(int)getenv('LOCATION_REQUEST'));
            }else{
                $request=Illuminate\Http\Request::create('/admin/beverages/pos/process','POST',json_decode(getenv('LOCATION_SALE'),true));
                $request->setUserResolver(fn()=>$user);
                app(App\Http\Controllers\BeverageApiController::class)->processSale($request);
            }
        }catch(Illuminate\Validation\ValidationException $error){
            echo $error->getMessage();
        }
        PHP;
        $process = new Process([PHP_BINARY, '-r', $code], base_path(), ['APP_ENV' => 'testing', 'LOCATION_DB' => json_encode(config('database.connections.mysql')), 'LOCATION_USER' => (string) $second->id, 'LOCATION_REQUEST' => (string) $pending?->id, 'LOCATION_SALE' => json_encode($sale)]);
        try {
            DB::transaction(function () use ($process, $product, $operational, $actor, $sale): void {
                Beverage::lockForUpdate()->findOrFail($product->id);
                $process->start();
                while ($process->isRunning() && ! str_contains($process->getOutput(), 'ready')) {
                    $process->checkTimeout();
                    usleep(10000);
                }
                $this->assertStringContainsString('ready', $process->getOutput(), $process->getErrorOutput());
                usleep(200000);
                $this->assertTrue($process->isRunning(), $process->getErrorOutput());
                if ($operational) {
                    (new BeverageLocations)->submit($actor, $product->id, 'transfer', 'kulkas', 1, '', (string) Str::uuid(), 9, 1);
                } else {
                    $this->actingAs($actor)->post(route('admin.beverages.pos.process'), $sale)->assertSessionHasNoErrors();
                }
            });
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $this->assertStringContainsString('kulkas tidak mencukupi', $process->getOutput());
            $this->assertSame(0, $product->refresh()->stok_kulkas);
            $this->assertSame($operational ? 10 : 9, $product->stok_gudang);
            $this->assertDatabaseCount('beverage_sales', $operational ? 0 : 1);
            $this->assertDatabaseCount('beverage_location_movements', 1);
            if ($pending) {
                $this->assertSame('pending', $pending->refresh()->status);
            }
        } finally {
            $process->stop();
            $pending?->items()->delete();
            $pending?->delete();
            $product->sales()->delete();
            DB::table('beverage_location_movements')->where('beverage_id', $product->id)->delete();
            $product->forceDelete();
            $actor->delete();
            $second->delete();
        }
    }
}
