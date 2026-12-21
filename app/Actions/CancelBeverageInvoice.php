<?php

namespace App\Actions;

use App\Models\BeverageInvoice;
use App\Models\BeverageRestock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class CancelBeverageInvoice
{
    public function __construct(private BeverageStockImpact $impact) {}

    /** @return array<string, mixed> */
    public function preview(int $id): array
    {
        abort_unless(in_array(auth()->user()?->role, ['admin', 'kasir_gym', 'manager_offline'], true), 403);

        return DB::transaction(function () use ($id): array {
            $invoice = BeverageInvoice::query()->lockForUpdate()->findOrFail($id);

            return $this->inspect($invoice, null);
        });
    }

    /** @return array<string, mixed> */
    public function previewForRestock(int $id, int $itemId): array
    {
        abort_unless(auth()->user()?->role === 'admin', 403);

        return DB::transaction(function () use ($id, $itemId): array {
            $invoice = BeverageInvoice::query()->lockForUpdate()->findOrFail($id);
            $items = $invoice->items()->orderBy('id')->get(['id', 'nama_barang', 'total_pcs']);
            $whole = $items->count() > 1 ? $this->inspect($invoice, null) : null;
            $selected = $this->inspect($invoice, $itemId);

            return $selected + [
                'items' => $items->toArray(),
                'whole_fingerprint' => $whole['fingerprint'] ?? null,
                'whole_error' => $whole['errors'][0] ?? null,
            ];
        });
    }

    /** @return array<string, mixed> */
    private function inspect(BeverageInvoice $invoice, ?int $itemId): array
    {
        $items = $invoice->items()->orderBy('id')->get();
        $selected = $itemId === null ? $items : $items->where('id', $itemId);
        if ($itemId !== null) {
            abort_unless(auth()->user()?->role === 'admin', 403);
            if (! $invoice->stock_posted_at || $selected->isEmpty()) {
                throw ValidationException::withMessages(['stock' => 'Item invoice sudah berubah. Muat ulang riwayat restock.']);
            }
        }
        if (! $invoice->stock_posted_at) {
            return ['invoice' => $invoice->no_faktur, 'legacy' => true, 'products' => [], 'errors' => [], 'error_count' => 0, 'fingerprint' => hash('sha256', $invoice->toJson().'|'.$invoice->items()->get()->toJson())];
        }
        $quantities = $selected->groupBy('beverage_id')->map(fn ($rows) => (int) $rows->sum('total_pcs'));
        $preview = $this->impact->inspect($quantities, $this->impact->lockProducts($quantities), $invoice->tanggal_menerima->toDateString(), -1);
        $preview['fingerprint'] = hash('sha256', $preview['fingerprint'].'|'.$invoice->toJson().'|'.$items->toJson().'|'.$itemId);

        return $preview + ['invoice' => $invoice->no_faktur, 'legacy' => false, 'delete_invoice' => $selected->count() === $items->count()];
    }

    /** Null means deleted or already missing; an array requires another review.
     * @return array<string, mixed>|null
     */
    public function execute(int $id, string $fingerprint, ?int $itemId = null): ?array
    {
        abort_unless(in_array(auth()->user()?->role, ['admin', 'kasir_gym', 'manager_offline'], true), 403);
        $image = null;
        $result = DB::transaction(function () use ($id, $fingerprint, $itemId, &$image): ?array {
            $invoice = BeverageInvoice::query()->lockForUpdate()->find($id);
            if (! $invoice) {
                return null;
            }
            $preview = $this->inspect($invoice, $itemId);
            if ($preview['error_count'] || ! hash_equals($preview['fingerprint'], $fingerprint)) {
                return $preview;
            }
            if ($invoice->stock_posted_at) {
                $items = $invoice->items()->when($itemId !== null, fn ($query) => $query->whereKey($itemId))->get();
                $quantities = $items->groupBy('beverage_id')->map(fn ($rows) => (int) $rows->sum('total_pcs'));
                $reference = 'invoice:'.$invoice->id.($itemId === null ? '' : ':item:'.$itemId).':cancel';
                $this->impact->apply($quantities, $invoice->tanggal_menerima->toDateString(), -1, 'restock', $reference);
                BeverageRestock::query()->whereIn('beverage_invoice_item_id', $items->modelKeys())->delete();
                if (! $preview['delete_invoice']) {
                    $items->first()->delete();

                    return null;
                }
            }
            $image = $invoice->image_path;
            $invoice->items()->delete();
            $invoice->delete();

            return null;
        }, 3);
        if ($result === null && $image) {
            Storage::disk('local')->delete($image);
        }

        return $result;
    }
}
