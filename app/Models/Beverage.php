<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Beverage extends Model
{
    use HasFactory, SoftDeletes;

    protected $attributes = ['stok_kulkas' => 0];

    public function getStokGudangAttribute(): int
    {
        return $this->stok_sekarang - $this->stok_kulkas;
    }

    protected $fillable = [
        'nama_produk',
        'harga_modal',
        'harga_jual',
        'stok_sekarang',
        'isi_per_dus',
    ];

    protected function casts(): array
    {
        return [
            'harga_modal' => 'integer',
            'harga_jual' => 'integer',
            'stok_sekarang' => 'integer',
            'stok_kulkas' => 'integer',
            'isi_per_dus' => 'integer',
        ];
    }

    public static function searchForPos(string $term): Collection
    {
        $term = trim($term);
        if ($term === '') {
            return new Collection;
        }

        return self::query()->where('nama_produk', 'like', '%'.$term.'%')
            ->orderByRaw('nama_produk = ? DESC', [$term])
            ->orderByRaw('stok_sekarang > 0 DESC')
            ->orderBy('nama_produk')
            ->limit(10)
            ->get(['id', 'nama_produk', 'harga_jual', 'stok_sekarang', 'stok_kulkas']);
    }

    public function usesStockLedger(): bool
    {
        return $this->ledger_start !== null && $this->ledger_start <= now('Asia/Jakarta')->toDateString();
    }

    public function restocks(): HasMany
    {
        return $this->hasMany(BeverageRestock::class);
    }

    public function sales(): HasMany
    {
        return $this->hasMany(BeverageSale::class);
    }
}
