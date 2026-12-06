<?php

namespace App\Actions;

use App\Models\Beverage;
use App\Models\BeverageRestock;
use App\Models\BeverageSale;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class BeverageStockLedger
{
    /** Call under the product row lock, in the business transaction. */
    public function post(Beverage $product, string $date, int $quantity, string $kind, string $reference, ?string $reason = null, ?int $actor = null): void
    {
        if ($product->ledger_start === null) {
            throw ValidationException::withMessages(['stock' => 'Saldo pembuka kartu stok belum ditetapkan.']);
        }
        $error = $this->dateError($product, $date);
        if ($error) {
            throw ValidationException::withMessages(['stock' => $error]);
        }
        if ($product->opening_balance === null) {
            $product->forceFill(['opening_balance' => $product->stok_sekarang])->save();
        }
        DB::table('beverage_stock_movements')->insert([
            'beverage_id' => $product->id, 'effective_date' => $date, 'quantity' => $quantity,
            'kind' => $kind, 'reference' => $reference, 'reason' => $reason,
            'user_id' => $actor ?? auth()->id(), 'created_at' => now(),
        ]);
        $product->increment('stok_sekarang', $quantity);
    }

    public function dateError(Beverage $product, string $date): ?string
    {
        if ($date < $product->ledger_start) {
            return 'Tanggal berada dalam arsip. Pilih tanggal sejak kartu stok mulai berlaku.';
        }

        return $date > now('Asia/Jakarta')->toDateString() ? 'Tanggal mutasi tidak boleh di masa depan.' : null;
    }

    /** Indexed sums before the range, then one grouped read for all days in the range. */
    public function period(Collection $products, string $start, string $end): array
    {
        $ids = $products->whereNotNull('ledger_start')->pluck('id');
        if ($ids->isEmpty()) {
            return [];
        }
        [$prior, $days] = DB::transaction(function () use ($ids, $start, $end): array {
            $query = DB::table('beverage_stock_movements')->whereIn('beverage_id', $ids);
            $prior = (clone $query)->where('effective_date', '<', $start)->groupBy('beverage_id')
                ->selectRaw('beverage_id, SUM(quantity) AS total')->pluck('total', 'beverage_id');
            $days = (clone $query)->whereBetween('effective_date', [$start, $end])
                ->groupBy('beverage_id', 'effective_date')->orderBy('effective_date')
                ->selectRaw("beverage_id, effective_date, SUM(quantity) AS delta,
                    SUM(CASE WHEN kind = 'restock' THEN quantity ELSE 0 END) AS added,
                    SUM(CASE WHEN kind = 'sale' THEN -quantity ELSE 0 END) AS sold,
                    SUM(CASE WHEN kind = 'operational' THEN -quantity ELSE 0 END) AS operational,
                    MAX(id) AS revision")->get()->groupBy('beverage_id');

            return [$prior, $days];
        });
        $period = [];
        foreach ($products as $product) {
            if ($product->ledger_start !== null) {
                $period[$product->id] = [
                    'start' => $product->ledger_start,
                    'opening' => ($product->opening_balance ?? $product->stok_sekarang) + (int) $prior->get($product->id, 0),
                    'days' => $days->get($product->id, collect())->keyBy('effective_date'),
                ];
            }
        }

        return $period;
    }

    /** Read an entire report once, including the archived portion of a mixed range. */
    public function report(Collection $products, string $start, string $end): \Generator
    {
        $period = $this->period($products, $start, $end);
        $archive = $products->filter(fn (Beverage $p) => ! $p->ledger_start || $p->ledger_start > $start);
        $ids = $archive->pluck('id');
        $snapshots = $incoming = $sales = collect();
        if ($ids->isNotEmpty()) {
            $snapshots = DB::table('beverage_stok_snapshots')->whereIn('beverage_id', $ids)
                ->whereBetween('tanggal', [$start, $end])->get()->keyBy(fn ($r) => "$r->beverage_id|$r->tanggal|$r->tipe");
            $incoming = BeverageRestock::query()->whereIn('beverage_id', $ids)->where('tipe', 'restock')
                ->whereBetween('tanggal', [$start, $end])->selectRaw('beverage_id, tanggal, SUM(jumlah_tambah) AS qty')
                ->groupBy('beverage_id', 'tanggal')->toBase()->get()->keyBy(fn ($r) => "$r->beverage_id|$r->tanggal");
            $sales = BeverageSale::query()->whereIn('beverage_id', $ids)
                ->where('waktu_transaksi', '>=', $start)->where('waktu_transaksi', '<', CarbonImmutable::parse($end)->addDay()->toDateString())
                ->whereNotIn('keterangan_bayar', ['pengeluaran_umum', 'deposit_hutang_cash', 'deposit_hutang_qris'])
                ->selectRaw('beverage_id, DATE(waktu_transaksi) AS day, SUM(jumlah_beli) AS qty')
                ->groupBy('beverage_id', 'day')->toBase()->get()->keyBy(fn ($r) => "$r->beverage_id|$r->day");
        }
        $balances = collect($period)->map(fn ($row) => $row['opening'])->all();
        foreach (CarbonPeriod::create($start, $end) as $day) {
            $date = $day->toDateString();
            $rows = [];
            foreach ($products as $product) {
                $id = $product->id;
                if (isset($period[$id]) && $date >= $period[$id]['start']) {
                    $movement = $period[$id]['days']->get($date);
                    $open = $balances[$id];
                    $added = (int) ($movement->added ?? 0);
                    $sold = (int) ($movement->sold ?? 0) + (int) ($movement->operational ?? 0);
                    $close = $balances[$id] += (int) ($movement->delta ?? 0);
                } else {
                    $key = "$id|$date";
                    $open = $snapshots->get("$key|init")->jumlah ?? null;
                    $close = $date === now('Asia/Jakarta')->toDateString() ? $product->stok_sekarang : ($snapshots->get("$key|last")->jumlah ?? null);
                    if ($close === null && $product->created_at?->toDateString() <= $date && $product->ledger_start === $day->copy()->addDay()->toDateString()) {
                        $close = $product->opening_balance ?? $product->stok_sekarang;
                    }
                    $added = (int) ($incoming->get($key)->qty ?? 0);
                    $sold = (int) ($sales->get($key)->qty ?? 0);
                }
                $rows[$id] = compact('open', 'close', 'added', 'sold');
            }
            yield $date => $rows;
        }
    }

    /** Validate closing balances after all entries of a correction have been written. */
    public function verify(Beverage $product, string $from): void
    {
        $period = $this->period(collect([$product]), $from, now('Asia/Jakarta')->toDateString())[$product->id];
        $balance = $period['opening'];
        foreach ($period['days'] as $date => $day) {
            $balance += $day->delta;
            if ($balance < 0) {
                throw ValidationException::withMessages(['stock' => $product->nama_produk.' memiliki stok negatif pada '.$date.'.']);
            }
        }
    }
}
