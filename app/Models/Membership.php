<?php

namespace App\Models;

use App\Actions\MembershipAddonApproval;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Membership extends Model
{
    public const PT_TRIAL_INTEREST_OPTIONS = [
        'yes' => 'Iya',
        'no' => 'Tidak',
        'later' => 'Mungkin nanti',
    ];

    protected $attributes = [
        'admin_fee' => 0,
        'is_renewal' => false,
    ];

    protected $fillable = [
        'renewal_from',
        'is_renewal',
        'operational_request_id',
        'pt_installment_expired_at',
        'pt_installment_expired_by',
        'membership_installment_expired_at',
        'membership_installment_expired_by',
        'user_id',
        'type',
        'pt_id',
        'admin_id',
        'follow_up_id',
        'follow_up_id_two',
        'gym_package_id',
        'pt_package_id',
        'base_price',
        'discount_applied',
        'admin_fee',
        'price_paid',
        'normal_price',
        'net_price',
        'unrecommended_price',
        'total_paid',
        'payment_status',
        'total_sessions',
        'remaining_sessions',
        'member_goal',
        'pt_trial_interest',
        'start_date',
        'pt_end_date',
        'membership_end_date',
        'status',
        'is_active',
        'notes',
        'transaction_type',
        'package_name',
        'gym_package_name_snapshot',
        'pt_package_name_snapshot',
        'sesi_ditambahkan',
        'sesi_hangus',
    ];

    protected $casts = [
        'renewal_from' => 'integer',
        'is_renewal' => 'boolean',
        'pt_installment_expired_at' => 'datetime',
        'membership_installment_expired_at' => 'datetime',
        'start_date' => 'date',
        'pt_end_date' => 'date',
        'membership_end_date' => 'date',
        'price_paid' => 'decimal:0',
        'admin_fee' => 'decimal:0',
        'total_sessions' => 'integer',
        'remaining_sessions' => 'integer',
        'sesi_ditambahkan' => 'integer',
        'sesi_hangus' => 'integer',
        'is_active' => 'boolean',
    ];

    public function ptTrialInterestLabel(): string
    {
        return self::PT_TRIAL_INTEREST_OPTIONS[$this->pt_trial_interest] ?? 'Belum diisi';
    }

    /**
     * Jenis wording "paket habis" yang sesuai dengan tipe paket terakhir member.
     */
    public function expiredPackageKind(): string
    {
        return match ($this->type) {
            'pt' => 'pt',
            'bundle_pt_membership' => 'bundle',
            default => 'membership',
        };
    }

    /**
     * Batasi query ke paket yang dapat diakses member, baik sebagai pembeli maupun anggota terdaftar.
     */
    public function scopeAccessibleTo(Builder $query, User $user): Builder
    {
        return $query->where(function (Builder $query) use ($user): void {
            $query->whereBelongsTo($user, 'user')
                ->orWhereHas('members', fn (Builder $members): Builder => $members->whereKey($user->getKey()));
        });
    }

    /**
     * Relasi ke Pembayar / Pendaftar Utama
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    public function renewalSuccessor(): BelongsTo
    {
        return $this->belongsTo(self::class, 'renewal_from');
    }

    public function hasRenewalSuccessor(): bool
    {
        return $this->renewalSuccessor?->is_renewal === true;
    }

    public function canBookUsingRenewal(): bool
    {
        return in_array($this->status, ['active', 'completed'], true)
            && $this->remaining_sessions > 0
            && $this->pt_package_id !== null
            && $this->pt_id !== null
            && $this->hasRenewalSuccessor();
    }

    public function ptBookingEndDate(): ?string
    {
        return $this->pt_end_date && ! $this->canBookUsingRenewal()
            ? $this->pt_end_date->toDateString()
            : null;
    }

    public function scopeWithBookingRenewal(Builder $query): Builder
    {
        return $query->whereIn('status', ['active', 'completed'])
            ->where('remaining_sessions', '>', 0)
            ->whereNotNull('pt_package_id')->whereNotNull('pt_id')
            ->whereHas('renewalSuccessor', fn (Builder $successor): Builder => $successor->where('is_renewal', true));
    }

    public function scopeBookableByAdmin(Builder $query): Builder
    {
        return $query->whereNotNull('pt_package_id')
            ->whereNotNull('pt_id')
            ->where(function (Builder $query): void {
                $query->where(function (Builder $active): void {
                    $active->where('status', 'active')->where('is_active', true);
                })->orWhere(function (Builder $renewed): void {
                    $renewed->whereIn('status', ['active', 'completed'])
                        ->whereHas('renewalSuccessor', fn (Builder $successor): Builder => $successor->where('is_renewal', true));
                });
            });
    }

    public function approvedPtBookings(): HasMany
    {
        return $this->ptBookings()->where('status', 'approved');
    }

    public function quotaBookings(): HasMany
    {
        return $this->ptBookings()->whereIn('status', ['pending', 'approved'])->where('is_free', false);
    }

    public function availableBookingSessions(): int
    {
        return max(0, (int) $this->total_sessions - ($this->quota_bookings_count ?? $this->quotaBookings()->count()));
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id')->withTrashed();
    }

    public function followUp(): BelongsTo
    {
        return $this->belongsTo(User::class, 'follow_up_id')->withTrashed();
    }

    public function followUpTwo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'follow_up_id_two')->withTrashed();
    }

    /**
     * Relasi ke SEMUA Anggota yang berhak masuk dengan membership ini
     * (Untuk mengambil data istri/teman di paket Couple/Group)
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'membership_users', 'membership_id', 'user_id')
            ->withTimestamps();
    }

    public function personalTrainer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pt_id')->withTrashed();
    }

    public function gymPackage(): BelongsTo
    {
        return $this->belongsTo(GymPackage::class, 'gym_package_id');
    }

    public function ptPackage()
    {
        return $this->belongsTo(GymPackage::class, 'pt_package_id');
    }

    public function users()
    {
        return $this->belongsToMany(User::class, 'membership_users');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(MembershipTransaction::class);
    }

    public function operationalRequest(): BelongsTo
    {
        return $this->belongsTo(MembershipOperationalRequest::class, 'operational_request_id');
    }

    public function isOperational(): bool
    {
        return $this->operational_request_id !== null;
    }

    public function holds(): HasMany
    {
        return $this->hasMany(MembershipHold::class);
    }

    public function addon(): HasOne
    {
        return $this->hasOne(MembershipAddon::class);
    }

    public function packageTransactions(): HasMany
    {
        return $this->transactions()->whereNull('membership_hold_id');
    }

    public function holdIneligibilityReason(): ?string
    {
        return match (true) {
            $this->type !== 'pt' => 'Hold hanya tersedia untuk paket PT.',
            ! in_array($this->status, ['active', 'completed'], true) => 'Paket pending atau ditolak tidak dapat di-hold.',
            $this->pt_end_date === null => 'Tanggal akhir PT belum ditentukan.',
            (int) $this->remaining_sessions <= 0 => 'Paket tanpa sisa sesi tidak dapat di-hold.',
            default => null,
        };
    }

    public function waivers(): HasMany
    {
        return $this->hasMany(MembershipWaiver::class);
    }

    public function ptSchedule(): HasOne
    {
        return $this->hasOne(PtSchedule::class);
    }

    public function ptBookings(): HasMany
    {
        return $this->hasMany(PtBooking::class)->orderBy('booking_date')->orderBy('booking_time');
    }

    public function scopeForBonusRecipient(Builder $query, User $staffUser): Builder
    {
        $query->where('type', '!=', 'visit')->whereNull('operational_request_id');

        if ($staffUser->role === 'pt') {
            return $query
                ->where('type', 'pt')
                ->whereBelongsTo($staffUser, 'followUp')
                ->whereBelongsTo($staffUser, 'followUpTwo');
        }

        return $query->where(function (Builder $query) use ($staffUser): void {
            $query->whereBelongsTo($staffUser, 'followUp')
                ->orWhereBelongsTo($staffUser, 'followUpTwo');
        });
    }

    public function scopeRunningPt(Builder $query): Builder
    {
        return $query->whereNotNull('pt_package_id')->where('is_active', true)->where('status', 'active');
    }

    public function scopeActiveGym(Builder $query): Builder
    {
        return $query->where('type', '!=', 'pt')->where('is_active', true)->where('status', 'active');
    }

    public function scopeAwaitingGymActivation(Builder $query): Builder
    {
        return $query->where('status', 'active')->where('type', 'membership')->where('is_active', false);
    }

    public function scopeAwaitingPtOnboarding(Builder $query): Builder
    {
        return $query->where('status', 'active')->where('type', 'pt')
            ->where(fn (Builder $onboarding) => $onboarding->whereNull('pt_id')->orWhereNull('pt_end_date'));
    }

    public function scopeInstallments(Builder $query, bool $ptOnly = false, bool $expired = false): Builder
    {
        $expiryColumn = $ptOnly ? 'pt_installment_expired_at' : 'membership_installment_expired_at';

        return $query->whereIn('payment_status', ['partial', 'unpaid'])
            ->where('type', $ptOnly ? '=' : '!=', 'pt')
            ->when($expired, fn (Builder $installments) => $installments->whereNotNull($expiryColumn),
                fn (Builder $installments) => $installments->whereNull($expiryColumn));
    }

    public function scopeRecentlyExpiredPt(Builder $query): Builder
    {
        $today = today('Asia/Jakarta');

        return $query->where('type', 'pt')
            ->where('pt_end_date', '>=', $today->copy()->subDays(30)->toDateString())
            ->where('pt_end_date', '<', $today->toDateString());
    }

    public function hasNormalPrice(): bool
    {
        return (float) $this->normal_price > 0 && (float) $this->price_paid >= (float) $this->normal_price;
    }

    public function getPriceLabel(): ?array
    {
        $pricePaid = (float) $this->price_paid;
        $normalPrice = (float) $this->normal_price;
        $netPrice = (float) $this->net_price;
        $unrecommendedPrice = (float) $this->unrecommended_price;

        $effectiveNormalPrice = $normalPrice > 0 ? $normalPrice : null;
        $effectiveNetPrice = $netPrice > 0 ? $netPrice : null;
        $effectiveUnrecommendedPrice = $unrecommendedPrice > 0 ? $unrecommendedPrice : null;

        if ($this->hasNormalPrice()) {
            return ['label' => 'Harga Normal', 'color' => 'bg-blue-100 text-blue-800'];
        }

        if ($effectiveNetPrice !== null && $pricePaid >= $effectiveNetPrice) {
            return ['label' => 'Harga Net', 'color' => 'bg-emerald-100 text-emerald-800'];
        }

        if ($pricePaid > 0 && ($effectiveNormalPrice !== null || $effectiveNetPrice !== null || $effectiveUnrecommendedPrice !== null)) {
            return ['label' => 'Harga Tidak Disarankan', 'color' => 'bg-red-100 text-red-800'];
        }

        return null;
    }

    public function getPtCategoryLabel(): string
    {
        return $this->pt_id === null ? 'SLS' : $this->getPtCategoryLabelFor((int) $this->pt_id);
    }

    public function getPtCategoryLabelFor(int $ptId): string
    {
        if ((int) $this->pt_id !== $ptId) {
            return 'SLS';
        }

        $followUpId = $this->follow_up_id === null ? $ptId : (int) $this->follow_up_id;
        $followUpIdTwo = $this->follow_up_id_two === null ? $ptId : (int) $this->follow_up_id_two;

        if ($followUpId !== $ptId || $followUpIdTwo !== $ptId) {
            return 'SLS';
        }

        $pricePaid = (float) $this->price_paid;
        $normalPrice = (float) $this->normal_price;
        $netPrice = (float) $this->net_price;

        if ($normalPrice > 0 && $pricePaid >= $normalPrice) {
            return 'SDR';
        }

        if ($netPrice > 0 && $pricePaid >= $netPrice) {
            return 'IR';
        }

        if ($normalPrice > 0 || $netPrice > 0 || (float) $this->unrecommended_price > 0) {
            return 'SPR';
        }

        return 'SDR';
    }

    public function calculateNominalAkhir(): float
    {
        if ($this->isOperational()) {
            return 0;
        }

        $nominal = $this->total_paid ?? 0;

        $isSameEligibleFollowUp = $this->follow_up_id !== null
            && $this->follow_up_id_two !== null
            && (int) $this->follow_up_id === (int) $this->follow_up_id_two
            && in_array($this->followUp?->role, ['pt', 'kasir_gym'], true);

        if ($isSameEligibleFollowUp) {
            return $nominal;
        }

        $pricePaid = (float) $this->price_paid;
        $normalPrice = (float) $this->normal_price;
        $netPrice = (float) $this->net_price;
        $basePrice = (float) $this->base_price;

        $effectiveNormalPrice = $normalPrice > 0 ? $normalPrice : null;
        $effectiveNetPrice = $netPrice > 0 ? $netPrice : null;

        $isUnrecommended = false;

        if ($effectiveNormalPrice !== null && $pricePaid >= $effectiveNormalPrice) {
            $isUnrecommended = false;
        } elseif ($effectiveNetPrice !== null && $pricePaid >= $effectiveNetPrice) {
            $isUnrecommended = false;
        } elseif ($pricePaid > 0) {
            $isUnrecommended = true;
        }

        if ($isUnrecommended) {
            return $nominal / 2;
        }

        if ($this->follow_up_id && $this->follow_up_id_two && ($this->follow_up_id !== $this->follow_up_id_two)) {
            return $nominal / 2;
        }

        return $nominal;
    }

    protected static function boot()
    {
        parent::boot();

        static::updated(function (Membership $membership): void {
            if ($membership->wasChanged(['payment_status', 'is_active', 'start_date', 'status'])) {
                app(MembershipAddonApproval::class)->synchronize($membership);
            }
        });

        static::deleting(function ($membership) {
            $membership->transactions()->delete();
            $membership->members()->detach();
            $membership->ptSchedule()->delete();
        });
    }
}
