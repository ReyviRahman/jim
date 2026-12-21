<?php

namespace App\Livewire\Pages\Dashboard\Admin\Beverages;

use App\Models\BeverageInvoice;
use App\Actions\SaveBeverageInvoice;
use App\Models\Beverage;
use Livewire\WithFileUploads;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Attributes\Layout;

new #[Layout('layouts::admin')] class extends Component
{
    #[Locked]
    public $invoiceId;

    #[Locked]
    public bool $stockLinked = false;

    #[Locked]
    public ?array $correction = null;

    #[Locked]
    public array $originalPcs = [];
    use WithFileUploads;

    #[\Livewire\Attributes\Validate('nullable|image|mimes:jpg,jpeg,png,webp|extensions:jpg,jpeg,png,webp|max:10240')]
    public $image;

    public $no_faktur = '';
    public $tanggal_order = '';
    public $tanggal_menerima = '';
    public $diterima_oleh = '';
    public $status = 'pending';
    public $metode_pembayaran = 'cash';
    public $items = [];

    public function mount($invoice)
    {
        abort_unless(in_array(auth()->user()?->role, ['admin', 'kasir_gym', 'manager_offline'], true), 403);
        $this->invoiceId = $invoice;
        $inv = BeverageInvoice::with('items')->findOrFail($invoice);

        $this->stockLinked = $inv->stock_posted_at !== null;
        $this->originalPcs = $inv->items->pluck('total_pcs')->all();
        $this->no_faktur = $inv->no_faktur;
        $this->tanggal_order = $inv->tanggal_order->format('Y-m-d');
        $this->tanggal_menerima = $inv->tanggal_menerima?->format('Y-m-d') ?? '';
        $this->diterima_oleh = $inv->diterima_oleh ?? '';
        $this->status = $inv->status;
        $this->metode_pembayaran = $inv->metode_pembayaran;

        $productNames = ! $this->stockLinked && $inv->items->contains('beverage_id', null)
            ? Beverage::orderBy('id')->pluck('nama_produk', 'id')
                ->map(fn (string $name): string => $this->normalizeProductName($name))->all()
            : [];

        foreach ($inv->items as $item) {
            $this->items[] = [
            'key' => (string) \Illuminate\Support\Str::uuid(),
                'id' => $item->id,
                'nama_barang' => $item->nama_barang,
                'beverage_id' => $item->beverage_id ?? $this->closestProductId($item->nama_barang, $productNames),
                'total_pcs' => $item->total_pcs,
                'qty' => $item->qty,
                'harga_perdus' => $item->harga_perdus,
                'biaya_ppn' => $item->biaya_ppn,
                'total' => $item->total,
            ];
        }
    }

    private function normalizeProductName(string $name): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower(\Illuminate\Support\Str::ascii($name)));
    }

    /** @param array<int, string> $productNames */
    private function closestProductId(string $name, array $productNames): ?int
    {
        $name = $this->normalizeProductName($name);
        if ($name === '') {
            return null;
        }

        $bestScore = 0;
        $bestId = null;
        foreach ($productNames as $id => $productName) {
            similar_text($name, $productName, $score);
            if ($score < 60) {
                continue;
            }

            if ($score > $bestScore) {
                $bestScore = $score;
                $bestId = $id;
            } elseif ($score === $bestScore) {
                $bestId = null;
            }
        }

        return $bestId;
    }

    public function addItem()
    {
        abort_if($this->stockLinked, 403);
        $this->items[] = [
            'key' => (string) \Illuminate\Support\Str::uuid(),
            'id' => null,
            'nama_barang' => '',
            'beverage_id' => '',
            'total_pcs' => '',
            'qty' => '',
            'harga_perdus' => '',
            'biaya_ppn' => '',
            'total' => 0,
        ];
    }

    public function removeItem($index)
    {
        abort_if($this->stockLinked, 403);
        if (count($this->items) > 1) {
            unset($this->items[$index]);
            $this->items = array_values($this->items);
        }
    }

    public function recalculateTotal($index)
    {
        $qty = intval($this->items[$index]['qty'] ?? 0);
        $harga = intval($this->items[$index]['harga_perdus'] ?? 0);
        $ppn = intval($this->items[$index]['biaya_ppn'] ?? 0);
        $this->items[$index]['total'] = ($qty * $harga) + $ppn;
    }

    public function getGrandTotalProperty(): int
    {
        return collect($this->items)->sum('total');
    }

    public function update(): void
    {
        $this->resetValidation();
        $this->correction = null;
        if ($this->stockLinked && collect($this->items)->pluck('total_pcs')->all() !== $this->originalPcs) {
            $this->correction = app(SaveBeverageInvoice::class)->previewCorrection((int) $this->invoiceId, $this->invoiceData());
            if ($this->correction) {
                return;
            }
        }
        $this->saveInvoice();
    }

    public function cancelCorrection(): void
    {
        $this->correction = null;
    }

    public function confirmCorrection(): void
    {
        if (!$this->correction) {
            return;
        }
        $confirmation = $this->correction['fingerprint'];
        $this->correction = null;
        $this->saveInvoice($confirmation);
    }

    private function invoiceData(): array
    {
        return [
            'no_faktur' => $this->no_faktur, 'tanggal_order' => $this->tanggal_order,
            'tanggal_menerima' => $this->tanggal_menerima, 'diterima_oleh' => $this->diterima_oleh,
            'status' => $this->status, 'metode_pembayaran' => $this->metode_pembayaran,
            'items' => $this->items,
        ];
    }

    private function saveInvoice(?string $confirmation = null): void
    {
        app(SaveBeverageInvoice::class)->execute($this->invoiceData(), $this->image, (int) $this->invoiceId, $confirmation);

        session()->flash('success', 'Invoice berhasil diperbarui.');

        $this->redirectRoute('admin.beverages.invoice', navigate: true);
    }

    public function with(): array
    {
        return [
            'invoice' => BeverageInvoice::findOrFail($this->invoiceId),
            'products' => $this->stockLinked ? collect() : Beverage::withTrashed()->orderBy('nama_produk')->get(['id', 'nama_produk', 'deleted_at']),
        ];
    }
};
?>

