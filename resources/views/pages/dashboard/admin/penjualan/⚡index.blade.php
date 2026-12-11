<?php

namespace App\Livewire\Admin;

use App\Actions\StoreCompressedPaymentProof;
use App\Models\Shift;
use Livewire\Component;
use Livewire\WithPagination;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use App\Models\MembershipTransaction;
use App\Models\Expense;
use Carbon\Carbon;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\PenjualanExport;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Illuminate\Support\Uri;
use App\Models\User;
use Livewire\WithFileUploads;

new #[Layout('layouts::admin')] class extends Component
{
    use WithFileUploads;
    use WithPagination;

    public $search = '';
    public $filterTime = 'today';
    public $dateStart;
    public $dateEnd;
    
    // Filter Baru
    public $perPage = '50';
    public $shift;
    
    public $showIncomeModal = false;
    public $incomeCategory = '';
    public $incomeAmount = '';
    public $incomePaymentMethod = 'qris';
    public $incomePaymentProof;

    public $searchUser = '';
    public $selectedUserId = null;
    public $selectedUserName = '';
    public $adminId;

    public function updatedIncomePaymentMethod(): void
    {
        $this->reset('incomePaymentProof');
        $this->resetValidation('incomePaymentProof');
    }

    private function paymentProofRules(): array
    {
        return [
            'required',
            'image',
            'mimes:jpg,jpeg,png,webp',
            'extensions:jpg,jpeg,png,webp',
            'max:10240',
        ];
    }

    /** @return Collection<string, string> */
    #[Computed]
    public function shiftOptions(): Collection
    {
        return Shift::filterOptions([MembershipTransaction::class, Expense::class]);
    }

    public function mount()
    {
        $user = Auth::user();
        // Cek apakah user sudah login untuk menghindari error
        if ($user) {
            if ($user->role === 'admin') {
                $this->shift = '';
            } else {
                $this->shift = mb_strtolower($user->assignedShift?->name ?? '');
            }
        } else {
            // Fallback default jika user belum login (opsional, sesuaikan kebutuhan)
            $this->shift = 'pagi';
        }
    }

    public function openIncomeModal()
    {
        $this->reset([
            'incomeCategory', 'incomeAmount', 'searchUser', 
            'selectedUserId', 'selectedUserName', 'incomePaymentProof'
        ]);
        $this->incomePaymentMethod = 'qris';
        
        // --- LOGIKA DEFAULT DROPDOWN ---
        $user = Auth::user();
        if (in_array($user->role, ['kasir_gym', 'manager_offline'], true)) {
            // Jika yang login kasir, otomatis pilih dirinya sendiri
            $this->adminId = $user->id; 
        } else {
            // Jika yang login admin/selain kasir, kosongkan agar wajib memilih manual
            $this->adminId = ''; 
        }
        
        $this->showIncomeModal = true;
    }

    public function closeIncomeModal()
    {
        $this->showIncomeModal = false;
        $this->reset('incomePaymentProof');
        $this->resetValidation();
    }

    public function selectUser($id, $name)
    {
        $this->selectedUserId = $id;
        $this->selectedUserName = $name;
        $this->searchUser = ''; // Kosongkan input pencarian
    }

    public function resetUserSelection()
    {
        $this->selectedUserId = null;
        $this->selectedUserName = '';
        $this->searchUser = '';
    }

    #[Computed]
    public function searchedUsers()
    {
        if (strlen($this->searchUser) >= 2) {
            return User::where('name', 'like', '%' . $this->searchUser . '%')
                        ->limit(5)
                        ->get();
        }
        return collect(); // Kembalikan collection kosong jika ketikan kurang dari 2 huruf
    }

    #[Computed]
    public function adminList()
    {
        // Asumsi admin dibedakan berdasarkan kolom 'role'. 
        // Jika beda, silakan sesuaikan query-nya (misal User::all() jika semua user muncul)
        return User::where('role', 'kasir_gym')->get(); 
    }

    public function saveIncome(StoreCompressedPaymentProof $storeCompressedPaymentProof)
    {
        $rules = [
            'selectedUserId' => 'required',
            'adminId' => 'required', // Tambahkan validasi admin_id
            'incomeCategory' => 'required|string|max:255',
            'incomeAmount' => 'required|numeric|min:0',
            'incomePaymentMethod' => 'required|in:transfer,debit,qris,cash',
        ];

        if ($this->incomePaymentMethod !== 'cash') {
            $rules['incomePaymentProof'] = $this->paymentProofRules();
        }

        $this->validate($rules, [
            'selectedUserId.required' => 'Silakan cari dan pilih User terlebih dahulu.',
            'adminId.required' => 'Silakan pilih Admin pencatat.',
            'incomePaymentProof.required' => 'Bukti pembayaran wajib diunggah untuk metode non-Cash.',
        ]);

        $invoiceNumber = 'INV-INC-' . time() . '-' . strtoupper(\Illuminate\Support\Str::random(3));

        $shiftSnapshot = User::find($this->adminId)?->shiftSnapshot();
        $storedProofPath = null;

        try {
            DB::beginTransaction();

            if ($this->incomePaymentMethod !== 'cash') {
                $storedProofPath = $storeCompressedPaymentProof->execute($this->incomePaymentProof);
            }

            MembershipTransaction::create([
                'invoice_number' => $invoiceNumber,
                'user_id' => $this->selectedUserId,
                'membership_id' => null,
                'admin_id' => $this->adminId,
                'shift' => $shiftSnapshot,
                'transaction_type' => 'Pemasukan Lain',
                'package_name' => $this->incomeCategory,
                'amount' => $this->incomeAmount,
                'payment_method' => $this->incomePaymentMethod,
                'payment_proof_path' => $storedProofPath,
                'payment_date' => now(),
                'notes' => 'Data Pemasukan Tambahan',
            ]);

            DB::commit();
        } catch (\Throwable $exception) {
            DB::rollBack();

            if ($storedProofPath) {
                Storage::disk('public')->delete($storedProofPath);
            }

            session()->flash('error', 'Terjadi kesalahan sistem: '.$exception->getMessage());

            return;
        }

        $this->closeIncomeModal();
        session()->flash('success', 'Data pemasukan lain berhasil dicatat!');
    }

    public function setFilterTime($val)
    {
        $this->filterTime = $val;
        $this->resetPage();
    }

    public function setDateRange($dateStr)
    {
        // Hindari memproses string kosong jika user menekan clear
        if (empty($dateStr)) {
            return; 
        }

        $dates = explode(' to ', $dateStr);

        if (count($dates) === 2) {
            // Jika user memilih rentang 2 tanggal (contoh: 2023-10-01 to 2023-10-05)
            $this->dateStart = $dates[0];
            $this->dateEnd = $dates[1];
        } elseif (count($dates) === 1) {
            // Jika user hanya memilih 1 tanggal (contoh: 2023-10-01)
            $this->dateStart = $dates[0];
            $this->dateEnd = $dates[0]; // Jadikan start dan end sama
        }

        // Terapkan filter dan reset halaman
        $this->filterTime = 'custom';
        $this->resetPage();
    }

    public function updatedPerPage() { $this->resetPage(); }
    public function updatedShift() { $this->resetPage(); }

    /**
     * Membuat Query dasar untuk dipakai tabel dan Grand Total
     */
    private function getBaseQuery()
    {
        $query = MembershipTransaction::with([
            'user',
            'admin',
            'membership.members',
            'membership.gymPackage',
            'membership.ptPackage',
            'hold',
        ]);

        // 1. Logika Pencarian
        if (!empty($this->search)) {
            $query->where(function ($q) {
                $q->whereHas('user', function ($subQ) {
                    $subQ->where('name', 'like', '%' . $this->search . '%');
                })
                ->orWhere('invoice_number', 'like', '%' . $this->search . '%')
                ->orWhere('package_name', 'like', '%' . $this->search . '%');
            });
        }

        // 2. Logika Filter Waktu
        if ($this->filterTime === 'today') {
            $this->dateStart = now()->format('Y-m-d');
            $this->dateEnd = now()->format('Y-m-d');
            $query->whereDate('payment_date', today());
        } elseif ($this->filterTime === 'week') {
            $this->dateStart = now()->startOfWeek()->format('Y-m-d');
            $this->dateEnd = now()->endOfWeek()->format('Y-m-d');
            $query->whereBetween('payment_date', [now()->startOfWeek(), now()->endOfWeek()]);
        } elseif ($this->filterTime === 'month') {
            $this->dateStart = now()->startOfMonth()->format('Y-m-d');
            $this->dateEnd = now()->endOfMonth()->format('Y-m-d');
            $query->whereMonth('payment_date', now()->month)
                  ->whereYear('payment_date', now()->year);
        } elseif ($this->filterTime === 'custom' && $this->dateStart && $this->dateEnd) {
            $query->whereDate('payment_date', '>=', $this->dateStart)
                  ->whereDate('payment_date', '<=', $this->dateEnd);
        }

        // 3. Logika Filter Shift
        if (filled($this->shift)) {
            $query->where('shift', $this->shift);
        }

        return $query;
    }

    #[Computed]
    public function transactions()
    {
        $query = $this->getBaseQuery()->with(['admin', 'followUp', 'followUpTwo']);
        $limit = $this->perPage === 'all' ? 10000 : $this->perPage;
        return $query->latest('payment_date')->paginate($limit);
    }

    /**
     * @return array<int, string|null>
     */
    #[Computed]
    public function whatsAppUrls(): array
    {
        return $this->transactions->getCollection()
            ->mapWithKeys(fn (MembershipTransaction $transaction): array => [
                $transaction->id => $this->buildWhatsAppUrl($transaction),
            ])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    #[Computed]
    public function whatsAppShareUrls(): array
    {
        return $this->transactions->getCollection()
            ->mapWithKeys(fn (MembershipTransaction $transaction): array => [
                $transaction->id => Uri::of('https://wa.me/')
                    ->withQuery(['text' => $this->buildWhatsAppGroupMessage($transaction)])
                    ->value(),
            ])
            ->all();
    }

    private function buildWhatsAppGroupMessage(MembershipTransaction $transaction): string
    {
        $messageLines = [
            'ASSALAMUALAIKUM WR.WB.',
            '',
            '- FOLLOW UP 1 : '.Str::upper($this->singleLineMessageValue($transaction->followUp?->name)),
            '- FOLLOW UP 2 : '.Str::upper($this->singleLineMessageValue($transaction->followUpTwo?->name)),
            '- STATUS : '.Str::upper($this->singleLineMessageValue($transaction->transaction_type)),
            '- MASA AKTIF : '.$this->activePeriodLabel($transaction),
            '',
        ];

        foreach ($this->whatsAppGroupMembers($transaction) as $index => $member) {
            $messageLines[] = ($index + 1).'. '.Str::upper($this->singleLineMessageValue($member->name));
            $messageLines[] = '   NO WA : '.$this->singleLineMessageValue($member->phone);
        }

        $messageLines = [
            ...$messageLines,
            '',
            '- JENIS LAYANAN : '.$this->serviceTypeLabel($transaction),
            '',
            '- TOTAL PEMBAYARAN :',
            '',
            '- Rp'.Number::format((float) $transaction->amount, locale: 'id').' ('.$this->paymentMethodLabel($transaction->payment_method).')',
            '',
            '- WAKTU KUNJUNGAN : '.($transaction->payment_date
                ? Str::upper($transaction->payment_date->locale('id')->translatedFormat('l, d F Y'))
                : '-'),
            '',
            '- STATUS : '.$this->paymentStatusLabel($transaction),
            '',
            '- NOTE :',
            '',
            filled($transaction->notes) ? trim((string) $transaction->notes) : '-',
        ];

        if (filled($transaction->payment_proof_path)) {
            $messageLines[] = '';
            $messageLines[] = '- BUKTI PEMBAYARAN : '.asset('storage/'.$transaction->payment_proof_path);
        }

        if ($transaction->membership_id !== null) {
            $messageLines[] = '';
            $messageLines[] = $transaction->membership?->status === 'active' && $transaction->membership?->is_active
                ? 'SUDAH DIAKTIFKAN DISISTEM'
                : 'BELUM DIAKTIFKAN DISISTEM';
        }

        return implode("\n", $messageLines);
    }

    private function singleLineMessageValue(?string $value): string
    {
        return filled($value) ? Str::squish($value) : '-';
    }

    private function activePeriodLabel(MembershipTransaction $transaction): string
    {
        if ($transaction->hold) {
            return $transaction->hold->months.' BULAN ('.$transaction->hold->previous_end_date->format('d/m/Y')
                .' - '.$transaction->hold->new_end_date->format('d/m/Y').')';
        }

        if ($transaction->membership_id === null
            || ! $transaction->start_date
            || ! $transaction->end_date
            || $transaction->end_date->lt($transaction->start_date)) {
            return 'BELUM AKTIF';
        }

        $interval = $transaction->start_date->diff($transaction->end_date);
        $months = ($interval->y * 12) + $interval->m;
        $days = (int) $interval->d;
        $durationParts = [];

        if ($months > 0) {
            $durationParts[] = $months.' BULAN';
        }

        if ($days > 0 || $months === 0) {
            $durationParts[] = max(1, $days).' HARI';
        }

        return implode(' ', $durationParts)
            .' ('.$transaction->start_date->format('d/m/Y')
            .' - '.$transaction->end_date->format('d/m/Y').')';
    }

    /** @return Collection<int, User> */
    private function whatsAppGroupMembers(MembershipTransaction $transaction): Collection
    {
        $payer = $transaction->user;
        $additionalMembers = $transaction->membership?->members
            ?->reject(fn (User $member): bool => $payer && $member->is($payer))
            ->sortBy(fn (User $member): string => Str::lower($member->name))
            ?? collect();

        return collect([$payer])
            ->filter()
            ->merge($additionalMembers)
            ->unique('id')
            ->values();
    }

    private function serviceTypeLabel(MembershipTransaction $transaction): string
    {
        if ($transaction->membership_hold_id !== null) {
            return 'HOLD PT';
        }

        $membership = $transaction->membership;
        $serviceLabel = match ($membership?->type) {
            'membership' => 'MEMBERSHIP',
            'pt' => 'MEMBER PT',
            'bundle_pt_membership' => 'BUNDLE PT + MEMBERSHIP',
            'visit' => 'VISIT',
            default => 'PEMASUKAN LAIN',
        };

        if (! $membership || ! in_array($membership->type, ['membership', 'pt', 'bundle_pt_membership'], true)) {
            return $serviceLabel;
        }

        $category = $membership?->ptPackage?->category
            ?? $membership?->gymPackage?->category;
        $serviceDetails = [$serviceLabel];

        if (filled($category)) {
            $serviceDetails[] = Str::upper((string) $category);
        }

        $totalSessions = (int) ($membership->total_sessions ?? 0);

        if ($totalSessions > 0) {
            $serviceDetails[] = $totalSessions.' SESI';
        }

        return implode(' ', $serviceDetails);
    }

    private function paymentMethodLabel(?string $paymentMethod): string
    {
        return match ($paymentMethod) {
            'cash' => 'CASH',
            'transfer' => 'TF BCA',
            'qris' => 'QRIS',
            'debit' => 'DEBIT',
            default => Str::upper($this->singleLineMessageValue($paymentMethod)),
        };
    }

    private function paymentStatusLabel(MembershipTransaction $transaction): string
    {
        if ($transaction->isOperational()) {
            return 'OPERASIONAL';
        }

        if ($transaction->membership_id === null || $transaction->membership_hold_id !== null) {
            return 'LUNAS';
        }

        return match ($transaction->membership?->payment_status) {
            'paid' => 'LUNAS',
            'partial' => 'CICILAN',
            default => 'BELUM LUNAS',
        };
    }

    private function buildWhatsAppUrl(MembershipTransaction $transaction): ?string
    {
        $payer = $transaction->user;
        $phoneNumber = $this->normalizeWhatsAppNumber($payer?->phone);

        if (! $payer || ! $phoneNumber) {
            return null;
        }

        $isMembershipTransaction = $transaction->membership_id !== null;
        $detailLabel = $isMembershipTransaction ? 'Paket' : 'Kategori';
        $messageLines = [
            "Halo {$payer->name},",
            '',
            'Terima kasih, pembayaran Anda telah kami terima.',
            '',
            'Detail pembayaran:',
            "{$detailLabel}: {$transaction->package_name}",
            'Tanggal pembayaran: '.($transaction->payment_date?->locale('id')->isoFormat('D MMMM YYYY') ?? '-'),
            'Nominal: Rp '.number_format((float) $transaction->amount, 0, ',', '.'),
            'Metode pembayaran: '.strtoupper($transaction->payment_method),
        ];

        if ($isMembershipTransaction) {
            $activePeriod = $transaction->start_date && $transaction->end_date
                ? $transaction->start_date->locale('id')->isoFormat('D MMMM YYYY').' s.d. '.$transaction->end_date->locale('id')->isoFormat('D MMMM YYYY')
                : 'Belum aktif';

            $messageLines[] = "Masa aktif: {$activePeriod}";
        }

        $messageLines[] = '';
        $messageLines[] = 'Terima kasih.';

        return Uri::of("https://wa.me/{$phoneNumber}")
            ->withQuery(['text' => implode("\n", $messageLines)])
            ->value();
    }

    private function normalizeWhatsAppNumber(?string $phoneNumber): ?string
    {
        $digits = preg_replace('/\D+/', '', $phoneNumber ?? '');

        if (! $digits) {
            return null;
        }

        if (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        } elseif (str_starts_with($digits, '8')) {
            $digits = '62'.$digits;
        }

        return preg_match('/^628\d{8,11}$/', $digits) === 1 ? $digits : null;
    }

    #[Computed]
    public function summary()
    {
        // ==========================================
        // 1. DATA PEMASUKAN (MembershipTransactions)
        // ==========================================
        // Ambil semua data pemasukan sesuai filter yang aktif
        $data = $this->getBaseQuery()->get();

        // Keuangan (Kiri)
        $transfer = $data->where('payment_method', 'transfer')->sum('amount');
        $debit = $data->where('payment_method', 'debit')->sum('amount'); 
        $qris = $data->where('payment_method', 'qris')->sum('amount');
        $cash = $data->where('payment_method', 'cash')->sum('amount');
        
        $totalSystemBalance = $transfer + $debit + $qris + $cash;
        
        // Statistik Uang Berdasarkan Kategori Paket (Kanan)
        $operational = $data->where('payment_method', 'operasional')->sum('amount');
        $data = $data->reject(fn ($item) => $item->isOperational());
        $visitData = $data->filter(fn($item) => $item->membership && $item->membership->type === 'visit');
        $ptData = $data->filter(fn($item) => $item->membership && $item->membership->type === 'pt' && $item->membership_hold_id === null);
        $nimbangData = $data->filter(fn($item) => is_null($item->membership_id));
        
        $totalUangVisit = $visitData->sum('amount');
        $totalUangPT = $ptData->sum('amount');
        $totalUangNimbang = $nimbangData->sum('amount');
        $totalUangHold = $data->whereNotNull('membership_hold_id')->sum('amount');
        $totalUangMember = $totalSystemBalance - $totalUangVisit - $totalUangPT - $totalUangNimbang - $totalUangHold;

        // ==========================================
        // 2. DATA PENGELUARAN (Expenses)
        // ==========================================
        // Buat query baru khusus untuk tabel pengeluaran
        $expenseQuery = Expense::query();

        // Terapkan Filter Waktu ke Pengeluaran
        if ($this->filterTime === 'today') {
            $expenseQuery->whereDate('expense_date', today());
        } elseif ($this->filterTime === 'week') {
            $expenseQuery->whereBetween('expense_date', [now()->startOfWeek(), now()->endOfWeek()]);
        } elseif ($this->filterTime === 'month') {
            $expenseQuery->whereMonth('expense_date', now()->month)
                         ->whereYear('expense_date', now()->year);
        } elseif ($this->filterTime === 'custom' && $this->dateStart && $this->dateEnd) {
            $expenseQuery->whereDate('expense_date', '>=', $this->dateStart)
                         ->whereDate('expense_date', '<=', $this->dateEnd);
        }

        // Terapkan Filter Shift ke Pengeluaran
        if (filled($this->shift)) {
            $expenseQuery->where('shift', $this->shift);
        }

        $rincianPengeluaran = $expenseQuery->with('admin')->get();
        // Hitung Total Pengeluaran dari data rincian tersebut
        $pengeluaran = $rincianPengeluaran->sum('amount');
        $realCash = $cash - $pengeluaran;

        return [
            'transfer' => $transfer,
            'debit' => $debit,
            'qris' => $qris,
            'cash' => $cash,
            'balance_merah' => $totalSystemBalance, // Total Masuk
            'pengeluaran' => $pengeluaran,          // Total Keluar
            'real_cash' => $realCash,               // Sisa Uang Fisik (Cash - Pengeluaran)
            'balance_hijau' => $totalSystemBalance - $pengeluaran, // Laba Bersih Keseluruhan
            
            'uang_member' => $totalUangMember,
            'uang_visit' => $totalUangVisit,
            'uang_pt' => $totalUangPT,
            'uang_nimbang' => $totalUangNimbang,
            'uang_hold' => $totalUangHold,
            'operasional' => $operational,
            'uang_total' => $totalSystemBalance, 
            'rincian_pengeluaran' => $rincianPengeluaran,
        ];
    }

    public function exportExcel()
    {
        // 1. Ambil data pemasukan
        $transactions = $this->getBaseQuery()->with(['admin', 'followUp', 'followUpTwo'])->get();

        $startDate = $this->dateStart;
        $endDate = $this->dateEnd;

        // 2. Hitung komponen uang pemasukan
        $transfer = $transactions->where('payment_method', 'transfer')->sum('amount');
        $debit = $transactions->where('payment_method', 'debit')->sum('amount');
        $qris = $transactions->where('payment_method', 'qris')->sum('amount');
        $cash = $transactions->where('payment_method', 'cash')->sum('amount');
        $totalSystemBalance = $transfer + $debit + $qris + $cash;

        $operational = $transactions->where('payment_method', 'operasional')->sum('amount');
        $moneyTransactions = $transactions->reject(fn ($item) => $item->isOperational());
        $visitData = $moneyTransactions->filter(fn($item) => $item->membership && $item->membership->type === 'visit');
        $ptData = $moneyTransactions->filter(fn($item) => $item->membership && $item->membership->type === 'pt' && $item->membership_hold_id === null);
        $nimbangData = $moneyTransactions->filter(fn($item) => is_null($item->membership_id));
        
        $uangVisit = $visitData->sum('amount');
        $uangPT = $ptData->sum('amount');
        $uangNimbang = $nimbangData->sum('amount');
        $uangHold = $moneyTransactions->whereNotNull('membership_hold_id')->sum('amount');
        $uangMember = $totalSystemBalance - $uangVisit - $uangPT - $uangNimbang - $uangHold;

        // 3. Ambil data pengeluaran dengan filter yang sama persis
        $expenseQuery = \App\Models\Expense::query();
        if ($this->filterTime === 'today') {
            $expenseQuery->whereDate('expense_date', today());
        } elseif ($this->filterTime === 'week') {
            $expenseQuery->whereBetween('expense_date', [now()->startOfWeek(), now()->endOfWeek()]);
        } elseif ($this->filterTime === 'month') {
            $expenseQuery->whereMonth('expense_date', now()->month)->whereYear('expense_date', now()->year);
        } elseif ($this->filterTime === 'custom' && $this->dateStart && $this->dateEnd) {
            $expenseQuery->whereDate('expense_date', '>=', $this->dateStart)
                         ->whereDate('expense_date', '<=', $this->dateEnd);
        }
        if (filled($this->shift)) {
            $expenseQuery->where('shift', $this->shift);
        }
        
        $rincianPengeluaran = $expenseQuery->with('admin')->get();
        $pengeluaran = $rincianPengeluaran->sum('amount');

        // 4. Jadikan satu array summaryTotal
        $summaryTotal = [
            'transfer' => $transfer, 'debit' => $debit, 'qris' => $qris, 'cash' => $cash,
            'balance_merah' => $totalSystemBalance,
            'pengeluaran' => $pengeluaran,
            'real_cash' => $cash - $pengeluaran,
            'balance_hijau' => $totalSystemBalance - $pengeluaran,
            'uang_member' => $uangMember, 'uang_visit' => $uangVisit, 'uang_pt' => $uangPT,
            'uang_nimbang' => $uangNimbang,
            'uang_hold' => $uangHold,
            'operasional' => $operational,
            'uang_total' => $totalSystemBalance,
            'rincian_pengeluaran' => $rincianPengeluaran // Rincian teks pengeluaran dilempar ke Excel
        ];

        // 5. Download Excel-nya
        // Jika 1 hari saja
        // Ubah format tanggal menjadi d-m-Y (Tanggal-Bulan-Tahun)
        $formatStart = \Carbon\Carbon::parse($startDate)->format('d-m-Y');
        $formatEnd = \Carbon\Carbon::parse($endDate)->format('d-m-Y');

        if ($startDate === $endDate) {
            $fileName = 'Laporan_Penjualan_' . $formatStart . '.xlsx';
        } 
        else {
            $fileName = 'Laporan_Penjualan_' . $formatStart . '_sd_' . $formatEnd . '.xlsx';
        }

        return \Maatwebsite\Excel\Facades\Excel::download(new PenjualanExport(
            $transactions, 
            $summaryTotal, 
            $startDate,
            $endDate,
            $this->shift 
        ), $fileName);
    }
};
?>

<div>
    @error('shift')<p role="alert" class="mb-4 text-sm text-red-700">{{ $message }}</p>@enderror
    <div class="flex flex-col items-center justify-between mb-6 sm:flex-row">
        <h5 class="text-xl font-semibold text-heading">
            Riwayat Penjualan Shift {{ blank($this->shift) ? 'Semua' : ($this->shiftOptions[$this->shift] ?? $this->shift) }}
        </h5>
        <div class="flex gap-2 mt-4 sm:mt-0">
            {{-- TOMBOL BUKA MODAL --}}
            <button wire:click="openIncomeModal" type="button" class="inline-flex items-center justify-center px-4 py-2.5 text-sm font-medium text-white bg-blue-600 border border-transparent rounded-md shadow-xs hover:bg-blue-700 focus:ring-4 focus:ring-blue-300 focus:outline-none">
                <svg class="w-4 h-4 me-2" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"><path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 12h14m-7 7V5"/></svg>
                Pemasukan Lain
            </button>

            <button wire:click="exportExcel" wire:loading.attr="disabled" class="inline-flex items-center justify-center text-white bg-emerald-600 border border-transparent hover:bg-emerald-700 focus:ring-4 focus:ring-emerald-300 shadow-xs font-medium rounded-md text-sm px-4 py-2.5 focus:outline-none disabled:opacity-50">
                <svg class="w-4 h-4 me-2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3M3 17V7a2 2 0 012-2h6l2 2h6a2 2 0 012 2v8a2 2 0 01-2 2H5a2 2 0 01-2-2z"></path></svg>
                <span wire:loading.remove wire:target="exportExcel">Export Excel</span>
                <span wire:loading wire:target="exportExcel">Memproses...</span>
            </button>
        </div>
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

    {{-- Filter Bar --}}
    <div class="relative overflow-hidden bg-neutral-primary-soft shadow-xs rounded-md border border-default mb-6">
        <div class="p-4 flex flex-col lg:flex-row items-center justify-between gap-4">
            
            {{-- Search --}}
            <div class="relative w-full lg:w-auto flex-1">
                <div class="absolute inset-y-0 start-0 flex items-center ps-3 pointer-events-none">
                    <svg class="w-4 h-4 text-body" fill="none" viewBox="0 0 24 24"><path stroke="currentColor" stroke-linecap="round" stroke-width="2" d="m21 21-3.5-3.5M17 10a7 7 0 1 1-14 0 7 7 0 0 1 14 0Z"/></svg>
                </div>
                <input type="text" wire:model.live.debounce.300ms="search" class="block w-full ps-9 pe-3 py-2.5 bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand shadow-xs" placeholder="Cari nama, atau paket...">
            </div>
            
        </div>
        <div class="flex flex-wrap items-center gap-3 w-full lg:w-auto px-4">
                
                {{-- Dropdown Per Page --}}
                <select wire:model.live="perPage" class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand pr-6 py-2.5 shadow-xs">
                    <option value="10">10 Baris</option>
                    <option value="50">50 Baris</option>
                    <option value="">Semua</option>
                </select>

                {{-- Dropdown Shift --}}
                <select wire:model.live="shift" class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand px-3 py-2.5 shadow-xs pr-6">
                    <option value="">Semua Shift</option>
                    @foreach ($this->shiftOptions as $value => $label)
                        <option wire:key="snapshot-shift-{{ $value }}" value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>

                {{-- Datepicker Custom (Tetap sama seperti sebelumnya) --}}
                <div class="relative w-full sm:w-56" wire:ignore>
                    <div class="absolute inset-y-0 start-0 flex items-center ps-3 pointer-events-none">
                        <svg class="w-4 h-4 text-body" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"><path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 10h16M8 14h8m-4-7V4M7 7V4m10 3V4M5 20h14a1 1 0 0 0 1-1V7a1 1 0 0 0-1-1H5a1 1 0 0 0-1 1v12a1 1 0 0 0 1 1Z"/></svg>
                    </div>
                    <input type="text" x-data x-init="flatpickr($el, { mode: 'range', dateFormat: 'Y-m-d', placeholder: 'Pilih Tanggal', onClose: function(selectedDates, dateStr) { $wire.setDateRange(dateStr) } })" class="block w-full ps-9 pe-3 py-2.5 bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand shadow-xs" placeholder="Pilih Rentang Tanggal">
                </div>

                {{-- Filter Presets (Hari ini, Bulan ini) --}}
                <div x-data="{ open: false }" class="relative">
                    <button @click="open = !open" @click.outside="open = false" class="inline-flex items-center justify-center text-body bg-white border border-default-medium hover:bg-gray-50 focus:ring-4 focus:ring-gray-100 shadow-xs font-medium rounded-md text-sm px-3 py-2.5" type="button">
                        <svg class="w-4 h-4 me-1.5" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"><path stroke="currentColor" stroke-linecap="round" stroke-width="2" d="M18.796 4H5.204a1 1 0 0 0-.753 1.659l5.302 6.058a1 1 0 0 1 .247.659v4.874a.5.5 0 0 0 .2.4l3 2.25a.5.5 0 0 0 .8-.4v-7.124a1 1 0 0 1 .247-.659l5.302-6.059c.566-.646.106-1.658-.753-1.658Z"/></svg>
                        @if($filterTime === 'today') Hari Ini
                        @elseif($filterTime === 'week') Minggu Ini
                        @elseif($filterTime === 'month') Bulan Ini
                        @elseif($filterTime === 'custom') Kustom @endif
                        <svg class="w-4 h-4 ms-1.5" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"><path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="m19 9-7 7-7-7"/></svg>
                    </button>
                    
                    <div x-show="open" style="display: none;" class="absolute right-0 z-50 mt-2 bg-white border border-gray-200 rounded-md shadow-lg w-40">
                        <ul class="p-2 text-sm text-gray-700 font-medium">
                            <li><button type="button" wire:click="setFilterTime('today')" @click="open = false" class="w-full text-left p-2 hover:bg-gray-100 rounded">Hari ini</button></li>
                            <li><button type="button" wire:click="setFilterTime('week')" @click="open = false" class="w-full text-left p-2 hover:bg-gray-100 rounded">Minggu ini</button></li>
                            <li><button type="button" wire:click="setFilterTime('month')" @click="open = false" class="w-full text-left p-2 hover:bg-gray-100 rounded">Bulan ini</button></li>
                        </ul>
                    </div>
                </div>
            </div>
        
        <table data-responsive-table data-responsive-breakpoint="xl" class="table-fixed w-full text-sm text-left rtl:text-right text-body">
            <thead class="text-sm text-body bg-neutral-secondary-medium border-b border-default-medium">
                <tr>
                    <th class="px-6 py-3 font-medium">No</th>
                    <th class="px-6 py-3 font-medium">Nama</th>
                    <th class="px-6 py-3 font-medium">Tanggal Bayar</th>
                    <th class="px-6 py-3 font-medium">Tgl Mulai Aktif</th>
                    <th class="px-6 py-3 font-medium text-right">Tgl Berakhir</th>
                    <th class="px-6 py-3 font-medium">Status</th>
                    <th class="px-6 py-3 font-medium">Paket Member</th>
                    <th class="px-6 py-3 font-medium">Catatan</th>
                    <th class="px-6 py-3 font-medium text-right">Nominal</th>
                    <th class="px-6 py-3 font-medium">Metode Bayar</th>
                    <th class="px-6 py-3 font-medium">Nama Kasir</th>
                    <th class="px-6 py-3 font-medium">Admin Follow Up</th>
                    <th class="px-6 py-3 font-medium">Sales Follow Up</th>
                    <th class="px-6 py-3 font-medium">Aksi</th>
                </tr>
            </thead>
            <tbody>
                @php($whatsAppUrls = $this->whatsAppUrls)
                @php($whatsAppShareUrls = $this->whatsAppShareUrls)

                @forelse ($this->transactions as $transaction)
                    <tr wire:key="{{ $transaction->id }}" class="bg-white border-b border-gray-100 hover:bg-gray-50">
                        <td class="px-6 py-4">{{ $loop->iteration + ($this->transactions->currentPage() - 1) * $this->transactions->perPage() }}</td>
                        <td class="px-6 py-4">
                            <div class="flex flex-col gap-1">
                                {{-- Cek apakah transaksi punya relasi membership dan ada anggotanya --}}
                                @if($transaction->membership && $transaction->membership->members->count() > 0)
                                    @foreach($transaction->membership->members as $member)
                                        <div class="flex items-center gap-2 font-bold text-gray-800">
                                            @if($member->photo)
                                                <a
                                                    href="{{ asset('storage/'.$member->photo) }}"
                                                    data-testid="sales-profile-photo-link-{{ $transaction->id }}-{{ $member->id }}"
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    title="Lihat foto profil {{ $member->name }}"
                                                    aria-label="Lihat foto profil {{ $member->name }} di tab baru"
                                                    class="shrink-0 rounded-full focus:outline-none focus:ring-4 focus:ring-blue-200"
                                                >
                                                    <img class="h-8 w-8 rounded-full border border-gray-200 object-cover" src="{{ asset('storage/'.$member->photo) }}" alt="Foto profil {{ $member->name }}">
                                                </a>
                                            @else
                                                <img class="h-8 w-8 shrink-0 rounded-full border border-gray-200 object-cover" src="https://ui-avatars.com/api/?name={{ urlencode($member->name) }}&background=random" alt="Avatar {{ $member->name }}">
                                            @endif

                                            <span>{{ $member->name }}</span>
                                        </div>
                                    @endforeach
                                @else
                                    {{-- Fallback: Jika tidak ada di pivot, tampilkan nama pembayar saja --}}
                                    @if($transaction->user)
                                        <div class="flex items-center gap-2 font-bold text-gray-800">
                                            @if($transaction->user->photo)
                                                <a
                                                    href="{{ asset('storage/'.$transaction->user->photo) }}"
                                                    data-testid="sales-profile-photo-link-{{ $transaction->id }}-{{ $transaction->user->id }}"
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    title="Lihat foto profil {{ $transaction->user->name }}"
                                                    aria-label="Lihat foto profil {{ $transaction->user->name }} di tab baru"
                                                    class="shrink-0 rounded-full focus:outline-none focus:ring-4 focus:ring-blue-200"
                                                >
                                                    <img class="h-8 w-8 rounded-full border border-gray-200 object-cover" src="{{ asset('storage/'.$transaction->user->photo) }}" alt="Foto profil {{ $transaction->user->name }}">
                                                </a>
                                            @else
                                                <img class="h-8 w-8 shrink-0 rounded-full border border-gray-200 object-cover" src="https://ui-avatars.com/api/?name={{ urlencode($transaction->user->name) }}&background=random" alt="Avatar {{ $transaction->user->name }}">
                                            @endif

                                            <span>{{ $transaction->user->name }}</span>
                                        </div>
                                    @else
                                        <div class="font-bold text-gray-800">User Terhapus</div>
                                    @endif
                                @endif
                            </div>
                        </td>
                        <td class="px-6 py-4">
                            <div class="font-medium">{{ $transaction->payment_date ? \Carbon\Carbon::parse($transaction->payment_date)->format('d M Y') : '-' }}</div>
                        </td>
                        <td class="px-6 py-4">
                            @if($transaction->transaction_type === 'Pemasukan Lain')
                                <span class="text-gray-400">-</span>
                            @else
                                {{ $transaction->start_date ? \Carbon\Carbon::parse($transaction->start_date)->format('d M Y') : 'BELUM AKTIF' }}
                            @endif
                        </td>

                        <td class="px-6 py-4 text-right">
                            @if($transaction->transaction_type === 'Pemasukan Lain')
                                <span class="text-gray-400">-</span>
                            @else
                                {{ $transaction->end_date ? \Carbon\Carbon::parse($transaction->end_date)->format('d M Y') : 'BELUM AKTIF' }}
                            @endif
                        </td>
                        <td class="px-6 py-4"><span class="px-2 py-0.5 text-[10px] uppercase font-bold rounded-full bg-blue-100 text-blue-800">{{ $transaction->transaction_type }}</span></td>
                        <td class="px-6 py-4 font-medium text-gray-700">{{ $transaction->package_name }}</td>
                        <td class="px-6 py-4 font-medium text-gray-700">{{ $transaction->notes }}</td>
                        <td class="px-6 py-4 text-right font-bold text-emerald-600">Rp {{ number_format($transaction->amount, 0, ',', '.') }}</td>
                        <td class="px-6 py-4"><span class="text-xs font-medium border bg-white px-2 py-0.5 rounded shadow-xs">{{ strtoupper($transaction->payment_method) }}</span></td>
                        <td class="px-6 py-4">{{ $transaction->admin->name ?? '-' }}</td>
                        <td class="px-6 py-4">{{ $transaction->followUp->name ?? '-' }}</td>
                        <td class="px-6 py-4">{{ $transaction->followUpTwo->name ?? '-' }}</td>
                        <td class="px-6 py-4">
                            @php($whatsAppUrl = $whatsAppUrls[$transaction->id] ?? null)
                            @php($whatsAppShareUrl = $whatsAppShareUrls[$transaction->id])

                            <div class="flex flex-wrap items-center gap-2">
                                <a href="{{ $whatsAppShareUrl }}"
                                    data-testid="sales-whatsapp-link-{{ $transaction->id }}"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    title="Buka WhatsApp dengan pesan siap, lalu pilih grup"
                                    aria-label="Buka WhatsApp dengan pesan siap untuk {{ $transaction->user->name }}, lalu pilih grup"
                                    class="inline-flex h-9 w-9 items-center justify-center rounded-md bg-green-600 text-white shadow-xs hover:bg-green-700 focus:outline-none focus:ring-4 focus:ring-green-200">
                                    <svg class="h-4 w-4" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                        <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8.5 11.5 11 14l4.5-5m5.5 3a9 9 0 0 1-13.8 7.6L3 21l1.4-4.2A9 9 0 1 1 21 12Z"/>
                                    </svg>
                                </a>

                                @if($transaction->payment_proof_path)
                                    <a
                                        href="{{ asset('storage/'.$transaction->payment_proof_path) }}"
                                        data-testid="sales-payment-proof-link-{{ $transaction->id }}"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        title="Lihat bukti pembayaran {{ $transaction->invoice_number }}"
                                        aria-label="Lihat bukti pembayaran {{ $transaction->invoice_number }}"
                                        class="inline-flex h-9 w-9 items-center justify-center rounded-md bg-blue-50 text-blue-700 shadow-xs hover:bg-blue-100 focus:outline-none focus:ring-4 focus:ring-blue-200"
                                    >
                                        <svg class="h-4 w-4" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                            <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 5a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V5Zm0 11 4-4 3 3 2-2 3 3 4-4M16 8h.01"/>
                                        </svg>
                                    </a>
                                @endif

                                <a
                                    href="{{ route('admin.penjualan.invoice', $transaction) }}"
                                    data-testid="sales-invoice-link-{{ $transaction->id }}"
                                    @if($whatsAppUrl)
                                        data-sales-invoice-whatsapp-url="{{ $whatsAppUrl }}"
                                        title="Unduh invoice {{ $transaction->invoice_number }} dan buka WhatsApp ke {{ $transaction->user->name }} di tab baru"
                                        aria-label="Unduh invoice {{ $transaction->invoice_number }} dan buka WhatsApp ke {{ $transaction->user->name }} di tab baru"
                                    @else
                                        title="Unduh invoice {{ $transaction->invoice_number }}"
                                        aria-label="Unduh invoice {{ $transaction->invoice_number }}"
                                    @endif
                                    class="inline-flex h-9 w-9 items-center justify-center rounded-md bg-yellow-50 text-yellow-700 shadow-xs hover:bg-yellow-100 focus:outline-none focus:ring-4 focus:ring-yellow-200"
                                >
                                    <svg class="h-4 w-4" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                        <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3v12m0 0 4-4m-4 4-4-4M5 15v4a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-4"/>
                                    </svg>
                                </a>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="14" class="px-6 py-8 text-center text-gray-500">Belum ada riwayat penjualan.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    
    <div class="mb-6">
        {{ $this->transactions->links() }}
    </div>

    {{-- KOTAK GRAND TOTAL DAN STATISTIK --}}
    {{-- SATU TABEL BESAR: GRAND TOTAL & KATEGORI --}}
    <div class="mb-10 bg-white shadow-sm border border-gray-200 rounded-lg overflow-hidden">
        
        {{-- Judul Besar --}}
        {{-- Judul Besar --}}
        <div class="bg-green-600 text-white font-bold px-4 py-3 text-lg flex justify-center items-center">
            <span>
                GRAND TOTAL (SHIFT {{ strtoupper(blank($shift) ? 'SEMUA' : ($this->shiftOptions[$shift] ?? $shift)) }})
            </span>
            
        </div>
        
        <div class="p-0 overflow-hidden">
            <table data-responsive-table data-responsive-breakpoint="xl" data-responsive-kind="summary" class="table-fixed w-full text-sm text-left text-gray-700">
                
                <tbody>
                    <tr class="border-b border-gray-100">
                        <td class="px-4 py-3 font-medium">TRANSFER BCA</td>
                        <td class="px-4 py-3 text-right font-bold">Rp {{ number_format($this->summary['transfer'], 0, ',', '.') }}</td>
                        
                        <td class="px-4 py-3 font-medium border-l border-gray-200">MEMBER</td>
                        <td class="px-4 py-3 text-right font-bold">Rp {{ number_format($this->summary['uang_member'], 0, ',', '.') }}</td>
                    </tr>
                    <tr class="border-b border-gray-100">
                        <td class="px-4 py-3 font-medium">DEBIT BCA</td>
                        <td class="px-4 py-3 text-right font-bold">Rp {{ number_format($this->summary['debit'], 0, ',', '.') }}</td>
                        
                        <td class="px-4 py-3 font-medium border-l border-gray-200">VISIT</td>
                        <td class="px-4 py-3 text-right font-bold">Rp {{ number_format($this->summary['uang_visit'], 0, ',', '.') }}</td>
                    </tr>
                    <tr class="border-b border-gray-100">
                        <td class="px-4 py-3 font-medium">QRIS BCA</td>
                        <td class="px-4 py-3 text-right font-bold">Rp {{ number_format($this->summary['qris'], 0, ',', '.') }}</td>
                        
                        <td class="px-4 py-3 font-medium border-l border-gray-200">PERSONAL TRAINER</td>
                        <td class="px-4 py-3 text-right font-bold">Rp {{ number_format($this->summary['uang_pt'], 0, ',', '.') }}</td>
                    </tr>
                    <tr class="border-b border-gray-100">
                        <td class="px-4 py-3 font-medium">CASH ON HAND</td>
                        <td class="px-4 py-3 text-right font-bold">Rp {{ number_format($this->summary['cash'], 0, ',', '.') }}</td>
                        
                        <td class="px-4 py-3 font-medium border-l border-gray-200">NIMBANG</td>
                        <td class="px-4 py-3 text-right font-bold">Rp {{ number_format($this->summary['uang_nimbang'], 0, ',', '.') }}</td>
                    </tr>
                    <tr class="border-b border-gray-100">
                        <td class="px-4 py-3"></td>
                        <td class="px-4 py-3"></td>
                        
                        <td class="px-4 py-3 font-medium border-l border-gray-200">HOLD</td>
                        <td class="px-4 py-3 text-right font-bold">Rp {{ number_format($this->summary['uang_hold'], 0, ',', '.') }}</td>
                    </tr>
                    <tr class="border-b border-gray-100">
                        <td class="px-4 py-3"></td>
                        <td class="px-4 py-3"></td>
                        <td class="px-4 py-3 font-medium border-l border-gray-200">OPERASIONAL</td>
                        <td class="px-4 py-3 text-right font-bold">Rp {{ number_format($this->summary['operasional'], 0, ',', '.') }}</td>
                    </tr>
                    <tr class="border-b border-gray-100">
                        <td colspan="2"></td>
                        <td class="px-4 py-3 bg-emerald-50 text-emerald-800 font-bold uppercase tracking-wide border-l border-gray-200">BALANCE</td>
                        <td class="px-4 py-3 bg-emerald-50 text-emerald-800 text-right font-black text-lg">Rp {{ number_format($this->summary['uang_total'], 0, ',', '.') }}</td>
                    </tr>
                    
                    {{-- Balance Masuk Kas (Sisi Kiri) --}}
                    <tr class="border-b border-gray-100 bg-red-50 text-red-700">
                        <td class="px-4 py-3 font-bold uppercase tracking-wide">BALANCE</td>
                        <td class="px-4 py-3 text-right font-bold text-base">Rp {{ number_format($this->summary['balance_merah'], 0, ',', '.') }}</td>
                        
                        {{-- RINCIAN PENGELUARAN (Sisi Kanan) --}}
                        <td colspan="2" rowspan="5" class="bg-gray-50 border-l border-gray-200 align-top p-4">
                            <div class="font-bold text-gray-700 mb-3 border-b border-gray-200 pb-2 text-sm uppercase tracking-wide">
                                CATATAN
                            </div>
                            
                            @if(count($this->summary['rincian_pengeluaran']) > 0)
                                <ul class="space-y-2.5 text-xs text-gray-600 max-h-32 overflow-y-auto pr-2">
                                    @foreach($this->summary['rincian_pengeluaran'] as $exp)
                                        <li class="flex justify-between items-start gap-3 border-b border-gray-100 pb-2 last:border-0 last:pb-0">
                                            <div class="flex-1">
                                                <span class="block font-semibold text-gray-800">{{ $exp->description }}</span>
                                                <span class="text-gray-500 text-[10px] mt-0.5 block">Admin: {{ $exp->admin->name ?? '-' }}</span>
                                            </div>
                                            <span class="font-bold text-red-600">- Rp {{ number_format($exp->amount, 0, ',', '.') }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                            @else
                                <div class="text-center text-gray-400 text-xs italic mt-6">
                                    Tidak ada catatan pengeluaran.
                                </div>
                            @endif
                            
                        </td>
                    </tr>
                    
                    {{-- Pengeluaran & Real Cash (Sisi Kiri) --}}
                    <tr class="border-b border-gray-100 bg-white">
                        <td class="px-4 py-3 font-medium">PENGELUARAN</td>
                        <td class="px-4 py-3 text-right font-bold text-red-600">- Rp {{ number_format($this->summary['pengeluaran'], 0, ',', '.') }}</td>
                    </tr>
                    <tr class="border-b border-gray-100 bg-white">
                        <td class="px-4 py-3 font-medium">REAL CASH</td>
                        <td class="px-4 py-3 text-right font-bold">Rp {{ number_format($this->summary['real_cash'], 0, ',', '.') }}</td>
                    </tr>
                    
                    {{-- Balance Final (Sisi Kiri) --}}
                    <tr class="bg-emerald-100 text-emerald-800">
                        <td class="px-4 py-4 font-bold uppercase tracking-wide text-lg">BALANCE</td>
                        <td class="px-4 py-4 text-right font-black text-xl">Rp {{ number_format($this->summary['balance_hijau'], 0, ',', '.') }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    @if($showIncomeModal)
    <div class="fixed inset-0 z-50 flex items-center justify-center w-full h-full overflow-y-auto bg-gray-900/20 backdrop-blur-sm">
        <div class="relative w-full max-w-md p-4 bg-white rounded-lg shadow sm:p-5">
            <div class="flex items-center justify-between pb-4 mb-4 border-b rounded-t">
                <h3 class="text-lg font-semibold text-gray-900">
                    Tambah Pemasukan Lain
                </h3>
                <button wire:click="closeIncomeModal" type="button" class="text-gray-400 bg-transparent hover:bg-gray-200 hover:text-gray-900 rounded-lg text-sm p-1.5 ml-auto inline-flex items-center">
                    <svg aria-hidden="true" class="w-5 h-5" fill="currentColor" viewBox="0 0 20 20" xmlns="http://www.w3.org/2000/svg"><path fill-rule="evenodd" d="M4.293 4.293a1 1 0 011.414 0L10 8.586l4.293-4.293a1 1 0 111.414 1.414L11.414 10l4.293 4.293a1 1 0 01-1.414 1.414L10 11.414l-4.293 4.293a1 1 0 01-1.414-1.414L8.586 10 4.293 5.707a1 1 0 010-1.414z" clip-rule="evenodd"></path></svg>
                    <span class="sr-only">Close modal</span>
                </button>
            </div>
            
            <form wire:submit.prevent="saveIncome">
                <div class="grid gap-4 mb-4 sm:grid-cols-2">
                    
                    {{-- SEARCHABLE DROPDOWN USER --}}
                    <div class="sm:col-span-2 relative">
                        <label class="block mb-2 text-sm font-medium text-gray-900">Pilih User</label>
                        
                        @if($selectedUserId)
                            <div class="flex items-center justify-between bg-green-50 border border-green-300 text-green-900 text-sm rounded-lg p-2.5">
                                <span class="font-semibold">{{ $selectedUserName }}</span>
                                <button type="button" wire:click="resetUserSelection" class="text-xs font-medium text-red-600 hover:underline">Ganti</button>
                            </div>
                        @else
                            <input type="text" wire:model.live.debounce.300ms="searchUser" class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-600 focus:border-blue-600 block w-full p-2.5" placeholder="Ketik nama user...">
                            
                            @if(strlen($searchUser) >= 2)
                                <ul class="absolute z-10 w-full mt-1 bg-white border border-gray-300 rounded-lg shadow-lg max-h-48 overflow-y-auto">
                                    @forelse($this->searchedUsers as $u)
                                        <li wire:click="selectUser({{ $u->id }}, '{{ $u->name }}')" class="px-4 py-2 text-sm text-gray-700 cursor-pointer hover:bg-blue-50 hover:text-blue-700 border-b last:border-b-0">
                                            {{ $u->name }}
                                        </li>
                                    @empty
                                        <li class="px-4 py-2 text-sm text-gray-500 italic text-center">User tidak ditemukan...</li>
                                    @endforelse
                                </ul>
                            @endif
                        @endif
                        
                        @error('selectedUserId') <span class="text-xs text-red-500 mt-1 block">{{ $message }}</span> @enderror
                    </div>

                    <div class="sm:col-span-2">
                        <label for="incomeCategory" class="block mb-2 text-sm font-medium text-gray-900">Kategori / Transaksi (Contoh: Nimbang)</label>
                        <input type="text" wire:model="incomeCategory" id="incomeCategory" class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-600 focus:border-blue-600 block w-full p-2.5" placeholder="Masukkan keterangan...">
                        @error('incomeCategory') <span class="text-xs text-red-500">{{ $message }}</span> @enderror
                    </div>
                    <div>
                        <label for="incomeAmount" class="block mb-2 text-sm font-medium text-gray-900">Nominal (Rp)</label>
                        <input type="number" wire:model="incomeAmount" id="incomeAmount" class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-600 focus:border-blue-600 block w-full p-2.5" placeholder="35000">
                        @error('incomeAmount') <span class="text-xs text-red-500">{{ $message }}</span> @enderror
                    </div>
                    <div>
                        <label for="incomePaymentMethod" class="block mb-2 text-sm font-medium text-gray-900">Metode Bayar</label>
                        <select wire:model.live="incomePaymentMethod" id="incomePaymentMethod" class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-600 focus:border-blue-600 block w-full p-2.5">
                            <option value="qris">QRIS</option>
                            <option value="transfer">Transfer</option>
                            <option value="debit">Debit</option>
                            <option value="cash">Cash</option>
                        </select>
                        @error('incomePaymentMethod') <span class="text-xs text-red-500">{{ $message }}</span> @enderror
                    </div>
                    @if($incomePaymentMethod !== 'cash')
                        <div class="sm:col-span-2">
                            <x-payment-proof-upload wire:key="income-payment-proof-{{ $incomePaymentMethod }}" model="incomePaymentProof" :proof="$incomePaymentProof" />
                        </div>
                    @endif
                    <div class="sm:col-span-2">
                        <label for="adminId" class="block mb-2 text-sm font-medium text-gray-900">Pilih Admin Pencatat</label>
                        <select wire:model="adminId" id="adminId" class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-600 focus:border-blue-600 block w-full p-2.5">
                            <option value="">-- Pilih Admin --</option>
                            @foreach($this->adminList as $admin)
                                <option value="{{ $admin->id }}">{{ $admin->name }}</option>
                            @endforeach
                        </select>
                        @error('adminId') <span class="text-xs text-red-500">{{ $message }}</span> @enderror
                    </div>
                </div>
                <button type="submit" wire:loading.attr="disabled" class="w-full text-white inline-flex justify-center items-center bg-blue-700 hover:bg-blue-800 focus:ring-4 focus:outline-none focus:ring-blue-300 font-medium rounded-lg text-sm px-5 py-2.5 text-center disabled:opacity-50 mt-2">
                    <span wire:loading.remove wire:target="saveIncome">Simpan Pemasukan</span>
                    <span wire:loading wire:target="saveIncome">Menyimpan...</span>
                </button>
            </form>
        </div>
    </div>
    @endif
</div>
