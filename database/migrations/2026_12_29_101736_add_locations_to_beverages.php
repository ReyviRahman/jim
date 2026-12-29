<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('beverages')->where('stok_sekarang', '<', 0)->exists()) {
            throw new RuntimeException('Periksa saldo minuman negatif sebelum aktivasi.');
        }
        $totals = DB::table('beverage_stock_movements')->selectRaw('beverage_id,SUM(quantity) AS delta')->groupBy('beverage_id');
        if (DB::table('beverages as b')->leftJoinSub($totals, 't', 't.beverage_id', '=', 'b.id')
            ->where('b.ledger_start', '<=', now('Asia/Jakarta')->toDateString())
            ->whereRaw('b.stok_sekarang <> COALESCE(b.opening_balance,b.stok_sekarang) + COALESCE(t.delta,0)')->exists()) {
            throw new RuntimeException('Saldo minuman tidak cocok dengan kartu stok. Periksa sebelum aktivasi.');
        }
        Schema::table('beverages', function (Blueprint $table): void {
            $table->unsignedInteger('stok_kulkas')->default(0);
        });
        DB::statement('ALTER TABLE beverages ADD CONSTRAINT beverages_location_balance CHECK (stok_kulkas <= stok_sekarang AND stok_sekarang >= 0)');
        Schema::create('beverage_location_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('beverage_id')->constrained()->restrictOnDelete();
            $table->string('reference', 120);
            $table->string('kind', 24);
            $table->integer('warehouse_before');
            $table->integer('fridge_before');
            $table->integer('warehouse_after');
            $table->integer('fridge_after');
            $table->string('reason')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->date('effective_date');
            $table->dateTime('recorded_at');
            $table->unique(['beverage_id', 'reference']);
            $table->index(['beverage_id', 'recorded_at']);
            $table->index('recorded_at');
            $table->index('reference');
        });
        $time = now('Asia/Jakarta');
        DB::table('beverage_location_movements')->insertUsing(
            ['beverage_id', 'reference', 'kind', 'warehouse_before', 'fridge_before', 'warehouse_after', 'fridge_after', 'effective_date', 'recorded_at'],
            DB::table('beverages')->selectRaw("id,'opening','opening',0,0,stok_sekarang,0,?,?", [$time->toDateString(), $time])
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('beverage_location_movements');
        DB::statement('ALTER TABLE beverages DROP CONSTRAINT beverages_location_balance');
        Schema::table('beverages', function (Blueprint $table): void {
            $table->dropColumn('stok_kulkas');
        });
    }
};
