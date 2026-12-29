<?php

namespace App\Livewire\Pages\Dashboard\Admin\Beverages;

use App\Actions\BeverageStockLedger;
use App\Actions\BeverageLocations;
use App\Actions\CancelBeverageInvoice;
use App\Models\Beverage;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use App\Models\BeverageRestock;
use Livewire\Component;
use Livewire\Attributes\Layout;
use Livewire\WithPagination;

new #[Layout('layouts::admin')] class extends Component
{
    use WithPagination;

    #[Locked]
    public string $entryToken;

    public $searchProduct = '';

    public $beverage_id = '';
    public $selectedBeverage = null;
    public $jumlah_tambah = '';
    public $keterangan = '';
    public $tanggal = '';

    public $editingId = null;
    public $edit_jumlah_tambah = '';
    public $edit_keterangan = '';
    public $edit_tanggal = '';

    public $deleteId = null;

    #[Locked]
    public ?array $invoiceDeletion = null;

    public string $deleteScope = 'item';

    public $start_date = '';
    public $end_date = '';

    public function mount()
    {
        $this->entryToken = (string) Str::uuid();
        $this->tanggal = date('Y-m-d');
        $this->start_date = date('Y-m-01');
        $this->end_date = date('Y-m-d');
    }

    public function selectProduct($id)
    {
        $this->beverage_id = $id;
        $this->selectedBeverage = Beverage::find($id);
        $this->searchProduct = '';
    }

    public function clearProduct()
    {
        $this->beverage_id = '';
        $this->selectedBeverage = null;
    }

    public function store()
    {
        return \Illuminate\Support\Facades\DB::transaction(function () {
            $this->validate([
                'tanggal' => 'required|date_format:Y-m-d|before_or_equal:today',
                'beverage_id' => 'required',
                'jumlah_tambah' => 'required|integer|min:1',
            ]);

            $beverage = Beverage::query()->lockForUpdate()->find($this->beverage_id);
            if (!$beverage) {
                session()->flash('error', 'Produk tidak ditemukan.');
                return;
            }

            if (\Illuminate\Support\Facades\DB::table('beverage_location_movements')->where('beverage_id', $beverage->id)->where('reference', 'like', 'restock:'.$this->entryToken.':%')->exists()) {
                return;
            }

            $restock = BeverageRestock::create([
                'beverage_id' => $this->beverage_id,
                'tanggal' => $this->tanggal,
                'jumlah_tambah' => $this->jumlah_tambah,
                'tipe' => 'restock',
                'keterangan' => $this->keterangan,
            ]);

            if ($beverage->usesStockLedger()) {
                (new BeverageStockLedger)->post($beverage, $this->tanggal, (int) $this->jumlah_tambah, 'restock', 'restock:'.$this->entryToken.':'.$restock->id);
            } else {
                (new BeverageLocations)->record($beverage,$this->tanggal,(int)$this->jumlah_tambah,'restock','restock:'.$this->entryToken.':'.$restock->id);
            }
            $this->entryToken = (string) Str::uuid();

            session()->flash('success', 'Stok berhasil ditambahkan.');

            $this->reset(['beverage_id', 'jumlah_tambah', 'keterangan', 'selectedBeverage']);
            $this->tanggal = date('Y-m-d');
        }, 3);
    }

    public function executeDelete()
    {
        abort_unless(auth()->user()?->role === 'admin', 403);
        if ($pending = $this->invoiceDeletion) {
            if ($pending['restock'] !== $this->deleteId) {
                $this->cancelDelete();
                return;
            }
            $whole = $this->deleteScope === 'invoice';
            if (!in_array($this->deleteScope, ['item', 'invoice'], true) || ($whole && (!$pending['whole_fingerprint'] || $pending['whole_error']))) {
                $this->addError('deleteScope', 'Pilihan penghapusan tidak tersedia.');
                return;
            }
            $this->cancelDelete();
            $changed = app(CancelBeverageInvoice::class)->execute(
                $pending['invoice'],
                $whole ? $pending['whole_fingerprint'] : $pending['fingerprint'],
                $whole ? null : $pending['item'],
            );
            if ($changed !== null) {
                $this->addError('stock', $changed['errors'][0] ?? 'Invoice atau stok berubah. Silakan periksa dan konfirmasi ulang.');
                return;
            }
            session()->flash('success', ($whole || $pending['last']) ? 'Invoice beserta produknya berhasil dihapus.' : 'Produk berhasil dihapus dari invoice.');
            return;
        }

        return \Illuminate\Support\Facades\DB::transaction(function () {
            if (!$this->deleteId) return;

            $restock = BeverageRestock::query()->lockForUpdate()->find($this->deleteId);
            if ($restock?->beverage_invoice_item_id) {
                throw \Illuminate\Validation\ValidationException::withMessages(['stock' => 'Stok ini berasal dari invoice. Gunakan halaman invoice untuk membatalkannya.']);
            }
            if ($restock) {
                $beverage = Beverage::query()->lockForUpdate()->find($restock->beverage_id);
                if ($beverage?->usesStockLedger()) {
                    $ledger = new BeverageStockLedger;
                    $date = $restock->tanggal->toDateString();
                    $ledger->post($beverage, $date, -$restock->jumlah_tambah, 'restock', 'restock:'.$restock->id.':cancel');
                    $ledger->verify($beverage, $date);
                } elseif ($beverage) {
                    (new BeverageLocations)->record($beverage,$restock->tanggal->toDateString(),-$restock->jumlah_tambah,'restock','restock:'.$restock->id.':cancel');
                }
                $restock->forceDelete();
                session()->flash('success', 'Data restock berhasil dihapus permanen.');
            }
            $this->deleteId = null;
        }, 3);
    }

    public function edit($id)
    {
        $restock = BeverageRestock::find($id);
        if ($restock?->beverage_invoice_item_id) {
            throw \Illuminate\Validation\ValidationException::withMessages(['stock' => 'Stok ini berasal dari invoice. Gunakan halaman invoice untuk membatalkannya.']);
        }
        if ($restock) {
            $this->editingId = $id;
            $this->edit_tanggal = $restock->tanggal->format('Y-m-d');
            $this->edit_jumlah_tambah = $restock->jumlah_tambah;
            $this->edit_keterangan = $restock->keterangan ?? '';
        }
    }

    public function cancelEdit()
    {
        $this->editingId = null;
        $this->edit_jumlah_tambah = '';
        $this->edit_keterangan = '';
        $this->edit_tanggal = '';
    }

    public function confirmDelete(int $id): void
    {
        abort_unless(auth()->user()?->role === 'admin', 403);
        $this->cancelDelete();
        $this->resetValidation('stock');
        $restock = BeverageRestock::with('invoiceItem')->findOrFail($id);
        if ($restock->beverage_invoice_item_id) {
            $invoiceId = $restock->invoiceItem?->beverage_invoice_id;
            if (!$invoiceId) {
                $this->addError('stock', 'Invoice tidak tersedia.');
                return;
            }
            $preview = app(CancelBeverageInvoice::class)->previewForRestock($invoiceId, $restock->beverage_invoice_item_id);
            if ($preview['error_count']) {
                $this->addError('stock', $preview['errors'][0]);
                return;
            }
            $this->invoiceDeletion = [
                'restock' => $id,
                'invoice' => $invoiceId,
                'item' => $restock->beverage_invoice_item_id,
                'fingerprint' => $preview['fingerprint'],
                'last' => $preview['delete_invoice'],
                'number' => $preview['invoice'],
                'items' => $preview['items'],
                'whole_fingerprint' => $preview['whole_fingerprint'],
                'whole_error' => $preview['whole_error'],
            ];
        }
        $this->deleteId = $id;
    }

    public function cancelDelete(): void
    {
        $this->invoiceDeletion = null;
        $this->deleteScope = 'item';
        $this->resetValidation('deleteScope');
        $this->deleteId = null;
    }

    public function update()
    {
        return \Illuminate\Support\Facades\DB::transaction(function () {
            $restock = BeverageRestock::query()->lockForUpdate()->find($this->editingId);
            if ($restock?->beverage_invoice_item_id) {
                throw \Illuminate\Validation\ValidationException::withMessages(['stock' => 'Stok ini berasal dari invoice. Gunakan halaman invoice untuk membatalkannya.']);
            }
            if (!$restock) {
                session()->flash('error', 'Data restock tidak ditemukan.');
                return;
            }

            $this->validate([
                'edit_tanggal' => 'required|date_format:Y-m-d|before_or_equal:today',
                'editingId' => 'required',
                'edit_jumlah_tambah' => 'required|integer|min:1',
            ]);

            $oldDate = $restock->tanggal->toDateString();
            $oldQuantity = $restock->jumlah_tambah;
            $selisih = $this->edit_jumlah_tambah - $restock->jumlah_tambah;

            $restock->update([
                'tanggal' => $this->edit_tanggal,
                'jumlah_tambah' => $this->edit_jumlah_tambah,
                'keterangan' => $this->edit_keterangan,
            ]);

            $beverage = Beverage::query()->lockForUpdate()->find($restock->beverage_id);
            if ($beverage?->usesStockLedger() && ($selisih !== 0 || $oldDate !== $this->edit_tanggal)) {
                $ledger = new BeverageStockLedger;
                $ref = 'restock:'.$restock->id.':'.Str::uuid();
                if ($oldDate === $this->edit_tanggal) {
                    $ledger->post($beverage, $oldDate, $selisih, 'restock', $ref);
                } else {
                    $ledger->post($beverage, $this->edit_tanggal, (int) $this->edit_jumlah_tambah, 'restock', $ref);
                    $ledger->post($beverage, $oldDate, -$oldQuantity, 'restock', $ref.':reverse');
                }
                $ledger->verify($beverage, min($oldDate, $this->edit_tanggal));
            } elseif ($beverage && ! $beverage->usesStockLedger()) {
                (new BeverageLocations)->record($beverage,$this->edit_tanggal,$selisih,'restock','restock:'.$restock->id.':'.Str::uuid());
            }

            session()->flash('success', 'Data restock berhasil diperbarui.');

            $this->cancelEdit();
        }, 3);
    }

    public function getProductsProperty()
    {
        if (strlen($this->searchProduct) < 1) {
            return collect();
        }
        return Beverage::where('nama_produk', 'like', '%' . $this->searchProduct . '%')
            ->orderBy('nama_produk')
            ->limit(10)
            ->get();
    }

    public function getRestocksProperty()
    {
        return BeverageRestock::with(['invoiceItem.invoice', 'beverage' => function ($query) {
            $query->withTrashed();
        }])
        ->where('tipe', 'restock')
        ->when($this->start_date, function ($query) {
            $query->whereDate('tanggal', '>=', $this->start_date);
        })
        ->when($this->end_date, function ($query) {
            $query->whereDate('tanggal', '<=', $this->end_date);
        })
        ->latest()
        ->paginate(10);
    }

    public function with(): array
    {
        return [];
    }
};
?>