<div>
    <div class="flex sm:flex-row flex-col justify-between items-center mb-6">
        <h5 class="text-xl font-semibold text-heading">Edit Invoice Pembelian</h5>
    </div>

    @if (session()->has('success'))
        <div class="p-4 mb-4 text-sm text-green-800 rounded-lg bg-green-50" role="alert">
            <span class="font-medium">Sukses!</span> {{ session('success') }}
        </div>
    @endif

    @if ($errors->any())
        <div role="alert" class="p-4 mb-4 text-sm text-red-800 rounded-lg bg-red-50">
            @foreach ($errors->all() as $error) <p>{{ $error }}</p> @endforeach
        </div>
    @endif
    <p class="mb-4 text-sm text-body">{{ $stockLinked ? 'Produk dan tanggal menerima dikunci. Perubahan Total Pcs akan menyesuaikan stok sejak tanggal penerimaan.' : 'Invoice arsip: pengisian total pcs hanya melengkapi informasi pembelian dan tidak mengubah stok.' }}</p>
    @if (! $stockLinked)
        <p class="mb-4 text-sm text-body">Master produk digunakan untuk ringkasan stok di Excel. Item yang belum dipetakan otomatis memilih produk aktif dengan nama paling mirip. Periksa pilihan sebelum menyimpan. Memilih produk tidak mengubah nama barang historis atau menambah stok.</p>
    @endif
    <x-beverage-invoice-photo :invoice="$invoice" :image="$image" />
    <form wire:submit.prevent="update" class="bg-neutral-primary-soft shadow-xs rounded-md border border-default p-6">
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4 mb-6">
            <div>
                <label for="no_faktur" class="block mb-2.5 text-sm font-medium text-heading">No Faktur *</label>
                <input type="text" id="no_faktur" wire:model="no_faktur"
                    class="block w-full px-3 py-2.5 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs placeholder:text-body"
                    placeholder="Contoh: INV-20250101-001">
                @error('no_faktur') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
            </div>

            <div>
                <label for="tanggal_order" class="block mb-2.5 text-sm font-medium text-heading">Tanggal Order *</label>
                <input type="date" id="tanggal_order" wire:model="tanggal_order"
                    class="block w-full px-3 py-2.5 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs">
                @error('tanggal_order') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
            </div>

            <div>
                <label for="tanggal_menerima" class="block mb-2.5 text-sm font-medium text-heading">Tanggal Menerima</label>
                <input type="date" id="tanggal_menerima" wire:model="tanggal_menerima" @disabled($stockLinked)
                    class="block w-full px-3 py-2.5 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs">
            </div>

            <div>
                <label for="diterima_oleh" class="block mb-2.5 text-sm font-medium text-heading">Diterima Oleh</label>
                <input type="text" id="diterima_oleh" wire:model="diterima_oleh"
                    class="block w-full px-3 py-2.5 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs placeholder:text-body"
                    placeholder="Nama penerima">
            </div>

            <div>
                <label for="status" class="block mb-2.5 text-sm font-medium text-heading">Status</label>
                <select id="status" wire:model="status"
                    class="block w-full px-3 py-2.5 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs">
                    <option value="pending">Pending</option>
                    <option value="lunas">Lunas</option>
                </select>
            </div>

            <div>
                <label for="metode_pembayaran" class="block mb-2.5 text-sm font-medium text-heading">Metode Pembayaran</label>
                <select id="metode_pembayaran" wire:model="metode_pembayaran"
                    class="block w-full px-3 py-2.5 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs">
                    <option value="cash">Cash</option>
                    <option value="tf_bca">Transfer BCA</option>
                    <option value="qris">QRIS</option>
                    <option value="hutang">Hutang</option>
                </select>
            </div>
        </div>

        <div class="mb-4">
            <div class="flex items-center justify-between mb-3">
                <h6 class="text-lg font-semibold text-heading">Daftar Barang</h6>
                <button type="button" wire:click="addItem" @disabled($stockLinked)
                    class="inline-flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium text-white bg-emerald-600 hover:bg-emerald-700 rounded-md transition-colors">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 5v14"/><path d="M5 12h14"/></svg>
                    Tambah Barang
                </button>
            </div>

            <div class="overflow-hidden">
                <table data-responsive-table data-responsive-breakpoint="lg" class="table-fixed w-full text-sm text-left rtl:text-right text-body">
                    <thead class="text-sm text-body bg-neutral-secondary-medium border-b border-default-medium">
                        <tr>
                            <th scope="col" class="px-4 py-3 font-medium w-48">Nama Barang</th>
                            <th scope="col" class="px-4 py-3 font-medium text-center w-24">Qty Dus</th>
                            <th scope="col" class="px-4 py-3 font-medium text-center">Total Pcs</th>
                            <th scope="col" class="px-4 py-3 font-medium text-right w-32">Harga Perdus</th>
                            <th scope="col" class="px-4 py-3 font-medium text-right w-32">Biaya PPN</th>
                            <th scope="col" class="px-4 py-3 font-medium text-right w-36">Total</th>
                            <th scope="col" class="px-4 py-3 font-medium text-center w-16">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($items as $index => $item)
                            <tr wire:key="invoice-item-{{ $item['id'] ?? $item['key'] ?? $index }}" class="border-b border-default hover:bg-neutral-secondary-medium">
                                <td class="px-4 py-2">
                                    @if ($stockLinked)
                                        {{ $item['nama_barang'] }}
                                    @else
                                        <input type="text" wire:model="items.{{ $index }}.nama_barang" class="block w-full px-3 py-2 border rounded-base">
                                        <label for="master-product-{{ $index }}" class="block text-sm">Master Produk</label>
                                        <select id="master-product-{{ $index }}" wire:model="items.{{ $index }}.beverage_id" class="block w-full px-3 py-2 border rounded-base">
                                            <option value="">Belum dipetakan</option>
                                            @foreach ($products as $product)
                                                <option value="{{ $product->id }}">{{ $product->nama_produk }}{{ $product->trashed() ? ' (Nonaktif)' : '' }}</option>
                                            @endforeach
                                        </select>
                                        @error('items.' . $index . '.beverage_id') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
                                    @endif
                                </td>
                                <td class="px-4 py-2">
                                    <input type="text" inputmode="numeric" pattern="[0-9]*"
                                        wire:model.live="items.{{ $index }}.qty"
                                        wire:keyup="recalculateTotal({{ $index }})"
                                        class="block w-full px-2 py-2 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs text-center"
                                        placeholder="0">
                                </td>
                                <td class="px-4 py-2 text-center">
                                    <input type="number" min="1" step="1" aria-label="Total pcs {{ $item['nama_barang'] }}"
                                        wire:model="items.{{ $index }}.total_pcs" @required($stockLinked)
                                        class="block w-full min-w-20 px-2 py-2 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs text-center"
                                        placeholder="{{ $stockLinked ? 'Pcs' : 'Opsional' }}">
                                    @error('items.' . $index . '.total_pcs') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
                                </td>
                                <td class="px-4 py-2">
                                    <div x-data="{
                                        value: @entangle('items.' . $index . '.harga_perdus'),
                                        formatted: '{{ isset($items[$index]['harga_perdus']) ? number_format((int)$items[$index]['harga_perdus'], 0, ',', '.') : '' }}',
                                        init() {
                                            this.$watch('value', v => {
                                                let num = parseInt(v) || 0;
                                                this.formatted = num.toLocaleString('id-ID');
                                                @this.call('recalculateTotal', {{ $index }});
                                            });
                                        }
                                    }">
                                        <input type="text"
                                            x-model="formatted"
                                            x-on:input="$el.value = $el.value.replace(/[^0-9]/g, ''); value = parseInt($el.value) || 0"
                                            x-on:blur="value = parseInt($el.value.replace(/[^0-9]/g, '')) || 0; formatted = parseInt(value).toLocaleString('id-ID')"
                                            class="block w-full px-2 py-2 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs text-right"
                                            placeholder="Rp 0">
                                    </div>
                                </td>
                                <td class="px-4 py-2">
                                    <div x-data="{
                                        value: @entangle('items.' . $index . '.biaya_ppn'),
                                        formatted: '{{ isset($items[$index]['biaya_ppn']) ? number_format((int)$items[$index]['biaya_ppn'], 0, ',', '.') : '' }}',
                                        init() {
                                            this.$watch('value', v => {
                                                let num = parseInt(v) || 0;
                                                this.formatted = num.toLocaleString('id-ID');
                                                @this.call('recalculateTotal', {{ $index }});
                                            });
                                        }
                                    }">
                                        <input type="text"
                                            x-model="formatted"
                                            x-on:input="$el.value = $el.value.replace(/[^0-9]/g, ''); value = parseInt($el.value) || 0"
                                            x-on:blur="value = parseInt($el.value.replace(/[^0-9]/g, '')) || 0; formatted = parseInt(value).toLocaleString('id-ID')"
                                            class="block w-full px-2 py-2 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs text-right"
                                            placeholder="Rp 0">
                                    </div>
                                </td>
                                <td class="px-4 py-2 text-right font-semibold text-heading">
                                    Rp {{ number_format($item['total'], 0, ',', '.') }}
                                </td>
                                <td class="px-4 py-2 text-center">
                                    @if (! $stockLinked && count($items) > 1)
                                        <button type="button" wire:click="removeItem({{ $index }})" class="text-red-500 hover:text-red-700">
                                            <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/></svg>
                                        </button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot class="bg-neutral-secondary-medium border-t-2 border-default">
                        <tr>
                            <td colspan="5" class="px-4 py-3 text-right font-bold text-heading">GRAND TOTAL:</td>
                            <td class="px-4 py-3 text-right font-bold text-emerald-600">Rp {{ number_format($this->grandTotal, 0, ',', '.') }}</td>
                            <td></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>

        <div class="flex items-center gap-3">
            <a href="{{ route('admin.beverages.invoice') }}" wire:navigate class="inline-flex items-center gap-1.5 px-4 py-2.5 text-sm font-medium text-body bg-neutral-secondary-medium border border-default-medium rounded-md hover:bg-neutral-secondary-strong transition-colors">
                Batal
            </a>
            <button type="submit" wire:loading.attr="disabled" class="px-6 py-2.5 text-white bg-brand hover:bg-brand-strong rounded-md font-medium text-sm focus:outline-none">
                Simpan Perubahan
            </button>
        </div>
    </form>
    @if ($correction)
        <dialog wire:ignore.self x-init="$el.showModal()" x-on:cancel.prevent="$wire.cancelCorrection()"
            aria-labelledby="correction-title"
            class="m-auto max-h-[90dvh] w-[calc(100%-2rem)] max-w-md overflow-y-auto rounded-xl bg-neutral-primary p-5 text-sm text-heading shadow-xl backdrop:bg-black/50">
            <h2 id="correction-title" class="text-lg font-semibold">Konfirmasi Koreksi Stok</h2>
            <p class="mt-1 text-body">Invoice {{ $no_faktur }} · {{ $invoice->tanggal_menerima->format('d M Y') }}</p>
            <h3 class="mt-4 font-medium">Perubahan Total Pcs</h3>
            <ul class="mt-2 divide-y divide-default rounded-lg border border-default">
                @foreach ($correction['changes'] as $change)
                    <li class="flex justify-between gap-3 px-3 py-2">
                        <span>{{ $change['line'] }}. {{ $change['name'] }}</span>
                        <span class="shrink-0 tabular-nums">{{ $change['from'] }} → {{ $change['to'] }} pcs</span>
                    </li>
                @endforeach
            </ul>
            <h3 class="mt-4 font-medium">Stok sekarang → setelah koreksi</h3>
            @foreach ($correction['products'] as $product)
                <div class="flex justify-between gap-3 py-2">
                    <span>{{ $product['name'] }}</span>
                    <span class="shrink-0 tabular-nums">{{ $product['before'] }} → {{ $product['after'] }} pcs
                        <strong>({{ sprintf('%+d', $product['pcs']) }})</strong>
                    </span>
                </div>
            @endforeach
            <p class="mt-2 text-xs text-body">Riwayat restock dan stok harian akan disesuaikan sejak tanggal penerimaan.</p>
            <div class="mt-5 flex justify-end gap-2">
                <button type="button" autofocus wire:click="cancelCorrection" wire:loading.attr="disabled"
                    class="rounded-lg border border-default px-4 py-2 font-medium hover:bg-neutral-secondary-medium">Batal</button>
                <button type="button" wire:click="confirmCorrection" wire:loading.attr="disabled"
                    class="rounded-lg bg-blue-600 px-4 py-2 font-medium text-white hover:bg-blue-700">Simpan Perubahan</button>
            </div>
        </dialog>
    @endif
</div>
