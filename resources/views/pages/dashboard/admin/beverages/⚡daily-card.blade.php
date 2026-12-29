<?php

namespace App\Livewire\Pages\Dashboard\Admin\Beverages;

use App\Actions\BeverageDailyCard;
use App\Exports\BeverageDailyCardExport;
use App\Models\Beverage;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

new #[Layout('layouts::admin')] class extends Component
{
    #[Url(as: 'produk')]
    public ?int $productId = null;

    #[Url(as: 'mulai')]
    public string $startDate = '';

    #[Url(as: 'sampai')]
    public string $endDate = '';

    public bool $details = false;

    public function mount(): void
    {
        $this->productId ??= $this->products->first()?->id;
        $today = \Carbon\CarbonImmutable::today('Asia/Jakarta');
        $month = request()->query('bulan');
        $first = is_string($month) && preg_match('/^(?:19|20)\d{2}-(0[1-9]|1[0-2])$/D', $month)
            ? \Carbon\CarbonImmutable::parse($month.'-01', 'Asia/Jakarta')
            : $today->startOfMonth();
        $this->startDate = $this->startDate ?: $first->toDateString();
        $this->endDate = $this->endDate ?: $first->endOfMonth()->min($today)->toDateString();
    }

    #[Computed]
    public function products(): Collection
    {
        return Beverage::withTrashed()->orderByRaw('deleted_at IS NOT NULL')->orderBy('nama_produk')->orderBy('id')->get();
    }

    #[Computed]
    public function product(): ?Beverage
    {
        return $this->products->find($this->productId);
    }

    #[Computed]
    public function rangeError(): ?string
    {
        return app(BeverageDailyCard::class)->rangeError($this->startDate, $this->endDate);
    }

    #[Computed]
    public function card(): ?array
    {
        if (!$this->product || $this->rangeError) {
            return null;
        }

        return app(BeverageDailyCard::class)->build($this->product, $this->startDate, $this->endDate);
    }

    public function exportExcel(): BinaryFileResponse
    {
        abort_unless($this->card, 422);

        return Excel::download(new BeverageDailyCardExport($this->product, $this->card),
            'kartu-stok-'.$this->productId.'-'.$this->startDate.'-sd-'.$this->endDate.'.xlsx');
    }
};
?>

