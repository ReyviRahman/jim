<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('beverages', function (Blueprint $table): void {
            $table->date('ledger_start')->nullable();
            $table->integer('opening_balance')->nullable();
        });
        Schema::create('beverage_stock_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('beverage_id')->constrained()->restrictOnDelete();
            $table->date('effective_date');
            $table->integer('quantity');
            $table->string('kind', 24);
            $table->string('reference', 120);
            $table->string('reason')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamp('created_at');
            $table->index(['beverage_id', 'effective_date']);
            $table->unique(['beverage_id', 'reference']);
        });
        Schema::create('beverage_checkout_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('beverage_checkout_requests');
        Schema::dropIfExists('beverage_stock_movements');
        Schema::table('beverages', function (Blueprint $table): void {
            $table->dropColumn(['ledger_start', 'opening_balance']);
        });
    }
};
