<?php

namespace App\Actions;

use App\MembershipDates;
use App\Models\Membership;
use Illuminate\Validation\ValidationException;

class StartPtMembershipOnApproval
{
    public function __construct(private MembershipDates $dates) {}

    public function needsDates(Membership $membership): bool
    {
        return $membership->type === 'pt'
            && ! ($membership->approved_pt_bookings_exists ?? $membership->approvedPtBookings()->exists());
    }

    /** @return array{start_date: string, pt_end_date: string} */
    public function datesFor(Membership $membership, string $bookingDate): array
    {
        $package = $membership->ptPackage;
        if ($package === null) {
            throw ValidationException::withMessages(['insertBooking' => 'Master paket PT tidak ditemukan.']);
        }

        try {
            $endDate = $this->dates->endDates($bookingDate, null, $package)['pt_end_date'];
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['insertBooking' => $exception->validator->errors()->first()]);
        }

        return ['start_date' => $bookingDate, 'pt_end_date' => $endDate];
    }
}
