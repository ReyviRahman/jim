<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, SoftDeletes;

    protected $attributes = [
        'is_sales_online' => false,
        'show_in_member_coaches' => true,
    ];

    protected $fillable = [
        'hikvision_employee_no', 'name', 'occupation', 'age', 'gender', 'phone',
        'medical_history', 'email', 'password', 'joined_at',
        'address', 'is_active', 'show_in_member_coaches', 'is_sales_online', 'photo', 'role', 'shift',
    ];

    protected $hidden = [
        'password', 'remember_token', 'active_unique_key',
    ];

    protected function casts(): array
    {
        return [
            'show_in_member_coaches' => 'boolean',
            'is_sales_online' => 'boolean',
            'is_head_coach' => 'boolean',
            'shift' => 'integer',
            'email_verified_at' => 'datetime',
            'joined_at' => 'date',
            'password' => 'hashed',
        ];
    }

    public function isHeadCoach(): bool
    {
        return $this->role === 'pt' && $this->is_head_coach;
    }

    public function dashboardRoute(): string
    {
        if ($this->isHeadCoach()) {
            return 'admin.cicilan.index';
        }

        return match ($this->role) {
            'admin', 'kasir_gym', 'manager_offline' => 'admin.absensi.index',
            'pt' => 'pt.absensi',
            'kasir_minum' => 'admin.beverages.index',
            default => 'member.dashboard',
        };
    }

    /**
     * Nomor WhatsApp format internasional tanpa "+" untuk tautan wa.me.
     */
    public function whatsAppNumber(): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $this->phone);

        if (blank($digits)) {
            return null;
        }

        return match (true) {
            str_starts_with($digits, '62') => $digits,
            str_starts_with($digits, '0') => '62'.substr($digits, 1),
            str_starts_with($digits, '8') => '62'.$digits,
            default => $digits,
        };
    }

    public function scopeForEmployeeAttendance(Builder $query, string $search = ''): Builder
    {
        return $query->whereNotIn('role', ['member', 'admin', 'head_coach'])
            ->where('is_active', true)->where('is_sales_online', false)
            ->where('is_head_coach', false)
            ->when(trim($search) !== '', fn (Builder $query) => $query->where('name', 'like', '%'.trim($search).'%'));
    }

    public function scopeForMemberCoachShowcase(Builder $query): Builder
    {
        return $query->where('role', 'pt')
            ->where('is_active', true)
            ->where('show_in_member_coaches', true);
    }

    public function memberCoachShowcasePriority(): int
    {
        if ($this->isHeadCoach()) {
            return 0;
        }

        $name = mb_strtolower($this->name);

        foreach (['tiwi', 'bintang', 'aditya', 'sri devi'] as $priority => $preferredName) {
            if (str_contains($name, $preferredName)) {
                return $priority + 1;
            }
        }

        return 5;
    }

    public function assignedShift(): BelongsTo
    {
        return $this->belongsTo(Shift::class, 'shift');
    }

    public function employeeAttendances(): HasMany
    {
        return $this->hasMany(AttendanceEmployee::class);
    }

    public function shiftSnapshot(): ?string
    {
        return $this->assignedShift?->name;
    }

    public function beverageShiftSnapshot(): string
    {
        return match ($name = $this->shiftSnapshot()) {
            null, 'Pagi' => 'pagi',
            'Siang' => 'siang',
            default => $name,
        };
    }

    // --- RELASI BARU ---

    /**
     * Relasi sebagai Anggota yang memiliki AKSES ke Gym/PT
     * Menggunakan tabel pivot membership_users
     */
    public function memberships(): BelongsToMany
    {
        return $this->belongsToMany(Membership::class, 'membership_users', 'user_id', 'membership_id')
            ->withTimestamps();
    }

    /**
     * Relasi sebagai Pendaftar/Pembayar Utama dari sebuah transaksi
     */
    public function paidMemberships(): HasMany
    {
        return $this->hasMany(Membership::class, 'user_id');
    }

    // --- UPDATE METHOD ---

    // --- RELASI BARU (HAS MANY UNTUK ROLE LAIN) ---

    /**
     * Relasi sebagai Admin yang memproses/menginput membership
     */
    public function adminMemberships(): HasMany
    {
        return $this->hasMany(Membership::class, 'admin_id');
    }

    /**
     * Relasi sebagai Personal Trainer (PT) yang menangani membership
     */
    public function ptMemberships(): HasMany
    {
        return $this->hasMany(Membership::class, 'pt_id');
    }

    /**
     * Relasi sebagai Staff yang ditugaskan untuk follow-up membership
     */
    public function followUpMemberships(): HasMany
    {
        return $this->hasMany(Membership::class, 'follow_up_id');
    }

    public function followUpTwoMemberships(): HasMany
    {
        return $this->hasMany(Membership::class, 'follow_up_id_two');
    }

    public function activeMembership()
    {
        // Sekarang mengecek akses dari pivot table, bukan cuma yang dia beli
        return $this->memberships()
            ->where('status', 'active')
            ->first();
    }

    public function pendingMembership()
    {
        return $this->memberships()
            ->where('status', 'pending')
            ->first();
    }

    public function ptBookingsAsMember(): HasMany
    {
        return $this->hasMany(PtBooking::class, 'member_id');
    }

    public function ptBookingsAsPt(): HasMany
    {
        return $this->hasMany(PtBooking::class, 'pt_id');
    }

    public function ptSessionCategories(): HasMany
    {
        return $this->hasMany(PtSessionCategory::class, 'pt_id');
    }
}
