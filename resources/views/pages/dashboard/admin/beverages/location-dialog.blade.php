<div x-data="{ saved: false, timer: null }" @stock-updated.window="saved = true; clearTimeout(timer); timer = setTimeout(() => saved = false, 3500)">
    <p x-cloak x-show="saved" role="status" class="fixed bottom-6 right-6 z-50 rounded-lg bg-teal-800 px-4 py-3 text-sm text-white shadow-lg">Stok berhasil diperbarui.</p>
    @if ($locationProduct)
        @php($p = $locationProduct)
        @php($transfer = $p['kind'] === 'transfer')
        <dialog wire:ignore.self wire:key="stock-{{ $p['token'] }}" x-data x-init="$el.showModal()" @cancel.prevent="$wire.closeLocation()"
            class="m-auto w-[min(92vw,28rem)] rounded-xl bg-white p-6 shadow-xl backdrop:bg-black/40" aria-labelledby="location-title">
            <form wire:submit="saveLocation" class="space-y-4 text-sm text-gray-800"
                x-data="{ warehouse: {{ $p['warehouse'] }}, fridge: {{ $p['fridge'] }}, transfer: @js($transfer),
                    get amount(){return Number(this.$wire.stockAmount || 0)}, get source(){return this.$wire.stockLocation === 'gudang'},
                    get available(){return this.source ? this.warehouse : this.fridge},
                    get insufficient(){return this.transfer && this.amount > this.available},
                    get valid(){return this.$wire.stockAmount !== null && this.$wire.stockAmount !== '' && Number.isInteger(this.amount) && this.amount >= (this.transfer ? 1 : 0) && !this.insufficient},
                    get delta(){return this.amount - this.available} }"
                x-effect="warehouse = $wire.locationProduct?.warehouse ?? 0; fridge = $wire.locationProduct?.fridge ?? 0">
                <h2 id="location-title" class="text-lg font-semibold">{{ $transfer ? 'Ambil Stok' : 'Stok Adjustment' }} · {{ $p['name'] }}</h2>
                <div class="grid grid-cols-2 gap-3 rounded-lg border border-default bg-neutral-secondary-medium p-3 text-heading tabular-nums">
                    <div>Gudang <strong class="block text-lg">{{ $p['warehouse'] }} pcs</strong></div>
                    <div>Kulkas <strong class="block text-lg">{{ $p['fridge'] }} pcs</strong></div>
                </div>
                @if ($transfer && $p['needed'] > $p['fridge'])
                    <p class="text-amber-800">Pesanan {{ $p['needed'] }} pcs. Kulkas kurang {{ $p['needed'] - $p['fridge'] }} pcs. Setelah mengambil stok, lanjutkan pesanan di kasir.</p>
                @endif
                <label class="block">{{ $transfer ? 'Asal dan tujuan' : 'Lokasi' }}
                    <select wire:model="stockLocation" class="mt-1 w-full rounded-md border-gray-300">
                        <option value="gudang">{{ $transfer ? 'Gudang → Kulkas' : 'Gudang' }}</option>
                        <option value="kulkas">{{ $transfer ? 'Kulkas → Gudang' : 'Kulkas' }}</option>
                    </select>
                </label>
                <label class="block">{{ $transfer ? 'Jumlah yang diambil' : 'Stok aktual' }} (pcs)
                    <input autofocus required type="number" min="{{ $transfer ? 1 : 0 }}" wire:model="stockAmount" class="mt-1 w-full rounded-md border-gray-300">
                </label>
                @unless ($transfer)
                    <label class="block">Alasan koreksi
                        <input required maxlength="255" wire:model="stockReason" class="mt-1 w-full rounded-md border-gray-300">
                    </label>
                @endunless
                <p x-cloak x-show="insufficient" role="alert" class="text-red-700"
                    x-text="'Stok ' + $wire.stockLocation + ' hanya tersedia ' + available + ' pcs. Kurangi jumlah yang diambil.'"></p>
                <div x-cloak x-show="valid" class="rounded-lg bg-emerald-50 p-3 text-emerald-800" aria-live="polite">
                    <p x-show="!transfer" x-text="'Selisih ' + (delta > 0 ? '+' : '') + delta + ' pcs'"></p>
                    Setelah disimpan · Gudang <b x-text="transfer ? warehouse + (source ? -amount : amount) : (source ? amount : warehouse)"></b>
                    · Kulkas <b x-text="transfer ? fridge + (source ? amount : -amount) : (source ? fridge : amount)"></b>
                </div>
                @error('stockAmount')<p role="alert" class="text-red-700">{{ $message }}</p>@enderror
                <div class="flex justify-end gap-3">
                    <button type="button" @click="$wire.closeLocation()" class="px-3 py-2">Batal</button>
                    <button wire:loading.attr="disabled" :disabled="!valid" class="disabled:cursor-not-allowed disabled:opacity-50 rounded-md bg-teal-700 px-4 py-2 font-semibold text-white">Konfirmasi {{ $transfer ? 'Ambil Stok' : 'Adjustment' }}</button>
                </div>
            </form>
        </dialog>
    @endif
</div>
