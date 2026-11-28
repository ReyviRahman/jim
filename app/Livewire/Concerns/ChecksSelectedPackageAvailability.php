<?php

namespace App\Livewire\Concerns;

use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;

trait ChecksSelectedPackageAvailability
{
    #[Computed]
    public function requiresPtOnboarding(): bool
    {
        if ($this->registration_type !== 'pt') {
            return false;
        }

        $ptHistory = fn ($query) => $query->whereIn('type', ['pt', 'bundle_pt_membership']);

        return User::whereKey($this->selectedUsers->modelKeys())
            ->whereDoesntHave('paidMemberships', $ptHistory)
            ->whereDoesntHave('memberships', $ptHistory)
            ->exists();
    }

    protected function validateSelectedPackageAvailability(): void
    {
        $fields = [];
        if (in_array($this->registration_type, ['membership', 'visit', 'bundle_pt_membership'], true)) {
            $fields[] = 'gym_package_id';
        }
        if (in_array($this->registration_type, ['pt', 'bundle_pt_membership'], true)) {
            $fields[] = 'pt_package_id';
        }
        foreach ($fields as $field) {
            if ($this->{$field} && ! GymPackage::availableNow()->whereKey($this->{$field})->exists()) {
                throw ValidationException::withMessages([$field => 'Paket tidak tersedia pada jam ini. Silakan pilih paket lain.']);
            }
        }
    }
}
