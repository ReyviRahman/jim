<?php

namespace App\Actions;

use App\Models\Beverage;
use App\Models\BeverageRestock;
use App\Models\BeverageSale;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class BeverageDailyCard
{
    /** @return array{rows: list<array<string,int|string|null>>, totals: array<string,int|null>, start: string, end: string} */
    public function build(Beverage $product, string $startDate, string $endDate): array
    {
        if ($error = $this->rangeError($startDate, $endDate)) {
            throw ValidationException::withMessages(['endDate' => $error]);
        }

        $start = CarbonImmutable::parse($startDate, 'Asia/Jakarta');
        $end = CarbonImmutable::parse($endDate, 'Asia/Jakarta');

        return DB::transaction(fn (): array => $this->period($product, $start, $end));
    }

    public function rangeError(string $startDate, string $endDate): ?string
    {
        foreach ([$startDate, $endDate] as $date) {
            if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts) || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) || $date < '1900-01-01') {
                return 'Lengkapi tanggal awal dan tanggal akhir yang valid.';
            }
        }
        if ($startDate > $endDate) {
            return 'Tanggal akhir tidak boleh sebelum tanggal awal.';
        }
        if ($endDate > CarbonImmutable::today('Asia/Jakarta')->toDateString()) {
            return 'Tanggal akhir tidak boleh melebihi hari ini.';
        }

        return null;
    }

    private function period(Beverage $product, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $from = $start->toDateString();
        $through = CarbonImmutable::today('Asia/Jakarta');
        $until = $through->addDay()->toDateString();
        $sales = BeverageSale::stockTotals([$product->id], $from, $until)->keyBy('day');
        $incoming = BeverageRestock::query()->leftJoin('beverage_invoice_items as item', 'item.id', '=', 'beverage_restocks.beverage_invoice_item_id')
            ->where('beverage_restocks.beverage_id', $product->id)->where('tipe', 'restock')->whereBetween('tanggal', [$from, $through->toDateString()])
            ->selectRaw('tanggal, SUM(item.qty) AS cartons, SUM(IF(item.id IS NULL,0,jumlah_tambah)) AS invoice, SUM(IF(item.id IS NULL,jumlah_tambah,0)) AS manual')
            ->groupBy('tanggal')->toBase()->get()->keyBy('tanggal');
        $history = DB::table('beverage_location_movements')->where('beverage_id', $product->id);
        $firstDay = (clone $history)->orderBy('id')->value('recorded_at');
        $locationsFrom = $firstDay ? substr($firstDay, 0, 10) : null;
        // Movements backdated before location tracking still affect the first day's closing balance.
        $priorFridgeChange = 0;
        if ($locationsFrom !== null && $from <= $locationsFrom && $locationsFrom <= $end->toDateString()) {
            $priorFridgeChange = (int) (clone $history)->where('effective_date', '<', $locationsFrom)
                ->where('kind', '!=', 'opening')->sum(DB::raw('fridge_after - fridge_before'));
        }
        $movements = $history->whereIn('kind', ['transfer', 'adjustment'])
            ->whereBetween('effective_date', [$from, $through->toDateString()])
            ->selectRaw("effective_date AS day,
                SUM(IF(kind='transfer',GREATEST(fridge_after-fridge_before,0),0)) AS taken,
                SUM(IF(kind='transfer',GREATEST(fridge_before-fridge_after,0),0)) AS returned,
                SUM(IF(kind='adjustment',fridge_after-fridge_before,0)) AS fridge_adjustment,
                SUM(IF(kind='adjustment',warehouse_after-warehouse_before,0)) AS warehouse_adjustment")
            ->groupBy('effective_date')->get()->keyBy('day');

        // Roll back later activity by business date, including edits and cancellations made after the report period.
        $balance = Beverage::withTrashed()->findOrFail($product->id);
        $fridge = $balance->stok_kulkas;
        $warehouse = $balance->stok_gudang;
        $afterEnd = $end->addDay()->toDateString();
        foreach ($sales as $date => $sale) {
            if ($date >= $afterEnd) {
                $fridge += $sale->sold + $sale->operational;
            }
        }
        foreach ($incoming as $date => $receipt) {
            if ($date >= $afterEnd) {
                $warehouse -= $receipt->invoice + $receipt->manual;
            }
        }
        foreach ($movements as $date => $movement) {
            if ($date >= $afterEnd) {
                $fridge -= $movement->taken - $movement->returned + $movement->fridge_adjustment;
                $warehouse -= $movement->returned - $movement->taken + $movement->warehouse_adjustment;
            }
        }

        $rows = [];
        $size = $product->isi_per_dus;
        for ($day = $end; $day >= $start; $day = $day->subDay()) {
            $date = $day->toDateString();
            $sale = $sales->get($date);
            $receipt = $incoming->get($date);
            $movement = $movements->get($date);
            $sold = (int) ($sale->sold ?? 0);
            $operational = (int) ($sale->operational ?? 0);
            $revenue = (int) ($sale->revenue ?? 0);
            $invoice = (int) ($receipt->invoice ?? 0);
            $manual = (int) ($receipt->manual ?? 0);
            $known = $locationsFrom !== null && $date >= $locationsFrom;
            if (! $known) {
                $fridge = $warehouse = null;
            }
            $taken = $known ? (int) ($movement->taken ?? 0) : null;
            $returned = $known ? (int) ($movement->returned ?? 0) : null;
            $fridgeAdjustment = $known ? (int) ($movement->fridge_adjustment ?? 0) : null;
            if ($date === $locationsFrom) {
                $fridgeAdjustment += $priorFridgeChange;
            }
            $warehouseAdjustment = $known ? (int) ($movement->warehouse_adjustment ?? 0) : null;
            $fridgeOpen = $known ? $fridge - $taken + $returned + $sold + $operational - $fridgeAdjustment : null;
            $warehouseOpen = $known ? $warehouse - $invoice - $manual + $taken - $returned - $warehouseAdjustment : null;
            $available = $known ? $fridgeOpen + $taken : null;
            $boxes = $known && $size ? intdiv($warehouse, $size) : null;
            $price = $sold && $sale->low_price === $sale->high_price ? (int) $sale->low_price : null;
            $invoiceBoxes = $receipt?->cartons === null ? null : (int) $receipt->cartons;
            $rows[] = compact('date', 'invoiceBoxes', 'invoice', 'manual', 'price', 'warehouseOpen', 'fridgeOpen', 'taken', 'available', 'returned', 'sold', 'revenue', 'operational', 'fridgeAdjustment', 'warehouseAdjustment', 'fridge', 'warehouse', 'boxes');
            $fridge = $fridgeOpen;
            $warehouse = $warehouseOpen;
        }
        $totals = [];
        foreach (['invoiceBoxes', 'invoice', 'manual', 'taken', 'returned', 'sold', 'revenue', 'operational', 'fridgeAdjustment', 'warehouseAdjustment'] as $key) {
            $values = array_filter(array_column($rows, $key), static fn (?int $value): bool => $value !== null);
            $totals[$key] = $values === [] ? null : array_sum($values);
        }

        return ['rows' => array_reverse($rows), 'totals' => $totals, 'start' => $from, 'end' => $end->toDateString()];
    }
}
