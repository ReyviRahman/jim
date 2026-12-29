<?php

namespace App\Livewire\Pages\Dashboard\Admin\Beverages;

use App\Exports\BeverageStockExport;
use App\Models\Beverage;
use App\Actions\BeverageStockLedger;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Livewire\Attributes\Layout;
use Livewire\WithPagination;
use Maatwebsite\Excel\Facades\Excel;

new #[Layout('layouts::admin')] class extends Component
{
    use \App\Livewire\Concerns\ManagesBeverageLocations;
    use WithPagination;

    public bool $showHistory=false;
    public string $historyProduct='';
    public string $historyKind='';
    public string $historyLocation='';
    public string $historyDate='';

    public function updated(string $name): void
    {
        if (str_starts_with($name,'history')) {
            $this->resetPage('movements');
        }
    }

    public function getLocationHistoryProperty(): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        return \Illuminate\Support\Facades\DB::table('beverage_location_movements as m')
            ->join('beverages as b','b.id','=','m.beverage_id')
            ->leftJoin('users as u','u.id','=','m.user_id')
            ->when($this->historyProduct!=='',fn($q)=>$q->where('b.nama_produk','like','%'.$this->historyProduct.'%'))
            ->when($this->historyDate,fn($q)=>$q->whereDate('m.recorded_at',$this->historyDate))
            ->when($this->historyKind,fn($q)=>$q->where('m.kind',$this->historyKind))
            ->when($this->historyLocation==='gudang',fn($q)=>$q->whereColumn('warehouse_before','<>','warehouse_after'))
            ->when($this->historyLocation==='kulkas',fn($q)=>$q->whereColumn('fridge_before','<>','fridge_after'))
            ->orderByDesc('m.id')->paginate(10,['m.*','b.nama_produk','u.name'],'movements');
    }

    public $search = '';
    public $start_date = '';
    public $statusFilter = 'active';
    public $isAdmin = false;
    public $showExportModal = false;
    public $exportStartDate = '';
    public $exportEndDate = '';

    public function mount()
    {
        $this->start_date = date('Y-m-d');
        $this->isAdmin = auth()->check() && auth()->user()->role === 'admin';
    }

    public function updatingStatusFilter()
    {
        $this->resetPage();
    }

    public function openExportModal()
    {
        $this->exportStartDate = $this->start_date;
        $this->exportEndDate = date('Y-m-d');
        $this->showExportModal = true;
    }

    public function closeExportModal()
    {
        $this->showExportModal = false;
    }

    public function updatingSearch()
    {
        $this->resetPage();
    }

    public function getIsTodayProperty(): bool
    {
        return empty($this->start_date) || $this->start_date === now('Asia/Jakarta')->toDateString();
    }

    public function getBeveragesWithStockProperty()
    {
        $beverages = Beverage::withTrashed()
            ->when($this->statusFilter === 'active', fn($q) => $q->whereNull('deleted_at'))
            ->when($this->statusFilter === 'inactive', fn($q) => $q->whereNotNull('deleted_at'))
            ->when($this->search, fn($q) => $q->where('nama_produk', 'like', '%' . $this->search . '%'))
            ->orderBy('nama_produk')
            ->paginate(10);

        $date = $this->start_date ?: now('Asia/Jakarta')->toDateString();
        $rows = (new BeverageStockLedger)->report($beverages->getCollection(), $date, $date)->current();
        foreach ($beverages as $beverage) {
            $row = $rows[$beverage->id];
            $beverage->warehouse=$row['warehouse'];
            $beverage->fridge=$row['fridge'];
            $beverage->adjustment=$row['adjustment'];
            $beverage->stok_awal = $row['open'];
            $beverage->stok_akhir = $row['close'];
            $beverage->ditambahkan = $row['added'];
            $beverage->terjual = $row['sold'];
            $beverage->jumlah_stok = $row['open'] === null ? null : $row['open'] + $row['added'] + $row['adjustment'];
            $beverage->total_penjualan = $row['revenue'];
            $beverage->operasional = $row['operational'];
        }

        return $beverages;
    }

    public function restore($id)
    {
        Beverage::withTrashed()->find($id)->restore();
        session()->flash('success', 'Produk berhasil diaktifkan.');
    }

    public function delete($id)
    {
        Beverage::withTrashed()->find($id)->delete();
        session()->flash('success', 'Produk berhasil dinonaktifkan.');
    }

    public function forceDelete(int $id): void
    {
        abort_unless(auth()->user()->role === 'admin', 403);
        try {
            DB::transaction(function () use ($id): void {
                $product = Beverage::onlyTrashed()->lockForUpdate()->findOrFail($id);
                if ($product->stok_sekarang !== 0 || $product->opening_balance > 0) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['product' => 'Produk masih memiliki saldo atau stok awal.']);
                }
                DB::table('beverage_location_movements')->where('beverage_id', $id)
                    ->where('kind', 'opening')->where('warehouse_after', 0)->where('fridge_after', 0)->delete();
                $product->forceDelete();
            });
            session()->flash('success', 'Produk berhasil dihapus permanen.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            session()->flash('error', $e->getMessage());
        } catch (\Illuminate\Database\QueryException $e) {
            if (($e->errorInfo[1] ?? null) !== 1451) {
                throw $e;
            }
            session()->flash('error', 'Gagal menghapus permanen. Produk masih memiliki data transaksi terkait.');
        }
    }

    public function exportExcel()
    {
        $this->validate([
            'exportStartDate' => 'required|date',
            'exportEndDate' => 'required|date|after_or_equal:exportStartDate',
        ]);

        $fileName = 'stok-minuman-' . $this->exportStartDate . '-sampai-' . $this->exportEndDate . '.xlsx';

        return Excel::download(
            new BeverageStockExport($this->search, $this->exportStartDate, $this->exportEndDate, $this->isAdmin),
            $fileName
        );
    }

};
?>

