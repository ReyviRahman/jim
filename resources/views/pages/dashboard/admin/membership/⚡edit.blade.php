<?php

namespace App\Livewire\Admin;

use App\Actions\StoreCompressedPaymentProof;
use App\Actions\StoreMembershipWaivers;
use App\Actions\BuildMembershipWaiverData;
use App\MembershipDates;
use App\Models\GymPackage;
use App\Models\Membership as MembershipModel;
use App\Models\MembershipTransaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

new #[Layout('layouts::admin')] class extends Component
{
    use WithFileUploads;

    #[Locked]
    public $membershipId;

    public $membership;

    #[Locked]
    public $selectedUsers;

    public array $waivers = [];

    #[Locked]
    public array $waiverRecords = [];

    #[Computed]
    public function waiverMembers(): \Illuminate\Database\Eloquent\Collection
    {
        return $this->membership->members()->get()->prepend($this->membership->user()->first())->filter()->unique('id');
    }

    public $mainUser;

    public $registration_type = '';

    public $gym_package_id = '';

    public $membership_end_date = '';

    public $pt_package_id = '';

    public $pt_id = '';

    public $pt_end_date = '';

    public $start_date = '';

    public $base_price = 0;

    public $manual_discount = 0;

    public $discount_applied = 0;

    public $admin_fee = 0;

    public $price_paid = 0;

    public $normal_price_ref = 0;

    public $net_price_ref = 0;

    public $unrecommended_price_ref = 0;

    public $calculated_total_sessions = 0;

    public $total_sessions = 0;

    public $remaining_sessions = 0;

    public $sesi_ditambahkan = 0;

    public $sesi_hangus = 0;

    public $payment_type = 'paid';

    public $amount_paid = 0;

    public $payment_method = 'cash';

    public $payment_date = '';

    public $transaction_type = '';

    public $package_name = '';

    public $notes = '';

    public $admin_id = '';

    public $follow_up_id = '';

    public $follow_up_id_two = '';

    public $is_active = true;

    public $membership_status = '';

    public $originalStartDate = '';

    public $originalMembershipEndDate = '';

    public $originalPtEndDate = '';

    public array $transactions = [];

    public array $transaction_payment_proofs = [];

    public $showPaymentWarning = false;

    public $paymentWarningMessage = '';

    public $showPartialToPaidWarning = false;

    public $redirectTo = '';

    public $redirectId = '';

    public function updatedTransactions(mixed $value, ?string $key): void
    {
        if (! $key || ! str_ends_with($key, '.payment_method')) {
            return;
        }

        $index = (int) explode('.', $key, 2)[0];
        $this->transaction_payment_proofs[$index] = null;
        $this->resetValidation('transaction_payment_proofs.'.$index);
    }

    private function paymentProofRules(bool $required): array
    {
        return [
            $required ? 'required' : 'nullable',
            'image',
            'mimes:jpg,jpeg,png,webp',
            'extensions:jpg,jpeg,png,webp',
            'max:10240',
        ];
    }

    public function mount($id)
    {
        abort_unless(auth()->user()?->can('edit-membership-history') || auth()->user()?->isHeadCoach(), 403);
        $this->membershipId = $id;
        $this->redirectTo = request()->query('redirect_to', '');
        $this->redirectId = request()->query('redirect_id', '');
        $this->membership = MembershipModel::with(['user', 'members', 'transactions'])->findOrFail($id);

        $this->selectedUsers = $this->membership->members;
        $this->mainUser = $this->membership->user;

        foreach (app(BuildMembershipWaiverData::class)->execute($this->membership) as $waiver) {
            $this->waiverRecords[$waiver['user_id']] = [
                'terms_snapshot' => $waiver['terms_snapshot'],
                'consent_label' => $waiver['consent_label'],
            ];
            $this->waivers[$waiver['user_id']] = [
                'accepted' => $waiver['accepted'],
                'signature' => $waiver['signature_data_uri'],
            ];
        }

        $this->registration_type = $this->membership->type;
        $this->gym_package_id = $this->membership->gym_package_id;
        $this->pt_package_id = $this->membership->pt_package_id;
        $this->pt_id = $this->membership->pt_id;
        $this->originalStartDate = $this->membership->start_date?->format('Y-m-d') ?? '';
        $this->originalMembershipEndDate = $this->membership->membership_end_date?->format('Y-m-d') ?? '';
        $this->originalPtEndDate = $this->membership->pt_end_date?->format('Y-m-d') ?? '';

        $this->start_date = $this->originalStartDate;
        $this->membership_end_date = $this->originalMembershipEndDate;
        $this->pt_end_date = $this->originalPtEndDate;

        $this->base_price = $this->membership->base_price;
        $this->discount_applied = $this->membership->discount_applied;
        $this->admin_fee = $this->membership->admin_fee ?? 0;
        $this->price_paid = $this->membership->price_paid;
        $this->normal_price_ref = $this->membership->normal_price ?? 0;
        $this->net_price_ref = $this->membership->net_price ?? 0;
        $this->unrecommended_price_ref = $this->membership->unrecommended_price ?? 0;

        // Hitung diskon manual dari data lama (total diskon - diskon paket)
        $gymDiscount = 0;
        $ptDiscount = 0;
        $jumlahUser = $this->selectedUsers->count();

        if (in_array($this->registration_type, ['membership', 'bundle_pt_membership', 'visit']) && $this->gym_package_id) {
            $pkg = GymPackage::find($this->gym_package_id);
            if ($pkg) {
                $multiplier = ($this->registration_type === 'visit') ? $jumlahUser : 1;
                $gymDiscount = ($pkg->discount ?? 0) * $multiplier;
            }
        }

        if (in_array($this->registration_type, ['pt', 'bundle_pt_membership']) && $this->pt_package_id) {
            $pkg = GymPackage::find($this->pt_package_id);
            if ($pkg) {
                $ptDiscount = $pkg->discount ?? 0;
            }
        }

        $this->manual_discount = max(0, $this->membership->discount_applied - ($gymDiscount + $ptDiscount));
        $this->calculated_total_sessions = $this->membership->total_sessions ?? 0;
        $this->total_sessions = $this->membership->total_sessions ?? 0;
        $this->remaining_sessions = $this->membership->remaining_sessions ?? 0;
        $this->sesi_ditambahkan = $this->membership->sesi_ditambahkan ?? 0;
        $this->sesi_hangus = $this->membership->sesi_hangus ?? 0;

        $this->payment_type = $this->membership->payment_status;
        $this->amount_paid = $this->membership->total_paid;
        $this->is_active = $this->membership->is_active;
        $this->membership_status = in_array($this->membership->status, ['active', 'completed', 'pending'])
            ? $this->membership->status
            : '';

        $latestTxn = $this->membership->transactions->whereNull('membership_hold_id')->sortByDesc('payment_date')->first();

        if ($latestTxn) {
            $this->payment_method = $latestTxn->payment_method;
            $this->payment_date = $latestTxn->payment_date?->format('Y-m-d') ?? now()->format('Y-m-d');
            $this->transaction_type = $latestTxn->transaction_type;
            $this->package_name = $latestTxn->package_name;
            $this->notes = $latestTxn->notes ?? '';
            $this->admin_id = $latestTxn->admin_id;
            $this->follow_up_id = $latestTxn->follow_up_id;
            $this->follow_up_id_two = $latestTxn->follow_up_id_two;
        } else {
            $this->payment_method = 'cash';
            $this->payment_date = now()->format('Y-m-d');
            $this->transaction_type = '';
            $this->package_name = '';
            $this->notes = $this->membership->notes ?? '';
            $this->admin_id = $this->membership->admin_id;
            $this->follow_up_id = $this->membership->follow_up_id;
            $this->follow_up_id_two = $this->membership->follow_up_id_two;
        }

        foreach ($this->membership->transactions->whereNull('membership_hold_id') as $txn) {
            $this->transactions[] = [
                'id' => $txn->id,
                'invoice_number' => $txn->invoice_number,
                'transaction_type' => $txn->transaction_type,
                'package_name' => $txn->package_name,
                'amount' => $txn->amount,
                'payment_method' => $txn->payment_method,
                'original_payment_method' => $txn->payment_method,
                'payment_proof_path' => $txn->payment_proof_path,
                'payment_date' => $txn->payment_date ? Carbon::parse($txn->payment_date)->format('Y-m-d') : '',
                'start_date' => $txn->start_date ? Carbon::parse($txn->start_date)->format('Y-m-d') : '',
                'end_date' => $txn->end_date ? Carbon::parse($txn->end_date)->format('Y-m-d') : '',
                'notes' => $txn->notes ?? '',
                'admin_id' => $txn->admin_id,
                'follow_up_id' => $txn->follow_up_id,
                'follow_up_id_two' => $txn->follow_up_id_two,
            ];
        }
    }

    #[Computed]
    public function adminUsers()
    {
        return User::with('assignedShift')->whereIn('role', ['kasir_gym'])->where('is_active', true)->get();
    }

    #[Computed]
    public function followUpUsers()
    {
        return User::whereIn('role', ['pt', 'kasir_gym', 'sales'])->where('is_active', true)->get();
    }

    #[Computed]
    public function gymPackages()
    {
        $jumlahUser = $this->selectedUsers->count();

        if ($this->registration_type === 'visit') {
            $query = GymPackage::where('is_active', true)->where('type', 'visit');
        } else {
            $query = GymPackage::where('is_active', true)->where('type', 'gym');
            if ($jumlahUser === 1) {
                $query->where('category', 'single');
            } elseif ($jumlahUser === 2) {
                $query->where('category', 'couple');
            } elseif ($jumlahUser >= 3) {
                $query->where('category', 'group')->where('max_members', '>=', $jumlahUser);
            }
        }

        return $query->latest()->get();
    }

    #[Computed]
    public function ptPackages()
    {
        $jumlahUser = $this->selectedUsers->count();
        $query = GymPackage::where('is_active', true)->where('type', 'pt');

        if ($jumlahUser === 1) {
            $query->where('category', 'single');
        } elseif ($jumlahUser === 2) {
            $query->where('category', 'couple');
        } elseif ($jumlahUser >= 3) {
            $query->where('category', 'group')->where('max_members', '>=', $jumlahUser);
        }

        return $query->latest()->get();
    }

    #[Computed]
    public function trainers()
    {
        return User::where('role', 'pt')->where('is_active', true)->get();
    }

    #[Computed]
    public function priceCategory()
    {
        $pricePaid = (float) $this->price_paid;
        $normalPrice = (float) $this->normal_price_ref;
        $netPrice = (float) $this->net_price_ref;
        $unrecommendedPrice = (float) $this->unrecommended_price_ref;

        $effectiveNormalPrice = $normalPrice > 0 ? $normalPrice : null;
        $effectiveNetPrice = $netPrice > 0 ? $netPrice : null;
        $effectiveUnrecommendedPrice = $unrecommendedPrice > 0 ? $unrecommendedPrice : null;

        if ($effectiveNormalPrice !== null && $pricePaid >= $effectiveNormalPrice) {
            return ['label' => 'Harga Normal', 'class' => 'bg-blue-100 text-blue-800 border-blue-200'];
        }

        if ($effectiveNetPrice !== null && $pricePaid >= $effectiveNetPrice) {
            return ['label' => 'Harga Net', 'class' => 'bg-emerald-100 text-emerald-800 border-emerald-200'];
        }

        if ($pricePaid > 0 && ($effectiveNormalPrice !== null || $effectiveNetPrice !== null || $effectiveUnrecommendedPrice !== null)) {
            return ['label' => 'Harga Tidak Disarankan', 'class' => 'bg-red-100 text-red-800 border-red-200'];
        }

        return null;
    }

    #[Computed]
    public function programDuration()
    {
        if (! $this->start_date) {
            return '-';
        }

        $start = Carbon::parse($this->start_date)->startOfDay();
        $end = null;

        if (in_array($this->registration_type, ['membership', 'bundle_pt_membership', 'visit']) && $this->membership_end_date) {
            $end = Carbon::parse($this->membership_end_date)->startOfDay();
        } elseif ($this->registration_type === 'pt' && $this->pt_end_date) {
            $end = Carbon::parse($this->pt_end_date)->startOfDay();
        }

        if ($end) {
            if ($this->registration_type === 'visit') {
                return '1 Hari (Visit Harian)';
            }

            $totalDays = $start->diffInDays($end) + 1;
            $months = floor($totalDays / 30);
            $days = $totalDays % 30;

            $parts = [];
            if ($months > 0) {
                $parts[] = $months.' Bulan';
            }
            if ($days > 0) {
                $parts[] = $days.' Hari';
            }

            if (empty($parts)) {
                return 'Berakhir hari ini';
            }

            return implode(' ', $parts);
        }

        return '-';
    }

    public function updated($property)
    {
        if ($property === 'admin_fee' && blank($this->admin_fee)) {
            $this->admin_fee = 0;
        }

        if ($property === 'is_active') {
            if (! $this->is_active) {
                $this->start_date = '';
                $this->membership_end_date = '';
                $this->pt_end_date = '';
            } else {
                $this->start_date = $this->originalStartDate;
                $this->membership_end_date = $this->originalMembershipEndDate;
                $this->pt_end_date = $this->originalPtEndDate;
            }
        }

        if ($property === 'registration_type') {
            $this->pt_package_id = '';
            $this->pt_id = '';
            $this->gym_package_id = '';

            if ($this->registration_type === 'visit') {
                $this->membership_end_date = $this->start_date;
                $this->payment_type = 'paid';
            }
        }

        if (in_array($property, ['registration_type', 'gym_package_id', 'pt_package_id'], true)) {
            $this->syncReferencePricesFromPackage();
        }

        if (in_array($property, ['registration_type', 'gym_package_id', 'pt_package_id', 'manual_discount', 'admin_fee'])) {
            $this->calculateTotal();
        }

        if (str_starts_with($property, 'transactions.')) {
            $this->calculateTotalPaid();
        }

        if (in_array($property, ['start_date', 'gym_package_id', 'pt_package_id', 'registration_type'], true)) {
            $this->membership_end_date = null;
            $this->pt_end_date = null;

            if ($this->is_active && $this->start_date) {
                $gym = $this->gym_package_id ? GymPackage::find($this->gym_package_id) : null;
                $pt = $this->pt_package_id ? GymPackage::find($this->pt_package_id) : null;
                $this->fill(app(MembershipDates::class)->endDates($this->start_date, $gym, $pt));
            }
        }

        if ($property === 'payment_type') {
            if ($this->payment_type === 'paid') {
                $this->amount_paid = $this->price_paid;
            } else {
                $this->amount_paid = '';
            }
        }
    }

    public function calculateTotal()
    {
        if ($this->membership->isOperational()) {
            $this->base_price = $this->membership->base_price;
            $this->discount_applied = $this->membership->discount_applied;
            $this->admin_fee = $this->membership->admin_fee;
            $this->price_paid = $this->membership->price_paid;
            $this->calculated_total_sessions = $this->membership->total_sessions;
            $this->calculateTotalPaid();
            return;
        }
        $hargaGym = 0;
        $diskonGym = 0;

        $hargaPt = 0;
        $diskonPt = 0;
        $this->calculated_total_sessions = 0;
        $jumlahUser = $this->selectedUsers->count();

        $isGymActive = in_array($this->registration_type, ['membership', 'bundle_pt_membership', 'visit']);
        if ($isGymActive && $this->gym_package_id) {
            $package = GymPackage::find($this->gym_package_id);
            if ($package) {
                $multiplier = ($this->registration_type === 'visit') ? $jumlahUser : 1;
                $hargaGym = $package->price * $multiplier;
                $diskonGym = ($package->discount ?? 0) * $multiplier;
            }
        }

        $isPtActive = in_array($this->registration_type, ['pt', 'bundle_pt_membership']);
        if ($isPtActive && $this->pt_package_id) {
            $ptPackage = GymPackage::find($this->pt_package_id);
            if ($ptPackage) {
                $hargaPt = $ptPackage->price;
                $diskonPt = $ptPackage->discount ?? 0;
                $this->calculated_total_sessions = $ptPackage->pt_sessions;
            }
        }

        $this->base_price = $hargaGym + $hargaPt;
        $diskonManualAngka = empty($this->manual_discount) ? 0 : (int) $this->manual_discount;
        $this->discount_applied = $diskonGym + $diskonPt + $diskonManualAngka;

        $this->price_paid = max(0, $this->base_price - $this->discount_applied) + (int) $this->admin_fee;

        $this->calculateTotalPaid();
    }

    private function syncReferencePricesFromPackage(): void
    {
        $packageId = in_array($this->registration_type, ['membership', 'bundle_pt_membership', 'visit'])
            ? $this->gym_package_id
            : $this->pt_package_id;
        $package = $packageId ? GymPackage::find($packageId) : null;

        $this->normal_price_ref = $package?->normal_price ?? 0;
        $this->net_price_ref = $package?->net_price ?? 0;
        $this->unrecommended_price_ref = $package?->unrecommended_price ?? 0;
    }

    public function calculateTotalPaid()
    {
        $this->amount_paid = collect($this->transactions)->sum(fn ($t) => (float) ($t['amount'] ?? 0));
        $this->payment_type = $this->amount_paid >= $this->price_paid ? 'paid' : 'partial';
    }

    public function cancelPaymentWarning(): void
    {
        $this->showPaymentWarning = false;
        $this->paymentWarningMessage = '';
    }

    public function cancelPartialToPaidWarning(): void
    {
        $this->showPartialToPaidWarning = false;
    }

    public function getFormattedDate($date)
    {
        if (! $date) {
            return '';
        }
        Carbon::setLocale('id');

        return Carbon::parse($date)->translatedFormat('l, d F Y');
    }

    public function save(StoreCompressedPaymentProof $storeCompressedPaymentProof, StoreMembershipWaivers $storeMembershipWaivers)
    {
        abort_unless(auth()->user()?->can('edit-membership-history') || auth()->user()?->isHeadCoach(), 403);
        $members = $this->membership->members()->get()->prepend($this->membership->user()->first())->filter()->unique('id');
        $validatedWaivers = $storeMembershipWaivers->validate($members, $this->waivers);
        $this->admin_fee = blank($this->admin_fee) ? 0 : $this->admin_fee;

        if (! $this->registration_type) {
            $this->addError('registration_type', 'Pilih jenis pendaftaran terlebih dahulu.');

            return;
        }

        if ($this->registration_type === 'visit' && $this->selectedUsers->count() > 1) {
            $this->addError('registration_type', 'Paket Visit / Harian hanya dapat didaftarkan untuk 1 orang per transaksi.');

            return;
        }

        $rules = [
            'registration_type' => 'required|in:membership,pt,bundle_pt_membership,visit',
            'membership_status' => 'nullable|in:active,completed,pending',
            'start_date' => $this->is_active ? 'required|date' : 'nullable|date',
            'payment_type' => 'required|in:paid,partial',
            'payment_method' => 'required|in:cash,transfer,qris,debit',
            'payment_date' => 'required|date',
            'transaction_type' => 'required|string',
            'package_name' => 'required|string',
            'notes' => 'required|string',
            'admin_id' => 'required|exists:users,id',
            'follow_up_id' => 'required|exists:users,id',
            'follow_up_id_two' => 'required|exists:users,id',
            'manual_discount' => 'nullable|numeric|min:0|max:'.$this->base_price,
            'admin_fee' => 'nullable|numeric|min:0',
            'normal_price_ref' => 'nullable|numeric|min:0',
            'net_price_ref' => 'nullable|numeric|min:0',
            'unrecommended_price_ref' => 'nullable|numeric|min:0',
        ];

        $messages = [
            'amount_paid.max' => 'Nominal cicilan tidak boleh lebih atau sama dengan total tagihan.',
            'amount_paid.min' => 'Nominal cicilan harus lebih dari 0.',
            'manual_discount.max' => 'Diskon tidak boleh melebihi total harga paket.',
        ];

        $existingTransactions = $this->membership->packageTransactions()->get()->keyBy('id');

        if ($this->membership->isOperational()) {
            if ($this->registration_type !== $this->membership->type || (int) $this->gym_package_id !== (int) $this->membership->gym_package_id || (int) $this->pt_package_id !== (int) $this->membership->pt_package_id) {
                $this->addError('registration_type', 'Jenis dan paket Operasional yang telah disetujui tidak dapat diganti.');
                return;
            }
            $this->follow_up_id = null;
            $this->follow_up_id_two = null;
            $rules['follow_up_id'] = 'nullable';
            $rules['follow_up_id_two'] = 'nullable';
            $rules['payment_method'] = 'required|in:operasional';
            $rules['payment_type'] = 'required|in:paid';
            $rules['transactions'] = 'required|array|size:'.$existingTransactions->count();
            $rules['transactions.*.id'] = 'required|integer|distinct';
        }

        foreach ($this->transactions as $index => $transactionData) {
            $existingTransaction = $existingTransactions->get((int) ($transactionData['id'] ?? 0));

            if (! $existingTransaction) {
                $this->addError('transactions.'.$index.'.id', 'Data transaksi tidak valid.');

                return;
            }

            $newPaymentMethod = $transactionData['payment_method'] ?? '';
            $rules['transactions.'.$index.'.payment_method'] = 'required|in:cash,transfer,qris,debit';

            if ($existingTransaction->isOperational()) {
                $rules['transactions.'.$index.'.payment_method'] = 'required|in:operasional';
                $rules['transactions.'.$index.'.amount'] = 'required|numeric|in:'.$existingTransaction->amount;
            }

            if (!in_array($newPaymentMethod, ['cash', 'operasional'], true)) {
                $requiresNewProof = $existingTransaction->payment_method !== $newPaymentMethod;
                $proofKey = 'transaction_payment_proofs.'.$index;
                $rules[$proofKey] = $this->paymentProofRules($requiresNewProof);
                $messages[$proofKey.'.required'] = 'Bukti pembayaran baru wajib diunggah ketika metode pembayaran diubah.';
            }
        }

        if ($this->payment_type === 'partial') {
            $rules['amount_paid'] = 'required|numeric|min:1|max:'.($this->price_paid - 1);
        }

        if (in_array($this->registration_type, ['membership', 'bundle_pt_membership', 'visit'])) {
            $rules['gym_package_id'] = 'required|exists:gym_packages,id';
            $rules['membership_end_date'] = $this->is_active ? 'required|date|after_or_equal:start_date' : 'nullable|date';
        }

        if (in_array($this->registration_type, ['pt', 'bundle_pt_membership'])) {
            $rules['pt_package_id'] = 'required|exists:gym_packages,id';
            $rules['pt_id'] = 'nullable|exists:users,id';
            $rules['pt_end_date'] = $this->is_active ? 'required|date|after_or_equal:start_date' : 'nullable|date';
        }

        $this->validate($rules, $messages);

        $this->calculateTotal();
        if ($this->membership->isOperational() && (int) $this->price_paid !== (int) $this->membership->price_paid) {
            $this->addError('price_paid', 'Nilai paket Operasional yang telah disetujui tidak dapat diubah.');
            return;
        }

        if (! $this->showPaymentWarning) {
            if ((float) $this->amount_paid < (float) $this->price_paid) {
                if ($this->membership->payment_status !== 'partial') {
                    $this->paymentWarningMessage = 'Total terbayar (Rp ' . number_format($this->amount_paid, 0, ',', '.') . ') kurang dari harga final (Rp ' . number_format($this->price_paid, 0, ',', '.') . '). Data akan masuk ke status Cicilan (Partial).';
                    $this->showPaymentWarning = true;

                    return;
                }
            }

            if ((float) $this->amount_paid > (float) $this->price_paid) {
                $this->paymentWarningMessage = 'Total terbayar (Rp ' . number_format($this->amount_paid, 0, ',', '.') . ') melebihi harga final (Rp ' . number_format($this->price_paid, 0, ',', '.') . ').';
                $this->showPaymentWarning = true;

                return;
            }
        }

        $this->showPaymentWarning = false;

        if (! $this->showPartialToPaidWarning) {
            if ($this->membership->payment_status === 'partial' && $this->payment_type === 'paid') {
                $this->showPartialToPaidWarning = true;

                return;
            }
        }

        $this->showPartialToPaidWarning = false;

        $storedProofPaths = [];
        $obsoleteProofPaths = [];
        $storedWaiverPaths = [];
        $oldWaiverPaths = $this->membership->waivers()->whereNotNull('signature_path')->pluck('signature_path')->all();

        try {
            DB::beginTransaction();

            $this->membership->update([
                'type' => $this->registration_type,
                'gym_package_id' => in_array($this->registration_type, ['membership', 'bundle_pt_membership', 'visit']) ? $this->gym_package_id : null,
                'pt_package_id' => in_array($this->registration_type, ['pt', 'bundle_pt_membership']) ? $this->pt_package_id : null,
                'pt_id' => in_array($this->registration_type, ['pt', 'bundle_pt_membership']) ? ($this->pt_id ?: null) : null,
                'admin_id' => $this->admin_id,
                'follow_up_id' => $this->follow_up_id ?: null,
                'follow_up_id_two' => $this->follow_up_id_two ?: null,
                'base_price' => $this->base_price,
                'discount_applied' => $this->discount_applied,
                'admin_fee' => $this->admin_fee,
                'normal_price' => $this->normal_price_ref ?: 0,
                'net_price' => $this->net_price_ref ?: 0,
                'unrecommended_price' => $this->unrecommended_price_ref ?: 0,
                'price_paid' => $this->price_paid,
                'total_sessions' => in_array($this->registration_type, ['pt', 'bundle_pt_membership']) ? $this->total_sessions : null,
                'remaining_sessions' => in_array($this->registration_type, ['pt', 'bundle_pt_membership']) ? $this->remaining_sessions : null,
                'sesi_ditambahkan' => in_array($this->registration_type, ['pt', 'bundle_pt_membership']) ? $this->sesi_ditambahkan : null,
                'sesi_hangus' => in_array($this->registration_type, ['pt', 'bundle_pt_membership']) ? $this->sesi_hangus : null,
                'start_date' => $this->start_date ?: null,
                'membership_end_date' => in_array($this->registration_type, ['membership', 'bundle_pt_membership', 'visit']) ? ($this->membership_end_date ?: null) : null,
                'pt_end_date' => in_array($this->registration_type, ['pt', 'bundle_pt_membership']) ? ($this->pt_end_date ?: null) : null,
                'is_active' => $this->is_active,
                'status' => $this->membership_status ?: $this->membership->status,
                'notes' => $this->notes,
            ]);

            $this->membership->members()->sync($this->selectedUsers->pluck('id')->toArray());

            foreach ($this->transactions as $index => $txnData) {
                $txn = $this->membership->packageTransactions()->findOrFail($txnData['id']);
                $paymentProofPath = $txn->payment_proof_path;
                $newPaymentProof = $this->transaction_payment_proofs[$index] ?? null;

                if (in_array($txnData['payment_method'], ['cash', 'operasional'], true)) {
                    if ($paymentProofPath) {
                        $obsoleteProofPaths[] = $paymentProofPath;
                    }

                    $paymentProofPath = null;
                } elseif ($newPaymentProof instanceof TemporaryUploadedFile) {
                    $newPaymentProofPath = $storeCompressedPaymentProof->execute($newPaymentProof);
                    $storedProofPaths[] = $newPaymentProofPath;

                    if ($paymentProofPath) {
                        $obsoleteProofPaths[] = $paymentProofPath;
                    }

                    $paymentProofPath = $newPaymentProofPath;
                }

                $txn->update([
                    'admin_id' => $this->admin_id,
                    'follow_up_id' => $this->follow_up_id ?: null,
                    'follow_up_id_two' => $this->follow_up_id_two ?: null,
                    'transaction_type' => $txnData['transaction_type'],
                    'package_name' => $this->package_name,
                    'amount' => $txnData['amount'],
                    'payment_method' => $txnData['payment_method'],
                    'payment_proof_path' => $paymentProofPath,
                    'payment_date' => $txnData['payment_date'],
                    'start_date' => $this->start_date ?: null,
                    'end_date' => in_array($this->registration_type, ['pt']) ? ($this->pt_end_date ?: null) : ($this->membership_end_date ?: null),
                    'notes' => $txnData['notes'],
                ]);
            }

            $calculatedTotalPaid = $this->membership->packageTransactions()->sum('amount');
            $paymentStatus = $calculatedTotalPaid >= $this->price_paid ? 'paid' : 'partial';

            $this->membership->update([
                'total_paid' => $calculatedTotalPaid,
                'payment_status' => $paymentStatus,
            ]);

            $storedWaiverPaths = $storeMembershipWaivers->execute($this->membership, $validatedWaivers, auth()->id(), update: true);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Storage::disk('public')->delete($storedProofPaths);
            Storage::disk('local')->delete($storedWaiverPaths);
            session()->flash('error', 'Terjadi kesalahan sistem: '.$e->getMessage());

            return;
        }

        Storage::disk('public')->delete(array_values(array_unique($obsoleteProofPaths)));
        $currentWaiverPaths = $this->membership->waivers()->whereNotNull('signature_path')->pluck('signature_path')->all();
        Storage::disk('local')->delete(array_values(array_diff($oldWaiverPaths, $currentWaiverPaths)));
        session()->flash('success', 'Data membership dan transaksi berhasil diperbarui.');

        if ($this->redirectTo && $this->redirectId) {
            return $this->redirectRoute($this->redirectTo, ['user' => $this->redirectId], navigate: true);
        }

        return $this->redirectRoute('admin.riwayat.index', navigate: true);
    }
}
?>

