<?php

namespace App\Livewire\Admin; 

use App\Actions\StoreCompressedPaymentProof;
use App\Actions\StoreMembershipWaivers;
use App\Actions\StoreCompressedProfilePhoto;
use App\Livewire\Concerns\HandlesRequiredMemberProfilePhotos;
use Livewire\Component;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Computed;
use App\Models\User;
use App\Models\GymPackage;
use App\Models\Membership as MembershipModel;
use App\Models\MembershipTransaction;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Database\Eloquent\Collection;
use Livewire\WithFileUploads;

new #[Layout('layouts::admin')] class extends Component
{
    use HandlesRequiredMemberProfilePhotos;
    use \App\Livewire\Concerns\SelectsRenewalMemberships;
    use \App\Livewire\Concerns\ChecksSelectedPackageAvailability;
    use \App\Livewire\Concerns\HasMembershipAddon;
    use \App\Livewire\Concerns\ReportsMembershipValidation;
    use \App\Livewire\Concerns\CalculatesMembershipDates;
    use WithFileUploads;

    #[\Livewire\Attributes\Locked]
    public $selectedUsers;

    /** @var array<int, array{accepted?: bool, signature?: string|null}> */
    public array $waivers = [];
    public $mainUser; 

    // --- FORM INPUTS ---
    public $registration_type = '';
    public $is_renewal = null;
    
    // Gym Input
    public $gym_package_id = '';
    public $membership_end_date = '';
    
    // PT Input
    public $pt_package_id = ''; 
    public $pt_id = null;
    public $pt_end_date = '';

    // General Input
    public $start_date = '';
    public $is_active = true; // Status aktif/tidak aktif membership

    // Kalkulasi Harga
    public $base_price = 0;
    public $manual_discount = 0;
    public $discount_applied = 0; 
    public $admin_fee = 0;
    public $price_paid = 0; // Total Tagihan Akhir
    public $calculated_total_sessions = 0;

    // Pembayaran & Transaksi
    public $payment_type = 'paid'; // 'paid' (Lunas) atau 'partial' (Nyicil)
    public $amount_paid = 0; // Uang yang dibayar SEKARANG
    public $payment_method = 'cash';
    public string $operational_reason = '';
    #[\Livewire\Attributes\Locked]
    public string $operational_submission_token = '';
    public $payment_proof;
    public $payment_date = '';
    public $transaction_type = '';
    public $package_name = '';
    public $notes = '';
    public ?string $pt_trial_interest = null;

    public $admin_id = '';
    public $follow_up_id = '';
    public $follow_up_id_two = '';

    // Split Payment
    public $is_split_payment = false;
    public $split_cash = '';
    public $split_transfer = '';
    public $split_qris = '';
    public $split_debit = '';
    public $split_payment_proofs = [
        'transfer' => null,
        'qris' => null,
        'debit' => null,
    ];

    public function updatedPaymentMethod(): void
    {
        if ($this->payment_method === 'operasional') {
            $this->payment_type = 'paid';
            $this->is_split_payment = false;
            $this->follow_up_id = null;
            $this->follow_up_id_two = null;
            $this->reset('split_payment_proofs');
            $this->resetValidation(['follow_up_id', 'follow_up_id_two']);
            $this->calculateTotal();
        }
        $this->reset('payment_proof');
        $this->resetValidation('payment_proof');
    }

    public function updatedIsSplitPayment(): void
    {
        $this->reset('payment_proof', 'split_payment_proofs');
        $this->resetValidation();
    }

    private function paymentProofRules(bool $required = true): array
    {
        return [
            $required ? 'required' : 'nullable',
            'image',
            'mimes:jpg,jpeg,png,webp',
            'extensions:jpg,jpeg,png,webp',
            'max:10240',
        ];
    }

    protected function memberProfileUsers(): Collection
    {
        return $this->selectedUsers;
    }

    public function mount()
    {
        $this->operational_submission_token = (string) \Illuminate\Support\Str::uuid();
        $userIds = request()->query('users', []);

        if (empty($userIds) || !is_array($userIds)) {
            session()->flash('error', 'Data user tidak valid atau kosong.');
            return redirect()->route('admin.membership.gabung');
        }

        $this->selectedUsers = User::whereIn('id', $userIds)->get();

        if ($this->selectedUsers->isEmpty()) {
            session()->flash('error', 'Data user tidak ditemukan.');
            return redirect()->route('admin.membership.gabung');
        }

        $this->mainUser = $this->selectedUsers->first();
        
        $this->start_date = now()->format('Y-m-d');
        $this->payment_date = now()->format('Y-m-d');
        
        $this->calculateTotal();
    }

    private function hasActiveOrPendingMembership($userId)
    {
        return User::find($userId)->memberships()
            ->whereIn('status', ['active', 'pending'])
            ->exists();
    }

    #[Computed]
    public function adminUsers()
    {
        // Sesuaikan 'admin', 'kasir' dengan role yang ada di sistemmu
        return User::with('assignedShift')->whereIn('role', ['kasir_gym'])->where('is_active', true)->get();
    }

    #[Computed]
    public function followUpUsers()
    {
        // Sesuaikan dengan role staff follow up di sistemmu
        return User::whereIn('role', ['pt', 'kasir_gym', 'sales'])->where('is_active', true)->get();
    }

    #[Computed]
    public function gymPackages()
    {
        $jumlahUser = $this->selectedUsers->count();
        
        if ($this->registration_type === 'visit') {
            $query = GymPackage::availableNow()->where('is_active', true)->where('type', 'visit');
        } else {
            $query = GymPackage::availableNow()->where('is_active', true)->where('type', 'gym');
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
        $query = GymPackage::availableNow()->where('is_active', true)->where('type', 'pt');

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

    public function updated($property)
    {
        if ($property === 'admin_fee' && blank($this->admin_fee)) {
            $this->admin_fee = 0;
        }

        if ($property === 'registration_type') {
            $this->pt_package_id = '';
            $this->pt_id = null;
            $this->gym_package_id = '';
            
            if ($this->registration_type === 'visit') {
                $this->payment_type = 'paid'; // Visit wajib lunas
            }
        }

        if (in_array($property, ['registration_type', 'gym_package_id', 'pt_package_id', 'manual_discount', 'admin_fee'])) {
            $this->calculateTotal();
        }

        if (in_array($property, ['registration_type', 'gym_package_id', 'pt_package_id', 'start_date', 'is_active', 'payment_type'], true)) {
            $this->syncMembershipDates();
        }

        if ($property === 'payment_type') {
            if ($this->payment_type === 'paid') {
                $this->amount_paid = $this->price_paid;
            } else {
                $this->amount_paid = '';
                $this->is_active = false;
                $this->start_date = null;
                $this->membership_end_date = null;
                $this->pt_end_date = null;
            }
        }

        if ($property === 'is_active') {
            if ($this->payment_method === 'operasional') {
                if (!$this->is_active) {
                    $this->start_date = null;
                    $this->membership_end_date = null;
                    $this->pt_end_date = null;
                }
                return;
            }
            if ($this->payment_type === 'partial') {
                $this->is_active = false;
                session()->flash('warning', 'Status keanggotaan tidak dapat diaktifkan karena tipe pembayaran masih cicilan. Silakan lunasi terlebih dahulu.');
                return;
            }
            if (!$this->is_active) {
                $this->payment_type = 'partial';
                $this->amount_paid = '';
                $this->start_date = null;
                $this->membership_end_date = null;
                $this->pt_end_date = null;
            }
        }
    }

    public function calculateTotal()
    {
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
                // Visit dihitung per orang, Gym paket (single/couple) harganya sudah pas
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

        // Auto isi jumlah bayar jika lunas
        if ($this->payment_type === 'paid') {
            $this->amount_paid = $this->price_paid;
        }
    }

    public function getFormattedDate($date)
    {
        if (\Illuminate\Support\Facades\Validator::make(['date' => $date], ['date' => 'required|date_format:Y-m-d'])->fails()) {
            return '';
        }
        Carbon::setLocale('id');
        return Carbon::parse($date)->translatedFormat('l, d F Y');
    }

    public function save(
        StoreCompressedProfilePhoto $storeCompressedProfilePhoto,
        StoreCompressedPaymentProof $storeCompressedPaymentProof,
    )
    {
        if (! $this->renewalSelectionReady((bool) $this->is_renewal)) {
            return;
        }
        if ($this->requiresPtOnboarding) {
            $this->pt_id = null;
        }
        $this->validateMembershipDates();
        $this->validateSelectedPackageAvailability();
        $addonInput = $this->validatedAddon();

        if ($this->payment_method === 'operasional') {
            $input = collect($this->all())->only([
                'registration_type', 'is_active', 'is_renewal', 'start_date', 'membership_end_date', 'pt_end_date',
                'gym_package_id', 'pt_package_id', 'pt_id', 'admin_id', 'manual_discount', 'admin_fee',
                'payment_date', 'transaction_type', 'package_name', 'notes', 'pt_trial_interest',
                'payment_type', 'is_split_payment',
                'has_addon', 'addon_name', 'addon_duration_months', 'addon_duration_weeks', 'addon_duration_days',
            ])->map(fn ($value) => $value === '' ? null : $value)->all();
            $input['user_ids'] = $this->selectedUsers->modelKeys();
            $input['renewal_selected_ids'] = $this->confirmedRenewalIds;
            $input['renewal_candidate_ids'] = $this->renewalCandidateIds;
            $input['reason'] = $this->operational_reason;
            $input['submission_token'] = $this->operational_submission_token;
            $approval = app(\App\Actions\MembershipOperationalApproval::class)->submit(auth()->user(), $input, $this->waivers, $this->memberPhotos);
            session()->flash('success', $approval->status === 'approved' ? 'Membership Operasional disetujui dan dicatat.' : 'Pengajuan menunggu persetujuan admin. Membership belum dapat digunakan.');
            return $this->redirectRoute('admin.riwayat.index', navigate: true);
        }
        $this->validateRequiredMemberProfilePhotos();
        $validatedWaivers = app(StoreMembershipWaivers::class)->validate($this->selectedUsers, $this->waivers, required: true);

        $this->admin_fee = blank($this->admin_fee) ? 0 : $this->admin_fee;

        if (!$this->registration_type) {
            throw \Illuminate\Validation\ValidationException::withMessages(['registration_type' => 'Pilih jenis pendaftaran terlebih dahulu.']);
        }

        if ($this->registration_type === 'visit' && $this->selectedUsers->count() > 1) {
            throw \Illuminate\Validation\ValidationException::withMessages(['registration_type' => 'Paket Visit / Harian hanya dapat didaftarkan untuk 1 orang per transaksi.']);
        }

        $rules = [
            'registration_type' => 'required|in:membership,pt,bundle_pt_membership,visit',
            'is_renewal' => ['required', 'boolean'],
            'start_date' => $this->is_active ? 'required|date' : 'nullable|date',
            'payment_type' => 'required|in:paid,partial',
            'payment_date' => 'required|date',
            'transaction_type' => 'required|string',
            'package_name' => 'required|string',
            'notes' => 'required|string',
            'pt_trial_interest' => ['required', \Illuminate\Validation\Rule::in(array_keys(MembershipModel::PT_TRIAL_INTEREST_OPTIONS))],
            'admin_id' => 'required|exists:users,id',
            'follow_up_id' => 'required|exists:users,id',
            'follow_up_id_two' => 'required|exists:users,id',
            'is_active' => 'required|boolean',
            'manual_discount' => 'nullable|numeric|min:0|max:' . $this->base_price,
            'admin_fee' => 'nullable|numeric|min:0',
        ];

        $messages = [
            'is_renewal.required' => 'Pilih Renewal atau Tidak Renewal.',
            'is_renewal.boolean' => 'Pilih Renewal atau Tidak Renewal.',
            'pt_trial_interest.required' => 'Pilih minat program personal trainer atau trial.',
            'pt_trial_interest.in' => 'Pilih Iya, Tidak, atau Mungkin nanti.',
            'amount_paid.max' => 'Nominal cicilan tidak boleh lebih atau sama dengan total tagihan.',
            'amount_paid.min' => 'Nominal cicilan harus lebih dari 0.',
            'manual_discount.max' => 'Diskon tidak boleh melebihi total harga paket.',
        ];

        if (! $this->is_split_payment) {
            $rules['payment_method'] = 'required|in:cash,transfer,qris,debit';

            if ($this->payment_method !== 'cash') {
                $rules['payment_proof'] = $this->paymentProofRules();
                $messages['payment_proof.required'] = 'Bukti pembayaran wajib diunggah untuk metode non-Cash.';
            }
        } else {
            foreach (['transfer', 'qris', 'debit'] as $method) {
                if ((int) $this->{'split_'.$method} > 0) {
                    $rules['split_payment_proofs.'.$method] = $this->paymentProofRules();
                    $messages['split_payment_proofs.'.$method.'.required'] = 'Bukti pembayaran '.strtoupper($method).' wajib diunggah.';
                }
            }
        }

        // Validasi Nominal Nyicil
        if ($this->payment_type === 'partial') {
            $rules['amount_paid'] = 'required|numeric|min:1|max:' . ($this->price_paid - 1);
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

        $this->validate($rules, array_replace($messages, \App\MembershipFormValidation::messages()));

        // Validasi Split Payment
        if ($this->is_split_payment) {
            $splitTotal = (int) $this->split_cash + (int) $this->split_transfer + (int) $this->split_qris + (int) $this->split_debit;
            $expectedTotal = $this->payment_type === 'paid' ? (int) $this->price_paid : (int) $this->amount_paid;

            if ($splitTotal <= 0) {
                throw \Illuminate\Validation\ValidationException::withMessages(['split_payment' => 'Minimal salah satu metode split payment harus diisi.']);
            }

            if ($splitTotal != $expectedTotal) {
                throw \Illuminate\Validation\ValidationException::withMessages(['split_payment' => 'Total split payment (Rp ' . number_format($splitTotal, 0, ',', '.') . ') harus sama dengan nominal yang dibayar (Rp ' . number_format($expectedTotal, 0, ',', '.') . ').']);
            }
        }

        $this->calculateTotal();

        if ($this->payment_type === 'partial') {
            $this->is_active = false;
        }

        // Nominal aktual yang dibayarkan saat ini
        $actualAmountPaid = $this->payment_type === 'paid' ? $this->price_paid : $this->amount_paid;

        // Ambil package data berdasarkan tipe registrasi
        $pkt = null;
        if (in_array($this->registration_type, ['membership', 'bundle_pt_membership', 'visit']) && $this->gym_package_id) {
            $pkt = GymPackage::find($this->gym_package_id);
        } elseif ($this->registration_type === 'pt' && $this->pt_package_id) {
            $pkt = GymPackage::find($this->pt_package_id);
        }

        $shiftSnapshot = User::find($this->admin_id)?->shiftSnapshot();
        $storedProofPaths = [];
        $storedProfilePhotoPaths = [];
        $storedWaiverPaths = [];

        // 👇 MULAI DATABASE TRANSACTION DI SINI 👇
        try {
            DB::beginTransaction();

            app(\App\Actions\LinkMembershipRenewal::class)->lockMembers($this->selectedUsers->modelKeys());
            $this->validateRenewalSelectionForSave((bool) $this->is_renewal);

            $storedProfilePhotoPaths = $this->storeRequiredMemberProfilePhotos($storeCompressedProfilePhoto);

            // 1. BUAT KONTRAK MEMBERSHIP
            $membership = MembershipModel::create([
                'gym_package_name_snapshot' => in_array($this->registration_type, ['membership', 'visit', 'bundle_pt_membership'], true) ? GymPackage::find($this->gym_package_id)?->name : null,
                'pt_package_name_snapshot' => in_array($this->registration_type, ['pt', 'bundle_pt_membership'], true) ? GymPackage::find($this->pt_package_id)?->name : null,
                'user_id' => $this->mainUser->id, 
                'type' => $this->registration_type,
                'is_renewal' => $this->is_renewal,
                
                'gym_package_id' => in_array($this->registration_type, ['membership', 'bundle_pt_membership', 'visit']) ? $this->gym_package_id : null,
                'pt_package_id' => in_array($this->registration_type, ['pt', 'bundle_pt_membership']) ? $this->pt_package_id : null,
                'pt_id' => in_array($this->registration_type, ['pt', 'bundle_pt_membership']) ? (($this->pt_id && $this->pt_id !== '') ? $this->pt_id : null) : null,
                'admin_id' => $this->admin_id,
                'follow_up_id' => $this->follow_up_id ?: null,
                'follow_up_id_two' => $this->follow_up_id_two ?: null,
                'base_price' => $this->base_price,
                'discount_applied' => $this->discount_applied,
                'admin_fee' => $this->admin_fee,
                'normal_price' => $pkt?->normal_price,
                'net_price' => $pkt?->net_price,
                'unrecommended_price' => $pkt?->unrecommended_price,
                'price_paid' => $this->price_paid, 
                
                'total_paid' => $actualAmountPaid, 
                'payment_status' => $this->payment_type, 
                
                'total_sessions' => in_array($this->registration_type, ['pt', 'bundle_pt_membership']) ? $this->calculated_total_sessions : null,
                'remaining_sessions' => in_array($this->registration_type, ['pt', 'bundle_pt_membership']) ? $this->calculated_total_sessions : null,
                
                'start_date' => $this->payment_type === 'paid' ? $this->start_date : null,
                'membership_end_date' => $this->payment_type === 'paid' && in_array($this->registration_type, ['membership', 'bundle_pt_membership', 'visit']) ? $this->membership_end_date : null,
                'pt_end_date' => $this->payment_type === 'paid' && in_array($this->registration_type, ['pt', 'bundle_pt_membership']) ? $this->pt_end_date : null,
                
                'status' => $this->payment_type === 'paid' ? 'active' : 'pending',
                'is_active' => $this->payment_type === 'paid' ? $this->is_active : false,
                'notes' => $this->notes,
                'pt_trial_interest' => $this->pt_trial_interest ?: null,
                'transaction_type' => $this->transaction_type,
                'package_name' => $this->package_name,
            ]);

            $membership->members()->attach($this->selectedUsers->pluck('id')->toArray());
            app(\App\Actions\LinkMembershipRenewal::class)->execute($membership, $this->selectedUsers->modelKeys(), $this->confirmedRenewalIds, $this->renewalCandidateIds);
            app(\App\Actions\MembershipAddonApproval::class)->submit($membership, $addonInput, Auth::id());
            $storedWaiverPaths = app(StoreMembershipWaivers::class)->execute($membership, $validatedWaivers, Auth::id());

            // 2. CATAT TRANSAKSI KEUANGAN KASIR
            $packageNameStr = 'Paket Custom';
            if ($this->registration_type === 'visit') $packageNameStr = 'Visit Harian';
            elseif ($this->gym_package_id) $packageNameStr = GymPackage::find($this->gym_package_id)->name ?? 'Paket Gym';
            elseif ($this->pt_package_id) $packageNameStr = GymPackage::find($this->pt_package_id)->name ?? 'Paket PT';

            if ($this->is_split_payment) {
                $splitMethods = [
                    'cash' => (int) $this->split_cash,
                    'transfer' => (int) $this->split_transfer,
                    'qris' => (int) $this->split_qris,
                    'debit' => (int) $this->split_debit,
                ];

                foreach ($splitMethods as $method => $amount) {
                    if ($amount > 0) {
                        $paymentProofPath = null;

                        if ($method !== 'cash') {
                            $paymentProofPath = $storeCompressedPaymentProof->execute($this->split_payment_proofs[$method]);
                            $storedProofPaths[] = $paymentProofPath;
                        }

                        MembershipTransaction::create([
                            'invoice_number' => 'INV-' . date('Ymd') . '-' . strtoupper(uniqid()),
                            'membership_id' => $membership->id,
                            'user_id' => $this->mainUser->id,
                            'admin_id' => $this->admin_id,
                            'shift' => $shiftSnapshot,
                            'follow_up_id' => $this->follow_up_id ?: null,
                            'follow_up_id_two' => $this->follow_up_id_two ?: null,
                            'transaction_type' => $this->transaction_type,
                            'package_name' => $this->package_name,
                            'amount' => $amount,
                            'payment_method' => $method,
                            'payment_proof_path' => $paymentProofPath,
                            'payment_date' => $this->payment_date,
                            'start_date' => $this->start_date,
                            'end_date' => in_array($this->registration_type, ['pt']) ? $this->pt_end_date : $this->membership_end_date,
                            'notes' => $this->notes,
                        ]);
                    }
                }
            } else {
                $paymentProofPath = null;

                if ($this->payment_method !== 'cash') {
                    $paymentProofPath = $storeCompressedPaymentProof->execute($this->payment_proof);
                    $storedProofPaths[] = $paymentProofPath;
                }

                MembershipTransaction::create([
                    'invoice_number' => 'INV-' . date('Ymd') . '-' . strtoupper(uniqid()),
                    'membership_id' => $membership->id,
                    'user_id' => $this->mainUser->id,
                    'admin_id' => $this->admin_id,
                    'shift' => $shiftSnapshot,
                    'follow_up_id' => $this->follow_up_id ?: null,
                    'follow_up_id_two' => $this->follow_up_id_two ?: null,
                    'transaction_type' => $this->transaction_type,
                    'package_name' => $this->package_name,
                    'amount' => $actualAmountPaid,
                    'payment_method' => $this->payment_method,
                    'payment_proof_path' => $paymentProofPath,
                    'payment_date' => $this->payment_date,
                    'start_date' => $this->start_date,
                    'end_date' => in_array($this->registration_type, ['pt']) ? $this->pt_end_date : $this->membership_end_date,
                    'notes' => $this->notes,
                ]);
            }

            // Jika semua berhasil, simpan permanen ke database
            DB::commit();

            session()->flash('success', 'Transaksi berhasil disimpan dan uang masuk sudah dicatat.');
            $route = auth()->user()->can('access-gym-management-pages') ? 'admin.penjualan.index' : 'admin.riwayat.index';

            return $this->redirectRoute($route, navigate: true);

        } catch (\Throwable $e) {
            // Jika ada gagal/error/putus di tengah jalan, batalkan semua insert data
            DB::rollBack();
            Storage::disk('public')->delete($storedProofPaths);
            Storage::disk('public')->delete($storedProfilePhotoPaths);
            Storage::disk('local')->delete($storedWaiverPaths);
            
            // Tampilkan pesan error ke layar agar kasir tahu
            if ($e instanceof \Illuminate\Validation\ValidationException) {
                throw $e;
            }
            session()->flash('error', 'Terjadi kesalahan sistem saat memproses transaksi: ' . $e->getMessage());
            return;
        }
    }
}
?>

<div>
    {{-- Container Fixed di Pojok Kanan Atas --}}
    <div class="fixed top-4 right-4 z-50 flex flex-col gap-3 w-full max-w-sm">
        
        {{-- Error Toast --}}
        @if (session()->has('error'))
            <div x-data="{ show: true }" x-show="show" 
                x-transition:enter="transition ease-out duration-300" 
                x-transition:enter-start="opacity-0 translate-y-[-1rem]" 
                x-transition:enter-end="opacity-100 translate-y-0" 
                x-transition:leave="transition ease-in duration-200" 
                x-transition:leave-start="opacity-100 translate-y-0" 
                x-transition:leave-end="opacity-0 translate-y-[-1rem]"
                class="flex items-center p-4 text-sm text-red-800 rounded-lg bg-red-50 border border-red-200 shadow-lg">
                
                <svg class="flex-shrink-0 w-5 h-5 me-2 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                
                <span class="flex-1">{{ session('error') }}</span>
                
                <button type="button" @click="show = false" class="ms-3 -mx-1.5 -my-1.5 text-red-500 hover:text-red-900 rounded-lg focus:ring-2 focus:ring-red-400 p-1.5 inline-flex items-center justify-center h-8 w-8">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                </button>
            </div>
        @endif

        {{-- Warning Toast --}}
        @if (session()->has('warning'))
            <div x-data="{ show: true }" x-show="show" 
                x-transition:enter="transition ease-out duration-300" 
                x-transition:enter-start="opacity-0 translate-y-[-1rem]" 
                x-transition:enter-end="opacity-100 translate-y-0" 
                x-transition:leave="transition ease-in duration-200" 
                x-transition:leave-start="opacity-100 translate-y-0" 
                x-transition:leave-end="opacity-0 translate-y-[-1rem]"
                class="flex items-center p-4 text-sm text-orange-800 rounded-lg bg-orange-50 border border-orange-200 shadow-lg">
                
                <svg class="flex-shrink-0 w-5 h-5 me-2 text-orange-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>
                
                <span class="flex-1">{{ session('warning') }}</span>
                
                <button type="button" @click="show = false" class="ms-3 -mx-1.5 -my-1.5 text-orange-500 hover:text-orange-900 rounded-lg focus:ring-2 focus:ring-orange-400 p-1.5 inline-flex items-center justify-center h-8 w-8">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                </button>
            </div>
        @endif

        {{-- Success Toast --}}
        @if (session()->has('success'))
            <div x-data="{ show: true }" x-init="setTimeout(() => show = false, 6000)" x-show="show" 
                x-transition:enter="transition ease-out duration-300" 
                x-transition:enter-start="opacity-0 translate-y-[-1rem]" 
                x-transition:enter-end="opacity-100 translate-y-0" 
                x-transition:leave="transition ease-in duration-200" 
                x-transition:leave-start="opacity-100 translate-y-0" 
                x-transition:leave-end="opacity-0 translate-y-[-1rem]"
                class="flex items-center p-4 text-sm text-green-800 rounded-lg bg-green-50 border border-green-200 shadow-lg">
                
                <svg class="flex-shrink-0 w-5 h-5 me-2 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                
                <span class="flex-1">{{ session('success') }}</span>
                
                <button type="button" @click="show = false" class="ms-3 -mx-1.5 -my-1.5 text-green-500 hover:text-green-900 rounded-lg focus:ring-2 focus:ring-green-400 p-1.5 inline-flex items-center justify-center h-8 w-8">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                </button>
            </div>
        @endif

    </div>
    <div class="mb-6 flex items-end gap-2">
        <a href="{{ route(auth()->user()->can('access-gym-management-pages') ? 'admin.akun.member.index' : 'admin.riwayat.index') }}" wire:navigate class="p-2 bg-white border border-default rounded-md hover:bg-gray-50 text-gray-600 transition-colors">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m15 18-6-6 6-6"/></svg>
        </a>
        <div>
            <h5 class="text-xl font-semibold text-heading mb-2">Pendaftaran & Transaksi Kasir</h5>
            <p class="text-body text-sm">Pilih jenis program, tentukan durasi, dan catat pembayaran.</p>
        </div>
    </div>

    <form wire:submit="save" novalidate x-data="membershipFormValidation" x-on:membership-form-invalid.window="showErrors($event.detail.fields)" class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <x-membership-validation-summary :members="$selectedUsers" />
        <p class="lg:col-span-3 text-sm text-body">Isian bertanda <span class="font-bold text-red-600">*</span> wajib diisi. Jika belum lengkap, periksa pesan pada formulir.</p>
        
        {{-- KOLOM KIRI: Form Input --}}
        <div class="lg:col-span-2 space-y-6">
            
            <x-member-profile-photo-requirements :members="$selectedUsers" :photos="$memberPhotos" />

            <div class="bg-white p-6 shadow-xs rounded-md border border-default">
                
                <div class="grid gap-6 mb-6 md:grid-cols-2">
                    
                    {{-- 1. PILIH JENIS PENDAFTARAN UTAMA --}}
                    <div class="md:col-span-2 pb-4 border-b border-default-medium">
                        <label for="registration_type" class="block mb-2.5 text-sm font-semibold text-brand-strong">Pilih Jenis Pendaftaran <span class="text-red-600">*</span></label>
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
                        <fieldset class="mt-3">
                            <legend class="mb-2 text-sm font-medium text-heading">Status Renewal <span class="text-red-500">*</span></legend>
                            <div class="flex gap-6">
                                <label class="flex items-center gap-2 text-sm text-heading">
                                    <input type="radio" name="is_renewal" wire:model.live="is_renewal" value="1" required class="text-brand focus:ring-brand w-4 h-4">
                                    Renewal
                                </label>
                                <label class="flex items-center gap-2 text-sm text-heading">
                                    <input type="radio" name="is_renewal" wire:model.live="is_renewal" value="0" required class="text-brand focus:ring-brand w-4 h-4">
                                    Tidak Renewal
                                </label>
                            </div>
                        </fieldset>
                        @error('is_renewal') <p role="alert" class="mt-1 text-xs text-red-500">{{ $message }}</p> @enderror

                        @error('registration_type') <span role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                    </div>

                    @if($registration_type)
                        @if(in_array($registration_type, ['pt', 'bundle_pt_membership']))
                        <div class="md:col-span-2 mt-2 p-4 bg-blue-50 rounded-md border border-blue-100">
                            <h6 class="text-sm font-semibold text-blue-800 mb-4 border-b border-blue-200 pb-2">Detail Personal Trainer (PT)</h6>
                            <div class="grid gap-6 md:grid-cols-2">
                                <div class="md:col-span-2">
                                    <label for="pt_package_id" class="block mb-2.5 text-sm font-medium text-heading">Pilih Paket Layanan PT <span class="text-red-600">*</span></label>
                                    <select id="pt_package_id" wire:model.live="pt_package_id" class="bg-white border border-blue-300 text-blue-900 text-sm rounded-md focus:ring-blue-500 focus:border-blue-500 block w-full px-3 py-2.5 shadow-xs">
                                        <option value="">-- Pilih Paket PT --</option>
                                        @foreach($this->ptPackages as $package)
                                            <option value="{{ $package->id }}">
                                                {{ $package->name }} [{{ $package->pt_sessions }} Sesi] (Rp {{ number_format($package->price, 0, ',', '.') }})
                                            </option>
                                        @endforeach
                                    </select>
                                    @error('pt_package_id') <span role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                                </div>

                                <div class="md:col-span-2">
                                    <label for="pt_id" class="block mb-2.5 text-sm font-medium text-heading">Pilih Personal Trainer</label>
                                    <select id="pt_id" @disabled($this->requiresPtOnboarding) wire:model.live="pt_id" class="disabled:opacity-60 bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2.5 shadow-xs">
                                        <option value="">-- Belum Ada Trainer --</option>
                                        @foreach($this->trainers as $trainer)
                                            <option value="{{ $trainer->id }}">{{ $trainer->name }}</option>
                                        @endforeach
                                    </select>
                                    @if($this->requiresPtOnboarding)
                                        <p class="mt-1 text-sm text-body">Head Coach akan menentukan di PT Onboarding.</p>
                                    @endif
                                    @error('pt_id') <span role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                                </div>
                            </div>
                        </div>
                        @endif

                        {{-- 3. FORM MEMBERSHIP GYM (TERMASUK VISIT) --}}
                        @if(in_array($registration_type, ['membership', 'bundle_pt_membership', 'visit']))
                        <div class="md:col-span-2 mt-2 p-4 bg-gray-50 rounded-md border border-gray-200">
                            <h6 class="text-sm font-semibold text-heading mb-4 border-b border-gray-200 pb-2">Detail {{ $registration_type === 'visit' ? 'Kunjungan Harian' : 'Membership Gym' }}</h6>
                            <div class="grid gap-6 md:grid-cols-2">
                                <div class="md:col-span-2">
                                    <label for="gym_package_id" class="block mb-2.5 text-sm font-medium text-heading">Pilih Paket {{ $registration_type === 'visit' ? 'Visit' : 'Gym' }} <span class="text-red-600">*</span></label>
                                    <select id="gym_package_id" wire:model.live="gym_package_id" class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2.5 shadow-xs">
                                        <option value="">-- Pilih Paket --</option>
                                        @foreach($this->gymPackages as $package)
                                            <option value="{{ $package->id }}">
                                                {{ $package->name }} (Rp {{ number_format($package->price, 0, ',', '.') }})
                                                @if($package->discount > 0) - Diskon Rp {{ number_format($package->discount, 0, ',', '.') }} @endif
                                            </option>
                                        @endforeach
                                    </select>
                                    @error('gym_package_id') <span role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                                </div>
                            </div>
                        </div>
                        @endif

                        {{-- 2. STATUS AKTIF / TIDAK AKTIF --}}
                        <div class="md:col-span-2 pb-4 border-b border-default-medium">
                            <label class="block mb-2.5 text-sm font-semibold text-brand-strong">Status Keanggotaan <span class="text-red-600">*</span></label>
                            <div class="flex gap-6">
                                <label class="flex items-center gap-2 cursor-pointer">
                                    <input type="radio" wire:model.live="is_active" value="1" {{ $is_active ? 'checked' : '' }} class="text-brand focus:ring-brand w-4 h-4">
                                    <span class="text-sm font-medium text-heading">✅ Aktif Sekarang</span>
                                </label>
                                <label class="flex items-center gap-2 cursor-pointer">
                                    <input type="radio" wire:model.live="is_active" value="0" {{ !$is_active ? 'checked' : '' }} class="text-red-500 focus:ring-red-500 w-4 h-4">
                                    <span class="text-sm font-medium text-heading">❌ Tidak Aktif (Pending)</span>
                                </label>
                            </div>
                            <p class="text-xs text-body mt-2">Jika "Tidak Aktif", member akan masuk status pending dan tanggal tidak perlu diisi hingga aktivasi.</p>
                        </div>

                        {{-- 3. DURASI PROGRAM (SEKARANG BERDAMPINGAN: MULAI, BERAKHIR, DURASI) --}}
                        <div class="md:col-span-2">
                            <h6 class="text-sm font-semibold text-heading mb-3">Durasi Program & Tanggal Aktif</h6>
                            <div class="grid gap-4 md:grid-cols-3 bg-gray-50 p-4 rounded border border-gray-200">
                                
                                {{-- Tanggal Mulai --}}
                                <div {{ !$this->is_active ? 'style=display:none' : '' }}>
                                    <label for="start_date" class="block mb-2.5 text-sm font-medium text-heading">Tanggal Mulai @if($is_active) <span class="text-red-600">*</span> @endif</label>
                                    <input type="date" id="start_date" wire:model.live="start_date" class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2.5 shadow-xs">
                                    <p class="mt-1.5 text-xs text-brand-strong font-medium">{{ $this->getFormattedDate($start_date) }}</p>
                                    @error('start_date') <span role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                                </div>
                                
                                {{-- Tanggal Berakhir (Menyesuaikan dengan tipe pendaftaran) --}}
                                @if(in_array($registration_type, ['membership', 'visit', 'bundle_pt_membership']))
                                <div>
                                    <label for="membership_end_date" class="block mb-2.5 text-sm font-medium text-heading">Tanggal Berakhir Gym</label>
                                    <output id="membership_end_date" class="block text-sm font-semibold text-heading">{{ $this->getFormattedDate($membership_end_date) ?: ($is_active ? 'Pilih paket Gym dan tanggal mulai.' : 'Menunggu aktivasi') }}</output>
                                    @error('membership_end_date') <span role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                                </div>
                                @endif

                                @if(in_array($registration_type, ['pt', 'bundle_pt_membership']))
                                <div>
                                    <label for="pt_end_date" class="block mb-2.5 text-sm font-medium text-heading">Berakhir Sesi PT</label>
                                    <output id="pt_end_date" class="block text-sm font-semibold text-heading">{{ $this->getFormattedDate($pt_end_date) ?: ($is_active ? 'Pilih paket PT dan tanggal mulai.' : 'Menunggu aktivasi') }}</output>
                                    @error('pt_end_date') <span role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                                </div>
                                @endif

                                {{-- Hitungan Durasi --}}
                                <div class="flex flex-col justify-start items-start {{ $registration_type === 'visit' ? 'md:col-span-2' : '' }} {{ !$this->is_active ? 'hidden' : '' }}">
                                    <span class="text-xs text-gray-500 mb-1">Total Durasi Program:</span>
                                    <span class="text-md font-bold text-brand-strong  px-3 py-2 rounded-md inline-block w-full border border-brand-medium">
                                        ⏱️ {{ $this->programDuration }}
                                    </span>
                                </div>

                            </div>
                        </div>

                        @include('components.membership-addon-fields')

                        {{-- 5. FORM PETUGAS INTERNAL --}}
                        <div class="md:col-span-2 mt-2 p-4 bg-gray-50 rounded-md border border-gray-200">
                            <h6 class="text-sm font-semibold text-heading mb-4 border-b border-gray-200 pb-2">Detail Petugas Internal</h6>
                            <div class="grid gap-6 md:grid-cols-2">
                                
                                {{-- Dropdown Admin / Kasir --}}
                                <div class="col-span-2">
                                    <label for="admin_id" class="block mb-2.5 text-sm font-medium text-heading">Shift <span class="text-red-600">*</span></label>
                                    <select id="admin_id" wire:model="admin_id" class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2.5 shadow-xs">
                                        <option value="">-- Pilih Shift --</option>
                                        @foreach($this->adminUsers as $admin)
                                            <option value="{{ $admin->id }}">{{ $admin->name }} ({{ $admin->assignedShift?->name }})</option>
                                        @endforeach
                                    </select>
                                    @error('admin_id') <span role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                                </div>

                                <div>
                                    <label for="follow_up_id" class="block mb-2.5 text-sm font-medium text-heading">Admin Follow Up <span class="text-red-600">*</span></label>
                                    <select id="follow_up_id" wire:model="follow_up_id" @disabled($payment_method === 'operasional') class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2.5 shadow-xs disabled:bg-gray-100">
                                        <option value="">{{ $payment_method === 'operasional' ? 'Tidak berlaku untuk Operasional' : '-- Pilih Staff --' }}</option>
                                        @foreach($this->followUpUsers as $staff)
                                            <option value="{{ $staff->id }}">{{ $staff->name }}</option>
                                        @endforeach
                                    </select>
                                    @error('follow_up_id') <span role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                                </div>

                                <div>
                                    <label for="follow_up_id_two" class="block mb-2.5 text-sm font-medium text-heading">Sales Follow Up <span class="text-red-600">*</span></label>
                                    <select id="follow_up_id_two" wire:model="follow_up_id_two" @disabled($payment_method === 'operasional') class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2.5 shadow-xs disabled:bg-gray-100">
                                        <option value="">{{ $payment_method === 'operasional' ? 'Tidak berlaku untuk Operasional' : '-- Pilih Staff --' }}</option>
                                        @foreach($this->followUpUsers as $staff)
                                            <option value="{{ $staff->id }}">{{ $staff->name }}</option>
                                        @endforeach
                                    </select>
                                    @error('follow_up_id_two') <span role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                                </div>

                            </div>
                        </div>

                    @else
                        {{-- State Kosong --}}
                        <div class="md:col-span-2 text-center py-8 text-gray-400 border border-dashed border-gray-300 rounded-md mt-4">
                            Silakan pilih jenis pendaftaran di atas untuk menampilkan form detail.
                        </div>
                    @endif

                </div>
            </div>
            <x-membership-pt-trial-interest />
            <x-membership-waiver-form :members="$selectedUsers" :required="true" />
        </div>

        {{-- KOLOM KANAN: Ringkasan & Pembayaran Kasir --}}
        <div>
            <div class="bg-neutral-primary-soft p-6 shadow-xs rounded-md border border-default sticky top-6">
                <h6 class="text-lg font-semibold text-heading mb-4 pb-4 border-b border-default-medium">Ringkasan & Kasir</h6>
                
                <div class="space-y-3 mb-6 text-sm text-body">
                    @if(!$registration_type)
                        <div class="flex justify-between text-gray-400">
                            <span>Belum ada layanan dipilih</span>
                            <span>Rp 0</span>
                        </div>
                    @endif

                    @if(in_array($registration_type, ['membership', 'bundle_pt_membership', 'visit']) && $gym_package_id)
                        @php 
                            $gymPkg = App\Models\GymPackage::find($gym_package_id);
                            $multiplier = ($registration_type === 'visit') ? $selectedUsers->count() : 1; 
                        @endphp
                        @if($gymPkg)
                            <div class="flex justify-between">
                                <span>{{ $registration_type === 'visit' ? 'Paket Visit' : 'Paket Gym' }}</span>
                                <span class="font-medium text-heading">Rp {{ number_format($gymPkg->price * ($registration_type === 'visit' ? $selectedUsers->count() : 1), 0, ',', '.') }}</span>
                            </div>
                            @if($gymPkg->discount > 0)
                                <div class="flex justify-between text-red-500 text-xs mt-1">
                                    <span>Diskon Paket</span>
                                    <span>- Rp {{ number_format($gymPkg->discount * $multiplier, 0, ',', '.') }}</span>
                                </div>
                            @endif
                        @endif
                    @endif

                    @if(in_array($registration_type, ['pt', 'bundle_pt_membership']) && $pt_package_id)
                        <div class="border-t border-default-medium my-2"></div>
                        @php $ptPkg = App\Models\GymPackage::find($pt_package_id); @endphp
                        @if($ptPkg)
                            <div class="flex justify-between">
                                <span>Paket PT ({{ $ptPkg->pt_sessions }} Sesi)</span>
                                <span class="font-medium text-heading">Rp {{ number_format($ptPkg->price, 0, ',', '.') }}</span>
                            </div>
                            @if($ptPkg->discount > 0)
                                <div class="flex justify-between text-red-500 text-xs mt-1">
                                    <span>Diskon Paket PT</span>
                                    <span>- Rp {{ number_format($ptPkg->discount, 0, ',', '.') }}</span>
                                </div>
                            @endif
                        @endif
                    @endif
                    @if((int)$manual_discount > 0)
                        <div class="border-t border-default-medium my-2"></div>
                        <div class="flex justify-between text-red-500 font-medium text-sm">
                            <span>Diskon Tambahan (Manual)</span>
                            <span>- Rp {{ number_format((int)$manual_discount, 0, ',', '.') }}</span>
                        </div>
                    @endif
                    @if((int)$admin_fee > 0)
                        <div class="border-t border-default-medium my-2"></div>
                        <div class="flex justify-between font-medium text-sm">
                            <span>Biaya Admin</span>
                            <span>+ Rp {{ number_format((int)$admin_fee, 0, ',', '.') }}</span>
                        </div>
                    @endif
                </div>

                <div class="border-y border-default-medium py-3 mb-4 flex justify-between items-center bg-gray-50 px-3 rounded">
                    <span class="text-sm font-semibold text-heading">Total Tagihan:</span>
                    <span class="text-2xl font-bold text-brand-strong">Rp {{ number_format($price_paid, 0, ',', '.') }}</span>
                </div>
                {{-- FORM INPUT DISKON MANUAL --}}
                @if($registration_type && $price_paid > 0)
                <div class="mb-4">
                    <label class="block mb-1 text-sm font-medium text-heading">Diskon Tambahan</label>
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
                            class="bg-white border border-default-medium text-heading text-lg font-bold rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2 shadow-xs text-red-600" 
                            placeholder="Diskon (Jika Ada)">
                    </div>
                    @error('manual_discount') <span role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                </div>
                @endif

                @if($registration_type)
                <div class="mb-4">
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
                            class="bg-white border border-default-medium text-heading text-lg font-bold rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2 shadow-xs text-brand-strong"
                            placeholder="Biaya Admin (Jika Ada)">
                    </div>
                    @error('admin_fee') <span role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                </div>
                @endif

                {{-- FORM KASIR (BAYAR) --}}
                @if($registration_type && $price_paid > 0)
                <div class="space-y-4 mb-6">
                    
                    {{-- Pilihan Nyicil / Lunas --}}
                    @if($registration_type !== 'visit')
                    <div>
                        <label class="block mb-2 text-sm font-medium text-heading">Tipe Pembayaran <span class="text-red-600">*</span></label>
                        <div class="flex gap-4">
                            <label class="flex items-center gap-2 cursor-pointer">
                                <input type="radio" wire:model.live="payment_type" value="paid" class="text-brand focus:ring-brand w-4 h-4">
                                <span class="text-sm font-medium">Lunas</span>
                            </label>
                            <label class="flex items-center gap-2 cursor-pointer">
                                <input type="radio" wire:model.live="payment_type" value="partial" @disabled($payment_method === 'operasional') class="text-brand focus:ring-brand w-4 h-4">
                                <span class="text-sm font-medium">Nyicil (DP)</span>
                            </label>
                        </div>
                    </div>
                    @endif

                    {{-- Nominal Dibayar Sekarang --}}
                    <div>
                        <label class="block mb-1 text-sm font-medium text-heading">{{ $payment_method === 'operasional' ? 'Ditanggung Operasional (Rp)' : 'Uang Diterima (Rp)' }} @if($payment_type === 'partial') <span class="text-red-600">*</span> @endif</label>
                        
                        {{-- Menggunakan Alpine.js dengan entangle.live agar real-time --}}
                        <div x-data="{ 
                            amount: $wire.entangle('amount_paid').live, 
                            formatted: '',
                            init() {
                                this.formatValue(this.amount);
                                
                                // Pantau perubahan jika kasir klik tombol 'Lunas'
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
                                this.amount = raw; // Ini otomatis trigger network request ke Livewire!
                                this.formatValue(raw);
                            }
                        }">
                            <input type="text" 
                                x-model="formatted" 
                                @input="updateValue($event)"
                                class="bg-white border border-default-medium text-heading text-lg font-bold rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2 shadow-xs {{ $payment_type === 'paid' ? 'bg-gray-100 text-gray-500 cursor-not-allowed' : 'text-green-600' }}" 
                                {{ $payment_type === 'paid' ? 'readonly' : '' }}
                                id="amount_paid" placeholder="Contoh: 150.000" @required($payment_type === 'partial')>
                        </div>

                        @error('amount_paid') <span role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                        
                        @if($payment_type === 'partial' && (int)$amount_paid > 0)
                            <div class="bg-orange-50 text-orange-700 text-xs px-3 py-2 rounded mt-2 font-medium border border-orange-200">
                                Sisa Tagihan (Utang): Rp {{ number_format($price_paid - (int)$amount_paid, 0, ',', '.') }}
                            </div>
                        @endif
                    </div>

                    {{-- Split Payment Toggle --}}
                    <div class="flex items-center gap-2">
                        <input type="checkbox" id="is_split_payment" wire:model.live="is_split_payment" @disabled($payment_method === 'operasional') class="w-4 h-4 text-brand focus:ring-brand border-gray-300 rounded">
                        <label for="is_split_payment" class="text-sm font-medium text-heading cursor-pointer">Split Payment (Pisah Metode Bayar)</label>
                    </div>
                    @error('split_payment') <span role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror

                    {{-- Split Payment Fields --}}
                    @if($is_split_payment)
                        <div class="grid grid-cols-2 gap-3 p-3 bg-blue-50 border border-blue-100 rounded-md">
                            <div>
                                <label class="block mb-1 text-xs font-medium text-heading">Cash (Rp)</label>
                                <div x-data="{
                                    val: $wire.entangle('split_cash').live,
                                    formatted: '',
                                    init() { this.formatValue(this.val); $watch('val', v => this.formatValue(v)); },
                                    formatValue(v) { if(!v){this.formatted='';return;} this.formatted = new Intl.NumberFormat('id-ID').format(v.toString().replace(/\D/g,'')); },
                                    update(e) { let raw = e.target.value.replace(/\D/g,''); this.val = raw; this.formatValue(raw); }
                                }">
                                    <input type="text" data-validation-field="split_cash" x-model="formatted" @input="update($event)" class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2 shadow-xs" placeholder="0">
                                </div>
                            </div>
                            <div>
                                <label class="block mb-1 text-xs font-medium text-heading">Transfer (Rp)</label>
                                <div x-data="{
                                    val: $wire.entangle('split_transfer').live,
                                    formatted: '',
                                    init() { this.formatValue(this.val); $watch('val', v => this.formatValue(v)); },
                                    formatValue(v) { if(!v){this.formatted='';return;} this.formatted = new Intl.NumberFormat('id-ID').format(v.toString().replace(/\D/g,'')); },
                                    update(e) { let raw = e.target.value.replace(/\D/g,''); this.val = raw; this.formatValue(raw); }
                                }">
                                    <input type="text" x-model="formatted" @input="update($event)" class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2 shadow-xs" placeholder="0">
                                </div>
                                @if((int) $split_transfer > 0)
                                    <x-payment-proof-upload
                                        class="mt-3"
                                        model="split_payment_proofs.transfer"
                                        error-key="split_payment_proofs.transfer"
                                        :proof="$split_payment_proofs['transfer'] ?? null"
                                        label="Bukti Transfer"
                                    />
                                @endif
                            </div>
                            <div>
                                <label class="block mb-1 text-xs font-medium text-heading">QRIS (Rp)</label>
                                <div x-data="{
                                    val: $wire.entangle('split_qris').live,
                                    formatted: '',
                                    init() { this.formatValue(this.val); $watch('val', v => this.formatValue(v)); },
                                    formatValue(v) { if(!v){this.formatted='';return;} this.formatted = new Intl.NumberFormat('id-ID').format(v.toString().replace(/\D/g,'')); },
                                    update(e) { let raw = e.target.value.replace(/\D/g,''); this.val = raw; this.formatValue(raw); }
                                }">
                                    <input type="text" x-model="formatted" @input="update($event)" class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2 shadow-xs" placeholder="0">
                                </div>
                                @if((int) $split_qris > 0)
                                    <x-payment-proof-upload
                                        class="mt-3"
                                        model="split_payment_proofs.qris"
                                        error-key="split_payment_proofs.qris"
                                        :proof="$split_payment_proofs['qris'] ?? null"
                                        label="Bukti QRIS"
                                    />
                                @endif
                            </div>
                            <div>
                                <label class="block mb-1 text-xs font-medium text-heading">Debit (Rp)</label>
                                <div x-data="{
                                    val: $wire.entangle('split_debit').live,
                                    formatted: '',
                                    init() { this.formatValue(this.val); $watch('val', v => this.formatValue(v)); },
                                    formatValue(v) { if(!v){this.formatted='';return;} this.formatted = new Intl.NumberFormat('id-ID').format(v.toString().replace(/\D/g,'')); },
                                    update(e) { let raw = e.target.value.replace(/\D/g,''); this.val = raw; this.formatValue(raw); }
                                }">
                                    <input type="text" x-model="formatted" @input="update($event)" class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2 shadow-xs" placeholder="0">
                                </div>
                                @if((int) $split_debit > 0)
                                    <x-payment-proof-upload
                                        class="mt-3"
                                        model="split_payment_proofs.debit"
                                        error-key="split_payment_proofs.debit"
                                        :proof="$split_payment_proofs['debit'] ?? null"
                                        label="Bukti Debit"
                                    />
                                @endif
                            </div>
                        </div>
                        @php
                            $splitTotal = (int) $split_cash + (int) $split_transfer + (int) $split_qris + (int) $split_debit;
                            $expectedTotal = $payment_type === 'paid' ? (int) $price_paid : (int) $amount_paid;
                        @endphp
                        <div class="text-xs font-medium {{ $splitTotal == $expectedTotal && $splitTotal > 0 ? 'text-green-600' : 'text-red-600' }}">
                            Total Split: Rp {{ number_format($splitTotal, 0, ',', '.') }} / Rp {{ number_format($expectedTotal, 0, ',', '.') }}
                        </div>
                    @else
                        {{-- Metode Bayar --}}
                        <div>
                            <label class="block mb-1 text-sm font-medium text-heading">Metode Pembayaran <span class="text-red-600">*</span></label>
                            <select wire:model.live="payment_method" class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2 shadow-xs">
                                <option value="operasional">Operasional</option>
                                <option value="cash">💵 Cash / Tunai</option>
                                <option value="transfer">🏦 Transfer Bank</option>
                                <option value="qris">📱 QRIS</option>
                                <option value="debit">💳 Debit</option>
                            </select>
                            @error('payment_method') <span role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                        </div>
                        @if(!in_array($payment_method, ['cash', 'operasional'], true))
                            <x-payment-proof-upload wire:key="package-payment-proof-{{ $payment_method }}" model="payment_proof" :proof="$payment_proof" />
                        @endif
                    @endif
                    <div>
                        <label class="block mb-1 text-sm font-medium text-heading">{{ $payment_method === 'operasional' ? 'Tanggal Pencatatan' : 'Tanggal Pembayaran' }} <span class="text-red-600">*</span></label>
                        <input type="date" wire:model="payment_date" class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2 shadow-xs">
                        <p class="mt-1.5 text-xs text-brand-strong font-medium">{{ $this->getFormattedDate($payment_date) }}</p>
                        @error('payment_date') <span role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <label class="block mb-1 text-sm font-medium text-heading">Paket Member <span class="text-red-600">*</span></label>
                        <textarea wire:model="package_name" rows="2" class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2 shadow-xs placeholder-gray-400" placeholder="Contoh: 1 BULAN, 6 + 2 BULAN, PT 20 SESI"></textarea>
                        @error('package_name') <span role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <label class="block mb-1 text-sm font-medium text-heading">Status <span class="text-red-600">*</span></label>
                        <textarea wire:model="transaction_type" rows="2" class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2 shadow-xs placeholder-gray-400" placeholder="Contoh: NEW MEMBER, NEW PT 20 SESI"></textarea>
                        @error('transaction_type') <span role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <label class="block mb-1 text-sm font-medium text-heading">Catatan <span class="text-red-600">*</span></label>
                        <textarea wire:model="notes" rows="2" class="bg-white border border-default-medium text-heading text-sm rounded-md focus:ring-brand focus:border-brand block w-full px-3 py-2 shadow-xs placeholder-gray-400" placeholder="Contoh: NEW MEMBER, NEW PT 20 SESI"></textarea>
                        @error('notes') <span role="alert" class="text-red-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                    </div>

                </div>
                @endif

                @if($payment_method === 'operasional')
                    <div class="rounded-md border border-amber-200 bg-amber-50 p-3">
                        <label for="operational-reason" class="mb-2 block text-sm font-medium text-heading">Alasan Operasional <span class="text-red-600">*</span></label>
                        <textarea id="operational-reason" wire:model="operational_reason" maxlength="1000" rows="3" class="w-full rounded-md border border-default-medium p-2 text-sm"></textarea>
                        @error('reason')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                        <p class="mt-2 text-xs text-body">Operasional menanggung seluruh tagihan, tanpa cicilan, split payment, atau bonus penjualan. Tanggal paket tetap mengikuti formulir.</p>
                        @if(auth()->user()->role !== 'admin')<p class="mt-2 text-xs text-body">Membership baru dibuat setelah admin menyetujui.</p>@endif
                    </div>
                @endif
                @if($errors->any())
                    <div role="alert" class="mb-3 rounded-md border border-red-500 bg-red-50 p-3 text-sm text-red-800">
                        <p class="font-semibold">Belum tersimpan. Ada isian yang perlu diperbaiki.</p>
                        <button type="button" class="mt-1 font-semibold underline" x-on:click="focusField('')">Lihat daftar isian yang perlu diperbaiki</button>
                    </div>
                @endif
                <button
                    type="submit"
                    class="w-full text-center text-white bg-brand hover:bg-brand-strong focus:ring-4 focus:ring-brand-medium font-medium rounded-md text-sm px-4 py-3 transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
                    wire:loading.attr="disabled"
                >
                    <span wire:loading.remove>{{ $payment_method === 'operasional' ? (auth()->user()->role === 'admin' ? 'Simpan Operasional' : 'Ajukan Approval') : 'Konfirmasi & Simpan Transaksi' }}</span>
                    <span wire:loading>Memproses...</span>
                </button>
            </div>
        </div>

        </form>
        @if ($is_renewal)
            <x-renewal-membership-selection />
        @endif
</div>
