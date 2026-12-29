<?php

namespace App\Actions;

use App\Models\Beverage;
use App\Models\BeverageInvoice;
use App\Models\BeverageRestock;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

final class SaveBeverageInvoice
{
    public const PHOTO_MESSAGES = [
        'image.image' => 'Pilih foto invoice berformat JPG, PNG, atau WebP.',
        'image.mimes' => 'Gunakan foto JPG, PNG, atau WebP.',
        'image.extensions' => 'Gunakan ekstensi .jpg, .jpeg, .png, atau .webp.',
        'image.max' => 'Ukuran foto invoice maksimal 10 MB.',
        'image.uploaded' => 'Foto gagal diunggah. Coba lagi dengan foto maksimal 10 MB.',
    ];

    public function __construct(private BeverageStockImpact $impact) {}

    /** @param array<string, mixed> $data */
    public function execute(array $data, ?UploadedFile $image = null, ?int $id = null, ?string $confirmation = null): BeverageInvoice
    {
        abort_unless(in_array(auth()->user()?->role, $id ? ['admin', 'kasir_gym', 'manager_offline'] : ['admin', 'kasir_gym', 'manager_offline', 'kasir_minum'], true), 403);
        Validator::make(['image' => $image], ['image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'extensions:jpg,jpeg,png,webp', 'max:10240']], self::PHOTO_MESSAGES)->validate();
        $newPath = null;
        $oldPath = null;
        try {
            if ($image) {
                $newPath = $image->store('beverage-invoices', 'local');
                if (! $newPath) {
                    throw ValidationException::withMessages(['image' => 'Foto invoice gagal disimpan.']);
                }
            }
            $invoice = DB::transaction(function () use ($data, $id, $newPath, $confirmation, &$oldPath): BeverageInvoice {
                $invoice = $id ? BeverageInvoice::query()->lockForUpdate()->findOrFail($id) : null;
                $validated = $this->validateData($data, $invoice);
                $linked = ! $invoice || $invoice->stock_posted_at !== null;
                $correction = $invoice && $linked ? $this->correction($invoice, $data) : null;
                if (($correction['fingerprint'] ?? null) !== $confirmation) {
                    throw ValidationException::withMessages(['stock' => 'Stok atau invoice berubah. Periksa kembali dan konfirmasi ulang.']);
                }
                $products = collect();
                if (! $invoice) {
                    $quantities = collect($validated['items'])->groupBy('beverage_id')->map(fn ($items) => (int) $items->sum('total_pcs'));
                    $products = $this->impact->lockProducts($quantities);
                    foreach ($quantities as $productId => $quantity) {
                        if (! $products->has($productId) || $products[$productId]->trashed()) {
                            $index = collect($validated['items'])->search(fn ($item) => (int) $item['beverage_id'] === (int) $productId);
                            throw ValidationException::withMessages(['items.'.$index.'.beverage_id' => 'Produk tidak aktif. Pilih produk lain.']);
                        }
                    }
                    $preview = $this->impact->inspect($quantities, $products, $validated['tanggal_menerima'], 1);
                    if ($preview['error_count']) {
                        throw ValidationException::withMessages(['stock' => $preview['errors']]);
                    }
                }
                $header = collect($validated)->except('items')->all();
                $oldPath = $invoice?->image_path;
                if ($newPath) {
                    $header['image_path'] = $newPath;
                }
                $creating = ! $invoice;
                if ($creating) {
                    $invoice = BeverageInvoice::create($header + ['stock_posted_at' => now()]);
                } else {
                    $invoice->update($header);
                }
                $kept = [];
                foreach ($data['items'] as $item) {
                    $attributes = [
                        'qty' => (int) $item['qty'], 'harga_perdus' => (int) $item['harga_perdus'],
                        'biaya_ppn' => (int) ($item['biaya_ppn'] ?? 0),
                        'total' => (int) $item['qty'] * (int) $item['harga_perdus'] + (int) ($item['biaya_ppn'] ?? 0),
                    ];
                    if ($creating) {
                        $attributes += ['beverage_id' => (int) $item['beverage_id'], 'total_pcs' => (int) $item['total_pcs'], 'nama_barang' => $products[(int) $item['beverage_id']]->nama_produk];
                    } elseif ($linked) {
                        $attributes['total_pcs'] = (int) $item['total_pcs'];
                    } else {
                        $attributes['nama_barang'] = $item['nama_barang'];
                        $attributes['total_pcs'] = filled($item['total_pcs'] ?? null) ? (int) $item['total_pcs'] : null;
                        $attributes['beverage_id'] = filled($item['beverage_id'] ?? null) ? (int) $item['beverage_id'] : null;
                    }
                    if (! $creating && ! empty($item['id'])) {
                        $row = $invoice->items()->findOrFail($item['id']);
                        $previousPcs = $row->total_pcs;
                        $row->update($attributes);
                        if ($linked && $row->wasChanged('total_pcs')) {
                            $updated = BeverageRestock::where('beverage_invoice_item_id', $row->id)
                                ->where('beverage_id', $row->beverage_id)
                                ->where('jumlah_tambah', $previousPcs)
                                ->update(['jumlah_tambah' => $row->total_pcs, 'keterangan' => 'Invoice '.$invoice->no_faktur]);
                            if ($updated !== 1) {
                                throw ValidationException::withMessages(['stock' => 'Riwayat restock tidak sesuai dengan invoice.']);
                            }
                        }
                    } else {
                        $row = $invoice->items()->create($attributes);
                    }
                    $kept[] = $row->id;
                    if ($creating) {
                        BeverageRestock::create([
                            'beverage_invoice_item_id' => $row->id, 'beverage_id' => $row->beverage_id,
                            'tanggal' => $invoice->tanggal_menerima, 'jumlah_tambah' => $row->total_pcs,
                            'tipe' => 'restock', 'keterangan' => 'Invoice '.$invoice->no_faktur,
                        ]);
                    }
                }
                $invoice->items()->whereNotIn('id', $kept)->delete();
                if ($creating) {
                    $this->impact->apply($quantities, $validated['tanggal_menerima'], 1, 'restock', 'invoice:'.$invoice->id);
                }

                if ($correction) {
                    $this->impact->apply(collect($correction['deltas'])->filter(), $validated['tanggal_menerima'], 1, 'restock', 'invoice:'.$invoice->id.':edit:'.Str::uuid());
                }

                return $invoice->unsetRelation('items');
            }, 3);
        } catch (Throwable $exception) {
            if ($newPath) {
                Storage::disk('local')->delete($newPath);
            }
            throw $exception;
        }
        if ($newPath && $oldPath) {
            Storage::disk('local')->delete($oldPath);
        }

        return $invoice;
    }

    public function previewCorrection(int $id, array $data): ?array
    {
        abort_unless(in_array(auth()->user()?->role, ['admin', 'kasir_gym', 'manager_offline'], true), 403);

        return DB::transaction(function () use ($id, $data): ?array {
            $invoice = BeverageInvoice::query()->lockForUpdate()->findOrFail($id);
            $this->validateData($data, $invoice);

            return $invoice->stock_posted_at ? $this->correction($invoice, $data) : null;
        });
    }

    private function correction(BeverageInvoice $invoice, array $data): ?array
    {
        $existing = $invoice->items->keyBy('id');
        $changes = [];
        $deltas = [];
        foreach ($data['items'] as $index => $item) {
            $old = $existing->get((int) $item['id']);
            $new = (int) $item['total_pcs'];
            $delta = $new - $old->total_pcs;
            if ($delta === 0) {
                continue;
            }
            $changes[] = ['id' => $old->id, 'line' => $index + 1, 'name' => $old->nama_barang, 'from' => $old->total_pcs, 'to' => $new];
            $deltas[$old->beverage_id] = ($deltas[$old->beverage_id] ?? 0) + $delta;
        }
        if (! $changes) {
            return null;
        }
        $quantities = collect($deltas);
        $preview = $this->impact->inspect($quantities, $this->impact->lockProducts($quantities), $data['tanggal_menerima'], 1);
        if ($preview['error_count']) {
            throw ValidationException::withMessages(['stock' => $preview['errors']]);
        }

        return [
            'changes' => $changes,
            'products' => $preview['products'],
            'deltas' => $deltas,
            'fingerprint' => hash('sha256', json_encode([$invoice->id, $existing, $changes, $preview['fingerprint']], JSON_THROW_ON_ERROR)),
        ];
    }

    private function validateData(array $data, ?BeverageInvoice $invoice): array
    {
        $id = $invoice?->id;
        $linked = ! $invoice || $invoice->stock_posted_at !== null;
        $rules = [
            'no_faktur' => ['required', 'string', 'max:255', Rule::unique('beverage_invoices', 'no_faktur')->ignore($id)],
            'tanggal_order' => ['required', 'date_format:Y-m-d'],
            'tanggal_menerima' => $linked ? ['required', 'date_format:Y-m-d', 'after_or_equal:tanggal_order', 'before_or_equal:'.now('Asia/Jakarta')->toDateString()] : ['nullable', 'date_format:Y-m-d'],
            'diterima_oleh' => ['nullable', 'string', 'max:255'],
            'status' => ['required', 'in:pending,lunas'],
            'metode_pembayaran' => ['required', 'in:cash,tf_bca,qris,hutang'],
            'items' => ['required', 'array', 'list', 'min:1'],
            'items.*.qty' => ['required', 'integer', 'min:1'],
            'items.*.harga_perdus' => ['required', 'integer', 'min:0'],
            'items.*.biaya_ppn' => ['nullable', 'integer', 'min:0'],
        ];
        if ($linked) {
            $rules['items.*.beverage_id'] = ['required', 'integer'];
            $rules['items.*.total_pcs'] = ['required', 'integer', 'min:1', 'max:2147483647'];
        } else {
            $rules['items.*.nama_barang'] = ['required', 'string', 'max:255'];
            $rules['items.*.total_pcs'] = ['nullable', 'integer', 'min:1'];
            $rules['items.*.beverage_id'] = ['nullable', 'integer', Rule::exists(Beverage::class, 'id')];
        }
        $validated = Validator::make($data, $rules, [
            'no_faktur.required' => 'Masukkan nomor faktur.',
            'no_faktur.unique' => 'Nomor faktur sudah digunakan. Periksa kembali nomor pada invoice.',
            'tanggal_order.required' => 'Pilih tanggal order.',
            'tanggal_menerima.required' => 'Pilih tanggal penerimaan barang.',
            'tanggal_menerima.after_or_equal' => 'Tanggal penerimaan tidak boleh lebih awal dari tanggal order.',
            'tanggal_menerima.before_or_equal' => 'Tanggal penerimaan tidak boleh melewati hari ini.',
            'date_format' => 'Pilih tanggal yang valid.',
            'status.required' => 'Pilih status pembayaran.',
            'status.in' => 'Pilih Pending atau Lunas.',
            'metode_pembayaran.required' => 'Pilih metode pembayaran.',
            'metode_pembayaran.in' => 'Pilih metode pembayaran yang tersedia.',
            'items.required' => 'Tambahkan minimal satu barang.',
            'items.min' => 'Tambahkan minimal satu barang.',
            'items.array' => 'Periksa kembali daftar barang.',
            'items.list' => 'Periksa kembali urutan barang.',
            'items.*.beverage_id.required' => 'Pilih produk.',
            'items.*.beverage_id.integer' => 'Pilih produk yang tersedia.',
            'items.*.beverage_id.exists' => 'Pilih produk yang tersedia.',
            'items.*.qty.required' => 'Isi jumlah dus.',
            'items.*.qty.min' => 'Minimal 1 dus.',
            'items.*.total_pcs.required' => 'Isi total pcs.',
            'items.*.total_pcs.min' => 'Minimal 1 pcs.',
            'items.*.total_pcs.max' => 'Maksimal 2.147.483.647 pcs.',
            'items.*.harga_perdus.required' => 'Isi harga per dus.',
            'items.*.harga_perdus.min' => 'Harga tidak boleh negatif.',
            'items.*.biaya_ppn.min' => 'PPN tidak boleh negatif.',
            'items.*.nama_barang.required' => 'Isi nama barang.',
            'integer' => ':Attribute harus berupa bilangan bulat.',
            'string' => ':Attribute harus berupa teks.',
            'max.string' => ':Attribute maksimal :max karakter.',
        ], [
            'no_faktur' => 'nomor faktur',
            'diterima_oleh' => 'nama penerima',
            'items.*.nama_barang' => 'nama barang',
            'items.*.qty' => 'jumlah dus',
            'items.*.total_pcs' => 'total pcs',
            'items.*.harga_perdus' => 'harga per dus',
            'items.*.biaya_ppn' => 'biaya PPN',
        ])->validate();
        $existing = $invoice?->items->keyBy('id');
        if ($invoice?->stock_posted_at) {
            $ids = collect($data['items'])->pluck('id')->map(fn ($value) => (int) $value)->sort()->values()->all();
            if ($ids !== $existing->keys()->sort()->values()->all() || $data['tanggal_menerima'] !== $invoice->tanggal_menerima->toDateString()) {
                throw ValidationException::withMessages(['items' => 'Produk, item, dan tanggal menerima tidak boleh diubah.']);
            }
            foreach ($data['items'] as $item) {
                $old = $existing->get((int) $item['id']);
                if ((int) $item['beverage_id'] !== $old->beverage_id || ($item['nama_barang'] ?? '') !== $old->nama_barang) {
                    throw ValidationException::withMessages(['items' => 'Produk sudah dicatat ke stok dan tidak boleh diubah.']);
                }
            }
        }

        return $validated;
    }
}
