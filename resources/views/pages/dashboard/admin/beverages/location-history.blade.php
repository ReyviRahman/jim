<section class="mb-4 rounded-lg border border-default bg-neutral-primary-soft p-4 text-sm">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <p class="text-gray-600">Gudang dan kulkas mengikuti waktu mutasi fisik. Tanda — berarti rincian lokasi belum tersedia.</p>
        <button type="button" wire:click="$toggle('showHistory')" aria-expanded="{{ $showHistory ? 'true' : 'false' }}"
            class="group inline-flex min-h-10 w-full cursor-pointer items-center justify-center gap-2 rounded-md bg-emerald-300 px-4 py-2 font-semibold text-slate-950 shadow-xs transition-colors hover:bg-emerald-200 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-500 active:bg-emerald-400 sm:w-auto">
            <svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M3 12a9 9 0 1 0 2.8-6.5L3 8m0-5v5h5M12 7v5l3 2"/>
            </svg>
            {{ $showHistory ? 'Tutup riwayat' : 'Riwayat mutasi' }}
            <svg aria-hidden="true" class="group-aria-expanded:rotate-180" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="m6 9 6 6 6-6"/>
            </svg>
        </button>
    </div>
    @if ($showHistory)
        @php($types = ['opening'=>'Saldo awal','restock'=>'Penerimaan','sale'=>'Penjualan','operational'=>'Operasional','transfer'=>'Ambil Stok','adjustment'=>'Adjustment'])
        <div class="my-4 grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
            <input class="rounded-md border-gray-300" type="search" aria-label="Produk" placeholder="Cari produk" wire:model.live.debounce.350ms="historyProduct">
            <input class="rounded-md border-gray-300" type="date" aria-label="Tanggal mutasi" wire:model.live="historyDate">
            <select class="rounded-md border-gray-300" aria-label="Lokasi" wire:model.live="historyLocation">
                <option value="">Semua lokasi</option><option value="gudang">Gudang</option><option value="kulkas">Kulkas</option>
            </select>
            <select class="rounded-md border-gray-300" aria-label="Jenis mutasi" wire:model.live="historyKind">
                <option value="">Semua jenis</option>
                @foreach($types as $kind => $label)<option value="{{ $kind }}">{{ $label }}</option>@endforeach
            </select>
        </div>
        @forelse ($this->locationHistory as $entry)
            <div wire:key="movement-{{ $entry->id }}" class="grid gap-2 border-t border-default py-3 sm:grid-cols-3">
                <div><strong>{{ $entry->nama_produk }}</strong> · {{ $types[$entry->kind] ?? $entry->kind }}
                    {{ str_ends_with($entry->reference, ':cancel') ? '(dibatalkan)' : '' }}
                    <p class="text-xs">{{ $entry->recorded_at }} WIB · {{ $entry->name ?? 'Sistem' }}</p>
                </div>
                <div class="tabular-nums">Gudang {{ $entry->warehouse_before }} → {{ $entry->warehouse_after }}<br>Kulkas {{ $entry->fridge_before }} → {{ $entry->fridge_after }}</div>
                <div class="break-all text-xs">Efektif {{ $entry->effective_date }} · {{ $entry->reference }}<p>{{ $entry->reason }}</p></div>
            </div>
        @empty
            <p>Belum ada mutasi yang sesuai.</p>
        @endforelse
        {{ $this->locationHistory->links() }}
    @endif
</section>
