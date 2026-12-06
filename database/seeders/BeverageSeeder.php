<?php

namespace Database\Seeders;

use App\Models\Beverage;
use Illuminate\Database\Seeder;

class BeverageSeeder extends Seeder
{
    public function run(): void
    {
        Beverage::factory()->count(50)->afterCreating(function (Beverage $beverage): void {
            $beverage->forceFill([
                'ledger_start' => now('Asia/Jakarta')->toDateString(),
                'opening_balance' => $beverage->stok_sekarang,
            ])->save();
        })->create();
    }
}
