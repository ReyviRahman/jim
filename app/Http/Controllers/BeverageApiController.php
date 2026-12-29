<?php

namespace App\Http\Controllers;

use App\Actions\BeverageLocations;
use App\Actions\BeverageOperationalApproval;
use App\Actions\BeverageStockLedger;
use App\Models\Beverage;
use App\Models\BeverageSale;
use App\Models\DepositBeverage;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;

class BeverageApiController extends Controller
{
    public function search(Request $request)
    {
        return response()->json(Beverage::searchForPos($request->string('q')->toString()));
    }

    public function activeDeposits(Request $request)
    {
        $q = $request->get('q', '');

        $deposits = DepositBeverage::where('is_used', false)
            ->where('sisa_nominal', '>', 0)
            ->when($q, function ($query) use ($q) {
                $query->where('nama_pelanggan', 'like', '%'.$q.'%');
            })
            ->orderBy('nama_pelanggan')
            ->limit(5)
            ->get(['id', 'nama_pelanggan', 'nominal', 'sisa_nominal']);

        return response()->json($deposits);
    }

    public function processSale(Request $request)
    {
        abort_unless(in_array($request->user()->role, ['admin', 'kasir_gym', 'manager_offline', 'kasir_minum'], true), 403);
        $request->validate([
            'keterangan_bayar' => ['required', 'in:cash,tf_bca_qris,hutang,deposit,operasional'],
            'checkout_id' => ['nullable', 'uuid'],
            'secondary_payment_method' => ['nullable', 'in:cash,tf_bca_qris,hutang,operasional'],
        ]);
        if ($request->keterangan_bayar === 'operasional' || ($request->keterangan_bayar === 'deposit' && $request->secondary_payment_method === 'operasional')) {
            $input = $request->all();
            $input['selected_products'] = json_decode($request->input('selected_products', '[]'), true);
            $approval = DB::transaction(function () use ($request, $input) {
                if (! $this->claimCheckout($request)) {
                    return null;
                }

                return app(BeverageOperationalApproval::class)->submit($request->user(), $input);
            }, 3);
            if (! $approval) {
                return back()->with('success', 'Transaksi sudah diterima.');
            }

            return back()->with('success', $approval->status === 'approved'
                ? 'Transaksi Operasional disetujui dan dicatat.'
                : 'Pengajuan #'.$approval->id.' menunggu persetujuan admin. Stok dan deposit belum berubah.');
        }

        return DB::transaction(function () use ($request) {
            $selectedProducts = json_decode($request->selected_products, true);

            if (empty($selectedProducts)) {
                Session::flash('error', 'Pilih produk terlebih dahulu.');

                return redirect()->back();
            }

            if ($request->keterangan_bayar === 'hutang' && empty($request->nama_penghutang)) {
                Session::flash('error', 'Nama penghutang harus diisi untuk transaksi hutang.');

                return redirect()->back();
            }

            $keteranganBayar = $request->keterangan_bayar;
            validator(['items' => $selectedProducts], [
                'items' => 'required|array',
                'items.*.beverage_id' => 'required|integer',
                'items.*.jumlah_beli' => 'required|integer|min:1|max:2147483647',
            ])->validate();
            $total = collect($selectedProducts)->sum(fn ($item) => $item['harga_satuan'] * $item['jumlah_beli']);

            if ($keteranganBayar === 'cash') {
                $cashReceived = (int) str_replace('.', '', $request->cash_received);
                if ($cashReceived < $total) {
                    Session::flash('error', 'Nominal cash yang diterima harus lebih besar atau sama dengan total belanja.');

                    return redirect()->back();
                }

                if ($request->save_change_as_deposit && empty($request->deposit_customer_name)) {
                    Session::flash('error', 'Nama pelanggan harus diisi jika kembalian disimpan sebagai deposit.');

                    return redirect()->back();
                }
            }

            $quantities = collect($selectedProducts)->groupBy('beverage_id')->map(fn ($items): int => $items->sum('jumlah_beli'));
            $locked = Beverage::query()->whereKey($quantities->keys())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $deposit = null;
            $depositUsed = 0;
            $remainingTotal = 0;
            $paymentMethodForProducts = $keteranganBayar;
            $namaPenghutangForProducts = null;

            if ($keteranganBayar === 'deposit') {
                if ($request->filled('checkout_id') && DB::table('beverage_checkout_requests')
                    ->where('id', $request->checkout_id)->where('user_id', $request->user()->id)->exists()) {
                    return back()->with('success', 'Transaksi sudah diterima.');
                }

                if (empty($request->selected_deposit_id)) {
                    Session::flash('error', 'Pilih deposit yang akan digunakan.');

                    return redirect()->back();
                }

                $deposit = DepositBeverage::query()->lockForUpdate()->where('id', $request->selected_deposit_id)
                    ->where('is_used', false)
                    ->where('sisa_nominal', '>', 0)
                    ->first();

                if (! $deposit) {
                    Session::flash('error', 'Deposit tidak ditemukan atau sudah digunakan.');

                    return redirect()->back();
                }

                $depositUsed = min($deposit->sisa_nominal, $total);
                $remainingTotal = $total - $depositUsed;

                if ($remainingTotal > 0) {
                    if (empty($request->secondary_payment_method)) {
                        Session::flash('error', 'Pilih metode pembayaran untuk sisa total bayar.');

                        return redirect()->back();
                    }

                    $paymentMethodForProducts = $request->secondary_payment_method;

                    if ($paymentMethodForProducts === 'cash') {
                        $secondaryCashReceived = (int) str_replace('.', '', $request->secondary_cash_received);
                        if ($secondaryCashReceived < $remainingTotal) {
                            Session::flash('error', 'Nominal cash untuk sisa pembayaran harus lebih besar atau sama dengan Rp '.number_format($remainingTotal, 0, ',', '.').'.');

                            return redirect()->back();
                        }
                    }

                    if ($paymentMethodForProducts === 'hutang') {
                        if (empty($request->secondary_nama_penghutang)) {
                            Session::flash('error', 'Nama penghutang harus diisi untuk sisa pembayaran hutang.');

                            return redirect()->back();
                        }
                        $namaPenghutangForProducts = $request->secondary_nama_penghutang;
                    }
                }
            }

            $namaStaff = $request->nama_staff;
            $shift = $request->user()->beverageShiftSnapshot();
            $now = now('Asia/Jakarta');
            $tanggal = $request->tanggal ? Carbon::parse($request->tanggal, 'Asia/Jakarta')->setTimezone('Asia/Jakarta') : $now;
            if ($request->tanggal === $tanggal->toDateString()) {
                $tanggal->setTimeFrom($now);
            }
            $isHutang = $keteranganBayar === 'hutang';
            $isSplitHutang = $keteranganBayar === 'deposit' && $paymentMethodForProducts === 'hutang';
            $isLunas = ! $isHutang && ! $isSplitHutang;

            if ($isHutang) {
                $namaPenghutangForProducts = $request->nama_penghutang;
            } elseif ($keteranganBayar === 'deposit' && ! $isSplitHutang && $deposit) {
                $namaPenghutangForProducts = $deposit->nama_pelanggan;
            }

            if (! $this->claimCheckout($request)) {
                return back()->with('success', 'Transaksi sudah diterima.');
            }
            foreach ($quantities as $id => $quantity) {
                if (! $locked->has($id) || $locked[$id]->stok_kulkas < $quantity) {
                    throw ValidationException::withMessages(['stock' => 'Stok kulkas tidak mencukupi. Ambil stok terlebih dahulu.']);
                }
            }

            $firstSale = null;
            $isSplitDeposit = $keteranganBayar === 'deposit' && $depositUsed > 0 && $remainingTotal > 0;
            $allocatedDeposit = 0;

            foreach ($selectedProducts as $index => $item) {
                $itemSubtotal = $item['harga_satuan'] * $item['jumlah_beli'];
                $itemTotal = $itemSubtotal;
                $itemProductName = $item['nama_produk'];
                $itemDepositAmount = null;

                if ($isSplitDeposit) {
                    $isLastItem = $index === count($selectedProducts) - 1;
                    $itemDepositShare = $isLastItem
                        ? $depositUsed - $allocatedDeposit
                        : (int) round($depositUsed * ($itemSubtotal / $total));
                    $allocatedDeposit += $itemDepositShare;
                    $itemTotal = $itemSubtotal - $itemDepositShare;
                    $itemProductName = $item['nama_produk'].' (dipotong deposit Rp '.number_format($itemDepositShare, 0, ',', '.').')';
                    $itemDepositAmount = $itemDepositShare;
                } elseif ($keteranganBayar === 'deposit' && $deposit) {
                    $itemDepositAmount = $itemSubtotal;
                }

                $sale = BeverageSale::create([
                    'beverage_id' => $item['beverage_id'],
                    'deposit_beverage_id' => $deposit?->id,
                    'deposit_amount' => $itemDepositAmount,
                    'nama_produk' => $itemProductName,
                    'nama_staff' => $namaStaff,
                    'waktu_transaksi' => $tanggal,
                    'shift' => $shift,
                    'jumlah_beli' => $item['jumlah_beli'],
                    'harga_satuan' => $item['harga_satuan'],
                    'total_harga' => $itemTotal,
                    'keterangan_bayar' => $paymentMethodForProducts,
                    'nama_penghutang' => $namaPenghutangForProducts,
                    'is_lunas' => $isLunas,
                ]);

                if ($firstSale === null) {
                    $firstSale = $sale;
                }

                $beverage = $locked->get($item['beverage_id']);
                if (! $beverage || (int) $item['jumlah_beli'] < 1 || $beverage->stok_kulkas < $item['jumlah_beli']) {
                    throw ValidationException::withMessages(['stock' => 'Jumlah atau stok produk tidak mencukupi.']);
                }
                if ($beverage->usesStockLedger()) {
                    $ledger = new BeverageStockLedger;
                    $ledger->post($beverage, $tanggal->toDateString(), -(int) $item['jumlah_beli'], 'sale', 'sale:'.$sale->id);
                    if ($tanggal->toDateString() < now('Asia/Jakarta')->toDateString()) {
                        $ledger->verify($beverage, $tanggal->toDateString());
                    }
                } else {
                    (new BeverageLocations)->record($beverage, $tanggal->toDateString(), -(int) $item['jumlah_beli'], 'sale', 'sale:'.$sale->id);
                }
            }

            if ($keteranganBayar === 'cash' && $request->save_change_as_deposit) {
                $cashReceived = (int) str_replace('.', '', $request->cash_received);
                $changeAmount = $cashReceived - $total;

                if ($changeAmount > 0 && $firstSale) {
                    DepositBeverage::create([
                        'beverage_sale_id' => $firstSale->id,
                        'nama_pelanggan' => $request->deposit_customer_name,
                        'nominal' => $changeAmount,
                        'sisa_nominal' => $changeAmount,
                        'is_used' => false,
                    ]);

                    $firstSale->update([
                        'nama_penghutang' => $request->deposit_customer_name,
                        'save_deposit' => $changeAmount,
                    ]);
                }
            }

            if ($keteranganBayar === 'deposit' && $paymentMethodForProducts === 'cash' && $remainingTotal > 0 && $request->save_secondary_change_as_deposit) {
                $secondaryCashReceived = (int) str_replace('.', '', $request->secondary_cash_received);
                $changeAmount = $secondaryCashReceived - $remainingTotal;

                if ($changeAmount > 0 && $firstSale) {
                    DepositBeverage::create([
                        'beverage_sale_id' => $firstSale->id,
                        'nama_pelanggan' => $request->secondary_deposit_customer_name,
                        'nominal' => $changeAmount,
                        'sisa_nominal' => $changeAmount,
                        'is_used' => false,
                    ]);

                    $firstSale->update([
                        'nama_penghutang' => $request->secondary_deposit_customer_name,
                        'save_deposit' => $changeAmount,
                    ]);
                }
            }

            if ($keteranganBayar === 'deposit' && $deposit) {
                $remaining = $deposit->sisa_nominal - $depositUsed;
                $deposit->update([
                    'sisa_nominal' => $remaining,
                    'is_used' => $remaining <= 0,
                ]);
            }
            Session::flash('success', 'Transaksi berhasil disimpan! Total: Rp '.number_format($total, 0, ',', '.'));

            return redirect()->back();
        }, 3);
    }

    private function claimCheckout(Request $request): bool
    {
        return ! $request->filled('checkout_id') || DB::table('beverage_checkout_requests')->insertOrIgnore([
            'id' => $request->checkout_id, 'user_id' => $request->user()->id,
        ]) === 1;
    }
}
