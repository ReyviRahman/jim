<?php

namespace App\Console\Commands;

use App\Models\Beverage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class OpenBeverageStockLedger extends Command
{
    protected $signature = 'beverages:open-ledger {--next-day : Mulai besok WIB menggunakan saldo buku akhir hari ini} {--confirm-balances : Saldo sudah dicocokkan sebelum transaksi pertama hari ini}';

    protected $description = 'Tetapkan saldo pembuka kartu stok sekali pada awal hari operasional WIB';

    public function handle(): int
    {
        $today = now('Asia/Jakarta')->toDateString();

        return DB::transaction(function () use ($today): int {
            $products = Beverage::withTrashed()->whereNull('ledger_start')->orderBy('id')->lockForUpdate()->get();
            if ($products->isEmpty()) {
                $this->info('Semua produk sudah memiliki saldo pembuka.');

                return self::SUCCESS;
            }
            $this->table(['ID', 'Produk', 'Saldo pembuka'], $products->map(fn ($p) => [$p->id, $p->nama_produk, $p->stok_sekarang]));
            if ($this->option('next-day')) {
                $start = now('Asia/Jakarta')->addDay()->toDateString();
                Beverage::withTrashed()->whereKey($products->modelKeys())->update(['ledger_start' => $start]);
                $this->info('Kartu stok mulai '.$start.' WIB. Saldo akhir hari ini menjadi saldo pembuka.');

                return self::SUCCESS;
            }
            if (! $this->option('confirm-balances')) {
                $this->info('Pratinjau. Cocokkan saldo sebelum menjalankan --confirm-balances.');

                return self::SUCCESS;
            }
            foreach (['beverage_sales', 'beverage_restocks'] as $table) {
                if (DB::table($table)->whereIn('beverage_id', $products->modelKeys())->where('created_at', '>=', $today)->exists()) {
                    $this->error('Sudah ada aktivitas hari ini. Lakukan peralihan sebelum transaksi pertama pada hari berikutnya.');

                    return self::FAILURE;
                }
            }
            Beverage::withTrashed()->whereKey($products->modelKeys())->update(['ledger_start' => $today, 'opening_balance' => DB::raw('stok_sekarang')]);
            $this->info('Saldo pembuka ditetapkan untuk '.$today.' WIB.');

            return self::SUCCESS;
        }, 3);
    }
}
