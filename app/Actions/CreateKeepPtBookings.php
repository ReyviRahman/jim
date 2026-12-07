<?php

namespace App\Actions;

use App\MemberPtSchedule;
use App\Models\Membership;
use App\Models\PtBooking;
use App\Models\User;
use App\PtStudioBooking;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

class CreateKeepPtBookings
{
    public function __construct(private MemberPtSchedule $schedule) {}

    private const DAY_OFFSETS = [
        'senin' => 0,
        'selasa' => 1,
        'rabu' => 2,
        'kamis' => 3,
        'jumat' => 4,
        'sabtu' => 5,
        'minggu' => 6,
    ];

    /**
     * @param  array<string, string>  $dayTimes
     * @param  array<string, mixed>|null  $confirmedPreview
     * @return array{preview?: array<string, mixed>, created_count: int, capacity: int, stop_reason: null|'invalid_membership'|'invalid_pattern'|'no_capacity'|'pt_end_date'}
     */
    public function execute(
        int $membershipId,
        int $ptId,
        CarbonInterface $weekStart,
        array $dayTimes,
        string $status,
        string $studioType,
        bool $previewOnly = false,
        ?array $confirmedPreview = null,
    ): array {
        return app(PtStudioBooking::class)->transaction($studioType, function () use ($membershipId, $ptId, $weekStart, $dayTimes, $status, $studioType, $previewOnly, $confirmedPreview): array {
            $membership = Membership::query()
                ->bookableByAdmin()
                ->lockForUpdate()
                ->find($membershipId);

            if (! $membership) {
                return $this->result(stopReason: 'invalid_membership');
            }

            $orderedDayTimes = collect(self::DAY_OFFSETS)
                ->filter(fn (int $offset, string $day): bool => isset($dayTimes[$day]))
                ->mapWithKeys(fn (int $offset, string $day): array => [$day => $dayTimes[$day]])
                ->all();

            if ($orderedDayTimes === [] || array_diff($orderedDayTimes, PtBooking::hourlySlots()) !== []) {
                return $this->result(stopReason: 'invalid_pattern');
            }

            $coach = User::query()->lockForUpdate()->findOrFail($ptId, ['id', 'name']);

            $activeBookings = PtBooking::query()
                ->whereBelongsTo($membership)
                ->whereIn('status', ['pending', 'approved'])
                ->where('attendance', 'not_yet')
                ->get(['booking_date', 'booking_time', 'is_free']);

            $capacity = $membership->availableBookingSessions();

            if ($capacity === 0) {
                return $this->result(capacity: 0, stopReason: 'no_capacity');
            }

            $activeBookingKeys = $activeBookings
                ->mapWithKeys(fn (PtBooking $booking): array => [$this->bookingKey(
                    $booking->booking_date->toDateString(),
                    $booking->booking_time->format('H:i:s'),
                ) => true])
                ->all();

            $currentWeekStart = Carbon::parse($weekStart->toDateString(), config('app.timezone'))->startOfDay();
            $startOnApproval = app(StartPtMembershipOnApproval::class);
            $startsMembership = $status === 'approved' && $startOnApproval->needsDates($membership);
            $membershipDates = null;
            $renewed = $membership->hasRenewalSuccessor();
            $expiresAt = $renewed ? null : $membership->pt_end_date?->copy()->endOfDay();
            $eligible = [];
            $expired = [];

            while (count($eligible) + count($expired) < $capacity) {
                foreach ($orderedDayTimes as $day => $time) {
                    $candidate = Carbon::createFromFormat(
                        'Y-m-d H:i',
                        $currentWeekStart->copy()->addDays(self::DAY_OFFSETS[$day])->toDateString().' '.$time,
                        config('app.timezone'),
                    );

                    $bookingKey = $this->bookingKey($candidate->toDateString(), $candidate->format('H:i:s'));

                    if (isset($activeBookingKeys[$bookingKey])) {
                        continue;
                    }

                    if ($startsMembership && $membershipDates === null) {
                        $membershipDates = $startOnApproval->datesFor($membership, $candidate->toDateString());
                        $expiresAt = $renewed ? null : Carbon::parse($membershipDates['pt_end_date'], config('app.timezone'))->endOfDay();
                    }

                    if ($expiresAt && $candidate->isAfter($expiresAt)) {
                        $expired[] = $candidate->toDateTimeString();
                    } else {
                        $conflict = $this->schedule->overlappingBookings($ptId, $candidate)
                            ->orderBy('booking_time')->lockForUpdate()->first(['booking_time']);

                        if ($conflict) {
                            throw ValidationException::withMessages([
                                'insertDayTimes.'.$day => 'Jadwal Keep '.$candidate->format('d/m/Y H:i').' bentrok dengan sesi coach pukul '.$conflict->booking_time->format('H:i').'. Pilih jam lain.',
                            ]);
                        }

                        app(PtStudioBooking::class)->validate($membership, $studioType, $candidate);
                        $eligible[] = $candidate->toDateTimeString();
                    }

                    if (count($eligible) + count($expired) === $capacity) {
                        break 2;
                    }
                }

                $currentWeekStart->addWeek();
            }

            $preview = [
                'membership_id' => $membership->id,
                'pt_id' => $ptId,
                'member' => $membership->user?->name,
                'coach' => $coach->name,
                'end_date' => $membershipDates['pt_end_date'] ?? $membership->pt_end_date?->toDateString(),
                'studio' => $studioType,
                'status' => $status,
                'eligible' => $eligible,
                'expired' => $expired,
            ];
            $stopReason = $expired === [] ? null : 'pt_end_date';
            if ($previewOnly || ($confirmedPreview !== null && $confirmedPreview !== $preview)) {
                return $this->result(capacity: $capacity, stopReason: $stopReason) + ['preview' => $preview];
            }

            if ($membershipDates !== null) {
                $membership->update($membershipDates);
            }

            foreach ($eligible as $slot) {
                $candidate = Carbon::parse($slot);
                PtBooking::create([
                    'studio_type' => $studioType,
                    'membership_id' => $membership->id,
                    'member_id' => $membership->user_id,
                    'pt_id' => $ptId,
                    'booking_date' => $candidate->toDateString(),
                    'booking_time' => $candidate->format('H:i:s'),
                    'status' => $status,
                    'type' => 'keep',
                    'attendance' => 'not_yet',
                    'is_free' => false,
                ]);

            }

            return $this->result(count($eligible), $capacity, $stopReason);
        });
    }

    private function bookingKey(string $date, string $time): string
    {
        return $date.'|'.$time;
    }

    /**
     * @return array{created_count: int, capacity: int, stop_reason: null|'invalid_membership'|'invalid_pattern'|'no_capacity'|'pt_end_date'}
     */
    private function result(int $createdCount = 0, int $capacity = 0, ?string $stopReason = null): array
    {
        return [
            'created_count' => $createdCount,
            'capacity' => $capacity,
            'stop_reason' => $stopReason,
        ];
    }
}