<div>
    <div class="flex sm:flex-row flex-col justify-between items-center mb-6">
        <h5 class="text-xl font-semibold text-heading">Stok Minuman</h5>
        <div class="flex gap-2">
            <a href="{{ route('admin.beverages.create') }}" wire:navigate class="text-white bg-brand box-border border border-transparent hover:bg-brand-strong focus:ring-4 focus:ring-brand-medium shadow-xs font-medium leading-5 rounded-md text-sm px-4 py-2.5 focus:outline-none">+ Tambah Produk</a>
            <a href="{{ route('admin.beverages.restock') }}" wire:navigate class="text-heading bg-neutral-secondary-medium border border-default-medium hover:bg-neutral-secondary-strong focus:ring-4 focus:ring-brand-medium shadow-xs font-medium leading-5 rounded-md text-sm px-4 py-2.5 focus:outline-none">Tambah Stock</a>
        </div>
    </div>

    @if (session()->has('success'))
        <div class="p-4 mb-4 text-sm text-green-800 rounded-lg bg-green-50" role="alert">
            <span class="font-medium">Sukses!</span> {{ session('success') }}
        </div>
    @endif

    @if (session()->has('error'))
        <div class="p-4 mb-4 text-sm text-red-800 rounded-lg bg-red-50" role="alert">
            <span class="font-medium">Error!</span> {{ session('error') }}
        </div>
    @endif

    <nav aria-label="Laporan stok" class="mb-4 flex gap-5 border-b border-default text-sm font-semibold">
        <span aria-current="page" class="border-b-2 border-brand pb-3 text-heading">Daftar Stok</span>
        <a wire:navigate href="{{ route('admin.beverages.daily-card') }}" class="pb-3 text-body hover:text-heading">Kartu Stok Harian</a>
    </nav>
    @include('pages.dashboard.admin.beverages.location-history')
    <div class="bg-neutral-primary-soft shadow-xs rounded-md border border-default">
        <div class="p-4 flex flex-col md:flex-row items-center justify-between gap-4">
            <div class="flex flex-col sm:flex-row gap-2 w-full">
                <div class="flex-1">
                    <input type="text" wire:model.live.debounce.300ms="search" class="block w-full ps-9 pe-3 py-2.5 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs placeholder:text-body" placeholder="Cari nama produk...">
                </div>
                <div>
                    <label class="block mb-1 text-xs font-medium text-heading">Status</label>
                    <select wire:model.live="statusFilter"
                        class="block px-3 py-2 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs">
                        <option value="active">Aktif</option>
                        <option value="inactive">Tidak Aktif</option>
                        <option value="all">Semua</option>
                    </select>
                </div>
                <div class="flex gap-2 items-end">
                    <div>
                        <label class="block mb-1 text-xs font-medium text-heading">Tanggal</label>
                        <input type="date" wire:model.live="start_date"
                            class="block px-2 py-1.5 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs">
                    </div>
                    <button type="button" wire:click="openExportModal" class="inline-flex items-center justify-center text-white bg-emerald-600 border border-transparent hover:bg-emerald-700 focus:ring-4 focus:ring-emerald-300 shadow-xs font-medium rounded-md text-sm px-4 py-2.5 focus:outline-none h-[34px]">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="mr-1.5"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/></svg>
                        <span>Export Excel</span>
                    </button>
                </div>
            </div>
        </div>

        <div class="overflow-hidden">
            <table data-responsive-table data-responsive-breakpoint="xl" class="table-fixed w-full text-sm text-left rtl:text-right text-body">
                <thead class="text-xs text-body bg-neutral-secondary-medium border-b border-default-medium">
                    <tr>
                        <th scope="col" class="px-4 py-3 font-medium">No</th>
                        <th scope="col" class="w-[12%] px-4 py-3 font-medium">Produk</th>
                        @if($this->isAdmin)
                            <th scope="col" class="px-4 py-3 font-medium text-right">Harga Modal</th>
                        @endif
                        <th scope="col" class="px-4 py-3 font-medium text-right">Harga Jual</th>
                        <th scope="col" class="px-4 py-3 font-medium text-center">Stok Awal</th>
                        <th scope="col" class="px-4 py-3 font-medium text-center">Masuk</th>
                        <th scope="col" class="px-4 py-3 font-medium text-center">Jumlah Stok</th>
                        <th scope="col" class="px-4 py-3 font-medium text-center">Terjual</th>
                        <th scope="col" class="px-4 py-3 font-medium text-center">Operasional</th>
                        <th scope="col" class="px-4 py-3 font-medium text-right">Total Penjualan</th>
                        <th scope="col" class="px-4 py-3 font-medium text-center">Total akhir</th>
                        <th class="px-2 py-3 text-center">Gudang</th>
                        <th class="px-2 py-3 text-center">Kulkas</th>
                        <th class="px-2 py-3 text-center">Koreksi</th>
                        <th scope="col" class="w-32 px-4 py-3 font-medium text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @php($date = \Carbon\CarbonImmutable::parse($this->start_date ?: 'today', 'Asia/Jakarta'))
                    @forelse ($this->beveragesWithStock as $beverage)
                        <tr wire:key="{{ $beverage->id }}" class="border-b border-default hover:bg-neutral-secondary-medium {{ $beverage->stok_akhir == 0 ? 'bg-red-100' : 'bg-neutral-primary-soft' }}">
                            <td class="px-4 py-3 font-medium text-heading">
                                {{ $loop->iteration + ($this->beveragesWithStock->currentPage() - 1) * $this->beveragesWithStock->perPage() }}
                            </td>
                            <td class="px-4 py-3 font-medium text-heading">
                                <a wire:navigate href="{{ route('admin.beverages.daily-card', ['produk' => $beverage->id, 'mulai' => $date->startOfMonth()->toDateString(), 'sampai' => $date->endOfMonth()->min(now('Asia/Jakarta'))->toDateString()]) }}" class="hover:underline" title="Buka kartu stok harian">{{ $beverage->nama_produk }}</a>
                                @if($beverage->isi_per_dus)
                                    <span class="block text-xs font-normal text-body">{{ $beverage->isi_per_dus }} pcs/dus</span>
                                @endif
                                @if ($beverage->trashed())
                                    <span class="ml-2 text-xs text-gray-600 bg-gray-100 px-2 py-0.5 rounded-full">Nonaktif</span>
                                @endif
                            </td>
                            @if($this->isAdmin)
                            <td class="px-4 py-3 text-right">
                                Rp {{ number_format($beverage->harga_modal, 0, ',', '.') }}
                            </td>
                            @endif
                            <td class="px-4 py-3 text-right">
                                Rp {{ number_format($beverage->harga_jual, 0, ',', '.') }}
                            </td>
                            <td class="px-4 py-3 text-center">
                                <span>{{ $beverage->stok_awal ?? '—' }}</span>

                            </td>
                            <td class="px-4 py-3 text-center text-emerald-600 font-semibold">
                                +{{ $beverage->ditambahkan }}
                            </td>
                            <td class="px-4 py-3 text-center font-semibold text-heading">
                                {{ $beverage->jumlah_stok ?? '—' }}
                            </td>
                            <td class="px-4 py-3 text-center text-red-600 font-semibold">
                                {{ $beverage->terjual }}
                            </td>
                            <td class="px-4 py-3 text-center">
                                {{ $beverage->operasional }}
                            </td>
                            <td class="px-4 py-3 text-right text-emerald-600 font-semibold">
                                Rp {{ number_format($beverage->total_penjualan, 0, ',', '.') }}
                            </td>
                            <td class="px-4 py-3 text-center">
                                <span class="{{ $beverage->stok_akhir <= 5 ? 'text-red-600 font-bold' : 'text-emerald-600 font-semibold' }}">
                                    {{ $beverage->stok_akhir ?? '—' }}
                                </span>

                            </td>
                            <td class="px-2 py-3 text-center tabular-nums">{{ $beverage->warehouse ?? '—' }}</td>
                            <td class="px-2 py-3 text-center font-semibold text-emerald-700">{{ $beverage->fridge ?? '—' }}</td>
                            <td class="px-2 py-3 text-center">{{ sprintf('%+d', $beverage->adjustment) }}</td>
                            <td class="px-4 py-3 text-center">
                                @if ($this->isToday && !$beverage->trashed())
                                    <div class="mx-auto mb-2 grid w-28 gap-1.5 text-xs font-bold">
                                        <button type="button" class="min-h-8 rounded-md bg-emerald-300 px-1 py-2 text-slate-950 transition-colors hover:bg-emerald-200 active:bg-emerald-400" wire:click="openLocation({{ $beverage->id }})">Ambil Stok</button>
                                        @if(in_array(auth()->user()->role, \App\Actions\BeverageLocations::ADJUSTERS, true))
                                            <button type="button" class="min-h-8 rounded-md bg-amber-300 px-1 py-2 text-slate-950 transition-colors hover:bg-amber-200 active:bg-amber-400" wire:click="openLocation({{ $beverage->id }}, 'adjustment')">Adjustment</button>
                                        @endif
                                    </div>
                                @endif
                                <div class="flex items-center justify-center gap-2">
                                    @if(auth()->check() && auth()->user()->role === 'admin')
                                        {{-- Toggle Switch On/Off --}}
                                        <button 
                                            type="button" 
                                            wire:click="{{ $beverage->trashed() ? 'restore('.$beverage->id.')' : 'delete('.$beverage->id.')' }}"
                                            class="relative inline-flex h-6 w-11 items-center rounded-full transition-colors focus:outline-none focus:ring-2 focus:ring-brand focus:ring-offset-2 {{ $beverage->trashed() ? 'bg-gray-300' : 'bg-emerald-500' }}"
                                            title="{{ $beverage->trashed() ? 'Produk tidak aktif - Klik untuk mengaktifkan' : 'Produk aktif - Klik untuk menonaktifkan' }}"
                                        >
                                            <span class="sr-only">Toggle status</span>
                                            <span 
                                                class="inline-block h-4 w-4 transform rounded-full bg-white shadow transition-transform {{ $beverage->trashed() ? 'translate-x-1' : 'translate-x-6' }}"
                                            ></span>
                                        </button>
                                        
                                        <a href="{{ route('admin.beverages.edit', ['beverage' => $beverage->id]) }}" wire:navigate class="inline-flex items-center gap-1 px-3 py-2 text-sm font-medium text-yellow-700 bg-yellow-50 border border-yellow-200 rounded-md hover:bg-yellow-100 focus:ring-2 focus:ring-yellow-300 transition-colors">
                                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 3a2.85 2.83 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z"></path></svg>
                                        </a>
                                        
                                        @if ($beverage->trashed())
                                            <button type="button" wire:click="forceDelete({{ $beverage->id }})" wire:confirm="Apakah Anda yakin ingin menghapus permanen produk ini?" class="inline-flex items-center gap-1 px-3 py-2 text-sm font-medium text-red-700 bg-red-50 border border-red-200 rounded-md hover:bg-red-100 focus:ring-2 focus:ring-red-300 transition-colors">
                                                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18"></path><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"></path><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"></path></svg>
                                            </button>
                                        @endif
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $this->isAdmin ? 15 : 14 }}" class="px-4 py-8 text-center text-gray-500">
                                Belum ada data minuman.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4 px-4">
            {{ $this->beveragesWithStock->links() }}
        </div>
    </div>

    {{-- Export Modal --}}
    @if($showExportModal)
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 backdrop-blur-sm" wire:click.self="closeExportModal">
        <div class="bg-white rounded-lg shadow-xl w-full max-w-md mx-4 p-6" @click.stop>
            <div class="flex justify-between items-center mb-4">
                <h3 class="text-lg font-semibold text-gray-900">Export Excel</h3>
                <button type="button" wire:click="closeExportModal" class="text-gray-400 hover:text-gray-600">
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                </button>
            </div>

            <div class="space-y-4">
                <div>
                    <label class="block mb-1 text-sm font-medium text-gray-700">Dari Tanggal</label>
                    <input type="date" wire:model="exportStartDate" class="block w-full px-3 py-2 bg-white border border-gray-300 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500">
                    @error('exportStartDate') <span class="text-sm text-red-600">{{ $message }}</span> @enderror
                </div>

                <div>
                    <label class="block mb-1 text-sm font-medium text-gray-700">Sampai Tanggal</label>
                    <input type="date" wire:model="exportEndDate" class="block w-full px-3 py-2 bg-white border border-gray-300 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500">
                    @error('exportEndDate') <span class="text-sm text-red-600">{{ $message }}</span> @enderror
                </div>
            </div>

            <div class="flex gap-3 mt-6">
                <button type="button" wire:click="closeExportModal" class="flex-1 px-4 py-2 text-sm font-medium text-gray-700 bg-gray-100 rounded-md hover:bg-gray-200 focus:outline-none focus:ring-2 focus:ring-gray-400">
                    Batal
                </button>
                <button type="button" wire:click="exportExcel" wire:loading.attr="disabled" class="flex-1 px-4 py-2 text-sm font-medium text-white bg-emerald-600 rounded-md hover:bg-emerald-700 focus:outline-none focus:ring-2 focus:ring-emerald-500 disabled:opacity-50">
                    <span wire:loading.remove wire:target="exportExcel">Export Excel</span>
                    <span wire:loading wire:target="exportExcel">Memproses...</span>
                </button>
            </div>
        </div>
    </div>
    @endif
    @include('pages.dashboard.admin.beverages.location-dialog')
</div>