<div>
    <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-xl font-semibold text-heading">Kartu Stok Harian</h1>
        <button type="button" wire:click="exportExcel" wire:loading.attr="disabled" @disabled(!$this->card)
            class="rounded-md bg-emerald-700 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-800 disabled:opacity-50">
            <span wire:loading.remove wire:target="exportExcel">Export Excel</span>
            <span wire:loading wire:target="exportExcel">Menyiapkan Excel…</span>
        </button>
    </div>
    <nav aria-label="Laporan stok" class="mb-4 flex gap-5 border-b border-default text-sm font-semibold">
        <a wire:navigate href="{{ route('admin.beverages.index') }}" class="pb-3 text-body hover:text-heading">Daftar Stok</a>
        <span aria-current="page" class="border-b-2 border-brand pb-3 text-heading">Kartu Stok Harian</span>
    </nav>
    <div class="mb-4 flex flex-wrap items-end gap-4">
        <label class="w-full sm:w-72 text-sm font-medium text-heading">Produk
            <select wire:model.live="productId" class="mt-1 block w-full rounded-md border border-default bg-neutral-secondary-medium px-3 py-2 text-sm">
                @unless($this->product)<option value="">Pilih produk</option>@endunless
                @foreach ($this->products as $item)
                    <option value="{{ $item->id }}">{{ $item->nama_produk }}{{ $item->trashed() ? ' (Nonaktif)' : '' }}</option>
                @endforeach
            </select>
        </label>
        @foreach (['startDate' => 'Tanggal Awal', 'endDate' => 'Tanggal Akhir'] as $field => $label)
            <label class="text-sm font-medium text-heading">{{ $label }}
                <input type="date" wire:model.live="{{ $field }}" min="1900-01-01" max="{{ now('Asia/Jakarta')->toDateString() }}"
                    class="mt-1 block rounded-md border border-default bg-neutral-secondary-medium px-3 py-2 text-sm">
            </label>
        @endforeach
        @if ($product = $this->product)
            <div class="pb-2 text-sm text-body">
                {{ $product->isi_per_dus ? $product->isi_per_dus.' pcs per dus' : 'Isi per dus belum diatur' }}
                @if (!$product->trashed() && auth()->user()->role === 'admin')
                    <a class="ml-2 font-semibold text-emerald-700 underline" wire:navigate href="{{ route('admin.beverages.edit', $product) }}">Edit produk</a>
                @endif
            </div>
        @endif
    </div>

    @if ($card = $this->card)
        @php
            $rows = $card['rows'];
            $last = $rows[array_key_last($rows)];
            $totals = $card['totals'];
            $format = static fn (?int $value): string => $value === null ? '—' : number_format($value, 0, ',', '.');
            $columns = $details ? [
                'warehouseOpen'=>'Awal gudang', 'invoiceBoxes'=>'Invoice (dus)', 'invoice'=>'Invoice (pcs)', 'manual'=>'Restock manual',
                'returned'=>'Kembali ke gudang', 'fridgeAdjustment'=>'Koreksi kulkas', 'warehouseAdjustment'=>'Koreksi gudang',
                'warehouse'=>'Akhir gudang',
            ] : [
                'fridgeOpen'=>'Awal kulkas', 'taken'=>'Ambil Stok', 'available'=>'Total kulkas', 'sold'=>'Terjual',
                'revenue'=>'Penjualan (Rp)', 'operational'=>'Operasional', 'fridge'=>'Akhir kulkas',
                'warehouse'=>'Akhir gudang', 'boxes'=>'Dus utuh',
            ];
        @endphp
        <div class="mb-5 grid grid-cols-2 gap-3 rounded-lg border border-default bg-neutral-secondary-soft p-4 text-sm text-body sm:grid-cols-4">
            <div>Terjual<strong class="mt-1 block text-lg text-heading">{{ $format($totals['sold']) }} pcs</strong></div>
            <div>Penjualan<strong class="mt-1 block text-lg text-heading">Rp{{ $format($totals['revenue']) }}</strong></div>
            <div>Akhir kulkas<strong class="mt-1 block text-lg text-emerald-700">{{ $format($last['fridge']) }}</strong></div>
            <div>Akhir gudang<strong class="mt-1 block text-lg text-amber-700">{{ $format($last['warehouse']) }}</strong></div>
        </div>
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
            <div class="flex gap-1 rounded-lg bg-neutral-secondary-medium p-1 text-sm font-semibold">
                @foreach (['Ringkasan','Rincian mutasi'] as $index => $label)
                    <button type="button" wire:click="$set('details', {{ $index ? 'true' : 'false' }})"
                        aria-pressed="{{ $details === (bool) $index ? 'true' : 'false' }}"
                        @class(['rounded-md px-3 py-2', 'bg-brand' => $details === (bool) $index, 'text-body hover:text-heading' => $details !== (bool) $index])>{{ $label }}</button>
                @endforeach
            </div>
            <span class="text-xs text-body">{{ \Carbon\Carbon::parse($card['start'])->locale('id')->translatedFormat('d M Y') }} – {{ \Carbon\Carbon::parse($card['end'])->locale('id')->translatedFormat('d F Y') }} · WIB · Stok dalam pcs</span>
        </div>
        @if ($rows[0]['fridgeOpen'] === null)
            <p class="mb-3 rounded-md bg-amber-50 p-3 text-sm text-amber-800">Tanda — berarti data belum tersedia. Saldo gudang dan kulkas mulai ditampilkan sejak pencatatan lokasi aktif.</p>
        @endif
        <div wire:key="daily-{{ $details ? 'detail' : 'summary' }}-{{ $startDate }}-{{ $endDate }}-{{ $productId }}" class="overflow-hidden rounded-lg border border-default">
            <table data-responsive-table data-responsive-breakpoint="xl" class="table-fixed w-full text-right text-sm tabular-nums text-body">
                <thead class="bg-neutral-secondary-medium text-heading">
                    <tr>
                        <th class="text-left">Tanggal</th>
                        @foreach ($columns as $key => $label)
                            <th @class(['w-[14%]' => $key === 'revenue', 'w-[11%]' => $key === 'operational'])>{{ $label }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr wire:key="day-{{ $row['date'] }}" class="border-b border-default hover:bg-neutral-secondary-medium">
                            <td class="text-left font-medium text-heading">{{ \Carbon\Carbon::parse($row['date'])->locale('id')->translatedFormat(substr($startDate, 0, 4) === substr($endDate, 0, 4) ? 'd M' : 'd M Y') }}</td>
                            @foreach ($columns as $key => $label)
                                <td @class(['font-bold text-emerald-700' => $key === 'fridge', 'font-bold text-amber-700' => $key === 'warehouse', 'text-heading' => $key === 'revenue'])>
                                    {{ $format($row[$key]) }}
                                    @if ($key === 'revenue' && $row['sold'])
                                        <small class="block text-body">{{ $row['price'] === null ? 'Harga beragam' : '@'.$format($row['price']).'/pcs' }}</small>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
                <tfoot class="bg-neutral-secondary-medium font-bold text-heading">
                    <tr><td class="text-left">Total</td>
                        @foreach ($columns as $key => $label)
                            <td>{{ $format($totals[$key] ?? null) }}</td>
                        @endforeach
                    </tr>
                </tfoot>
            </table>
        </div>
        <p class="mt-3 text-xs leading-5 text-body">Total kulkas = stok awal + Ambil Stok. Stok akhir juga memperhitungkan penjualan, operasional, pengembalian ke gudang dan koreksi. Dus utuh dihitung dari stok akhir gudang berdasarkan isi per dus saat ini.</p>
        <p class="text-xs leading-5 text-body">Stok masuk mengikuti tanggal penerimaan. Penjualan dan operasional mengikuti tanggal transaksi. Ambil Stok dan koreksi mengikuti tanggal pelaksanaan.</p>
    @else
        <p class="rounded-md bg-amber-50 p-4 text-sm text-amber-800">{{ $this->rangeError ?? 'Pilih produk untuk melihat kartu stok.' }}</p>
    @endif
</div>
