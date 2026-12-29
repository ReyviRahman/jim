<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;

class BeverageSale extends Model
{
    use HasFactory;

    protected $fillable = [
        'operational_request_id',
        'beverage_id',
        'deposit_beverage_id',
        'deposit_amount',
        'save_deposit',
        'parent_beverage_sale_id',
        'nama_produk',
        'nama_staff',
        'waktu_transaksi',
        'shift',
        'jumlah_beli',
        'harga_satuan',
        'total_harga',
        'keterangan_bayar',
        'nama_penghutang',
        'is_lunas',
    ];

    protected function casts(): array
    {
        return [
            'waktu_transaksi' => 'datetime',
            'jumlah_beli' => 'integer',
            'harga_satuan' => 'integer',
            'total_harga' => 'integer',
            'deposit_amount' => 'integer',
            'save_deposit' => 'integer',
        ];
    }

    /** The upper date bound is exclusive. Split payments include the redeemed deposit once. */
    public static function stockTotals(array $ids, string $from, string $until, bool $daily = true): Collection
    {
        return self::query()->whereIn('beverage_id', $ids)
            ->where('waktu_transaksi', '>=', $from)->where('waktu_transaksi', '<', $until)
            ->whereNotIn('keterangan_bayar', ['deposit_hutang_cash', 'deposit_hutang_qris', 'pengeluaran_umum'])
            ->selectRaw("beverage_id,
                SUM(IF(keterangan_bayar='operasional',0,jumlah_beli)) AS sold,
                SUM(IF(keterangan_bayar='operasional',jumlah_beli,0)) AS operational,
                SUM(IF(keterangan_bayar='operasional',0,total_harga + IF(keterangan_bayar='deposit',0,COALESCE(deposit_amount,0)))) AS revenue,
                MIN(IF(keterangan_bayar='operasional',NULL,harga_satuan)) AS low_price,
                MAX(IF(keterangan_bayar='operasional',NULL,harga_satuan)) AS high_price")
            ->groupBy('beverage_id')
            ->when($daily, fn ($query) => $query->selectRaw('DATE(waktu_transaksi) AS day')->groupBy('day'))
            ->toBase()->get();
    }

    public function isProductSale(): bool
    {
        return ! in_array($this->keterangan_bayar, ['operasional', 'pengeluaran_umum', 'deposit_hutang_cash', 'deposit_hutang_qris'], true);
    }

    public function productRevenue(): int
    {
        if (! $this->isProductSale()) {
            return 0;
        }

        return $this->total_harga + ($this->keterangan_bayar === 'deposit' ? 0 : (int) $this->deposit_amount);
    }

    public function cashMovement(): int
    {
        return match ($this->keterangan_bayar) {
            'cash' => $this->total_harga + (int) $this->save_deposit,
            'deposit_hutang_cash' => $this->total_harga,
            'pengeluaran_umum' => -$this->total_harga,
            default => 0,
        };
    }

    public function beverage(): BelongsTo
    {
        return $this->belongsTo(Beverage::class);
    }

    public function depositBeverage(): BelongsTo
    {
        return $this->belongsTo(DepositBeverage::class);
    }

    public function parentBeverageSale(): BelongsTo
    {
        return $this->belongsTo(BeverageSale::class, 'parent_beverage_sale_id');
    }

    public function childBeverageSales(): HasMany
    {
        return $this->hasMany(BeverageSale::class, 'parent_beverage_sale_id');
    }

    public function changeDeposit(): HasOne
    {
        return $this->hasOne(DepositBeverage::class, 'beverage_sale_id');
    }
}
