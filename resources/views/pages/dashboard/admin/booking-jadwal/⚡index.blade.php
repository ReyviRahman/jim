<?php

namespace App\Livewire\Admin;

use App\Actions\CreateKeepPtBookings;
use App\Actions\StartPtMembershipOnApproval;
use App\Models\Membership;
use App\Models\PtBooking;
use App\Models\User;
use App\PtStudioBooking;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Uri;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

new #[Layout('layouts::admin')] class extends Component
{
    private const WHATSAPP_RECIPIENT = '6282373996912';

    public $search = '';

    public string $studioType = '';

    public $statusFilter = '';

    public $ptFilter = '';

    public $dateFrom = '';

    public $dateTo = '';

    public string $dayView = 'all';

    public $showCancelModal = false;

    public $cancelBookingId = null;

    public $cancelReason = '';

    public $showRejectModal = false;

    public $rejectBookingId = null;

    public $rejectReason = '';

    public $showDetailModal = false;

    public $selectedBookingId = null;

    #[\Livewire\Attributes\Locked]
    public ?array $keepPreview = null;

    public $showInsertModal = false;

    public $showInsertErrorModal = false;

    public $insertErrorMessage = '';

    public $insertMembershipId = null;

    public $insertMembershipSearch = '';

    public $insertType = 'fleksibel';

    public $insertDate = '';

    public $insertTime = '';

    #[Locked]
    public $insertWeekStart = '';

    public $insertSelectedDays = [];

    public $insertDayTimes = [];

    public $insertPtId = '';

    public $insertIsFree = false;

    public $showChangeCoachModal = false;

    public string $editStudioType = '';

    public $changeCoachBookingId = null;

    public $newCoachId = '';

    public $newIsFree = false;

    public function canManageApprovals(): bool
    {
        $user = Auth::user();

        return $user->role === 'admin' || $user->isHeadCoach();
    }

    public function whatsAppUrl(PtBooking $booking, User $member): ?string
    {
        $isBookingMember = (int) $booking->member_id === $member->id;
        $isMembershipMember = $booking->membership?->members->contains('id', $member->id) ?? false;

        if (! $isBookingMember && ! $isMembershipMember) {
            return null;
        }

        $message = implode("\n", [
            "Halo {$member->name},",
            '',
            'Berikut detail jadwal booking PT Anda:',
            'Tanggal: '.$booking->booking_date->locale('id')->isoFormat('dddd, D MMMM YYYY'),
            'Waktu: '.$booking->booking_time->format('H:i'),
            'Coach: '.($booking->pt?->name ?? '-'),
            '',
            'Terima kasih.',
        ]);

        $recipient = self::WHATSAPP_RECIPIENT;

        if (Auth::user()->isHeadCoach()) {
            $recipient = preg_replace('/\D+/', '', $member->phone ?? '');

            if (str_starts_with($recipient, '0')) {
                $recipient = '62'.substr($recipient, 1);
            } elseif (str_starts_with($recipient, '8')) {
                $recipient = '62'.$recipient;
            }

            if (preg_match('/^628\d{8,11}$/', $recipient) !== 1) {
                return null;
            }

            $message = implode("\n", [
                'Halo Kak, ini jadwal PT Kakak:',
                '',
                'Coach: '.($booking->pt?->name ?? '-'),
                'Tanggal: '.$booking->booking_date->locale('id')->isoFormat('dddd, D MMMM YYYY'),
                'Waktu: '.$booking->booking_time->format('H.i').'-'.$booking->booking_time->copy()->addHour()->format('H.i').' WIB',
                '',
                'Mohon konfirmasi kehadiran Kakak untuk sesi besok ya',
            ]);
        }

        return Uri::of('https://wa.me/'.$recipient)
            ->withQuery(['text' => $message])
            ->value();
    }

    public function mount(): void
    {
        $this->setSelectedDate(now());
    }

    public function updatingSearch()
    {
        // no pagination to reset
    }

    public function updatingStatusFilter()
    {
        // no pagination to reset
    }

    public function updatingPtFilter()
    {
        // no pagination to reset
    }

    public function getWeekStart(): Carbon
    {
        return $this->getSelectedDate()->startOfWeek(Carbon::MONDAY);
    }

    public function getSelectedDate(): Carbon
    {
        if (! is_string($this->dateFrom) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->dateFrom)) {
            return now()->startOfDay();
        }

        [$year, $month, $day] = array_map('intval', explode('-', $this->dateFrom));

        if (! checkdate($month, $day, $year)) {
            return now()->startOfDay();
        }

        return Carbon::create($year, $month, $day)->startOfDay();
    }

    public function setDayView(string $dayView): void
    {
        if (! in_array($dayView, ['today', 'all'], true)) {
            return;
        }

        $this->dayView = $dayView;
        $this->syncDateRange();
    }

    public function updatedDateFrom(): void
    {
        $this->syncDateRange();
    }

    public function previousDay(): void
    {
        $this->dayView = 'today';
        $this->setSelectedDate($this->getSelectedDate()->subDay());
    }

    public function today(): void
    {
        $this->dayView = 'today';
        $this->setSelectedDate(now());
    }

    public function nextDay(): void
    {
        $this->dayView = 'today';
        $this->setSelectedDate($this->getSelectedDate()->addDay());
    }

    public function previousWeek(): void
    {
        $this->dayView = 'all';
        $this->setSelectedDate($this->getSelectedDate()->subWeek());
    }

    public function nextWeek(): void
    {
        $this->dayView = 'all';
        $this->setSelectedDate($this->getSelectedDate()->addWeek());
    }

    public function thisWeek(): void
    {
        $this->dayView = 'all';
        $this->setSelectedDate(now());
    }

    public function setDateRange(?string $rangeStr): void
    {
        if ($rangeStr && str_contains($rangeStr, ' to ')) {
            [$rangeStr] = explode(' to ', $rangeStr);
        }

        $this->dateFrom = $rangeStr ?: '';
        $this->updatedDateFrom();
    }

    private function setSelectedDate(Carbon $date): void
    {
        $this->dateFrom = $date->copy()->startOfDay()->toDateString();
        $this->syncDateRange();
    }

    private function syncDateRange(): void
    {
        $selectedDate = $this->getSelectedDate();

        $this->dateFrom = $selectedDate->toDateString();
        $this->dateTo = $this->dayView === 'today'
            ? $selectedDate->toDateString()
            : $selectedDate->copy()->startOfWeek(Carbon::MONDAY)->addDays(6)->toDateString();
    }

    #[Computed]
    public function ptList()
    {
        return User::where('role', 'pt')
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
    }

    #[Computed]
    public function bookings()
    {
        $bookingTable = (new PtBooking)->getTable();

        $sessionNumber = PtBooking::query()
            ->from($bookingTable.' as earlier_bookings')
            ->selectRaw('COUNT(*) + 1')
            ->whereColumn('earlier_bookings.membership_id', $bookingTable.'.membership_id')
            ->where('earlier_bookings.is_free', false)
            ->where(function ($query) use ($bookingTable) {
                $query->whereColumn('earlier_bookings.booking_date', '<', $bookingTable.'.booking_date')
                    ->orWhere(function ($query) use ($bookingTable) {
                        $query->whereColumn('earlier_bookings.booking_date', $bookingTable.'.booking_date')
                            ->whereColumn('earlier_bookings.booking_time', '<', $bookingTable.'.booking_time');
                    });
            });

        $query = PtBooking::with(['member', 'pt', 'membership.ptPackage', 'membership.members', 'cancelledBy'])
            ->addSelect(['session_number' => $sessionNumber])
            ->withCasts(['session_number' => 'integer'])
            ->orderBy('booking_date')
            ->orderBy('booking_time');

        if ($this->dayView === 'today') {
            $query->whereDate('booking_date', $this->getSelectedDate()->toDateString());
        } else {
            $weekStart = $this->getWeekStart();
            $weekEnd = $weekStart->copy()->addDays(6);

            $query->whereBetween('booking_date', [$weekStart->toDateString(), $weekEnd->toDateString()]);
        }

        if (! empty($this->search)) {
            $search = '%'.$this->search.'%';
            $query->where(function ($q) use ($search) {
                $q->whereHas('member', function ($sub) use ($search) {
                    $sub->where('name', 'like', $search);
                })
                    ->orWhereHas('membership.members', function ($sub) use ($search) {
                        $sub->where('name', 'like', $search);
                    });
            });
        }

        if (! empty($this->statusFilter)) {
            if ($this->statusFilter === 'pending_cancel') {
                $query->whereNotNull('cancellation_requested_at')
                    ->where('status', 'approved');
            } else {
                $query->where('status', $this->statusFilter);
            }
        }

        if (! empty($this->ptFilter)) {
            $query->where('pt_id', $this->ptFilter);
        }

        return $query->get();
    }

    public function timeSlots(): array
    {
        $slots = [];
        for ($h = 7; $h <= 22; $h++) {
            $start = str_pad((string) $h, 2, '0', STR_PAD_LEFT).':00';
            $end = str_pad((string) ($h + 1), 2, '0', STR_PAD_LEFT).':00';
            $bookable = ! in_array($h, PtBooking::CLOSED_HOURS, true);
            if (! $bookable && ! $this->bookings->contains(fn (PtBooking $booking): bool => (int) $booking->booking_time->format('H') === $h)) {
                continue;
            }

            $slots[] = ['hour' => $h, 'label' => $start.' - '.$end, 'bookable' => $bookable];
        }

        return $slots;
    }

    public function daysOfWeek(): array
    {
        return [
            'senin' => 'Senin',
            'selasa' => 'Selasa',
            'rabu' => 'Rabu',
            'kamis' => 'Kamis',
            'jumat' => 'Jumat',
            'sabtu' => 'Sabtu',
            'minggu' => 'Minggu',
        ];
    }

    public function getBookingsForSlot(Carbon $date, int $hour)
    {
        return $this->bookings->filter(function ($booking) use ($date, $hour) {
            $bookingHour = (int) $booking->booking_time->format('H');

            return $booking->booking_date->isSameDay($date) && $bookingHour === $hour;
        });
    }

    #[Computed]
    public function selectedBooking(): ?PtBooking
    {
        if (! $this->selectedBookingId) {
            return null;
        }

        return PtBooking::with([
            'member', 'pt', 'membership.ptPackage', 'membership.members', 'cancelledBy',
        ])->find($this->selectedBookingId);
    }

    public function openDetailModal($bookingId)
    {
        $this->selectedBookingId = $bookingId;
        $this->showDetailModal = true;
    }

    public function closeDetailModal()
    {
        $this->showDetailModal = false;
        $this->selectedBookingId = null;
    }

    public function approveCancellation($bookingId)
    {
        if (! $this->canManageApprovals()) {
            session()->flash('error', 'Anda tidak memiliki izin untuk melakukan tindakan ini.');

            return;
        }

        $booking = PtBooking::find($bookingId);

        if (! $booking || ! $booking->isCancellationPending()) {
            session()->flash('error', 'Booking tidak ditemukan atau tidak ada request pembatalan.');

            return;
        }

        $booking->update([
            'status' => 'cancelled',
            'cancelled_at' => now(),
        ]);

        session()->flash('success', 'Request pembatalan berhasil disetujui. Booking telah dibatalkan.');
    }

    public function rejectCancellation($bookingId)
    {
        if (! $this->canManageApprovals()) {
            session()->flash('error', 'Anda tidak memiliki izin untuk melakukan tindakan ini.');

            return;
        }

        $booking = PtBooking::find($bookingId);

        if (! $booking || ! $booking->isCancellationPending()) {
            session()->flash('error', 'Booking tidak ditemukan atau tidak ada request pembatalan.');

            return;
        }

        if ($booking->isAttended()) {
            session()->flash('error', 'Booking sudah diabsen, tidak bisa menolak pembatalan.');

            return;
        }

        $booking->update([
            'cancelled_by' => null,
            'cancellation_reason' => null,
            'cancellation_requested_at' => null,
        ]);

        session()->flash('success', 'Request pembatalan ditolak. Booking kembali ke status approved.');
    }

    public function openCancelModal($bookingId)
    {
        $this->cancelBookingId = $bookingId;
        $this->cancelReason = '';
        $this->showDetailModal = false;
        $this->showCancelModal = true;
    }

    public function closeCancelModal()
    {
        $this->showCancelModal = false;
        $this->cancelBookingId = null;
        $this->cancelReason = '';
    }

    public function cancelBooking()
    {
        $this->validate([
            'cancelReason' => 'required|string|min:5|max:500',
        ], [
            'cancelReason.required' => 'Alasan pembatalan wajib diisi.',
            'cancelReason.min' => 'Alasan pembatalan minimal 5 karakter.',
            'cancelReason.max' => 'Alasan pembatalan maksimal 500 karakter.',
        ]);

        $booking = PtBooking::find($this->cancelBookingId);

        if (! $booking || $booking->status !== 'approved') {
            session()->flash('error', 'Booking tidak ditemukan atau status tidak valid.');
            $this->closeCancelModal();

            return;
        }

        $booking->update([
            'status' => 'cancelled',
            'cancelled_by' => Auth::id(),
            'cancelled_at' => now(),
            'cancellation_reason' => $this->cancelReason,
        ]);

        $this->closeCancelModal();
        session()->flash('success', 'Booking berhasil dibatalkan.');
    }

    public function openRejectModal($bookingId)
    {
        $this->rejectBookingId = $bookingId;
        $this->rejectReason = '';
        $this->showDetailModal = false;
        $this->showRejectModal = true;
    }

    public function closeRejectModal()
    {
        $this->showRejectModal = false;
        $this->rejectBookingId = null;
        $this->rejectReason = '';
    }

    public function submitRejectBooking()
    {
        if (! $this->canManageApprovals()) {
            session()->flash('error', 'Anda tidak memiliki izin untuk melakukan tindakan ini.');
            $this->closeRejectModal();

            return;
        }

        $this->validate([
            'rejectReason' => 'required|string|min:5|max:500',
        ], [
            'rejectReason.required' => 'Alasan reject wajib diisi.',
            'rejectReason.min' => 'Alasan reject minimal 5 karakter.',
            'rejectReason.max' => 'Alasan reject maksimal 500 karakter.',
        ]);

        $booking = PtBooking::find($this->rejectBookingId);

        if (! $booking || ! $booking->isPending()) {
            session()->flash('error', 'Booking tidak ditemukan atau status tidak valid.');
            $this->closeRejectModal();

            return;
        }

        $booking->update([
            'status' => 'rejected',
            'rejected_at' => now(),
            'rejection_reason' => $this->rejectReason,
        ]);

        $this->closeRejectModal();
        session()->flash('success', 'Booking berhasil di-reject.');
    }

    public function markAsNoshow($bookingId)
    {
        $booking = PtBooking::find($bookingId);

        if (! $booking || $booking->status !== 'approved' || $booking->attendance !== 'not_yet') {
            session()->flash('error', 'Booking tidak valid untuk ditandai hangus.');

            return;
        }

        $membership = $booking->membership;

        $booking->update(['attendance' => 'noshow']);

        if ($membership && $membership->remaining_sessions > 0) {
            $membership->decrement('remaining_sessions');
            if ($membership->remaining_sessions == 0) {
                $membership->update(['status' => 'completed']);
            }
        }

        session()->flash('success', 'Booking ditandai hangus. Sesi PT berkurang.');
    }

    public function markAsAttended(int $bookingId): void
    {
        if (Auth::user()?->role !== 'admin') {
            session()->flash('error', 'Anda tidak memiliki izin untuk melakukan tindakan ini.');

            return;
        }

        $booking = PtBooking::with('membership')->find($bookingId);

        if (! $booking || ! $booking->isApproved() || ! $booking->isAttendanceNotYet()) {
            session()->flash('error', 'Booking tidak valid untuk ditandai hadir.');

            return;
        }

        $booking->update(['attendance' => 'attended']);

        if (! $booking->is_free && $booking->membership?->remaining_sessions > 0) {
            $booking->membership->decrement('remaining_sessions');

            if ($booking->membership->remaining_sessions === 0) {
                $booking->membership->update(['status' => 'completed']);
            }
        }

        session()->flash('success', 'Booking berhasil ditandai hadir.');
    }

    public function restoreNoshow($bookingId)
    {
        $booking = PtBooking::find($bookingId);

        if (! $booking || $booking->attendance !== 'noshow') {
            session()->flash('error', 'Booking tidak valid untuk direstore.');

            return;
        }

        $membership = $booking->membership;

        $booking->update(['attendance' => 'not_yet']);

        if ($membership) {
            $membership->increment('remaining_sessions');
            if ($membership->status === 'completed') {
                $membership->update(['status' => 'active']);
            }
        }

        session()->flash('success', 'Booking berhasil direstore. Sesi PT dikembalikan.');
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->statusFilter = '';
        $this->ptFilter = '';
        $this->setSelectedDate(now());
    }

    #[Computed]
    public function canChoosePrivateStudio(): bool
    {
        return $this->insertMembershipId && Membership::find($this->insertMembershipId)?->hasNormalPrice();
    }

    public function updatedInsertMembershipId()
    {
        $this->studioType = '';
        $this->resetErrorBag();
    }

    public function updatedInsertType($type)
    {
        if ($type === 'keep') {
            $this->insertIsFree = false;
        } else {
            $this->insertSelectedDays = [];
            $this->insertDayTimes = [];
        }

        $this->resetValidation();
    }

    public function openInsertModal(string $dayKey, int $hour): void
    {
        if (! in_array(sprintf('%02d:00', $hour), PtBooking::bookableTimes(), true)) {
            return;
        }

        $dayOffset = array_search($dayKey, array_keys($this->daysOfWeek()));
        $date = $this->getWeekStart()->copy()->addDays($dayOffset);

        $this->insertDate = $date->format('Y-m-d');
        $this->insertTime = str_pad((string) $hour, 2, '0', STR_PAD_LEFT).':00:00';
        $this->insertWeekStart = $this->getWeekStart()->toDateString();
        $this->insertMembershipId = null;
        $this->studioType = '';
        $this->insertMembershipSearch = '';
        $this->insertType = 'fleksibel';
        $this->insertSelectedDays = [];
        $this->insertDayTimes = [];
        $this->insertPtId = '';
        $this->insertIsFree = false;
        $this->showInsertErrorModal = false;
        $this->insertErrorMessage = '';
        $this->resetErrorBag();
        $this->keepPreview = null;
        $this->showInsertModal = true;
    }

    public function closeInsertModal()
    {
        $this->keepPreview = null;
        $this->showInsertModal = false;
        $this->insertMembershipId = null;
        $this->studioType = '';
        $this->insertMembershipSearch = '';
        $this->insertType = 'fleksibel';
        $this->insertDate = '';
        $this->insertTime = '';
        $this->insertWeekStart = '';
        $this->insertSelectedDays = [];
        $this->insertDayTimes = [];
        $this->insertPtId = '';
        $this->insertIsFree = false;
        $this->showInsertErrorModal = false;
        $this->insertErrorMessage = '';
        $this->resetValidation();
    }

    public function closeInsertErrorModal(): void
    {
        $this->showInsertErrorModal = false;
        $this->insertErrorMessage = '';
    }

    private function showInsertCapacityError(): void
    {
        $this->resetValidation('insertBooking');
        $this->insertErrorMessage = 'Kuota booking paket PT sudah habis.';
        $this->showInsertErrorModal = true;
    }

    public function getMembershipSessionNumber(int $membershipId): int
    {
        $countBefore = PtBooking::where('membership_id', $membershipId)
            ->where('is_free', false)
            ->where(function ($query) {
                $query->where('booking_date', '<', $this->insertDate)
                    ->orWhere(function ($q) {
                        $q->where('booking_date', $this->insertDate)
                            ->where('booking_time', '<', $this->insertTime);
                    });
            })
            ->count();

        return $countBefore + 1;
    }

    public function approveBooking(int $bookingId): void
    {
        if (! $this->canManageApprovals()) {
            session()->flash('error', 'Anda tidak memiliki izin untuk melakukan tindakan ini.');

            return;
        }

        $booking = PtBooking::find($bookingId);

        if (! $booking || ! $booking->isPending()) {
            session()->flash('error', 'Booking tidak ditemukan atau status tidak valid.');

            return;
        }

        try {
            $approved = DB::transaction(function () use ($booking): bool {
                $membership = Membership::query()->lockForUpdate()->find($booking->membership_id);
                $pendingBooking = PtBooking::query()->lockForUpdate()->find($booking->id);

                if (! $pendingBooking?->isPending() || $pendingBooking->membership_id !== $booking->membership_id) {
                    return false;
                }

                $startOnApproval = app(StartPtMembershipOnApproval::class);
                if ($membership && $startOnApproval->needsDates($membership)) {
                    $membership->update($startOnApproval->datesFor($membership, $pendingBooking->booking_date->toDateString()));
                }

                return $pendingBooking->update(['status' => 'approved']);
            }, 3);
        } catch (ValidationException $exception) {
            session()->flash('error', $exception->validator->errors()->first());

            return;
        }

        if (! $approved) {
            session()->flash('error', 'Booking tidak ditemukan atau status tidak valid.');

            return;
        }

        $this->showDetailModal = false;
        session()->flash('success', 'Booking berhasil di-approve.');
    }

    public function deleteBooking($bookingId)
    {
        $booking = PtBooking::find($bookingId);

        if (! $booking) {
            session()->flash('error', 'Booking tidak ditemukan.');

            return;
        }

        if (in_array(Auth::user()->role, ['kasir_gym', 'manager_offline'], true) && $booking->status === 'approved') {
            session()->flash('error', 'Anda tidak memiliki izin untuk menghapus booking approved.');

            return;
        }

        $booking->delete();
        $this->closeDetailModal();
        session()->flash('success', 'Booking berhasil dihapus.');
    }

    public function selectMembership(int $id): void
    {
        $membership = Membership::query()->bookableByAdmin()->find($id);
        if (! $membership || $this->insertMembershipWarning($membership) !== null) {
            return;
        }

        $this->insertMembershipId = $id;
        $this->studioType = '';
        $this->insertMembershipSearch = '';

        $this->insertPtId = $membership->pt_id;

        $this->resetErrorBag();
    }

    #[Computed]
    public function filteredMemberships()
    {
        $query = Membership::with(['user', 'ptPackage', 'personalTrainer', 'renewalSuccessor'])->withCount('quotaBookings')
            ->withExists('approvedPtBookings')
            ->where(function ($options) {
                $options->where(fn ($bookable) => $bookable->bookableByAdmin());

                if ($this->insertDate) {
                    $options->orWhere(fn ($expired) => $expired
                        ->whereIn('status', ['active', 'completed'])
                        ->whereNotNull('pt_package_id')->whereNotNull('pt_id')
                        ->whereDate('pt_end_date', '<', $this->insertDate));
                }
            });

        if (! empty($this->insertMembershipSearch)) {
            $search = '%'.$this->insertMembershipSearch.'%';
            $query->where(function ($q) use ($search) {
                $q->whereHas('user', fn ($sub) => $sub->where('name', 'like', $search))
                    ->orWhereHas('personalTrainer', fn ($sub) => $sub->where('name', 'like', $search));
            });
        }

        return $query->orderBy('start_date', 'desc')
            ->limit(50)
            ->get();
    }

    protected function insertMembershipWarning(Membership $membership): ?string
    {
        if ($membership->availableBookingSessions() === 0) {
            return 'Kuota booking paket PT sudah habis.';
        }

        $renewed = in_array($membership->status, ['active', 'completed'], true) && $membership->hasRenewalSuccessor();
        $endDate = $renewed ? null : $membership->pt_end_date?->toDateString();
        $inactive = ($membership->status !== 'active' || ! $membership->is_active) && ! $renewed;

        if (($this->insertType === 'fleksibel' || $inactive) && $endDate && $this->insertDate > $endDate) {
            if (! $inactive && Auth::user()->isHeadCoach() && app(StartPtMembershipOnApproval::class)->needsDates($membership)) {
                return null;
            }

            $session = Carbon::parse($this->insertDate)->locale('id')->isoFormat('D MMMM YYYY');
            $expiry = $membership->pt_end_date->locale('id')->isoFormat('D MMMM YYYY');

            return "Booking tidak bisa dibuat karena tanggal sesi {$session} melewati tanggal akhir PT {$expiry}.";
        }

        return $inactive ? 'Booking tidak bisa dibuat karena membership tidak aktif.' : null;
    }

    public function editKeepBooking(): void
    {
        $this->keepPreview = null;
        $this->resetValidation();
    }

    public function confirmKeepBooking(CreateKeepPtBookings $createKeepPtBookings): void
    {
        if ($this->keepPreview !== null && $this->keepPreview['eligible'] !== [] && $this->insertType === 'keep') {
            $confirmed = $this->keepPreview;
            $this->keepPreview = null;
            $this->processInsertBooking($createKeepPtBookings, $confirmed);
        }
    }

    public function saveInsertBooking(CreateKeepPtBookings $createKeepPtBookings): void
    {
        $this->keepPreview = null;
        $this->processInsertBooking($createKeepPtBookings, null);
    }

    private function processInsertBooking(CreateKeepPtBookings $createKeepPtBookings, ?array $confirmed): void
    {
        $rules = [
            'studioType' => ['required', Rule::in(['private_studio', 'regular'])],
            'insertMembershipId' => ['required', 'integer', Rule::exists((new Membership)->getTable(), 'id')],
            'insertPtId' => ['required', 'integer', Rule::exists((new User)->getTable(), 'id')],
            'insertType' => ['required', Rule::in(['fleksibel', 'keep'])],
            'insertIsFree' => ['boolean'],
        ];

        if ($this->insertType === 'keep') {
            $rules['insertWeekStart'] = ['required', 'date'];
            $rules['insertSelectedDays'] = ['required', 'array', 'min:1'];
            $rules['insertSelectedDays.*'] = ['required', 'string', 'distinct', Rule::in(array_keys($this->daysOfWeek()))];
            $rules['insertDayTimes'] = ['required', 'array'];

            foreach ((array) $this->insertSelectedDays as $day) {
                if (is_string($day) && array_key_exists($day, $this->daysOfWeek())) {
                    $rules['insertDayTimes.'.$day] = ['required', Rule::in(PtBooking::bookableTimes())];
                }
            }
        } else {
            $rules['insertDate'] = ['required', 'date_format:Y-m-d'];
            $rules['insertTime'] = ['bail', 'required', 'date_format:H:i,H:i:s', function ($attribute, string $value, \Closure $fail): void {
                if (in_array((int) $value, PtBooking::CLOSED_HOURS, true)) {
                    $fail('Jam ini ditutup untuk booking baru.');
                }
            }];
        }

        $validated = $this->validate($rules, [
            'studioType.required' => 'Pilih Private Studio atau Regular.',
            'studioType.in' => 'Pilihan studio tidak valid.',
            'insertMembershipId.required' => 'Pilih membership terlebih dahulu.',
            'insertMembershipId.exists' => 'Membership tidak valid.',
            'insertPtId.required' => 'Pilih coach terlebih dahulu.',
            'insertPtId.exists' => 'Coach tidak valid.',
            'insertType.required' => 'Pilih tipe booking terlebih dahulu.',
            'insertType.in' => 'Tipe booking tidak valid.',
            'insertDate.required' => 'Tanggal booking wajib tersedia.',
            'insertDate.date_format' => 'Tanggal booking tidak valid.',
            'insertTime.required' => 'Waktu booking wajib tersedia.',
            'insertTime.date_format' => 'Waktu booking tidak valid.',
            'insertWeekStart.required' => 'Minggu awal booking wajib tersedia.',
            'insertWeekStart.date' => 'Minggu awal booking tidak valid.',
            'insertSelectedDays.required' => 'Pilih minimal satu hari untuk booking Keep.',
            'insertSelectedDays.min' => 'Pilih minimal satu hari untuk booking Keep.',
            'insertSelectedDays.*.in' => 'Hari booking Keep tidak valid.',
            'insertSelectedDays.*.distinct' => 'Hari booking Keep tidak boleh duplikat.',
            'insertDayTimes.required' => 'Waktu untuk hari terpilih wajib diisi.',
            'insertDayTimes.*.required' => 'Waktu untuk hari terpilih wajib diisi.',
            'insertDayTimes.*.in' => 'Pilih jam booking yang tersedia.',
        ]);

        if ($validated['insertType'] === 'keep' && $this->insertIsFree) {
            $this->addError('insertIsFree', 'Sesi Gratis tidak tersedia untuk booking Keep.');

            return;
        }

        $status = Auth::user()->isHeadCoach() ? 'approved' : 'pending';

        if ($validated['insertType'] === 'keep') {
            $dayTimes = collect($validated['insertSelectedDays'])
                ->mapWithKeys(fn (string $day): array => [$day => $validated['insertDayTimes'][$day]])
                ->all();
            $result = $createKeepPtBookings->execute(
                membershipId: (int) $validated['insertMembershipId'],
                ptId: (int) $validated['insertPtId'],
                weekStart: Carbon::parse($validated['insertWeekStart']),
                dayTimes: $dayTimes,
                status: $status,
                studioType: $this->studioType,
                previewOnly: $confirmed === null,
                confirmedPreview: $confirmed,
            );

            if (isset($result['preview'])) {
                $this->keepPreview = $result['preview'];

                if ($confirmed !== null) {
                    $this->addError('insertBooking', 'Jadwal berubah. Periksa kembali pratinjau sebelum menyimpan.');
                }

                return;
            }

            if ($result['created_count'] === 0) {
                if ($result['stop_reason'] === 'no_capacity') {
                    $this->showInsertCapacityError();

                    return;
                }

                $message = match ($result['stop_reason']) {
                    'pt_end_date' => 'Tidak ada jadwal Keep yang dapat dibuat sebelum masa PT berakhir.',
                    'invalid_pattern' => 'Pola hari dan waktu booking Keep tidak valid.',
                    default => 'Membership tidak valid atau sisa sesi sudah habis.',
                };

                $this->addError('insertBooking', $message);

                return;
            }

            $createdCount = $result['created_count'];
            $message = $result['stop_reason'] === 'pt_end_date'
                ? "{$createdCount} booking Keep berhasil ditambahkan sampai masa PT berakhir."
                : "{$createdCount} booking Keep berhasil ditambahkan.";

            $this->closeInsertModal();
            session()->flash('success', $message);

            return;
        }

        $result = app(PtStudioBooking::class)->transaction($this->studioType, function () use ($validated, $status): string {
            $membership = Membership::query()
                ->bookableByAdmin()
                ->lockForUpdate()
                ->find($validated['insertMembershipId']);

            if (! $membership) {
                return 'invalid_membership';
            }

            $startOnApproval = app(StartPtMembershipOnApproval::class);
            $membershipDates = $status === 'approved' && $startOnApproval->needsDates($membership)
                ? $startOnApproval->datesFor($membership, $validated['insertDate'])
                : null;
            $endDate = $membership->hasRenewalSuccessor()
                ? null
                : ($membershipDates['pt_end_date'] ?? $membership->pt_end_date?->toDateString());
            if ($endDate !== null && $validated['insertDate'] > $endDate) {
                throw \Illuminate\Validation\ValidationException::withMessages(['insertDate' => 'Tanggal sesi melewati masa berlaku paket PT.']);
            }

            if ($membership->availableBookingSessions() === 0) {
                return 'no_capacity';
            }

            app(PtStudioBooking::class)->validate($membership, $validated['studioType'], Carbon::parse($validated['insertDate'].' '.$validated['insertTime']));

            if ($membershipDates !== null) {
                $membership->update($membershipDates);
            }

            PtBooking::create([
                'studio_type' => $validated['studioType'],
                'membership_id' => $membership->id,
                'member_id' => $membership->user_id,
                'pt_id' => $validated['insertPtId'],
                'booking_date' => $validated['insertDate'],
                'booking_time' => $validated['insertTime'],
                'status' => $status,
                'type' => 'fleksibel',
                'attendance' => 'not_yet',
                'is_free' => $validated['insertIsFree'],
            ]);

            return 'created';
        });

        if ($result !== 'created') {
            if ($result === 'no_capacity') {
                $this->showInsertCapacityError();

                return;
            }

            $this->addError('insertBooking', 'Membership tidak valid atau sisa sesi sudah habis.');

            return;
        }

        $this->closeInsertModal();
        session()->flash('success', 'Booking berhasil ditambahkan.');
    }

    public function openChangeCoachModal($bookingId)
    {
        $booking = PtBooking::find($bookingId);

        if (! $booking) {
            session()->flash('error', 'Booking tidak ditemukan.');

            return;
        }

        $this->changeCoachBookingId = $bookingId;
        $this->newCoachId = $booking->pt_id ?? '';
        $this->newIsFree = $booking->is_free ?? false;
        $this->editStudioType = $booking->studio_type ?? '';
        $this->resetErrorBag();
        $this->showChangeCoachModal = true;
    }

    public function closeChangeCoachModal()
    {
        $this->showChangeCoachModal = false;
        $this->changeCoachBookingId = null;
        $this->newCoachId = '';
        $this->editStudioType = '';
        $this->newIsFree = false;
    }

    public function saveChangeCoach()
    {
        $this->validate([
            'newCoachId' => 'required|exists:users,id',
        ], [
            'newCoachId.required' => 'Pilih coach baru terlebih dahulu.',
        ]);

        $booking = PtBooking::find($this->changeCoachBookingId);

        if (! $booking) {
            session()->flash('error', 'Booking tidak ditemukan.');
            $this->closeChangeCoachModal();

            return;
        }

        app(PtStudioBooking::class)->transaction('private_studio', function (): void {
            $booking = PtBooking::query()->lockForUpdate()->findOrFail($this->changeCoachBookingId);
            abort_unless(in_array($booking->status, ['pending', 'approved'], true), 403);
            $this->validate([
                'editStudioType' => [$booking->studio_type === null ? 'nullable' : 'required', Rule::in(['private_studio', 'regular'])],
                'newIsFree' => ['boolean'],
            ], [
                'editStudioType.required' => 'Pilih Private Studio atau Regular.',
                'editStudioType.in' => 'Pilihan studio tidak valid.',
            ]);
            $studioType = $this->editStudioType === '' ? null : $this->editStudioType;
            if ($studioType !== null && $studioType !== $booking->studio_type) {
                $membership = Membership::query()->lockForUpdate()->findOrFail($booking->membership_id);
                try {
                    app(PtStudioBooking::class)->validate(
                        $membership,
                        $studioType,
                        $booking->booking_date->copy()->setTimeFrom($booking->booking_time),
                        $booking->id,
                    );
                } catch (\Illuminate\Validation\ValidationException $exception) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['editStudioType' => $exception->errors()['studioType']]);
                }
            }
            $isFree = (bool) $this->newIsFree;
            if ($booking->isAttended() && $booking->is_free !== $isFree) {
                $membership = Membership::query()->lockForUpdate()->findOrFail($booking->membership_id);
                if (! $isFree && $membership->remaining_sessions <= 0) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'newIsFree' => 'Sisa sesi sudah habis. Booking Hadir tidak dapat diubah menjadi sesi berbayar.',
                    ]);
                }

                $membership->remaining_sessions += $isFree ? 1 : -1;
                if ($membership->remaining_sessions === 0) {
                    $membership->status = 'completed';
                } elseif ($membership->status === 'completed' && ($membership->pt_end_date === null || $membership->pt_end_date->gte(today()))) {
                    $membership->status = 'active';
                }
                $membership->save();
            }

            $booking->update([
                'pt_id' => $this->newCoachId,
                'is_free' => $this->newIsFree,
                'studio_type' => $studioType,
            ]);
        });

        $this->closeChangeCoachModal();
        session()->flash('success', 'Booking berhasil diperbarui.');
    }
}; ?>

