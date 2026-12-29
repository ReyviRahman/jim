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
    public function post(Beverage $product, string $date, int $quantity, string $kind, string $reference, ?string $reason = null, ?int $actor = null, ?int $fridgeChange = null): void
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
        (new BeverageLocations)->record($product, $date, $quantity, $kind, $reference, $reason, $actor, $fridgeChange);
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

    /** Daily location balances follow physical movement time, including backdated corrections. */
    public function locations(Collection $products, string $start, string $end): \Generator
    {
        $from = $start.' 00:00:00';
        $until = CarbonImmutable::parse($end)->addDay()->toDateString();
        $query = DB::table('beverage_location_movements')->whereIn('beverage_id', $products->pluck('id'));
        $previous = (clone $query)->where('recorded_at', '<', $from)->groupBy('beverage_id')->selectRaw('MAX(id)');
        $last = (clone $query)->where('recorded_at', '>=', $from)->where('recorded_at', '<', $until)->groupBy('beverage_id', DB::raw('DATE(recorded_at)'))->selectRaw('MAX(id)');
        $days = DB::table('beverage_location_movements')->whereIn('id', $previous)->orWhereIn('id', $last)->orderBy('id')->get()
            ->groupBy(fn ($row) => substr($row->recorded_at, 0, 10) < $start ? 'prior' : substr($row->recorded_at, 0, 10));
        $adjustments = $query->where('kind', 'adjustment')->whereBetween('effective_date', [$start, $end])
            ->groupBy('beverage_id', 'effective_date')->selectRaw('beverage_id,effective_date,SUM(warehouse_after+fridge_after-warehouse_before-fridge_before) AS delta')->get()->keyBy(fn ($r) => "$r->beverage_id|$r->effective_date");
        $balances = $days->get('prior', collect())->keyBy('beverage_id');
        foreach (CarbonPeriod::create($start, $end) as $day) {
            $date = $day->toDateString();
            foreach ($days->get($date, []) as $row) {
                $balances->put($row->beverage_id, $row);
            }
            $result = [];
            foreach ($products as $product) {
                $balance = $balances->get($product->id);
                $result[$product->id] = ['warehouse' => $balance?->warehouse_after, 'fridge' => $balance?->fridge_after, 'adjustment' => (int) ($adjustments->get("$product->id|$date")->delta ?? 0)];
            }
            yield $date => $result;
        }
    }

    /** Read an entire report once, including the archived portion of a mixed range. */
    public function report(Collection $products, string $start, string $end): \Generator
    {
        $period = $this->period($products, $start, $end);
        $archive = $products->filter(fn (Beverage $p) => ! $p->ledger_start || $p->ledger_start > $start);
        $ids = $archive->pluck('id');
        $snapshots = $incoming = collect();
        if ($ids->isNotEmpty()) {
            $snapshots = DB::table('beverage_stok_snapshots')->whereIn('beverage_id', $ids)
                ->whereBetween('tanggal', [$start, $end])->get()->keyBy(fn ($r) => "$r->beverage_id|$r->tanggal|$r->tipe");
            $incoming = BeverageRestock::query()->whereIn('beverage_id', $ids)->where('tipe', 'restock')
                ->whereBetween('tanggal', [$start, $end])->selectRaw('beverage_id, tanggal, SUM(jumlah_tambah) AS qty')
                ->groupBy('beverage_id', 'tanggal')->toBase()->get()->keyBy(fn ($r) => "$r->beverage_id|$r->tanggal");
        }
        $sales = BeverageSale::stockTotals($products->pluck('id')->all(), $start, CarbonImmutable::parse($end)->addDay()->toDateString())
            ->keyBy(fn ($r) => "$r->beverage_id|$r->day");
        $balances = collect($period)->map(fn ($row) => $row['opening'])->all();
        foreach ($this->locations($products, $start, $end) as $date => $locations) {
            $day = CarbonImmutable::parse($date);
            $rows = [];
            foreach ($products as $product) {
                $id = $product->id;
                $sale = $sales->get("$id|$date");
                $revenue = (int) ($sale->revenue ?? 0);
                if (isset($period[$id]) && $date >= $period[$id]['start']) {
                    $movement = $period[$id]['days']->get($date);
                    $open = $balances[$id];
                    $added = (int) ($movement->added ?? 0);
                    $sold = (int) ($movement->sold ?? 0);
                    $operational = (int) ($movement->operational ?? 0);
                    $close = $balances[$id] += (int) ($movement->delta ?? 0);
                } else {
                    $key = "$id|$date";
                    $open = $snapshots->get("$key|init")->jumlah ?? null;
                    $close = $date === now('Asia/Jakarta')->toDateString() ? $product->stok_sekarang : ($snapshots->get("$key|last")->jumlah ?? null);
                    if ($close === null && $product->created_at?->toDateString() <= $date && $product->ledger_start === $day->copy()->addDay()->toDateString()) {
                        $close = $product->opening_balance ?? $product->stok_sekarang;
                    }
                    $added = (int) ($incoming->get($key)->qty ?? 0);
                    $sold = (int) ($sale->sold ?? 0);
                    $operational = (int) ($sale->operational ?? 0);
                }
                $rows[$id] = compact('open', 'close', 'added', 'sold', 'operational', 'revenue') + $locations[$id];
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
