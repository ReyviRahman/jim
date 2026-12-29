<?php

namespace App\Livewire\Concerns;

use App\Actions\BeverageLocations;
use App\Models\Beverage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

trait ManagesBeverageLocations
{
    #[Locked]
    public ?array $locationProduct = null;

    public string $stockLocation = 'gudang';

    public string $stockReason = '';

    public $stockAmount = null;

    public function openLocation(int $id, string $kind = 'transfer', int $needed = 0): void
    {
        abort_unless(in_array(auth()->user()->role, $kind === 'transfer' ? BeverageLocations::OPERATORS : BeverageLocations::ADJUSTERS, true), 403);
        $product = Beverage::findOrFail($id);
        $this->resetValidation();
        $this->locationProduct = ['id' => $id, 'needed' => $needed, 'kind' => $kind, 'name' => $product->nama_produk, 'warehouse' => $product->stok_gudang, 'fridge' => $product->stok_kulkas, 'token' => (string) Str::uuid()];
        $this->stockLocation = 'gudang';
        $this->stockReason = '';
        $this->stockAmount = $needed > $product->stok_kulkas ? $needed - $product->stok_kulkas : null;
    }

    public function closeLocation(): void
    {
        $this->locationProduct = null;
    }

    public function saveLocation(BeverageLocations $locations): void
    {
        $this->validate(['stockAmount' => 'required|integer|min:0|max:2147483647']);
        $p = $this->locationProduct;
        abort_if(! $p, 422);
        try {
            $locations->submit(auth()->user(), $p['id'], $p['kind'], $this->stockLocation, (int) $this->stockAmount, $this->stockReason, $p['token'], $p['warehouse'], $p['fridge']);
        } catch (ValidationException $error) {
            $current = Beverage::findOrFail($p['id']);
            $this->locationProduct['warehouse'] = $current->stok_gudang;
            $this->locationProduct['fridge'] = $current->stok_kulkas;
            $this->addError('stockAmount', collect($error->errors())->flatten()->first());

            return;
        }
        $current = Beverage::findOrFail($p['id']);
        $this->locationProduct = null;
        $this->dispatch('stock-updated', id: $p['id'], fridge: $current->stok_kulkas, total: $current->stok_sekarang);
    }
}