<div>
    @error('stock') <p role="alert" class="text-red-600">{{ $message }}</p> @enderror
    <div class="flex sm:flex-row flex-col justify-between items-center mb-6">
        <h5 class="text-xl font-semibold text-heading">Tambah Stok Minuman</h5>
    </div>

    @if (session()->has('success'))
        <div class="p-4 mb-4 text-sm text-green-800 rounded-lg bg-green-50" role="alert">
            <span class="font-medium">Sukses!</span> {{ session('success') }}
        </div>
    @endif
    @if (session()->has('error'))
        <div class="p-4 mb-4 text-sm text-red-800 rounded-lg bg-red-50" role="alert">
            <span class="font-medium">Gagal!</span> {{ session('error') }}
        </div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <div class="bg-neutral-primary-soft shadow-xs rounded-md border border-default p-6">
            <h6 class="text-lg font-semibold text-heading mb-4">Form Tambah Stok</h6>
            <form wire:submit.prevent="store">
                <div class="mb-4">
                    <label for="tanggal" class="block mb-2.5 text-sm font-medium text-heading">Tanggal</label>
                    <input type="date" id="tanggal" wire:model="tanggal"
                        class="block w-full px-3 py-2.5 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs">
                </div>

                <div class="mb-4">
                    <label class="block mb-2.5 text-sm font-medium text-heading">Pilih Produk · Barang masuk ke gudang</label>
                    @if ($this->selectedBeverage)
                        <div class="flex items-center gap-3 p-3 bg-emerald-50 border border-emerald-200 rounded-md">
                            <div class="flex-1">
                                <div class="font-semibold text-heading">{{ $this->selectedBeverage->nama_produk }}</div>
                                <div class="text-sm text-gray-500">Gudang {{ $this->selectedBeverage->stok_gudang }} · Kulkas {{ $this->selectedBeverage->stok_kulkas }} · Total <span class="font-semibold text-emerald-600">{{ $this->selectedBeverage->stok_sekarang }}</span></div>
                            </div>
                            <button type="button" wire:click="clearProduct" class="text-red-500 hover:text-red-700">
                                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18"></path><path d="m6 6 12 12"></path></svg>
                            </button>
                        </div>
                    @else
                        <div class="relative">
                            <input type="text" wire:model.live="searchProduct"
                                class="block w-full px-3 py-2.5 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs placeholder:text-body"
                                placeholder="Ketik nama produk...">
                            @if ($this->products->count() > 0)
                                <div class="absolute z-10 w-full mt-1 bg-white border border-default-medium rounded-md shadow-lg max-h-60 overflow-y-auto">
                                    @foreach ($this->products as $product)
                                        <button type="button" wire:click="selectProduct({{ $product->id }})"
                                            class="w-full px-4 py-2 text-left hover:bg-neutral-secondary-medium transition-colors border-b border-default last:border-b-0">
                                            <div class="font-semibold text-heading">{{ $product->nama_produk }}</div>
                                            <div class="text-xs text-gray-500">Gudang {{ $product->stok_gudang }} · Kulkas {{ $product->stok_kulkas }}</div>
                                        </button>
                                    @endforeach
                                </div>
                            @elseif (strlen($this->searchProduct) >= 1)
                                <div class="absolute z-10 w-full mt-1 bg-white border border-default-medium rounded-md shadow-lg p-3 text-sm text-gray-500">
                                    Produk "{{ $this->searchProduct }}" tidak ditemukan.
                                </div>
                            @endif
                        </div>
                    @endif
                    @error('beverage_id') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
                </div>

                <div class="mb-4">
                    <label for="jumlah_tambah" class="block mb-2.5 text-sm font-medium text-heading">Jumlah Tambah</label>
                    <input type="text" 
                        inputmode="numeric" 
                        pattern="[0-9]*" 
                        id="jumlah_tambah" 
                        wire:model.live="jumlah_tambah" 
                        class="block w-full px-3 py-2.5 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs placeholder:text-body"
                        placeholder="Contoh: 10">
                    @error('jumlah_tambah') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
                </div>

                <div class="mb-4">
                    <label for="keterangan" class="block mb-2.5 text-sm font-medium text-heading">Keterangan (Opsional)</label>
                    <input type="text" id="keterangan" wire:model="keterangan"
                        class="block w-full px-3 py-2.5 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs placeholder:text-body"
                        placeholder="Contoh: Pengiriman dari supplier">
                </div>

                <div class="flex items-center gap-3">
            <a href="{{ route('admin.beverages.index') }}" wire:navigate class="inline-flex items-center gap-1.5 px-3 py-2 text-sm font-medium text-body bg-neutral-secondary-medium border border-default-medium rounded-md hover:bg-neutral-secondary-strong transition-colors">
                Batal
            </a>
            <button type="submit" class="px-4 py-2.5 text-white bg-brand hover:bg-brand-strong rounded-md font-medium text-sm focus:outline-none">
                Simpan Stok
            </button>
        </div>
            </form>
        </div>

        <div class="bg-neutral-primary-soft shadow-xs rounded-md border border-default">
            <div class="p-4 border-b border-default-medium">
                <div class="flex flex-col gap-3">
                    <h6 class="text-lg font-semibold text-heading">Riwayat Restock</h6>
                    <div class="flex gap-2">
                        <div class="flex-1">
                            <label class="block mb-1 text-xs font-medium text-heading">Tanggal Mulai</label>
                            <input type="date" wire:model.live="start_date"
                                class="block w-full px-2 py-1.5 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs">
                        </div>
                        <div class="flex-1">
                            <label class="block mb-1 text-xs font-medium text-heading">Tanggal Akhir</label>
                            <input type="date" wire:model.live="end_date"
                                class="block w-full px-2 py-1.5 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs">
                        </div>
                    </div>
                </div>
            </div>
            <div class="overflow-hidden">
                <table data-responsive-table data-responsive-breakpoint="lg" class="table-fixed w-full text-sm text-left rtl:text-right text-body">
                    <thead class="text-sm text-body bg-neutral-secondary-medium border-b border-default-medium">
                        <tr>
                            <th scope="col" class="px-4 py-3 font-medium">Tanggal</th>
                            <th scope="col" class="px-4 py-3 font-medium">Produk</th>
                            <th scope="col" class="px-4 py-3 font-medium text-center">Jumlah</th>
                            <th scope="col" class="px-4 py-3 font-medium">Keterangan</th>
                            <th scope="col" class="px-4 py-3 font-medium text-center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($this->restocks as $restock)
                            <tr wire:key="{{ $restock->id }}" class="bg-neutral-primary-soft border-b border-default hover:bg-neutral-secondary-medium">
                                @php
                                    $invoice = $restock->invoiceItem?->invoice;
                                    $isEditing = !$restock->beverage_invoice_item_id && $restock->id === $this->editingId;
                                @endphp
                                @if ($isEditing)
                                    <td class="px-4 py-3">
                                        <input type="date" wire:model.live="edit_tanggal" class="block w-full px-2 py-1 bg-white border border-default-medium text-heading text-xs rounded-base">
                                    </td>
                                @else
                                    <td class="px-4 py-3">{{ $restock->tanggal->format('d M Y') }}</td>
                                @endif
                                <td class="px-4 py-3">
                                    <div class="flex flex-wrap items-center gap-2">
                                        {{ $restock->beverage->nama_produk ?? '-' }}
                                        @if ($restock->beverage_invoice_item_id)
                                            <span class="rounded-full bg-blue-100 px-2 py-0.5 text-xs font-medium text-blue-800">Invoice</span>
                                        @else
                                            <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-700">Manual</span>
                                        @endif
                                    </div>
                                </td>
                                @if ($isEditing)
                                    <td class="px-4 py-3">
                                        <input type="text" inputmode="numeric" pattern="[0-9]*" wire:model.live="edit_jumlah_tambah" class="block w-20 px-2 py-1 bg-white border border-default-medium text-heading text-xs rounded-base text-center">
                                    </td>
                                    <td class="px-4 py-3">
                                        <input type="text" wire:model.live="edit_keterangan" class="block w-full px-2 py-1 bg-white border border-default-medium text-heading text-xs rounded-base" placeholder="Keterangan">
                                    </td>
                                @else
                                    <td class="px-4 py-3 text-center text-emerald-600 font-semibold">+{{ $restock->jumlah_tambah }}</td>
                                    <td class="px-4 py-3 text-xs">{{ $restock->keterangan ?? '-' }}</td>
                                @endif
                                <td class="px-4 py-3 text-center">
                                    @if(auth()->check() && auth()->user()->role === 'admin')
                                        @if ($restock->beverage_invoice_item_id && !$invoice)
                                            <span class="text-xs text-body">Invoice tidak tersedia</span>
                                        @elseif ($isEditing)
                                            <div class="flex items-center justify-center gap-1">
                                                <button type="button" wire:click="update" class="inline-flex items-center gap-1 px-2 py-1 text-xs font-medium text-white bg-emerald-600 border border-emerald-600 rounded-md hover:bg-emerald-700">
                                                    Simpan
                                                </button>
                                                <button type="button" wire:click="cancelEdit" class="inline-flex items-center gap-1 px-2 py-1 text-xs font-medium text-gray-700 bg-gray-100 border border-gray-300 rounded-md hover:bg-gray-200">
                                                    Batal
                                                </button>
                                            </div>
                                        @elseif (!$invoice && $this->deleteId === $restock->id)
                                            <div class="flex items-center justify-center gap-1">
                                                <span class="text-xs font-medium text-red-600">Hapus?</span>
                                                <button type="button" wire:click="executeDelete" class="inline-flex items-center gap-1 px-2 py-1 text-xs font-medium text-white bg-red-600 border border-red-600 rounded-md hover:bg-red-700">
                                                    Ya
                                                </button>
                                                <button type="button" wire:click="cancelDelete" class="inline-flex items-center gap-1 px-2 py-1 text-xs font-medium text-gray-700 bg-gray-100 border border-gray-300 rounded-md hover:bg-gray-200">
                                                    Tidak
                                                </button>
                                            </div>
                                        @else
                                            <div class="flex items-center justify-center gap-1">
                                                @if ($invoice)
                                                    <a href="{{ route('admin.beverages.invoice.edit', $invoice->id) }}" wire:navigate
                                                        aria-label="Edit invoice {{ $invoice->no_faktur }}"
                                                        class="inline-flex items-center gap-1 px-2 py-1 text-xs font-medium text-blue-700 bg-blue-50 border border-blue-200 rounded-md hover:bg-blue-100">
                                                        Edit
                                                    </a>
                                                @else
                                                    <button type="button" wire:click="edit({{ $restock->id }})" class="inline-flex items-center gap-1 px-2 py-1 text-xs font-medium text-blue-700 bg-blue-50 border border-blue-200 rounded-md hover:bg-blue-100">
                                                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 3a2.85 2.83 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z"/><path d="m15 5 4 4"/></svg>
                                                        Edit
                                                    </button>
                                                @endif
                                                <button type="button" wire:click="confirmDelete({{ $restock->id }})" class="inline-flex items-center gap-1 px-2 py-1 text-xs font-medium text-red-700 bg-red-50 border border-red-200 rounded-md hover:bg-red-100 focus:ring-2 focus:ring-red-300 transition-colors">
                                                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/></svg>
                                                    Hapus
                                                </button>
                                            </div>
                                        @endif
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="px-4 py-8 text-center text-gray-500">Belum ada riwayat restock.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="mt-4 px-4">
                {{ $this->restocks->links() }}
            </div>
        </div>
    </div>

    @if ($invoiceDeletion)
        <dialog wire:key="delete-invoice-{{ $invoiceDeletion['restock'] }}" wire:ignore.self
            x-init="$el.showModal()" x-on:cancel.prevent="$wire.cancelDelete()"
            aria-labelledby="delete-restock-title"
            class="m-auto max-h-[90dvh] w-[calc(100%-2rem)] max-w-md overflow-y-auto rounded-xl bg-neutral-primary p-5 text-sm text-heading shadow-xl backdrop:bg-black/50">
            <h2 id="delete-restock-title" class="text-lg font-semibold">Hapus Restock</h2>
            <p class="mt-1 text-body">Invoice {{ $invoiceDeletion['number'] }}</p>
            <ul class="my-4 max-h-48 divide-y divide-default overflow-y-auto rounded-lg border border-default">
                @foreach ($invoiceDeletion['items'] as $item)
                    <li class="flex justify-between gap-3 px-3 py-2">
                        <span>{{ $item['nama_barang'] }}
                            @if ($item['id'] === $invoiceDeletion['item'])
                                <span class="text-xs font-medium text-blue-600">(dipilih)</span>
                            @endif
                        </span>
                        <span class="shrink-0 font-medium">{{ $item['total_pcs'] }} pcs</span>
                    </li>
                @endforeach
            </ul>
            @if ($invoiceDeletion['last'])
                <p class="font-medium text-red-600">Ini produk terakhir. Invoice {{ $invoiceDeletion['number'] }} juga akan dihapus. Lanjutkan?</p>
            @else
                <fieldset class="space-y-2">
                    <legend class="mb-2 font-medium">Pilih tindakan</legend>
                    <label class="flex cursor-pointer items-center gap-2">
                        <input type="radio" name="deleteScope" wire:model="deleteScope" value="item">
                        Hapus produk ini saja
                    </label>
                    <label class="flex items-center gap-2 text-red-600">
                        <input type="radio" name="deleteScope" wire:model="deleteScope" value="invoice" @disabled($invoiceDeletion['whole_error'])>
                        Hapus seluruh invoice beserta {{ count($invoiceDeletion['items']) }} produknya
                    </label>
                    @if ($invoiceDeletion['whole_error'])
                        <p class="text-xs text-red-600">{{ $invoiceDeletion['whole_error'] }}</p>
                    @endif
                    @error('deleteScope') <p role="alert" class="text-red-600">{{ $message }}</p> @enderror
                </fieldset>
            @endif
            <p class="mt-3 text-xs text-body">Stok akan disesuaikan otomatis. Penghapusan tidak dapat dibatalkan.</p>
            <div class="mt-5 flex justify-end gap-2">
                <button type="button" autofocus wire:click="cancelDelete" wire:loading.attr="disabled"
                    class="rounded-lg border border-default px-4 py-2 font-medium hover:bg-neutral-secondary-medium">Batal</button>
                <button type="button" wire:click="executeDelete" wire:loading.attr="disabled"
                    class="rounded-lg bg-red-600 px-4 py-2 font-medium text-white hover:bg-red-700">Konfirmasi Hapus</button>
            </div>
        </dialog>
    @endif
</div>
