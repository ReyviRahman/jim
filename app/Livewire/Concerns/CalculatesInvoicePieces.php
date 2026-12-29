<?php

namespace App\Livewire\Concerns;

use App\Models\Beverage;
use Livewire\Attributes\Computed;

trait CalculatesInvoicePieces
{
    /** @var array<int, bool> */
    private array $editedPieces = [];

    /** @return array<int, int|null> */
    #[Computed]
    public function cartonSizes(): array
    {
        return Beverage::withTrashed()->whereKey(collect($this->items)->pluck('beverage_id')->filter()->unique()->values())
            ->pluck('isi_per_dus', 'id')->all();
    }

    /** A single Livewire request may contain both a quantity change and a manual entry. */
    public function updatingItems(mixed $value, ?string $key): void
    {
        if (preg_match('/^(\d+)\.total_pcs$/D', (string) $key, $matches)) {
            $this->editedPieces[(int) $matches[1]] = true;
        }
    }

    public function updatedItems(mixed $value, ?string $key): void
    {
        if (! preg_match('/^(\d+)\.(beverage_id|qty|total_pcs)$/D', (string) $key, $matches)) {
            return;
        }
        $index = (int) $matches[1];
        $field = $matches[2];
        if ($field === 'qty') {
            $this->recalculateTotal($index);
        }
        if (isset($this->editedPieces[$index])) {
            $this->items[$index]['manual_pcs'] = true;

            return;
        }
        if ($field === 'beverage_id') {
            $this->items[$index]['manual_pcs'] = false;
            if (empty($this->items[$index]['id'])) {
                $this->items[$index]['total_pcs'] = '';
            }
        }
        if (empty($this->items[$index]['manual_pcs'])) {
            $this->calculatePieces($index);
        }
    }

    public function calculatePieces(int $index): void
    {
        $item = $this->items[$index] ?? null;
        $size = $this->cartonSizes[$item['beverage_id'] ?? ''] ?? null;
        if (! $size) {
            return;
        }
        $qty = filter_var($item['qty'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
        $this->items[$index]['total_pcs'] = $qty ? $qty * $size : '';
        $this->items[$index]['manual_pcs'] = false;
        $this->resetValidation("items.$index.total_pcs");
    }
}
