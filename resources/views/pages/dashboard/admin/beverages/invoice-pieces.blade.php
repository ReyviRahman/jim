@php
    $size = $this->cartonSizes[$item['beverage_id'] ?? ''] ?? null;
    $qty = filter_var($item['qty'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
    $manual = $item['manual_pcs'] ?? false;
@endphp
<input type="number" min="1" step="1" max="2147483647" aria-label="Total pcs {{ ($item['nama_barang'] ?? '') ?: 'baris '.($index + 1) }}"
    @error('items.' . $index . '.total_pcs') aria-invalid="true" aria-describedby="error-total-pcs-{{ $index }}" @enderror
    wire:model.live.debounce.250ms="items.{{ $index }}.total_pcs" @required($required)
    class="block w-full rounded-md border border-default-medium bg-neutral-secondary-medium px-2 py-2 text-center text-sm text-heading"
    placeholder="{{ $required ? 'Pcs' : 'Opsional' }}">
@if ($size)
    <div class="mt-1 text-xs text-body">{{ $qty ? $qty.' dus × '.$size.' = '.($qty * $size).' pcs' : $size.' pcs/dus' }}</div>
    @if ($qty && ($manual || (int) $item['total_pcs'] !== $qty * $size))
        <div class="mt-1 flex flex-wrap items-center justify-center gap-2 text-xs">
            <span class="text-amber-700">{{ $manual ? 'Manual' : 'Nilai tersimpan' }}</span>
            <button type="button" wire:click="calculatePieces({{ $index }})" class="font-semibold text-emerald-700 underline">Hitung ulang</button>
        </div>
    @endif
@elseif (!empty($item['beverage_id']))
    <div class="mt-1 text-xs text-body">Isi per dus belum diatur. Masukkan pcs manual.</div>
@endif
@error('items.' . $index . '.total_pcs') <p id="error-total-pcs-{{ $index }}" class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