<div class="admin-booking-page">
    @if (session()->has('success'))
        <div class="mb-4 p-3 bg-green-950 border border-green-400 text-green-300 rounded text-sm">
            {{ session('success') }}
        </div>
    @endif
    @if (session()->has('error'))
        <div class="mb-4 p-3 bg-red-950 border border-red-400 text-red-300 rounded text-sm">
            {{ session('error') }}
        </div>
    @endif

    <div class="flex sm:flex-row flex-col justify-between items-center mb-6">
        <h5 class="text-xl font-semibold text-brand">PT Schedule</h5>
    </div>

    <div x-data="bookingDayFilter" class="relative overflow-hidden bg-neutral-primary-soft shadow-xs rounded-md border border-default">
        <div class="p-4 flex flex-col md:flex-row items-center justify-between gap-4">
            <div class="relative w-full md:w-auto md:flex-1">
                <div class="absolute inset-y-0 start-0 flex items-center ps-3 pointer-events-none">
                    <svg class="w-4 h-4 text-body" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" width="24" height="24" fill="none" viewBox="0 0 24 24"><path stroke="currentColor" stroke-linecap="round" stroke-width="2" d="m21 21-3.5-3.5M17 10a7 7 0 1 1-14 0 7 7 0 0 1 14 0Z"/></svg>
                </div>
                <input type="text" wire:model.live.debounce.300ms="search" class="block w-full max-w-sm ps-9 pe-3 py-2.5 bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs placeholder:text-body" placeholder="Cari nama member...">
            </div>

            <div class="flex items-center gap-3 w-full md:w-auto flex-wrap">
                {{-- <select wire:model.live="statusFilter" class="bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs block w-full md:w-40 ps-3 pe-8 py-2.5">
                    <option value="">Semua Status</option>
                    <option value="pending">Pending</option>
                    <option value="approved">Approved</option>
                    <option value="cancelled">Cancelled</option>
                    <option value="rejected">Rejected</option>
                    <option value="pending_cancel">Pending Cancel</option>
                </select> --}}

                <select wire:model.live="ptFilter" class="bg-neutral-secondary-medium border border-default-medium text-heading text-sm rounded-base focus:ring-brand focus:border-brand shadow-xs block w-full md:w-48 ps-3 pe-8 py-2.5">
                    <option value="">Semua PT</option>
                    @foreach($this->ptList as $pt)
                        <option value="{{ $pt->id }}">{{ $pt->name }}</option>
                    @endforeach
                </select>

                <button wire:click="clearFilters" class="inline-flex items-center gap-1 px-3 py-2.5 text-sm font-medium text-body bg-neutral-secondary-medium border border-default-medium rounded hover:bg-neutral-secondary-dark transition-colors">
                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18M7 12h10M11 18h2"/></svg>
                    Clear
                </button>
            </div>
        </div>

        <div class="p-4 border-t border-default-medium flex flex-col md:flex-row items-center justify-between gap-4">
            <div class="flex w-full flex-wrap items-center gap-2 md:w-auto">
                <button wire:click="previousDay" x-on:click="dayView = 'today'" x-show="dayView === 'today'" class="inline-flex items-center gap-1 px-3 py-2 text-sm font-medium text-body bg-neutral-secondary-medium border border-default-medium rounded hover:bg-neutral-secondary-dark transition-colors sm:hidden">
                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/></svg>
                    Kemarin
                </button>
                <button wire:click="today" x-on:click="dayView = 'today'" x-show="dayView === 'today'" class="inline-flex items-center gap-1 px-3 py-2 text-sm font-medium text-black bg-brand border border-brand rounded hover:bg-brand-strong transition-colors sm:hidden">
                    Hari Ini
                </button>
                <button wire:click="nextDay" x-on:click="dayView = 'today'" x-show="dayView === 'today'" class="inline-flex items-center gap-1 px-3 py-2 text-sm font-medium text-body bg-neutral-secondary-medium border border-default-medium rounded hover:bg-neutral-secondary-dark transition-colors sm:hidden">
                    Besok
                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg>
                </button>
                <button wire:click="previousWeek" x-on:click="dayView = 'all'" x-show="dayView === 'all'" class="hidden items-center gap-1 px-3 py-2 text-sm font-medium text-body bg-neutral-secondary-medium border border-default-medium rounded hover:bg-neutral-secondary-dark transition-colors sm:inline-flex">
                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/></svg>
                    Minggu Lalu
                </button>
                <button wire:click="thisWeek" x-on:click="dayView = 'all'" x-show="dayView === 'all'" class="hidden items-center gap-1 px-3 py-2 text-sm font-medium text-black bg-brand border border-brand rounded hover:bg-brand-strong transition-colors sm:inline-flex">
                    Minggu Ini
                </button>
                <button wire:click="nextWeek" x-on:click="dayView = 'all'" x-show="dayView === 'all'" class="hidden items-center gap-1 px-3 py-2 text-sm font-medium text-body bg-neutral-secondary-medium border border-default-medium rounded hover:bg-neutral-secondary-dark transition-colors sm:inline-flex">
                    Minggu Depan
                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg>
                </button>
                <input type="date" wire:model.change.live="dateFrom"
                    x-on:change="selectDate"
                    class="px-3 py-2 text-sm font-medium text-heading bg-neutral-secondary-medium border border-default-medium rounded focus:ring-brand focus:border-brand shadow-xs"
                    title="Pilih tanggal jadwal">
            </div>
            <div class="hidden w-full items-center justify-center sm:flex md:w-auto md:justify-end">
                <span x-show="dayView === 'all'" class="text-sm font-medium text-heading">
                    {{ $this->getWeekStart()->locale('id')->isoFormat('D MMM YYYY') }} - {{ $this->getWeekStart()->copy()->addDays(6)->locale('id')->isoFormat('D MMM YYYY') }}
                </span>
            </div>
        </div>

        <div class="overflow-hidden">
            @php
                $selectedDate = $this->getSelectedDate();
                $weekStart = $this->getWeekStart();
                $dayLabels = $this->daysOfWeek();
            @endphp
            <table data-responsive-table data-responsive-breakpoint="xl" data-booking-schedule
                x-bind:data-day-view="dayView"
                class="table-fixed w-full text-sm text-left text-body border-collapse">
                <caption data-booking-schedule-today-header x-show="dayView === 'today'"
                    class="text-left text-sm font-semibold text-heading sm:hidden">
                    {{ $this->getSelectedDate()->locale('id')->isoFormat('dddd, D MMMM YYYY') }}
                </caption>
                <thead class="text-sm text-body bg-neutral-secondary-medium border-b border-default-medium">
                    <tr>
                        <th scope="col" class="px-4 py-3 font-medium border-r border-default-medium w-28">Time</th>
                        @foreach($dayLabels as $dayKey => $dayName)
                            @php
                                $dayDate = $weekStart->copy()->addDays($loop->index);
                            @endphp
                            <th scope="col" data-date="{{ $dayDate->toDateString() }}"
                                class="{{ $dayDate->isSameDay($selectedDate) ? '' : 'hidden sm:table-cell' }} px-4 py-3 font-medium text-center border-r border-default-medium">
                                {{ $dayName }}
                                <div class="text-xs font-normal text-body mt-0.5">
                                    {{ $dayDate->locale('id')->isoFormat('D MMM') }}
                                </div>
                            </th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse($this->timeSlots() as $slot)
                        <tr class="bg-neutral-primary-soft border-b border-default hover:bg-neutral-secondary-medium/50">
                            <td class="px-4 py-3 font-medium text-heading border-r border-default-medium bg-neutral-secondary-medium/30">
                                {{ $slot['label'] }}
                            </td>
                            @foreach(array_keys($dayLabels) as $dayKey)
                                @php
                                    $dayDate = $weekStart->copy()->addDays($loop->index);
                                    $slotBookings = $this->getBookingsForSlot($dayDate, $slot['hour']);
                                @endphp
                                <td data-date="{{ $dayDate->toDateString() }}"
                                    class="{{ $dayDate->isSameDay($selectedDate) ? '' : 'hidden sm:table-cell' }} min-w-0 max-w-full overflow-hidden px-2 py-2 border-r border-default align-top">
                                    <div class="flex w-full min-w-0 max-w-full flex-col gap-1.5">
                                        @foreach($slotBookings as $booking)
                                            <div wire:key="booking-{{ $booking->id }}"
                                                wire:click="openDetailModal({{ $booking->id }})"
                                                class="w-full min-w-0 max-w-full overflow-hidden cursor-pointer p-2 rounded border text-xs transition-colors
                                                @if($booking->status === 'cancelled') bg-neutral-primary-soft border-default opacity-60
                                                @elseif($booking->isRejected()) bg-red-950/40 border-red-800
                                                @elseif($booking->isPending()) bg-orange-950/40 border-orange-800
                                                @elseif($booking->isCancellationPending()) bg-yellow-950/40 border-yellow-800
                                                @else bg-green-950/40 border-green-800
                                                @endif">
                                                @php
                                                    $memberWhatsAppUrl = $booking->member
                                                        ? $this->whatsAppUrl($booking, $booking->member)
                                                        : null;
                                                @endphp
                                                <div class="flex w-full min-w-0 max-w-full items-start gap-1.5">
                                                    <div data-booking-card-name="member" class="w-full min-w-0 max-w-full whitespace-normal wrap-anywhere font-semibold text-heading">{{ Str::of($booking->member?->name ?? '-')->squish() }}</div>
                                                    @if($memberWhatsAppUrl)
                                                        <a href="{{ $memberWhatsAppUrl }}"
                                                            target="_blank"
                                                            rel="noopener noreferrer"
                                                            x-on:click.stop
                                                            title="Kirim jadwal {{ $booking->member->name }} ke WhatsApp {{ ltrim(parse_url($memberWhatsAppUrl, PHP_URL_PATH), '/') }}"
                                                            aria-label="Kirim jadwal {{ $booking->member->name }} ke WhatsApp {{ ltrim(parse_url($memberWhatsAppUrl, PHP_URL_PATH), '/') }}"
                                                            class="inline-flex size-6 shrink-0 items-center justify-center rounded-full bg-green-600 text-white shadow-xs transition-colors hover:bg-green-700 focus:outline-none focus:ring-2 focus:ring-green-300">
                                                            <svg class="size-3.5" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                                                <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8.5 11.5 11 14l4.5-5m5.5 3a9 9 0 0 1-13.8 7.6L3 21l1.4-4.2A9 9 0 1 1 21 12Z"/>
                                                            </svg>
                                                            <span class="sr-only">Kirim jadwal {{ $booking->member->name }} ke WhatsApp {{ ltrim(parse_url($memberWhatsAppUrl, PHP_URL_PATH), '/') }}</span>
                                                        </a>
                                                    @endif
                                                </div>
                                                @if($booking->membership && $booking->membership->members)
                                                    @foreach($booking->membership->members->where('id', '!=', $booking->member_id) as $member)
                                                        @php
                                                            $memberWhatsAppUrl = $this->whatsAppUrl($booking, $member);
                                                        @endphp
                                                        <div wire:key="booking-{{ $booking->id }}-member-{{ $member->id }}"
                                                            class="flex w-full min-w-0 max-w-full items-start gap-1.5">
                                                            <div data-booking-card-name="member" class="w-full min-w-0 max-w-full whitespace-normal wrap-anywhere font-semibold text-heading">{{ Str::of($member->name)->squish() }}</div>
                                                            @if($memberWhatsAppUrl)
                                                                <a href="{{ $memberWhatsAppUrl }}"
                                                                    target="_blank"
                                                                    rel="noopener noreferrer"
                                                                    x-on:click.stop
                                                                    title="Kirim jadwal {{ $member->name }} ke WhatsApp {{ ltrim(parse_url($memberWhatsAppUrl, PHP_URL_PATH), '/') }}"
                                                                    aria-label="Kirim jadwal {{ $member->name }} ke WhatsApp {{ ltrim(parse_url($memberWhatsAppUrl, PHP_URL_PATH), '/') }}"
                                                                    class="inline-flex size-6 shrink-0 items-center justify-center rounded-full bg-green-600 text-white shadow-xs transition-colors hover:bg-green-700 focus:outline-none focus:ring-2 focus:ring-green-300">
                                                                    <svg class="size-3.5" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                                                        <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8.5 11.5 11 14l4.5-5m5.5 3a9 9 0 0 1-13.8 7.6L3 21l1.4-4.2A9 9 0 1 1 21 12Z"/>
                                                                    </svg>
                                                                    <span class="sr-only">Kirim jadwal {{ $member->name }} ke WhatsApp {{ ltrim(parse_url($memberWhatsAppUrl, PHP_URL_PATH), '/') }}</span>
                                                                </a>
                                                            @endif
                                                        </div>
                                                    @endforeach
                                                @endif
                                                <div>{{ $booking->studioLabel() }}</div>
                                                <div data-booking-card-name="coach" class="mt-0.5 w-full min-w-0 max-w-full whitespace-normal wrap-anywhere text-body">{{ Str::of($booking->pt?->name ?? '-')->squish()->after(' ')->before(' ') }}</div>
                                                <div class="mt-1 flex min-w-0 max-w-full flex-wrap items-center gap-1">
                                                    @if($booking->isCancellationPending())
                                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-medium bg-yellow-950 text-yellow-300">Pending Cancel</span>
                                                    @else
                                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-medium capitalize
                                                            @if($booking->status === 'pending') bg-orange-950 text-orange-300
                                                            @elseif($booking->status === 'approved') bg-green-950 text-green-300
                                                            @elseif($booking->status === 'cancelled') bg-neutral-secondary-medium text-body
                                                            @elseif($booking->status === 'rejected') bg-red-950 text-red-300
                                                            @else bg-neutral-secondary-medium text-heading
                                                            @endif">
                                                            {{ $booking->status }}
                                                        </span>
                                                    @endif
                                                    @if($booking->is_free)
                                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-medium bg-purple-950 text-purple-300">Free</span>
                                                    @endif
                                                    @if($booking->status === 'approved')
                                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-medium capitalize
                                                            @if($booking->attendance === 'attended') bg-green-950 text-green-300
                                                            @elseif($booking->attendance === 'noshow') bg-red-950 text-red-300
                                                            @else bg-neutral-secondary-medium text-body
                                                            @endif">
                                                            @if($booking->attendance === 'attended') Hadir
                                                            @elseif($booking->attendance === 'noshow') Hangus
                                                            @elseif($booking->attendance === 'not_yet' && $booking->booking_date->lt(today(config('app.timezone')))) Tidak Hadir
                                                            @else Belum
                                                            @endif
                                                        </span>
                                                    @endif
                                                </div>
                                            </div>
                                        @endforeach

                                        @if($slot['bookable'])
                                            <div wire:click="openInsertModal('{{ $dayKey }}', {{ $slot['hour'] }})"
                                                class="w-full min-w-0 max-w-full overflow-hidden cursor-pointer hover:bg-brand/10 rounded flex items-center justify-center transition-colors
                                                @if($slotBookings->isEmpty()) min-h-[60px] bg-brand/5 @else py-1 border border-dashed border-brand/30 @endif">
                                                <svg class="w-5 h-5 text-brand" xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 5v14M5 12h14"/></svg>
                                            </div>
                                        @endif
                                    </div>
                                </td>
                            @endforeach
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="px-6 py-8 text-center text-body">
                                Tidak ada data slot waktu.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if($showCancelModal)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 backdrop-blur-sm" wire:click.self="closeCancelModal">
            <div class="bg-neutral-primary-soft rounded-lg shadow-xl w-full max-w-md mx-4 p-6" @click.stop>
                <div class="flex justify-between items-center mb-4">
                    <h3 class="text-lg font-semibold text-heading">Alasan Pembatalan</h3>
                    <button type="button" wire:click="closeCancelModal" class="text-gray-400 hover:text-heading">
                        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                    </button>
                </div>

                @if($errors->any())
                    <div class="mb-4 p-3 bg-red-950 border border-red-400 text-red-300 rounded text-sm">
                        <ul class="list-disc list-inside">
                            @foreach($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <form wire:submit.prevent="cancelBooking" class="space-y-4">
                    <div>
                        <label for="cancelReason" class="block text-sm font-medium text-body mb-1">
                            Alasan Pembatalan <span class="text-red-400">*</span>
                        </label>
                        <textarea id="cancelReason" wire:model="cancelReason" rows="4"
                            class="block w-full px-3 py-2 bg-neutral-primary-soft border border-default-medium rounded-md text-sm focus:ring-brand focus:border-brand"
                            placeholder="Silakan isi alasan mengapa booking ini dibatalkan..."></textarea>
                        @error('cancelReason') <span class="text-sm text-red-300">{{ $message }}</span> @enderror
                    </div>

                    <div class="flex gap-3 pt-2">
                        <button type="button" wire:click="closeCancelModal"
                            class="flex-1 px-4 py-2 text-sm font-medium text-body bg-neutral-secondary-medium rounded-md hover:bg-neutral-secondary-dark">
                            Batal
                        </button>
                        <button type="submit" wire:loading.attr="disabled"
                            class="flex-1 px-4 py-2 text-sm font-medium text-white bg-red-600 rounded-md hover:bg-red-700 disabled:opacity-50">
                            <span wire:loading.remove wire:target="cancelBooking">Batalkan Booking</span>
                            <span wire:loading wire:target="cancelBooking">Menyimpan...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @if($showRejectModal)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 backdrop-blur-sm" wire:click.self="closeRejectModal">
            <div class="bg-neutral-primary-soft rounded-lg shadow-xl w-full max-w-md mx-4 p-6" @click.stop>
                <div class="flex justify-between items-center mb-4">
                    <h3 class="text-lg font-semibold text-heading">Alasan Reject</h3>
                    <button type="button" wire:click="closeRejectModal" class="text-gray-400 hover:text-heading">
                        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                    </button>
                </div>

                @if($errors->any())
                    <div class="mb-4 p-3 bg-red-950 border border-red-400 text-red-300 rounded text-sm">
                        <ul class="list-disc list-inside">
                            @foreach($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <form wire:submit.prevent="submitRejectBooking" class="space-y-4">
                    <div>
                        <label for="rejectReason" class="block text-sm font-medium text-body mb-1">
                            Alasan Reject <span class="text-red-400">*</span>
                        </label>
                        <textarea id="rejectReason" wire:model="rejectReason" rows="4"
                            class="block w-full px-3 py-2 bg-neutral-primary-soft border border-default-medium rounded-md text-sm focus:ring-brand focus:border-brand"
                            placeholder="Silakan isi alasan mengapa booking ini di-reject..."></textarea>
                        @error('rejectReason') <span class="text-sm text-red-300">{{ $message }}</span> @enderror
                    </div>

                    <div class="flex gap-3 pt-2">
                        <button type="button" wire:click="closeRejectModal"
                            class="flex-1 px-4 py-2 text-sm font-medium text-body bg-neutral-secondary-medium rounded-md hover:bg-neutral-secondary-dark">
                            Batal
                        </button>
                        <button type="submit" wire:loading.attr="disabled"
                            class="flex-1 px-4 py-2 text-sm font-medium text-white bg-red-600 rounded-md hover:bg-red-700 disabled:opacity-50">
                            <span wire:loading.remove wire:target="submitRejectBooking">Reject Booking</span>
                            <span wire:loading wire:target="submitRejectBooking">Menyimpan...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @if($showDetailModal && $this->selectedBooking)
        @php
            $booking = $this->selectedBooking;
            $membership = $booking->membership;
            $totalSessions = $membership?->total_sessions;
            $remainingSessions = $membership?->remaining_sessions;
            $usedSessions = $membership ? max(0, $totalSessions - $remainingSessions) : null;
            $sessionProgress = $totalSessions > 0 ? (int) round(min(100, max(0, $usedSessions / $totalSessions * 100))) : 0;
            $initials = str($booking->member?->name ?? '')->squish()->explode(' ')->filter()->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->implode('');
            $detailFields = [
                ['label' => 'Paket', 'value' => $membership?->ptPackage?->name ?? '-', 'icon' => 'M6 7v10M3 10v4m15-7v10m3-7v4M6 12h12'],
                ['label' => 'Coach', 'value' => $booking->pt?->name ?? '-', 'icon' => 'M20 21v-2a7 7 0 0 0-14 0v2M12 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8'],
                ['label' => 'Tanggal', 'value' => $booking->booking_date?->locale('id')->isoFormat('dddd, D MMM YYYY') ?? '-', 'icon' => 'M8 2v4m8-4v4M3 10h18M5 4h14a2 2 0 0 1 2 2v14H3V6a2 2 0 0 1 2-2M7 14h2m4 0h2m-8 4h2'],
                ['label' => 'Waktu', 'value' => $booking->booking_time?->format('H:i') ?? '-', 'icon' => 'M12 8v5l3 2M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0'],
                ['label' => 'Studio', 'value' => $booking->studioLabel(), 'icon' => 'M3 10l9-8 9 8v11h-6v-7H9v7H3z'],
            ];
        @endphp
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/70 backdrop-blur-sm p-2 sm:p-4" wire:click.self="closeDetailModal" @keydown.escape.window="$wire.closeDetailModal()">
            <section class="booking-detail-modal w-full max-w-3xl max-h-[90vh] overflow-y-auto rounded-3xl shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="booking-detail-title" @click.stop>
                <div class="booking-detail-header sticky top-0 z-10 flex items-center justify-between gap-4 px-6 py-6 sm:px-8">
                    <h3 id="booking-detail-title" class="text-2xl sm:text-4xl font-bold tracking-tight">Detail Booking</h3>
                    <button type="button" wire:click="closeDetailModal" aria-label="Tutup detail booking" class="shrink-0 p-2 text-gray-400 hover:text-white">
                        <svg class="size-7" aria-hidden="true" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>

                <div class="booking-detail-content p-5 sm:p-6">
                    <div class="booking-detail-member flex items-center gap-5 px-2 py-2">
                        <div class="booking-detail-avatar flex size-20 shrink-0 items-center justify-center rounded-full text-3xl font-bold uppercase" aria-hidden="true">{{ $initials ?: '-' }}</div>
                        <div class="min-w-0 flex-1">
                            <div class="booking-detail-label">Member</div>
                            <div class="text-xl sm:text-2xl font-bold break-words">{{ $booking->member?->name ?? '-' }}</div>
                            @if($membership?->members->count() > 1)
                                @foreach($membership->members->where('id', '!=', $booking->member_id) as $member)
                                    <div wire:key="booking-detail-member-{{ $booking->id }}-{{ $member->id }}" class="font-medium break-words">{{ $member->name }}</div>
                                @endforeach
                            @endif
                        </div>
                        <div class="booking-detail-status shrink-0">
                                @if($booking->isCancellationPending())
                                    <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium bg-yellow-950 text-yellow-300">Pending Cancel</span>
                                @else
                                    <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium capitalize
                                        @if($booking->status === 'pending') bg-orange-950 text-orange-300
                                        @elseif($booking->status === 'approved') bg-green-950 text-green-300
                                        @elseif($booking->status === 'cancelled') bg-neutral-secondary-medium text-body
                                        @elseif($booking->status === 'rejected') bg-red-950 text-red-300
                                        @else bg-neutral-secondary-medium text-heading
                                        @endif">
                                        {{ $booking->status }}
                                    </span>
                                @endif

                        </div>
                    </div>

                    <div class="booking-detail-panel grid grid-cols-2 overflow-hidden">
                        @foreach($detailFields as $field)
                            <div wire:key="booking-detail-field-{{ $field['label'] }}" class="booking-detail-field flex items-start gap-5 p-5">
                                <div class="booking-detail-icon flex size-14 shrink-0 items-center justify-center rounded-2xl">
                                    <svg class="size-8" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><path d="{{ $field['icon'] }}"/></svg>
                                </div>
                                <div class="min-w-0">
                                    <div class="booking-detail-label">{{ $field['label'] }}</div>
                                    <div class="text-lg sm:text-xl font-semibold break-words">{{ $field['value'] }}</div>
                                    @if($field['label'] === 'Paket' && $membership)
                                        <div class="booking-detail-label">{{ $totalSessions }} Sessions</div>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>

                    <section class="rounded-2xl border border-white/15 bg-linear-to-br from-neutral-900 to-neutral-950 p-4 text-white sm:p-5">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h4 class="text-xl font-bold sm:text-2xl">Progress Sesi PT</h4>
                            <span class="rounded-full border border-white/15 bg-white/5 px-3 py-1 text-xs font-semibold">Paket {{ $totalSessions ?? '–' }} Sesi</span>
                        </div>
                        <p class="mt-1 text-sm text-neutral-300">Status penggunaan sesi paket</p>

                        <div class="my-4 grid grid-cols-[minmax(0,2fr)_minmax(0,3fr)] items-center gap-3 sm:gap-5">
                            <div class="relative mx-auto grid aspect-square w-full max-w-40 place-items-center rounded-full p-[9%]" style="background: conic-gradient(#ffe000 {{ $sessionProgress }}%, #343940 0)">
                                <div class="flex size-full flex-col items-center justify-center rounded-full bg-neutral-950 text-center">
                                    <strong class="text-2xl leading-none sm:text-4xl">{{ $membership ? $sessionProgress.'%' : '–' }}</strong>
                                    <span class="mt-1 text-xs leading-tight">Sesi<br>terpakai</span>
                                </div>
                            </div>
                            <div class="grid gap-2 border-l border-white/10 pl-3 sm:pl-5">
                                @foreach([
                                    ['label' => 'Sesi Terpakai', 'value' => $usedSessions, 'icon' => 'M5 12l4 4L19 6'],
                                    ['label' => 'Sisa Sesi', 'value' => $remainingSessions, 'icon' => 'M12 7v5l3 2M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0'],
                                ] as $stat)
                                    <div @class(['flex items-center gap-2 rounded-xl border px-3 py-2 sm:gap-4 sm:px-4', $loop->first ? 'border-green-600/50 bg-linear-to-br from-green-700 to-green-950' : 'border-yellow-400 bg-linear-to-br from-yellow-300 to-yellow-500 text-neutral-950'])>
                                        <svg @class(['size-6 shrink-0', 'rounded bg-white p-1 text-green-800' => $loop->first]) aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><path d="{{ $stat['icon'] }}"/></svg>
                                        <div><div class="text-sm font-semibold">{{ $stat['label'] }}</div>
                                            <strong class="text-3xl leading-none">{{ $stat['value'] ?? '–' }}</strong> <span class="text-xs font-semibold">sesi</span>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                        <div class="mb-2 flex items-end justify-between gap-2 text-sm">
                            <span>{{ $membership ? $usedSessions.' dari '.$totalSessions.' sesi telah digunakan' : 'Data paket tidak tersedia' }}</span>
                            <strong class="text-yellow-300">{{ $membership ? $sessionProgress.'%' : '–' }}</strong>
                        </div>
                        <div class="h-2.5 overflow-hidden rounded-full bg-neutral-700" role="progressbar" aria-label="Sesi PT terpakai" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $sessionProgress }}">
                            <div class="h-full rounded-full bg-yellow-300" style="width: {{ $sessionProgress }}%"></div>
                        </div>
                    </section>

                    <div class="booking-detail-validity booking-detail-panel p-5">
                        <h4 class="text-xl font-bold mb-5">Masa Berlaku Paket</h4>
                        @php
                            $renewal = $membership?->is_renewal ? $membership : null;
                            if ($membership?->pt_end_date && $booking->booking_date->gt($membership->pt_end_date) && $membership->hasRenewalSuccessor()) {
                                $renewal = $membership->renewalSuccessor;
                            }
                            $validityPackage = $renewal ?? $membership;
                            $endDate = $validityPackage?->pt_end_date ?? $validityPackage?->membership_end_date;
                        @endphp
                        @if($renewal)
                            <p class="mb-4 text-sm text-brand">Renewal <a class="underline underline-offset-2" href="{{ route('admin.riwayat.detail', $renewal->user_id) }}#membership-{{ $renewal->id }}">{{ $renewal->package_name ?: ($renewal->pt_package_name_snapshot ?: $renewal->ptPackage?->name ?: $renewal->gym_package_name_snapshot ?: $renewal->gymPackage?->name ?: 'paket #'.$renewal->id) }}</a></p>
                        @endif
                        <div class="grid grid-cols-2 gap-5">
                            <div class="flex items-center gap-5">
                                <div class="booking-detail-icon flex size-14 shrink-0 items-center justify-center rounded-2xl text-white">
                                    <svg class="size-8" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" viewBox="0 0 24 24"><path d="M8 2v4m8-4v4M3 10h18M5 4h14a2 2 0 0 1 2 2v14H3V6a2 2 0 0 1 2-2M7 14h2m4 0h2m-8 4h2"/></svg>
                                </div>
                                <div><div class="booking-detail-label">Tanggal Mulai</div><div class="text-xl font-semibold mt-1">{{ $membership?->start_date?->locale('id')->isoFormat('D MMM YYYY') ?? '-' }}</div></div>
                            </div>
                            <div class="border-l border-white/10 pl-3 sm:pl-6"><div class="booking-detail-label">Tanggal Berakhir</div><div class="text-xl font-semibold mt-1">{{ $endDate?->locale('id')->isoFormat('D MMM YYYY') ?? '-' }}</div></div>
                        </div>
                    </div>



                    @if($booking->isCancellationPending())
                        <div class="border-t border-default pt-3">
                            <span class="text-yellow-300 font-medium text-sm">Request Pembatalan</span>
                            <div class="text-xs text-body mt-1">
                                {{ $booking->cancelledBy?->name ?? '-' }} - {{ $booking->cancellation_requested_at->locale('id')->isoFormat('D MMM YYYY HH:mm') }}
                            </div>
                            @if($booking->cancellation_reason)
                                <div class="text-red-300 mt-1 italic text-xs">"{{ $booking->cancellation_reason }}"</div>
                            @endif
                        </div>
                    @elseif($booking->status === 'cancelled' && $booking->cancelled_at)
                        <div class="border-t border-default pt-3">
                            <span class="text-body font-medium text-sm">Dibatalkan</span>
                            <div class="text-xs text-body mt-1">
                                {{ $booking->cancelledBy?->name ?? '-' }} - {{ $booking->cancelled_at->locale('id')->isoFormat('D MMM YYYY HH:mm') }}
                            </div>
                            @if($booking->cancellation_reason)
                                <div class="text-body mt-1 italic text-xs">"{{ $booking->cancellation_reason }}"</div>
                            @endif
                        </div>
                    @elseif($booking->status === 'rejected')
                        <div class="border-t border-default pt-3">
                            <span class="text-red-300 font-medium text-sm">Booking Ditolak</span>
                            <div class="text-xs text-body mt-1">
                                {{ $booking->rejected_at?->locale('id')->isoFormat('D MMM YYYY HH:mm') ?? '-' }}
                            </div>
                            @if($booking->rejection_reason)
                                <div class="text-red-400 mt-1 italic text-xs">"{{ $booking->rejection_reason }}"</div>
                            @endif
                        </div>
                    @endif

                    <div class="border-t border-default pt-4 flex flex-wrap gap-2">
                        @if($booking->isCancellationPending())
                            @if($this->canManageApprovals())
                                <button wire:click="approveCancellation({{ $booking->id }})" wire:confirm="Setujui request pembatalan ini?"
                                    class="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium text-white bg-green-600 rounded hover:bg-green-700 transition-colors">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
                                    Approve Cancel
                                </button>
                                @if($booking->isAttendanceNotYet())
                                    <button wire:click="rejectCancellation({{ $booking->id }})" wire:confirm="Tolak request pembatalan ini?"
                                        class="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium text-white bg-gray-500 rounded hover:bg-gray-600 transition-colors">
                                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                                        Reject Cancel
                                    </button>
                                @endif
                            @endif
                        @elseif($booking->status === 'pending')
                            @if($this->canManageApprovals())
                                <button wire:click="approveBooking({{ $booking->id }})" wire:confirm="Approve booking ini?"
                                    class="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium text-white bg-green-600 rounded hover:bg-green-700 transition-colors">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
                                    Approve
                                </button>
                                <button wire:click="openRejectModal({{ $booking->id }})"
                                    class="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium text-white bg-red-600 rounded hover:bg-red-700 transition-colors">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                                    Reject
                                </button>
                            @endif
                        @elseif($booking->status === 'rejected')
                            <span class="text-xs text-red-400">Booking ditolak</span>
                        @elseif($booking->status === 'approved')
                            @if($booking->attendance === 'not_yet')
                                @if(Auth::user()->role === 'admin')
                                    <button wire:click="markAsAttended({{ $booking->id }})" wire:confirm="Tandai booking ini sebagai hadir?"
                                        wire:loading.attr="disabled" wire:target="markAsAttended({{ $booking->id }})"
                                        class="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium text-white bg-green-600 rounded hover:bg-green-700 transition-colors disabled:pointer-events-none disabled:opacity-50">
                                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
                                        Tandai Hadir
                                    </button>
                                @endif
                                <button wire:click="openCancelModal({{ $booking->id }})"
                                    class="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium text-white bg-red-600 rounded hover:bg-red-700 transition-colors">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                                    Batal
                                </button>
                                <button wire:click="markAsNoshow({{ $booking->id }})" wire:confirm="Tandai booking ini sebagai hangus? Sesi akan berkurang."
                                    class="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium text-black bg-orange-400 rounded hover:bg-orange-300 transition-colors">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
                                    Hangus
                                </button>
                            @elseif($booking->attendance === 'noshow')
                                <button wire:click="restoreNoshow({{ $booking->id }})" wire:confirm="Restore booking ini? Sesi akan dikembalikan."
                                    class="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium text-black bg-brand rounded hover:bg-brand-strong transition-colors">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"/></svg>
                                    Restore
                                </button>
                            @endif
                        @endif

                        @if(in_array($booking->status, ['approved', 'pending']))
                            <button wire:click="openChangeCoachModal({{ $booking->id }})"
                                class="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium text-black bg-brand rounded hover:bg-brand-strong transition-colors">
                                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                                Edit
                            </button>
                        @endif

                        @if(! in_array($booking->attendance, ['attended', 'noshow']) && ! (in_array(Auth::user()->role, ['kasir_gym', 'manager_offline'], true) && $booking->status === 'approved'))
                            <button wire:click="deleteBooking({{ $booking->id }})" wire:confirm="Hapus booking ini? Data tidak bisa dikembalikan."
                                class="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-medium text-white bg-gray-600 rounded hover:bg-gray-700 transition-colors ml-auto">
                                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                                Hapus
                            </button>
                        @endif
                    </div>

                    <div class="flex flex-wrap items-center gap-3 text-sm">
                        <span class="booking-detail-label">Absensi</span>
                                @if($booking->status === 'approved')
                                    <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium capitalize
                                        @if($booking->attendance === 'attended') bg-green-950 text-green-300
                                        @elseif($booking->attendance === 'noshow') bg-red-950 text-red-300
                                        @else bg-neutral-secondary-medium text-body
                                        @endif">
                                        @if($booking->attendance === 'attended') Hadir
                                        @elseif($booking->attendance === 'noshow') Hangus
                                        @elseif($booking->attendance === 'not_yet' && $booking->booking_date->lt(today(config('app.timezone')))) Tidak Hadir
                                        @else Belum Absen
                                        @endif
                                    </span>
                                @elseif($booking->status === 'pending')
                                    <span class="text-xs text-orange-400">Menunggu Approval</span>
                                @else
                                    <span class="text-xs text-gray-400">-</span>
                                @endif

                        @if($booking->is_free)
                            <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium bg-purple-950 text-purple-300">Free</span>
                        @endif
                    </div>
                </div>
            </section>
        </div>
    @endif

    @if($showChangeCoachModal)
        <div class="fixed inset-0 z-[60] flex items-center justify-center bg-black/50 backdrop-blur-sm" wire:click.self="closeChangeCoachModal">
            <div class="bg-neutral-primary-soft rounded-lg shadow-xl w-full max-w-md mx-4 p-6" @click.stop>
                <div class="flex justify-between items-center mb-4">
                    <h3 class="text-lg font-semibold text-heading">Edit Booking</h3>
                    <button type="button" wire:click="closeChangeCoachModal" class="text-gray-400 hover:text-heading">
                        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                    </button>
                </div>

                @php
                    $changeBooking = \App\Models\PtBooking::with(['member', 'pt', 'membership'])->find($changeCoachBookingId);
                @endphp

                @if($changeBooking)
                    <div class="mb-4 p-3 bg-neutral-primary-soft border border-default rounded-md text-sm">
                        <div class="flex justify-between mb-1">
                            <span class="text-body">Member:</span>
                            <span class="font-medium text-heading">{{ $changeBooking->member?->name ?? '-' }}</span>
                        </div>
                        <div class="flex justify-between mb-1">
                            <span class="text-body">Tanggal:</span>
                            <span class="font-medium text-heading">{{ $changeBooking->booking_date->locale('id')->isoFormat('dddd, D MMM YYYY') }}</span>
                        </div>
                        <div class="flex justify-between mb-1">
                            <span class="text-body">Waktu:</span>
                            <span class="font-medium text-heading">{{ $changeBooking->booking_time->format('H:i') }}</span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-body">Coach Saat Ini:</span>
                            <span class="font-medium text-heading">{{ $changeBooking->pt?->name ?? '-' }}</span>
                        </div>
                    </div>
                @endif

                <form wire:submit.prevent="saveChangeCoach" class="space-y-4">
                    <div>
                        <label for="editStudioType" class="block text-sm font-medium text-body mb-1">Akses Gym</label>
                        <select id="editStudioType" wire:model="editStudioType" class="block w-full px-3 py-2 bg-neutral-primary-soft border border-default-medium rounded-md text-sm">
                            @if($changeBooking?->studio_type === null)
                                <option value="">Belum dipilih (data lama)</option>
                            @endif
                            <option value="private_studio" @disabled(! $changeBooking?->membership?->hasNormalPrice() && $changeBooking?->studio_type !== 'private_studio')>Private Studio</option>
                            <option value="regular">Regular</option>
                        </select>
                        @if(! $changeBooking?->membership?->hasNormalPrice())
                            <p class="text-sm text-body">Private Studio hanya tersedia untuk membership Harga Normal.</p>
                        @endif
                        @error('editStudioType') <span class="text-sm text-red-300">{{ $message }}</span> @enderror
                        @error('studioType') <span class="text-sm text-red-300">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <label for="newCoachId" class="block text-sm font-medium text-body mb-1">
                            Coach <span class="text-red-400">*</span>
                        </label>
                        <select id="newCoachId" wire:model="newCoachId"
                            class="block w-full px-3 py-2 bg-neutral-primary-soft border border-default-medium rounded-md text-sm focus:ring-brand focus:border-brand">
                            <option value="">Pilih Coach</option>
                            @foreach($this->ptList as $pt)
                                <option value="{{ $pt->id }}">{{ $pt->name }}</option>
                            @endforeach
                        </select>
                        @error('newCoachId') <span class="text-sm text-red-300">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <label class="flex items-center gap-2 cursor-pointer">
                            <input type="checkbox" wire:model="newIsFree" value="1"
                                class="w-4 h-4 text-brand bg-neutral-secondary-medium border-default-medium rounded focus:ring-brand">
                            <span class="text-sm font-medium text-body">Sesi Gratis</span>
                        </label>
                        <p class="text-xs text-body mt-1">Untuk booking Hadir, perubahan Sesi Gratis akan menyesuaikan sisa sesi membership.</p>
                        @error('newIsFree') <span class="text-sm text-red-300">{{ $message }}</span> @enderror
                    </div>

                    <div class="flex gap-3 pt-2">
                        <button type="button" wire:click="closeChangeCoachModal"
                            class="flex-1 px-4 py-2 text-sm font-medium text-body bg-neutral-secondary-medium rounded-md hover:bg-neutral-secondary-dark">
                            Batal
                        </button>
                        <button type="submit" wire:loading.attr="disabled"
                            class="flex-1 px-4 py-2 text-sm font-medium text-black bg-brand rounded-md hover:bg-brand-strong disabled:opacity-50">
                            <span wire:loading.remove wire:target="saveChangeCoach">Simpan Perubahan</span>
                            <span wire:loading wire:target="saveChangeCoach">Menyimpan...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @if($showInsertModal)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 backdrop-blur-sm" wire:click.self="closeInsertModal">
            <div class="bg-neutral-primary-soft rounded-lg shadow-xl w-full max-w-lg max-h-[90vh] overflow-y-auto mx-4 p-6" @click.stop>
                <div class="flex justify-between items-center mb-4">
                    <h3 class="text-lg font-semibold text-heading">{{ $keepPreview === null ? 'Tambah Booking' : 'Pratinjau booking Keep' }}</h3>
                    <button type="button" wire:click="closeInsertModal" class="text-gray-400 hover:text-heading">
                        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                    </button>
                </div>

                @if($errors->has('insertBooking'))
                    <div class="mb-4 p-3 bg-red-950 border border-red-400 text-red-300 rounded text-sm">
                        {{ $errors->first('insertBooking') }}
                    </div>
                @endif

                @if($keepPreview !== null)
                    <div class="space-y-4 text-sm text-body">
                        <dl class="grid grid-cols-2 gap-2">
                            <dt>Member</dt><dd>{{ $keepPreview['member'] }}</dd>
                            <dt>Coach</dt><dd>{{ $keepPreview['coach'] }}</dd>
                            <dt>Tanggal akhir PT</dt><dd>{{ $keepPreview['end_date'] ? \Carbon\Carbon::parse($keepPreview['end_date'])->locale('id')->isoFormat('D MMMM YYYY') : 'Belum ditentukan' }}</dd>
                        </dl>
                        @foreach(['eligible' => 'Akan disimpan', 'expired' => 'booking di bawah ini tidak akan tersimpan karena Melewati tanggal akhir PT'] as $group => $label)
                            @continue($group === 'expired' && empty($keepPreview['expired']))
                            <section>
                                <h4 class="font-semibold text-heading">{{ $group === 'eligible' ? $label.' ('.count($keepPreview[$group]).')' : $label }}</h4>
                                <ul class="divide-y divide-default">
                                    @foreach($keepPreview[$group] as $slot)
                                        <li class="py-1">{{ \Carbon\Carbon::parse($slot)->locale('id')->isoFormat('dddd, D MMMM YYYY [�] HH:mm') }}</li>
                                    @endforeach
                                </ul>
                            </section>
                        @endforeach
                        @if(empty($keepPreview['eligible']))
                            <p>Semua jadwal melewati tanggal akhir PT.</p>
                        @endif
                        <div class="flex gap-3">
                            <button type="button" wire:click="editKeepBooking" class="flex-1 rounded-md bg-neutral-secondary-medium px-4 py-2">Kembali untuk mengubah</button>
                            @if($keepPreview['eligible'])
                                <button type="button" wire:click="confirmKeepBooking" wire:loading.attr="disabled" class="flex-1 rounded-md bg-brand px-4 py-2 font-medium text-black">Simpan {{ count($keepPreview['eligible']) }} booking</button>
                            @endif
                        </div>
                    </div>
                @else
                <form wire:submit.prevent="saveInsertBooking" class="space-y-4">
                    <div>
                        <label class="block text-sm font-medium text-body mb-1">
                            Membership <span class="text-red-400">*</span>
                        </label>

                        @php $membershipWarning = null; @endphp
                        @if($insertMembershipId)
                            @php $selectedMembership = \App\Models\Membership::with(['user', 'personalTrainer', 'renewalSuccessor'])->withCount('quotaBookings')->find($insertMembershipId); @endphp
                            @if($selectedMembership)
                                <div class="mb-2 p-2 bg-brand/10 border border-brand/30 rounded-md text-sm text-brand flex justify-between items-center">
                                    <span>{{ $selectedMembership->user?->name ?? '-' }} — {{ $selectedMembership->personalTrainer?->name ?? '-' }} (Sisa: {{ $selectedMembership->availableBookingSessions() }} · Mulai: {{ $selectedMembership->start_date?->locale('id')->isoFormat('D MMM YYYY') ?? '-' }} · Berakhir: {{ $selectedMembership->pt_end_date?->locale('id')->isoFormat('D MMM YYYY') ?? '-' }})</span>
                                    <button type="button" wire:click="$set('insertMembershipId', null)" class="text-brand hover:text-brand text-xs underline">Ganti</button>
                                </div>
                                @php $membershipWarning = $this->insertMembershipWarning($selectedMembership); @endphp
                                @if($membershipWarning)
                                    <p role="status" class="text-sm text-red-300">{{ $membershipWarning }}</p>
                                @elseif($insertType === 'fleksibel')
                                    @php $sessionNumber = $this->getMembershipSessionNumber($insertMembershipId); @endphp
                                    <div class="mt-1.5 text-xs text-body">
                                        Booking ini akan menjadi <span class="font-semibold text-heading">Sesi ke-{{ $sessionNumber }}</span>
                                    </div>
                                @endif
                            @endif
                        @endif

                        @if(!$insertMembershipId)
                            <input type="text" wire:model.live.debounce.300ms="insertMembershipSearch"
                                class="block w-full px-3 py-2 bg-neutral-primary-soft border border-default-medium rounded-md text-sm focus:ring-brand focus:border-brand"
                                placeholder="Cari member atau coach...">

                            <div class="mt-1 border border-default rounded-md max-h-48 overflow-y-auto">
                                @forelse($this->filteredMemberships as $membership)
                                    @php $optionWarning = $this->insertMembershipWarning($membership); @endphp
                                    <button type="button" wire:click="selectMembership({{ $membership->id }})" @disabled($optionWarning !== null)
                                        class="block w-full px-3 py-2 text-left text-sm enabled:hover:bg-neutral-secondary-dark disabled:cursor-not-allowed disabled:opacity-60 transition-colors border-b border-default last:border-0">
                                        {{ $membership->user?->name ?? '-' }} — {{ $membership->personalTrainer?->name ?? '-' }} (Sisa: {{ $membership->availableBookingSessions() }} · Mulai: {{ $membership->start_date?->locale('id')->isoFormat('D MMM YYYY') ?? '-' }} · Berakhir: {{ $membership->pt_end_date?->locale('id')->isoFormat('D MMM YYYY') ?? '-' }})
                                        @if($optionWarning)
                                            <span class="block text-xs text-red-300">{{ $optionWarning }}</span>
                                        @endif
                                    </button>
                                @empty
                                    <div class="px-3 py-2 text-sm text-body">Tidak ada membership ditemukan.</div>
                                @endforelse
                            </div>
                        @endif

                        @error('insertMembershipId') <span class="text-sm text-red-300">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <label for="insertPtId" class="block text-sm font-medium text-body mb-1">
                            Coach <span class="text-red-400">*</span>
                        </label>
                        <select id="insertPtId" wire:model.live="insertPtId"
                            class="block w-full px-3 py-2 bg-neutral-primary-soft border border-default-medium rounded-md text-sm focus:ring-brand focus:border-brand">
                            <option value="">Pilih Coach</option>
                            @foreach($this->ptList as $pt)
                                <option value="{{ $pt->id }}">{{ $pt->name }}</option>
                            @endforeach
                        </select>
                        @error('insertPtId') <span class="text-sm text-red-300">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <label for="studioType" class="block text-sm font-medium text-body mb-1">Akses Gym *</label>
                        <select id="studioType" wire:model="studioType" required class="block w-full px-3 py-2 bg-neutral-primary-soft border border-default-medium rounded-md text-sm">
                            <option value="">Pilih studio</option>
                            <option value="private_studio" @disabled(! $this->canChoosePrivateStudio)>Private Studio</option>
                            <option value="regular">Regular</option>
                        </select>
                        @if(! $this->canChoosePrivateStudio)
                            <p class="text-sm text-body">Private Studio hanya tersedia untuk membership Harga Normal.</p>
                        @endif
                        @error('studioType') <span class="text-sm text-red-300">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <label for="insertType" class="block text-sm font-medium text-body mb-1">Tipe Booking <span class="text-red-400">*</span></label>
                        <select id="insertType" wire:model.live="insertType"
                            class="block w-full px-3 py-2 bg-neutral-primary-soft border border-default-medium rounded-md text-sm focus:ring-brand focus:border-brand">
                            <option value="fleksibel">Fleksibel</option>
                            <option value="keep">Keep</option>
                        </select>
                        @error('insertType') <span class="text-sm text-red-300">{{ $message }}</span> @enderror
                    </div>

                    @if($insertType === 'fleksibel')
                        <div class="grid grid-cols-2 gap-4">
                            <div>
                                <label class="block text-sm font-medium text-body mb-1">Tanggal</label>
                                <input type="text" readonly value="{{ \Carbon\Carbon::parse($insertDate)->locale('id')->isoFormat('dddd, D MMM YYYY') }}"
                                    class="block w-full px-3 py-2 bg-neutral-secondary-medium border border-default-medium rounded-md text-sm text-body">
                                @error('insertDate') <span class="text-sm text-red-300">{{ $message }}</span> @enderror
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-body mb-1">Waktu</label>
                                <input type="text" readonly value="{{ \Carbon\Carbon::parse($insertTime)->format('H:i') }}"
                                    class="block w-full px-3 py-2 bg-neutral-secondary-medium border border-default-medium rounded-md text-sm text-body">
                                @error('insertTime') <span class="text-sm text-red-300">{{ $message }}</span> @enderror
                            </div>
                        </div>

                        <div>
                            <label class="flex items-center gap-2 cursor-pointer">
                                <input type="checkbox" wire:model="insertIsFree" value="1"
                                    class="w-4 h-4 text-brand bg-neutral-secondary-medium border-default-medium rounded focus:ring-brand">
                                <span class="text-sm font-medium text-body">Sesi Gratis</span>
                            </label>
                            <p class="text-xs text-body mt-1">Centang jika Sesi Gratis</p>
                        </div>
                    @else
                        <div>
                            <div class="mb-2">
                                <span class="block text-sm font-medium text-body">Pilih Hari dan Waktu <span class="text-red-400">*</span></span>
                                <p class="text-xs text-body mt-1">Booking dibuat berulang mulai minggu yang sedang ditampilkan hingga sisa sesi habis atau masa PT berakhir.</p>
                            </div>

                            <div class="space-y-2">
                                @foreach($this->daysOfWeek() as $day => $dayLabel)
                                    <div wire:key="insert-keep-day-{{ $day }}"
                                        class="flex items-start gap-3 p-3 rounded-lg border transition-colors {{ in_array($day, $insertSelectedDays, true) ? 'border-brand bg-brand/10' : 'border-default bg-neutral-primary-soft' }}">
                                        <input type="checkbox"
                                            id="insert-keep-day-{{ $day }}"
                                            wire:model.live="insertSelectedDays"
                                            value="{{ $day }}"
                                            class="w-4 h-4 mt-2 text-brand bg-neutral-secondary-medium border-default-medium rounded focus:ring-brand">
                                        <label for="insert-keep-day-{{ $day }}" class="w-20 mt-1.5 text-sm font-medium text-body cursor-pointer">
                                            {{ $dayLabel }}
                                        </label>

                                        @if(in_array($day, $insertSelectedDays, true))
                                            <div class="flex-1">
                                                <select wire:model="insertDayTimes.{{ $day }}"
                                                    aria-label="Waktu {{ $dayLabel }}"
                                                    class="block w-full px-3 py-2 bg-neutral-primary-soft border border-default-medium rounded-md text-sm focus:ring-brand focus:border-brand">
                                                    <option value="">Pilih jam</option>
                                                    @foreach (\App\Models\PtBooking::bookableTimes() as $time)
                                                        <option value="{{ $time }}">{{ $time }}</option>
                                                    @endforeach
                                                </select>
                                                @error("insertDayTimes.{$day}") <span class="text-sm text-red-300">{{ $message }}</span> @enderror
                                            </div>
                                        @else
                                            <span class="mt-1.5 text-sm text-gray-400">Tidak dipilih</span>
                                        @endif
                                    </div>
                                @endforeach
                            </div>

                            @error('insertSelectedDays') <span class="text-sm text-red-300">{{ $message }}</span> @enderror
                            @error('insertDayTimes') <span class="text-sm text-red-300">{{ $message }}</span> @enderror
                        </div>

                        <div class="p-3 bg-brand/10 border border-brand/30 rounded-md text-sm text-brand">
                            Booking Keep selalu menggunakan kuota membership dan tidak dapat dijadikan Sesi Gratis.
                        </div>
                    @endif

                    @error('insertIsFree') <span class="text-sm text-red-300">{{ $message }}</span> @enderror

                    <div class="flex gap-3 pt-2">
                        <button type="button" wire:click="closeInsertModal"
                            class="flex-1 px-4 py-2 text-sm font-medium text-body bg-neutral-secondary-medium rounded-md hover:bg-neutral-secondary-dark">
                            Batal
                        </button>
                        <button type="submit" @disabled($membershipWarning !== null) wire:loading.attr="disabled"
                            class="flex-1 px-4 py-2 text-sm font-medium text-black bg-brand rounded-md hover:bg-brand-strong disabled:opacity-50">
                            <span wire:loading.remove wire:target="saveInsertBooking">{{ $insertType === 'keep' ? 'Lihat pratinjau' : 'Simpan Booking' }}</span>
                            <span wire:loading wire:target="saveInsertBooking">Memproses...</span>
                        </button>
                    </div>
                </form>
                @endif
            </div>
        </div>
    @endif

    @if($showInsertErrorModal)
        <div class="fixed inset-0 z-[70] flex items-center justify-center bg-black/50 p-4 backdrop-blur-sm"
            role="dialog" aria-modal="true" aria-labelledby="insert-booking-error-title"
            wire:click.self="closeInsertErrorModal">
            <div class="w-full max-w-md rounded-lg border border-red-800 bg-neutral-primary-soft p-6 shadow-xl">
                <div class="mb-4 flex items-center gap-3">
                    <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-red-950">
                        <svg class="h-6 w-6 text-red-300" xmlns="http://www.w3.org/2000/svg" fill="none"
                            viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round"
                                d="M12 9v3.75m9-.75a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 3.75h.008v.008H12v-.008Z" />
                        </svg>
                    </div>
                    <h3 id="insert-booking-error-title" class="text-lg font-semibold text-heading">
                        Booking Tidak Dapat Dibuat
                    </h3>
                </div>

                <p class="mb-6 text-sm text-body">{{ $insertErrorMessage }}</p>

                <button type="button" wire:click="closeInsertErrorModal"
                    class="w-full rounded-md bg-red-600 px-4 py-2.5 text-sm font-medium text-white transition-colors hover:bg-red-700 focus:ring-4 focus:ring-red-200">
                    Mengerti
                </button>
            </div>
        </div>
    @endif
</div>