<div>
    @if (session()->has('error'))
        <div class="mb-4 p-4 text-sm text-red-800 rounded-lg bg-red-50 border border-red-200">
            {{ session('error') }}
        </div>
    @endif
    @if (session()->has('success'))
        <div class="mb-4 p-4 text-sm text-green-800 rounded-lg bg-green-50 border border-green-200">
            {{ session('success') }}
        </div>
    @endif

    @if($showPaymentWarning)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 backdrop-blur-sm" wire:click.self="cancelPaymentWarning">
            <div class="bg-white rounded-lg shadow-xl border border-default-medium w-full max-w-md mx-4 p-6">
                <div class="flex items-center gap-3 mb-4">
                    <div class="flex-shrink-0 w-10 h-10 rounded-full bg-orange-100 flex items-center justify-center">
                        <svg class="w-6 h-6 text-orange-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>
                    </div>
                    <h3 class="text-lg font-semibold text-heading">Perhatian</h3>
                </div>
                <p class="text-sm text-body mb-6">{{ $paymentWarningMessage }}</p>
                <div class="flex gap-3">
                    <button type="button" wire:click="cancelPaymentWarning" class="flex-1 text-center text-body bg-white border border-default-medium hover:bg-gray-50 focus:ring-4 focus:ring-gray-100 font-medium rounded-md text-sm px-4 py-2.5 transition-colors">
                        Batal
                    </button>
                    <button type="button" wire:click="save" class="flex-1 text-center text-white bg-brand hover:bg-brand-strong focus:ring-4 focus:ring-brand-medium font-medium rounded-md text-sm px-4 py-2.5 transition-colors">
                        Lanjutkan Simpan
                    </button>
                </div>
            </div>
        </div>
    @endif

    @if($showPartialToPaidWarning)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 backdrop-blur-sm" wire:click.self="cancelPartialToPaidWarning">
            <div class="bg-white rounded-lg shadow-xl border border-default-medium w-full max-w-md mx-4 p-6">
                <div class="flex items-center gap-3 mb-4">
                    <div class="flex-shrink-0 w-10 h-10 rounded-full bg-emerald-100 flex items-center justify-center">
                        <svg class="w-6 h-6 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                    </div>
                    <h3 class="text-lg font-semibold text-heading">Konfirmasi Perubahan Status</h3>
                </div>
                <p class="text-sm text-body mb-6">Status pembayaran membership ini akan berubah dari <strong>Cicilan (Partial)</strong> menjadi <strong>Lunas (Paid)</strong>. Pastikan semua data transaksi sudah benar sebelum menyimpan.</p>
                <div class="flex gap-3">
                    <button type="button" wire:click="cancelPartialToPaidWarning" class="flex-1 text-center text-body bg-white border border-default-medium hover:bg-gray-50 focus:ring-4 focus:ring-gray-100 font-medium rounded-md text-sm px-4 py-2.5 transition-colors">
                        Batal
                    </button>
                    <button type="button" wire:click="save" class="flex-1 text-center text-white bg-brand hover:bg-brand-strong focus:ring-4 focus:ring-brand-medium font-medium rounded-md text-sm px-4 py-2.5 transition-colors">
                        Lanjutkan Simpan
                    </button>
                </div>
            </div>
        </div>
    @endif

    <div class="mb-6 flex items-end gap-2">
        @if($redirectTo && $redirectId)
            <a href="{{ route($redirectTo, ['user' => $redirectId]) }}" wire:navigate class="p-2 bg-white border border-default rounded-md hover:bg-gray-50 text-gray-600 transition-colors">
                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m15 18-6-6 6-6"/></svg>
            </a>
        @else
            <a href="{{ route('admin.riwayat.index') }}" wire:navigate class="p-2 bg-white border border-default rounded-md hover:bg-gray-50 text-gray-600 transition-colors">
                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m15 18-6-6 6-6"/></svg>
            </a>
        @endif
        <div>
            <h5 class="text-xl font-semibold text-heading mb-2">Edit Membership & Transaksi</h5>
            <p class="text-body text-sm">Ubah data membership dan transaksi kasir.</p>
        </div>
    </div>

    <div class="space-y-6">

            <div class="p-4 bg-neutral-primary-soft shadow-xs rounded-md border border-default">
                <h6 class="text-sm font-semibold text-heading mb-3 pb-2 border-b border-default-medium">Member yang Didaftarkan</h6>
                <div class="space-y-4">
                    @foreach($selectedUsers as $index => $u)
                        <div class="flex items-center">
                            @if($u->photo)
                                <img class="w-12 h-12 rounded-full object-cover" src="{{ asset('storage/' . $u->photo) }}" alt="{{ $u->name }}">
                            @else
                                <img class="w-12 h-12 rounded-full object-cover" src="https://ui-avatars.com/api/?name={{ urlencode($u->name) }}&background=random" alt="{{ $u->name }}">
                            @endif
                            <div class="ps-4">
                                <div class="text-lg font-semibold text-heading flex items-center gap-2">
                                    {{ $u->name }}
                                </div>
                                <div class="text-sm text-body">{{ $u->email }} • {{ $u->occupation ?? 'Member' }}</div>
                            </div>  
                        </div>
                    @endforeach
                </div>
            </div>

            <form wire:submit="save" class="bg-white p-6 shadow-xs rounded-md border border-default">
                
                <div class="grid gap-6 mb-6 md:grid-cols-2">
                    
                    <div class="md:col-span-2 pb-4 border-b border-default-medium">
                        <label for="registration_type" class="block mb-2.5 text-sm font-semibold text-brand-strong">Pilih Jenis Pendaftaran</label>
                        <select id="registration_type" wire:model.live="registration_type" class="bg-white border border-brand-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-3 shadow-sm font-medium">
                            <option value="">-- Silakan Pilih Jenis Program --</option>
                            @if($selectedUsers->count() > 1)
                                <option value="visit" disabled class="text-gray-400">🎟️ Visit / Harian (Hanya bisa 1 orang per transaksi)</option>
                            @else
                                <option value="visit">🎟️ Visit / Harian</option>
                            @endif
                            <option value="membership">🏋️ Membership Gym Only</option>
                            <option value="pt">👨‍🏫 Personal Trainer Only</option>
                        </select>
                        @error('registration_type') <span data-validation-error role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                    </div>

                    @if($registration_type)
                        <div class="md:col-span-2">
                            <label for="membership_status" class="block mb-2 text-sm font-medium text-heading">Status Membership</label>
                            <select id="membership_status" wire:model="membership_status" class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2.5 shadow-xs">
                                <option value="">-- Pilih Status --</option>
                                <option value="active">Active</option>
                                <option value="completed">Completed</option>
                                <option value="pending">Pending</option>
                            </select>
                            @error('membership_status') <span data-validation-error role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                        </div>

                        <div class="md:col-span-2">
                            <label class="block mb-2 text-sm font-medium text-heading">Ubah Tanggal</label>
                            <div class="flex gap-4">
                                <label class="flex items-center gap-2 cursor-pointer">
                                    <input type="radio" wire:model.live="is_active" value="1" class="text-brand focus:ring-brand w-4 h-4">
                                    <span class="text-sm font-medium">Member Aktif</span>
                                </label>
                                <label class="flex items-center gap-2 cursor-pointer">
                                    <input type="radio" wire:model.live="is_active" value="0" class="text-red-600 focus:ring-red-500 w-4 h-4">
                                    <span class="text-sm font-medium text-red-600">Belum Aktif</span>
                                </label>
                            </div>
                        </div>

                        <div class="md:col-span-2">
                            <h6 class="text-sm font-semibold text-heading mb-3">Durasi Program & Tanggal Aktif</h6>
                            <div class="grid gap-4 md:grid-cols-3 bg-gray-50 p-4 rounded border border-gray-200">

                                <div>
                                    <label for="start_date" class="block mb-2.5 text-sm font-medium text-heading">Tanggal Mulai</label>
                                    <input type="date" id="start_date" wire:model.live="start_date" @disabled(! $is_active) class="border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2.5 shadow-xs @if(! $is_active) bg-gray-100 text-gray-500 cursor-not-allowed @else bg-white @endif">
                                    <p class="mt-1.5 text-xs text-brand-strong font-medium">{{ $this->getFormattedDate($start_date) }}</p>
                                    @error('start_date') <span data-validation-error role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                                </div>

                                @if(in_array($registration_type, ['membership', 'visit']))
                                <div class="{{ $registration_type === 'visit' ? 'hidden' : '' }}">
                                    <label for="membership_end_date" class="block mb-2.5 text-sm font-medium text-heading">Tanggal Berakhir Gym</label>
                                    <input type="date" id="membership_end_date" wire:model.live="membership_end_date" @disabled(! $is_active) class="border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2.5 shadow-xs @if(! $is_active) bg-gray-100 text-gray-500 cursor-not-allowed @else bg-white @endif">
                                    <p class="mt-1.5 text-xs text-brand-strong font-medium">{{ $this->getFormattedDate($membership_end_date) }}</p>
                                    @error('membership_end_date') <span data-validation-error role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                                </div>
                                @endif

                                @if(in_array($registration_type, ['pt']))
                                <div>
                                    <label for="pt_end_date" class="block mb-2.5 text-sm font-medium text-heading">Berakhir Sesi PT</label>
                                    <input type="date" id="pt_end_date" wire:model.live="pt_end_date" @disabled(! $is_active) class="border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2.5 shadow-xs @if(! $is_active) bg-gray-100 text-gray-500 cursor-not-allowed @else bg-white @endif">
                                    <p class="mt-1.5 text-xs text-brand-strong font-medium">{{ $this->getFormattedDate($pt_end_date) }}</p>
                                    @error('pt_end_date') <span data-validation-error role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                                </div>
                                @endif

                                <div class="flex flex-col justify-start items-start {{ $registration_type === 'visit' ? 'md:col-span-2' : '' }}">
                                    <span class="text-xs text-gray-500 mb-1">Total Durasi Program:</span>
                                    <span class="text-md font-bold text-brand-strong  px-3 py-2 rounded-md inline-block w-full border border-brand-medium">
                                        ⏱️ {{ $this->programDuration }}
                                    </span>
                                </div>

                            </div>
                        </div>

                        @if(in_array($registration_type, ['membership', 'bundle_pt_membership', 'visit']))
                        <div class="md:col-span-2 mt-2 p-4 bg-gray-50 rounded-md border border-gray-200">
                            <h6 class="text-sm font-semibold text-heading mb-4 border-b border-gray-200 pb-2">Detail {{ $registration_type === 'visit' ? 'Kunjungan Harian' : 'Membership Gym' }}</h6>
                            <div class="grid gap-6 md:grid-cols-2">
                                <div class="md:col-span-2">
                                    <label for="gym_package_id" class="block mb-2.5 text-sm font-medium text-heading">Pilih Paket {{ $registration_type === 'visit' ? 'Visit' : 'Gym' }}</label>
                                    <select id="gym_package_id" wire:model.live="gym_package_id" class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2.5 shadow-xs">
                                        <option value="">-- Pilih Paket --</option>
                                        @foreach($this->gymPackages as $package)
                                            <option value="{{ $package->id }}">
                                                {{ $package->name }} (Rp {{ number_format($package->price, 0, ',', '.') }}) 
                                                @if($package->discount > 0) - Diskon Rp {{ number_format($package->discount, 0, ',', '.') }} @endif
                                            </option>
                                        @endforeach
                                    </select>
                                    @error('gym_package_id') <span data-validation-error role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                                </div>
                            </div>
                        </div>
                        @endif

                        @if(in_array($registration_type, ['pt', 'bundle_pt_membership']))
                        <div class="md:col-span-2 mt-2 p-4 bg-blue-50 rounded-md border border-blue-100">
                            <h6 class="text-sm font-semibold text-blue-800 mb-4 border-b border-blue-200 pb-2">Detail Personal Trainer (PT)</h6>
                            <div class="grid gap-6 md:grid-cols-2">
                                <div class="md:col-span-1">
                                    <label for="pt_package_id" class="block mb-2.5 text-sm font-medium text-heading">Pilih Paket Layanan PT</label>
                                    <select id="pt_package_id" wire:model.live="pt_package_id" class="bg-white border border-blue-300 text-blue-900 text-sm rounded-md focus:ring-blue-500 focus:border-blue-500 block w-full px-3 py-2.5 shadow-xs">
                                        <option value="">-- Pilih Paket PT --</option>
                                        @foreach($this->ptPackages as $package)
                                            <option value="{{ $package->id }}">
                                                {{ $package->name }} [{{ $package->pt_sessions }} Sesi] (Rp {{ number_format($package->price, 0, ',', '.') }})
                                            </option>
                                        @endforeach
                                    </select>
                                    @error('pt_package_id') <span data-validation-error role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                                </div>

                                <div class="md:col-span-1 grid grid-cols-2 gap-4">
                                    <div>
                                        <label for="total_sessions" class="block mb-2 text-sm font-medium text-heading">Sesi Awal</label>
                                        <input type="number" id="total_sessions" wire:model="total_sessions" class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2.5 shadow-xs">
                                        @error('total_sessions') <span data-validation-error role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                                    </div>
                                    <div>
                                        <label for="remaining_sessions" class="block mb-2 text-sm font-medium text-heading">Sisa Sesi</label>
                                        <input type="number" id="remaining_sessions" wire:model="remaining_sessions" class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2.5 shadow-xs">
                                        @error('remaining_sessions') <span data-validation-error role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                                    </div>
                                    <div>
                                        <label for="sesi_hangus" class="block mb-2 text-sm font-medium text-heading">Sesi Hangus</label>
                                        <input type="number" id="sesi_hangus" wire:model="sesi_hangus" class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2.5 shadow-xs">
                                        @error('sesi_hangus') <span data-validation-error role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                                    </div>
                                </div>

                                <div class="md:col-span-2">
                                    <label for="pt_id" class="block mb-2.5 text-sm font-medium text-heading">Pilih Personal Trainer</label>
                                    <select id="pt_id" wire:model.live="pt_id" class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2.5 shadow-xs">
                                        <option value="">-- Pilih Trainer --</option>
                                        @foreach($this->trainers as $trainer)
                                            <option value="{{ $trainer->id }}">{{ $trainer->name }}</option>
                                        @endforeach
                                    </select>
                                    @error('pt_id') <span data-validation-error role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                                </div>
                            </div>
                        </div>
                        @endif

                        <div class="md:col-span-2 mt-2 p-4 bg-gray-50 rounded-md border border-gray-200">
                            <h6 class="text-sm font-semibold text-heading mb-4 border-b border-gray-200 pb-2">Detail Petugas Internal</h6>
                            <div class="grid gap-6 md:grid-cols-2">
                                
                                <div class="col-span-2">
                                    <label for="admin_id" class="block mb-2.5 text-sm font-medium text-heading">Shift</label>
                                    <select id="admin_id" wire:model="admin_id" class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2.5 shadow-xs">
                                        <option value="">-- Pilih Shift --</option>
                                        @foreach($this->adminUsers as $admin)
                                            <option value="{{ $admin->id }}">{{ $admin->name }} ({{ $admin->assignedShift?->name }})</option>
                                        @endforeach
                                    </select>
                                    @error('admin_id') <span data-validation-error role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                                </div>

                                <div>
                                    <label for="follow_up_id" class="block mb-2.5 text-sm font-medium text-heading">Admin Follow Up</label>
                                    <select id="follow_up_id" wire:model="follow_up_id" @disabled($membership->isOperational()) class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2.5 shadow-xs">
                                        <option value="">-- Pilih Staff --</option>
                                        @foreach($this->followUpUsers as $staff)
                                            <option value="{{ $staff->id }}">{{ $staff->name }}</option>
                                        @endforeach
                                    </select>
                                    @error('follow_up_id') <span data-validation-error role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                                </div>

                                <div>
                                    <label for="follow_up_id_two" class="block mb-2.5 text-sm font-medium text-heading">Sales Follow Up</label>
                                    <select id="follow_up_id_two" wire:model="follow_up_id_two" @disabled($membership->isOperational()) class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2.5 shadow-xs">
                                        <option value="">-- Pilih Staff --</option>
                                        @foreach($this->followUpUsers as $staff)
                                            <option value="{{ $staff->id }}">{{ $staff->name }}</option>
                                        @endforeach
                                    </select>
                                    @error('follow_up_id_two') <span data-validation-error role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                                </div>

                            </div>
                        </div>

                        <div class="md:col-span-2 mt-2 p-4 bg-white shadow-xs rounded-md border border-default">
                            <h6 class="text-sm font-semibold text-heading mb-3 pb-2 border-b border-default-medium">Informasi Membership</h6>

                            <div class="grid gap-3 md:grid-cols-3 mb-4">
                                <div class="p-3 rounded-md border bg-blue-50 border-blue-200">
                                    <label for="normal_price_ref" class="block mb-1 text-xs font-medium text-blue-700">Harga Normal</label>
                                    <div class="flex items-center text-sm font-bold text-blue-900" x-data="{
                                        price: $wire.entangle('normal_price_ref').live,
                                        formatted: '',
                                        init() {
                                            this.formatValue(this.price);
                                            $watch('price', value => this.formatValue(value));
                                        },
                                        formatValue(value) {
                                            this.formatted = value === null || value === '' ? '' : new Intl.NumberFormat('id-ID').format(value.toString().replace(/\D/g, ''));
                                        },
                                        updateValue(event) {
                                            let raw = event.target.value.replace(/\D/g, '');
                                            this.price = raw;
                                            this.formatValue(raw);
                                        }
                                    }">
                                        <span class="mr-2">Rp</span>
                                        <input type="text" id="normal_price_ref" inputmode="numeric" x-model="formatted" @input="updateValue($event)" class="block w-full bg-white border border-blue-200 rounded-md px-2 py-1 text-sm font-semibold text-blue-900 focus:border-brand focus:ring-brand">
                                    </div>
                                    @error('normal_price_ref') <span data-validation-error role="alert" class="block mt-1 text-xs text-red-500">{{ $message }}</span> @enderror
                                </div>

                                <div class="p-3 rounded-md border bg-emerald-50 border-emerald-200">
                                    <label for="net_price_ref" class="block mb-1 text-xs font-medium text-emerald-700">Harga Net</label>
                                    <div class="flex items-center text-sm font-bold text-emerald-900" x-data="{
                                        price: $wire.entangle('net_price_ref').live,
                                        formatted: '',
                                        init() {
                                            this.formatValue(this.price);
                                            $watch('price', value => this.formatValue(value));
                                        },
                                        formatValue(value) {
                                            this.formatted = value === null || value === '' ? '' : new Intl.NumberFormat('id-ID').format(value.toString().replace(/\D/g, ''));
                                        },
                                        updateValue(event) {
                                            let raw = event.target.value.replace(/\D/g, '');
                                            this.price = raw;
                                            this.formatValue(raw);
                                        }
                                    }">
                                        <span class="mr-2">Rp</span>
                                        <input type="text" id="net_price_ref" inputmode="numeric" x-model="formatted" @input="updateValue($event)" class="block w-full bg-white border border-emerald-200 rounded-md px-2 py-1 text-sm font-semibold text-emerald-900 focus:border-brand focus:ring-brand">
                                    </div>
                                    @error('net_price_ref') <span data-validation-error role="alert" class="block mt-1 text-xs text-red-500">{{ $message }}</span> @enderror
                                </div>

                                <div class="p-3 rounded-md border bg-red-50 border-red-200">
                                    <label for="unrecommended_price_ref" class="block mb-1 text-xs font-medium text-red-700">Harga Tidak Disarankan</label>
                                    <div class="flex items-center text-sm font-bold text-red-900" x-data="{
                                        price: $wire.entangle('unrecommended_price_ref').live,
                                        formatted: '',
                                        init() {
                                            this.formatValue(this.price);
                                            $watch('price', value => this.formatValue(value));
                                        },
                                        formatValue(value) {
                                            this.formatted = value === null || value === '' ? '' : new Intl.NumberFormat('id-ID').format(value.toString().replace(/\D/g, ''));
                                        },
                                        updateValue(event) {
                                            let raw = event.target.value.replace(/\D/g, '');
                                            this.price = raw;
                                            this.formatValue(raw);
                                        }
                                    }">
                                        <span class="mr-2">Rp</span>
                                        <input type="text" id="unrecommended_price_ref" inputmode="numeric" x-model="formatted" @input="updateValue($event)" class="block w-full bg-white border border-red-200 rounded-md px-2 py-1 text-sm font-semibold text-red-900 focus:border-brand focus:ring-brand">
                                    </div>
                                    @error('unrecommended_price_ref') <span data-validation-error role="alert" class="block mt-1 text-xs text-red-500">{{ $message }}</span> @enderror
                                </div>
                            </div>

                            <div class="grid gap-4 md:grid-cols-3">
                                <div>
                                    <label class="block mb-1 text-sm font-medium text-heading">Status Pembayaran</label>
                                    <input type="text" readonly value="{{ $payment_type === 'paid' ? 'Lunas' : 'Cicilan (Partial)' }}" class="bg-gray-100 border border-default-medium text-heading text-sm rounded-md block w-full px-3 py-2 shadow-xs cursor-not-allowed">
                                </div>

                                <div>
                                    <label class="block mb-1 text-sm font-medium text-heading">Diskon Manual</label>
                                    <div x-data="{ 
                                        discount: $wire.entangle('manual_discount').live, 
                                        formatted: '',
                                        init() {
                                            this.formatValue(this.discount);
                                            $watch('discount', value => {
                                                this.formatValue(value);
                                            });
                                        },
                                        formatValue(value) {
                                            if (!value) {
                                                this.formatted = '';
                                                return;
                                            }
                                            let raw = value.toString().replace(/\D/g, '');
                                            this.formatted = new Intl.NumberFormat('id-ID').format(raw);
                                        },
                                        updateValue(event) {
                                            let raw = event.target.value.replace(/\D/g, '');
                                            this.discount = raw; 
                                            this.formatValue(raw);
                                        }
                                    }">
                                        <input type="text" 
                                            x-model="formatted" 
                                            @input="updateValue($event)"
                                            class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2 shadow-xs"
                                            placeholder="Diskon (Jika Ada)">
                                    </div>
                                    @error('manual_discount') <span data-validation-error role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                                </div>

                                <div>
                                    <label class="block mb-1 text-sm font-medium text-heading">Biaya Admin</label>
                                    <div x-data="{
                                        adminFee: $wire.entangle('admin_fee').live,
                                        formatted: '',
                                        init() {
                                            this.formatValue(this.adminFee);
                                            $watch('adminFee', value => this.formatValue(value));
                                        },
                                        formatValue(value) {
                                            this.formatted = value ? new Intl.NumberFormat('id-ID').format(value.toString().replace(/\D/g, '')) : '';
                                        },
                                        updateValue(event) {
                                            let raw = event.target.value.replace(/\D/g, '');
                                            this.adminFee = raw;
                                            this.formatValue(raw);
                                        }
                                    }">
                                        <input type="text" x-model="formatted" @input="updateValue($event)"
                                            class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2 shadow-xs"
                                            placeholder="Biaya Admin (Jika Ada)">
                                    </div>
                                    @error('admin_fee') <span data-validation-error role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                                </div>

                                <div>
                                    <label class="block mb-1 text-sm font-medium text-heading">Total Tagihan</label>
                                    <input type="text" readonly
                                        x-data="{ fmt(v) { return 'Rp ' + (v ? parseInt(v).toLocaleString('id-ID') : '0'); } }"
                                        x-effect="$el.value = fmt($wire.price_paid)"
                                        class="bg-gray-100 border border-default-medium text-heading text-sm rounded-md block w-full px-3 py-2 shadow-xs cursor-not-allowed"
                                    >
                                    @if($this->priceCategory)
                                        <div class="mt-1.5">
                                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[10px] font-semibold border {{ $this->priceCategory['class'] }}">
                                                {{ $this->priceCategory['label'] }}
                                            </span>
                                        </div>
                                    @endif
                                </div>

                                <div>
                                    <label class="block mb-1 text-sm font-medium text-heading">Total Terbayar</label>
                                    <input type="text" readonly
                                        x-data="{ fmt(v) { return 'Rp ' + (v ? parseInt(v).toLocaleString('id-ID') : '0'); } }"
                                        x-effect="$el.value = fmt($wire.amount_paid)"
                                        class="bg-gray-100 border border-default-medium text-heading text-sm rounded-md block w-full px-3 py-2 shadow-xs cursor-not-allowed"
                                    >
                                </div>
                            </div>
                        </div>

                        <div class="md:col-span-2 mt-2 p-4 bg-white shadow-xs rounded-md border border-default">
                            <h6 class="text-sm font-semibold text-heading mb-3 pb-2 border-b border-default-medium">Detail Transaksi</h6>
                            <div class="grid gap-4 md:grid-cols-3">
                                <div>
                                    <label class="block mb-1 text-sm font-medium text-heading">Paket Member</label>
                                    <textarea wire:model="package_name" rows="2" class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2 shadow-xs placeholder-gray-400" placeholder="Contoh: 1 BULAN, 6 + 2 BULAN, PT 20 SESI"></textarea>
                                    @error('package_name') <span data-validation-error role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                                </div>

                                <div>
                                    <label class="block mb-1 text-sm font-medium text-heading">Status</label>
                                    <textarea wire:model="transaction_type" rows="2" class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2 shadow-xs placeholder-gray-400" placeholder="Contoh: NEW MEMBER, NEW PT 20 SESI"></textarea>
                                    @error('transaction_type') <span data-validation-error role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                                </div>

                                <div>
                                    <label class="block mb-1 text-sm font-medium text-heading">Catatan</label>
                                    <textarea wire:model="notes" rows="2" class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2 shadow-xs placeholder-gray-400" placeholder="Catatan transaksi"></textarea>
                                    @error('notes') <span data-validation-error role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                                </div>
                            </div>
                        </div>

                        <div class="md:col-span-2 mt-2">
                            @if(count($transactions) > 0)
                                <div class="bg-white p-6 shadow-xs rounded-md border border-default space-y-6">
                                    <h6 class="text-lg font-semibold text-heading mb-2 pb-2 border-b border-default-medium">Data Transaksi (MembershipTransaction)</h6>

                                    <div class="space-y-4">
                                        <h6 class="text-sm font-semibold text-heading mb-4">Edit Transaksi</h6>
                                        @foreach($transactions as $index => $txn)
                                            <div wire:key="membership-transaction-{{ $txn['id'] }}" class="mb-6 p-4 bg-gray-50 rounded-md border border-gray-200 {{ $index > 0 ? 'mt-4' : '' }}">
                                                <div class="flex items-center justify-between mb-3">
                                                    <h6 class="text-sm font-semibold text-heading">
                                                        Transaksi #{{ $index + 1 }}
                                                        <span class="text-xs text-gray-500 font-normal ml-2">{{ $txn['invoice_number'] }}</span>
                                                    </h6>
                                                </div>
                                                
                                                <div class="grid gap-4 md:grid-cols-2">
                                                    <div>
                                                        <label class="block mb-1 text-sm font-medium text-heading">Status</label>
                                                        <input type="text" wire:model="transactions.{{ $index }}.transaction_type" class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2 shadow-xs">
                                                    </div>

                                                    <div>
                                                        <label class="block mb-1 text-sm font-medium text-heading">Jumlah (Rp)</label>
                                                        <div x-data="{
                                                            amount: $wire.entangle('transactions.{{ $index }}.amount').live,
                                                            formatted: '',
                                                            init() {
                                                                this.formatValue(this.amount);
                                                                $watch('amount', value => {
                                                                    this.formatValue(value);
                                                                });
                                                            },
                                                            formatValue(value) {
                                                                if (!value) {
                                                                    this.formatted = '';
                                                                    return;
                                                                }
                                                                let raw = value.toString().replace(/\D/g, '');
                                                                this.formatted = new Intl.NumberFormat('id-ID').format(raw);
                                                            },
                                                            updateValue(event) {
                                                                let raw = event.target.value.replace(/\D/g, '');
                                                                this.amount = raw;
                                                                this.formatValue(raw);
                                                            }
                                                        }">
                                                            <input type="text"
                                                                x-model="formatted"
                                                                @input="updateValue($event)"
                                                                class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2 shadow-xs"
                                                                placeholder="Jumlah pembayaran">
                                                        </div>
                                                    </div>

                                                    <div>
                                                        <label class="block mb-1 text-sm font-medium text-heading">Metode Pembayaran</label>
                                                        <select wire:model.live="transactions.{{ $index }}.payment_method" @disabled($membership->isOperational()) class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2 shadow-xs">
                                                            @if($membership->isOperational())<option value="operasional">Operasional</option>@endif
                                                            <option value="cash">💵 Cash / Tunai</option>
                                                            <option value="transfer">🏦 Transfer Bank</option>
                                                            <option value="qris">📱 QRIS</option>
                                                            <option value="debit">💳 Debit</option>
                                                        </select>
                                                    </div>

                                                    @if(!in_array($txn['payment_method'], ['cash', 'operasional'], true))
                                                        @php
                                                            $existingProofPath = $txn['payment_proof_path'] ?? null;
                                                            $proofIsRequired = ($txn['original_payment_method'] ?? null) !== $txn['payment_method'];
                                                        @endphp
                                                        <div class="md:col-span-2">
                                                            <x-payment-proof-upload
                                                                wire:key="transaction-payment-proof-{{ $txn['id'] }}-{{ $txn['payment_method'] }}"
                                                                model="transaction_payment_proofs.{{ $index }}"
                                                                error-key="transaction_payment_proofs.{{ $index }}"
                                                                :proof="$transaction_payment_proofs[$index] ?? null"
                                                                :existing-url="$existingProofPath ? asset('storage/'.$existingProofPath) : null"
                                                                :required="$proofIsRequired"
                                                                label="Bukti Pembayaran {{ strtoupper($txn['payment_method']) }}"
                                                            />
                                                            @if(! $existingProofPath && ! $proofIsRequired)
                                                                <p class="mt-2 text-xs text-amber-700">Transaksi lama ini belum memiliki bukti. Anda dapat menambahkannya tanpa diwajibkan.</p>
                                                            @endif
                                                        </div>
                                                    @endif

                                                    <div>
                                                        <label class="block mb-1 text-sm font-medium text-heading">Tanggal Pembayaran</label>
                                                        <input type="date" wire:model="transactions.{{ $index }}.payment_date" class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2 shadow-xs">
                                                    </div>

                                                    <div class="md:col-span-2">
                                                        <label class="block mb-1 text-sm font-medium text-heading">Catatan</label>
                                                        <textarea wire:model="transactions.{{ $index }}.notes" rows="2" class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2 shadow-xs placeholder-gray-400" placeholder="Catatan transaksi"></textarea>
                                                    </div>
                                                </div>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            @else
                                <div class="bg-white p-6 shadow-xs rounded-md border border-default text-center py-8 text-gray-400">
                                    Belum ada data transaksi untuk membership ini.
                                </div>
                            @endif
                        </div>

                    @else
                        <div class="md:col-span-2 text-center py-8 text-gray-400 border border-dashed border-gray-300 rounded-md mt-4">
                            Silakan pilih jenis pendaftaran di atas untuk menampilkan form detail.
                        </div>
                    @endif

                </div>

                <div class="mb-6">
                    <x-membership-waiver-form :members="$this->waiverMembers" :records="$waiverRecords" />
                </div>

                @if($membership->holds()->exists())
                    <section class="mb-6 rounded-md border border-default-medium p-4 text-sm text-body">
                        <h2 class="mb-3 font-semibold text-heading">Riwayat Hold PT (tidak dapat diedit)</h2>
                        @foreach($membership->holds()->with('transactions')->orderBy('id')->get() as $hold)
                            <div wire:key="membership-hold-{{ $hold->id }}" class="mb-3">
                                <x-membership-hold-description :hold="$hold" />
                                @foreach($hold->transactions as $transaction)
                                    <a wire:key="hold-transaction-{{ $transaction->id }}" href="{{ route('admin.penjualan.invoice', $transaction) }}" class="mt-1 block text-fg-brand">{{ $transaction->invoice_number }} · {{ strtoupper($transaction->payment_method) }} · Rp {{ number_format($transaction->amount, 0, ',', '.') }}</a>
                                @endforeach
                            </div>
                        @endforeach
                    </section>
                @endif

                <div class="pt-4 border-t border-default-medium space-y-3">
                    <button
                        type="submit"
                        class="w-full text-center text-white bg-brand hover:bg-brand-strong focus:ring-4 focus:ring-brand-medium font-medium rounded-md text-sm px-4 py-3 transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
                        wire:loading.attr="disabled"
                    >
                        <span wire:loading.remove>Simpan Perubahan</span>
                        <span wire:loading>Memproses...</span>
                    </button>

                    @if($redirectTo && $redirectId)
                        <a href="{{ route($redirectTo, ['user' => $redirectId]) }}" wire:navigate class="block w-full text-center text-body bg-white border border-default-medium hover:bg-gray-50 focus:ring-4 focus:ring-gray-100 font-medium rounded-md text-sm px-4 py-3 transition-colors">
                            Batal
                        </a>
                    @else
                        <a href="{{ route('admin.riwayat.index') }}" wire:navigate class="block w-full text-center text-body bg-white border border-default-medium hover:bg-gray-50 focus:ring-4 focus:ring-gray-100 font-medium rounded-md text-sm px-4 py-3 transition-colors">
                            Batal
                        </a>
                    @endif
                </div>
            </form>
        </div>
    </div>
</div>

@script
<script>
    $wire.interceptMessage('save', ({ onSuccess }) => {
        onSuccess(({ onRender }) => {
            onRender(() => {
                const error = Array.from($wire.$el.querySelectorAll('[data-validation-error], [role="alert"]'))
                    .find((element) => element.getClientRects().length > 0);

                if (!error) {
                    return;
                }

                error.setAttribute('tabindex', '-1');
                error.focus({ preventScroll: true });
                error.scrollIntoView({
                    behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth',
                    block: 'center',
                });
            });
        });
    });
</script>
@endscript
