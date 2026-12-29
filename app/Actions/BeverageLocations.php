<?php

namespace App\Actions;

use App\Models\Beverage;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class BeverageLocations
{
    public const ADJUSTERS = ['admin', 'manager_offline'];

    public const OPERATORS = [...self::ADJUSTERS, 'kasir_gym', 'kasir_minum'];

    public function adjustments(Collection $products, string $start, string $end): Collection
    {
        return DB::table('beverage_location_movements')->whereIn('beverage_id', $products->pluck('id'))
            ->where('kind', 'adjustment')->whereBetween('effective_date', [$start, $end])
            ->groupBy('beverage_id')->selectRaw('beverage_id,SUM(warehouse_after+fridge_after-warehouse_before-fridge_before) AS delta')
            ->pluck('delta', 'beverage_id');
    }

    public function submit(User $actor, int $id, string $kind, string $location, int $amount, string $reason, string $token, int $warehouse, int $fridge): void
    {
        $transfer = $kind === 'transfer';
        abort_unless(in_array($actor->role, $transfer ? self::OPERATORS : self::ADJUSTERS, true), 403);
        $reason = trim($reason);
        Validator::make(compact('kind', 'location', 'amount', 'reason', 'token'), [
            'kind' => 'required|in:transfer,adjustment',
            'location' => 'required|in:gudang,kulkas',
            'amount' => 'integer|min:'.($transfer ? 1 : 0).'|max:2147483647',
            'reason' => [$transfer ? 'nullable' : 'required', 'string', 'max:255'],
            'token' => 'required|uuid',
        ], ['reason.required' => 'Isi alasan koreksi stok.', 'amount.min' => 'Jumlah minimal :min pcs.'])->validate();
        DB::transaction(function () use ($id, $kind, $location, $amount, $reason, $token, $actor, $warehouse, $fridge, $transfer): void {
            $product = Beverage::lockForUpdate()->findOrFail($id);
            $reference = 'manual:'.$token;
            if (DB::table('beverage_location_movements')->where('beverage_id', $id)->where('reference', $reference)->exists()) {
                return;
            }
            if ($product->stok_gudang !== $warehouse || $product->stok_kulkas !== $fridge) {
                throw ValidationException::withMessages(['stock' => 'Saldo berubah. Periksa kembali jumlah terbaru sebelum menyimpan.']);
            }
            $isFridge = $location === 'kulkas';
            $available = $isFridge ? $fridge : $warehouse;
            if ($transfer && $amount > $available) {
                throw ValidationException::withMessages(['stock' => "Stok {$location} hanya tersedia {$available} pcs. Kurangi jumlah yang diambil."]);
            }
            $delta = $transfer ? 0 : $amount - ($isFridge ? $fridge : $warehouse);
            if (! $transfer && ! $delta) {
                throw ValidationException::withMessages(['stock' => 'Stok aktual sama dengan saldo saat ini.']);
            }
            $date = now('Asia/Jakarta')->toDateString();
            $fridgeChange = $transfer ? ($isFridge ? -$amount : $amount) : ($isFridge ? $delta : 0);
            if (! $transfer && $product->usesStockLedger()) {
                (new BeverageStockLedger)->post($product, $date, $delta, $kind, $reference, $reason, $actor->id, $fridgeChange);
            } else {
                $this->record($product, $date, $delta, $kind, $reference, $reason, $actor->id, $fridgeChange);
                if (! $transfer) {
                    (new BeverageStockImpact)->snapshots([$id], $date)->increment('jumlah', $delta);
                }
            }
        }, 3);
    }

    /** Called within the transaction holding the product lock. */
    public function record(Beverage $product, string $date, int $delta, string $kind, string $reference, ?string $reason = null, ?int $actor = null, ?int $fridgeChange = null): void
    {
        $history = DB::table('beverage_location_movements')->where('beverage_id', $product->id);
        if ($fridgeChange === null) {
            $sale = in_array($kind, ['sale', 'operational'], true);
            $fridgeChange = $sale && ($delta < 0 || $history->where('reference', str_replace(':cancel', '', $reference))->exists()) ? $delta : 0;
        }
        $fridge = $product->stok_kulkas + $fridgeChange;
        $total = $product->stok_sekarang + $delta;
        $warehouse = $total - $fridge;
        if ($warehouse < 0 || $fridge < 0 || $total > 2147483647) {
            throw ValidationException::withMessages(['stock' => $product->nama_produk.': '.($total > 2147483647 ? 'Total terlalu besar.' : ($fridge < 0 ? 'Stok kulkas tidak mencukupi. Ambil stok terlebih dahulu.' : 'Stok gudang tidak mencukupi. Periksa saldo gudang.'))]);
        }
        DB::table('beverage_location_movements')->insert([
            'beverage_id' => $product->id, 'reference' => $reference, 'kind' => $kind,
            'warehouse_before' => $kind === 'opening' ? 0 : $product->stok_gudang, 'warehouse_after' => $warehouse,
            'fridge_before' => $product->stok_kulkas, 'fridge_after' => $fridge,
            'user_id' => $actor ?? auth()->id(), 'reason' => $reason, 'effective_date' => $date, 'recorded_at' => now('Asia/Jakarta'),
        ]);
        $product->forceFill(['stok_kulkas' => $fridge, 'stok_sekarang' => $total])->save();
    }
}
