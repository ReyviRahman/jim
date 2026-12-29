<?php

namespace App\Livewire\Pages\Dashboard\Admin\Beverages;

use App\Models\BeverageInvoice;
use App\Livewire\Concerns\CalculatesInvoicePieces;
use App\Actions\SaveBeverageInvoice;
use App\Models\Beverage;
use Livewire\WithFileUploads;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Attributes\Layout;

new #[Layout('layouts::admin')] class extends Component
{
    use CalculatesInvoicePieces;
    use WithFileUploads;

    #[\Livewire\Attributes\Validate('nullable|image|mimes:jpg,jpeg,png,webp|extensions:jpg,jpeg,png,webp|max:10240', message: SaveBeverageInvoice::PHOTO_MESSAGES)]
    public $image;

    public $no_faktur = '';
    public $tanggal_order = '';
    public $tanggal_menerima = '';
    public $diterima_oleh = '';
    public $status = 'pending';
    public $metode_pembayaran = 'cash';
    public $items = [];

    public function mount()
    {
        abort_unless(in_array(auth()->user()?->role, ['admin', 'kasir_gym', 'manager_offline', 'kasir_minum'], true), 403);
        $this->tanggal_order = now('Asia/Jakarta')->toDateString();
        $this->tanggal_menerima = $this->tanggal_order;
        $this->addItem();
    }

    public function addItem()
    {
        $this->items[] = [
            'key' => (string) \Illuminate\Support\Str::uuid(),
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
        if (count($this->items) > 1) {
            $this->resetValidation(['items', 'items.*']);
            unset($this->items[$index]);
            $this->items = array_values($this->items);
        }
    }

    public function updated(string $property): void
    {
        if ($property !== 'image') {
            $this->resetValidation($property);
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

    public function store()
    {
        app(SaveBeverageInvoice::class)->execute([
            'no_faktur' => $this->no_faktur, 'tanggal_order' => $this->tanggal_order,
            'tanggal_menerima' => $this->tanggal_menerima, 'diterima_oleh' => $this->diterima_oleh,
            'status' => $this->status, 'metode_pembayaran' => $this->metode_pembayaran,
            'items' => $this->items,
        ], $this->image);

        session()->flash('success', 'Invoice berhasil dibuat.');

        return $this->redirectRoute('admin.beverages.invoice', navigate: true);
    }

    public function with(): array
    {
        return ['products' => Beverage::query()->orderBy('nama_produk')->get(), 'invoice' => null];
    }
};
?>

<div>
    <div class="flex sm:flex-row flex-col justify-between items-center mb-6">
        <h5 class="text-xl font-semibold text-heading">Tambah Invoice Pembelian</h5>
    </div>

    @if (session()->has('success'))
        <div class="p-4 mb-4 text-sm text-green-800 rounded-lg bg-green-50" role="alert">
            <span class="font-medium">Sukses!</span> {{ session('success') }}
        </div>
    @endif

    @if ($errors->any())
        <div role="alert" class="p-4 mb-4 text-sm text-red-800 rounded-lg bg-red-50">
            @if ($errors->hasAny(['stock', 'items']))
                @foreach ($errors->get('stock') as $error) <p>{{ $error }}</p> @endforeach
                @error('items') <p>{{ $message }}</p> @enderror
            @else
                Periksa isian yang ditandai merah sebelum menyimpan invoice.
            @endif
        </div>
    @endif
    <x-beverage-invoice-photo :invoice="$invoice" :image="$image" />
    <form novalidate wire:submit.prevent="store" class="bg-neutral-primary-soft shadow-xs rounded-md border border-default p-6">
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4 mb-6">
            <div>
                <label for="no_faktur" class="block mb-2.5 text-sm font-medium text-heading">No Faktur *</label>
                <input type="text" id="no_faktur" wire:model="no_faktur"
                    @error('no_faktur') aria-invalid="true" aria-describedby="error-no_faktur" @enderror
                    class="block w-full px-3 py-2.5 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs placeholder:text-body"
                    placeholder="Contoh: INV-20250101-001">
                @error('no_faktur') <p id="error-no_faktur" class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="tanggal_order" class="block mb-2.5 text-sm font-medium text-heading">Tanggal Order *</label>
                <input type="date" id="tanggal_order" wire:model="tanggal_order"
                    @error('tanggal_order') aria-invalid="true" aria-describedby="error-tanggal_order" @enderror
                    class="block w-full px-3 py-2.5 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs">
                @error('tanggal_order') <p id="error-tanggal_order" class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="tanggal_menerima" class="block mb-2.5 text-sm font-medium text-heading">Tanggal Penerimaan *</label>
                <input type="date" id="tanggal_menerima" wire:model="tanggal_menerima"
                    @error('tanggal_menerima') aria-invalid="true" aria-describedby="error-tanggal_menerima" @enderror
                    class="block w-full px-3 py-2.5 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs">
                @error('tanggal_menerima') <p id="error-tanggal_menerima" class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="diterima_oleh" class="block mb-2.5 text-sm font-medium text-heading">Diterima Oleh</label>
                <input type="text" id="diterima_oleh" wire:model="diterima_oleh"
                    @error('diterima_oleh') aria-invalid="true" aria-describedby="error-diterima_oleh" @enderror
                    class="block w-full px-3 py-2.5 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs placeholder:text-body"
                    placeholder="Nama penerima">
                @error('diterima_oleh') <p id="error-diterima_oleh" class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="status" class="block mb-2.5 text-sm font-medium text-heading">Status</label>
                <select id="status" wire:model="status"
                    @error('status') aria-invalid="true" aria-describedby="error-status" @enderror
                    class="block w-full px-3 py-2.5 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs">
                    <option value="pending">Pending</option>
                    <option value="lunas">Lunas</option>
                </select>
                @error('status') <p id="error-status" class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="metode_pembayaran" class="block mb-2.5 text-sm font-medium text-heading">Metode Pembayaran</label>
                <select id="metode_pembayaran" wire:model="metode_pembayaran"
                    @error('metode_pembayaran') aria-invalid="true" aria-describedby="error-metode_pembayaran" @enderror
                    class="block w-full px-3 py-2.5 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs">
                    <option value="cash">Cash</option>
                    <option value="tf_bca">Transfer BCA</option>
                    <option value="qris">QRIS</option>
                    <option value="hutang">Hutang</option>
                </select>
                @error('metode_pembayaran') <p id="error-metode_pembayaran" class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
        </div>

        <div class="mb-4">
            <div class="flex items-center justify-between mb-3">
                <h6 class="text-lg font-semibold text-heading">Daftar Barang</h6>
                <button type="button" wire:click="addItem"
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
                                    <select wire:model.live="items.{{ $index }}.beverage_id"
                                        @error('items.' . $index . '.beverage_id') aria-invalid="true" aria-describedby="error-beverage_id-{{ $index }}" @enderror
                                        class="block w-full px-3 py-2 bg-neutral-secondary-medium border border-default-medium rounded-base">
                                        <option value="">Pilih produk</option>
                                        @foreach ($products as $product)
                                            <option value="{{ $product->id }}">{{ $product->nama_produk }}</option>
                                        @endforeach
                                    </select>
                                    @error('items.' . $index . '.beverage_id') <p id="error-beverage_id-{{ $index }}" class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                                </td>
                                <td class="px-4 py-2">
                                    <input type="text" inputmode="numeric" pattern="[0-9]*"
                                        @error('items.' . $index . '.qty') aria-invalid="true" aria-describedby="error-qty-{{ $index }}" @enderror
                                        wire:model.live="items.{{ $index }}.qty"
                                        class="block w-full px-2 py-2 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs text-center"
                                        placeholder="0">
                                    @error('items.' . $index . '.qty') <p id="error-qty-{{ $index }}" class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                                </td>
                                <td class="px-4 py-2 text-center">
                                    @include('pages.dashboard.admin.beverages.invoice-pieces', ['required' => true])
                                </td>
                                <td class="px-4 py-2">
                                    <div x-data="{
                                        value: @entangle('items.' . $index . '.harga_perdus'),
                                        formatted: '',
                                        init() {
                                            this.$watch('value', v => {
                                                let num = parseInt(v) || 0;
                                                this.formatted = num.toLocaleString('id-ID');
                                                @this.call('recalculateTotal', {{ $index }});
                                            });
                                        }
                                    }">
                                        <input type="text"
                                            @error('items.' . $index . '.harga_perdus') aria-invalid="true" aria-describedby="error-harga_perdus-{{ $index }}" @enderror
                                        x-model="formatted"
                                            x-on:input="$el.value = $el.value.replace(/[^0-9]/g, ''); value = parseInt($el.value) || 0"
                                            x-on:blur="value = parseInt($el.value.replace(/[^0-9]/g, '')) || 0; formatted = parseInt(value).toLocaleString('id-ID')"
                                            class="block w-full px-2 py-2 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs text-right"
                                            placeholder="Rp 0">
                                    </div>
                                    @error('items.' . $index . '.harga_perdus') <p id="error-harga_perdus-{{ $index }}" class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                                </td>
                                <td class="px-4 py-2">
                                    <div x-data="{
                                        value: @entangle('items.' . $index . '.biaya_ppn'),
                                        formatted: '',
                                        init() {
                                            this.$watch('value', v => {
                                                let num = parseInt(v) || 0;
                                                this.formatted = num.toLocaleString('id-ID');
                                                @this.call('recalculateTotal', {{ $index }});
                                            });
                                        }
                                    }">
                                        <input type="text"
                                            @error('items.' . $index . '.biaya_ppn') aria-invalid="true" aria-describedby="error-biaya_ppn-{{ $index }}" @enderror
                                        x-model="formatted"
                                            x-on:input="$el.value = $el.value.replace(/[^0-9]/g, ''); value = parseInt($el.value) || 0"
                                            x-on:blur="value = parseInt($el.value.replace(/[^0-9]/g, '')) || 0; formatted = parseInt(value).toLocaleString('id-ID')"
                                            class="block w-full px-2 py-2 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs text-right"
                                            placeholder="Rp 0">
                                    </div>
                                    @error('items.' . $index . '.biaya_ppn') <p id="error-biaya_ppn-{{ $index }}" class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                                </td>
                                <td class="px-4 py-2 text-right font-semibold text-heading">
                                    Rp {{ number_format($item['total'], 0, ',', '.') }}
                                </td>
                                <td class="px-4 py-2 text-center">
                                    @if (count($items) > 1)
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
                Simpan Invoice
            </button>
        </div>
    </form>
</div>
