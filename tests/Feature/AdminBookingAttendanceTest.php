<?php

namespace Tests\Feature;

use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\PtBooking;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AdminBookingAttendanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_find_and_book_a_package_before_its_start_date(): void
    {
        Carbon::setTestNow('2026-12-01 08:00:00');
        $package = GymPackage::create([
            'type' => 'pt', 'name' => 'PT Single', 'category' => 'single',
            'max_members' => 1, 'price' => 500000, 'discount' => 0, 'is_active' => true,
        ]);
        $older = $this->createMembership(['pt_package_id' => $package->id, 'start_date' => '2026-10-01', 'pt_end_date' => '2027-01-01']);
        $sameDay = $this->createMembership(['pt_package_id' => $package->id, 'start_date' => '2026-12-01']);
        $future = $this->createMembership(['pt_package_id' => $package->id, 'start_date' => '2026-12-10']);

        $page = Livewire::actingAs($this->createUser(['role' => 'admin']))
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->call('openInsertModal', 'selasa', 9)
            ->assertSet('insertDate', '2026-12-01')
            ->assertSee('Mulai: 1 Okt 2026')->assertSee('Berakhir: 1 Jan 2027');
        $this->assertEqualsCanonicalizing([$older->id, $sameDay->id, $future->id], $page->get('filteredMemberships')->modelKeys());
        $page->set('insertMembershipSearch', $future->user->name);
        $this->assertSame([$future->id], $page->get('filteredMemberships')->modelKeys());
        $page->call('selectMembership', $future->id)
            ->set('insertPtId', $future->pt_id)->set('insertType', 'fleksibel')->set('studioType', 'regular')
            ->call('saveInsertBooking')->assertHasNoErrors();
        $this->assertDatabaseHas('pt_bookings', ['membership_id' => $future->id, 'booking_date' => '2026-12-01']);
    }

    public function test_detail_uses_session_balance_of_only_the_selected_membership(): void
    {
        $membership = $this->createMembership([
            'remaining_sessions' => 4,
            'start_date' => '2026-01-02',
            'pt_end_date' => '2026-12-30',
        ]);
        $otherMember = $this->createUser();
        $membership->members()->attach([$membership->user_id, $otherMember->id]);
        $booking = $this->createBookingForMembership($membership, ['attendance' => 'attended']);
        $this->createBookingForMembership($membership, [
            'member_id' => $otherMember->id,
            'attendance' => 'attended',
            'booking_date' => '2026-01-05',
        ]);

        foreach ([
            ['attendance' => 'attended', 'is_free' => true],
            ['attendance' => 'noshow'],
            ['attendance' => 'not_yet'],
            ['attendance' => 'attended', 'status' => 'pending'],
            ['attendance' => 'attended', 'status' => 'cancelled'],
            ['attendance' => 'attended', 'status' => 'rejected'],
        ] as $attributes) {
            $this->createBookingForMembership($membership, $attributes);
        }
        $this->createBooking(['attendance' => 'attended']);

        Livewire::actingAs($this->createUser(['role' => 'admin']))
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->call('openDetailModal', $booking->id)
            ->assertSeeInOrder(['Progress Sesi PT', 'Sesi Terpakai', 'Sisa Sesi', '6 dari 10 sesi', 'Tanggal Mulai', '2 Jan 2026', 'Tanggal Berakhir', '30 Des 2026']);
    }

    public function test_detail_refreshes_membership_summary_when_switching_bookings_and_handles_empty_dates(): void
    {
        $first = $this->createBooking(['attendance' => 'attended']);
        $second = $this->createBookingForMembership($this->createMembership([
            'remaining_sessions' => 0,
            'start_date' => null,
            'pt_end_date' => null,
        ]));

        Livewire::actingAs($this->createUser(['role' => 'admin']))
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->call('openDetailModal', $first->id)
            ->assertSeeInOrder(['Progress Sesi PT', 'Sesi Terpakai', 'Sisa Sesi', '0 dari 10 sesi'])
            ->call('closeDetailModal')
            ->call('openDetailModal', $second->id)
            ->assertSeeInOrder(['Progress Sesi PT', 'Sesi Terpakai', 'Sisa Sesi', '10 dari 10 sesi', 'Tanggal Mulai', '-', 'Tanggal Berakhir', '-']);
    }

    public function test_editing_attended_booking_to_free_refunds_once_and_can_charge_it_again(): void
    {
        $membership = $this->createMembership(['remaining_sessions' => 1]);
        $booking = $this->createBookingForMembership($membership);
        $page = Livewire::actingAs($this->createUser(['role' => 'admin']))
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->call('markAsAttended', $booking->id);
        $this->assertSame(0, $membership->fresh()->remaining_sessions);
        $this->assertSame('completed', $membership->fresh()->status);

        $page->call('openChangeCoachModal', $booking->id)
            ->set('newIsFree', true)->call('saveChangeCoach')->assertHasNoErrors();
        $this->assertSame(1, $membership->fresh()->remaining_sessions);
        $this->assertSame('active', $membership->fresh()->status);
        $this->assertTrue($booking->fresh()->is_free);

        $page->call('openChangeCoachModal', $booking->id)->call('saveChangeCoach')->assertHasNoErrors();
        $this->assertSame(1, $membership->fresh()->remaining_sessions);

        $page->call('openChangeCoachModal', $booking->id)
            ->set('newIsFree', false)->call('saveChangeCoach')->assertHasNoErrors();
        $this->assertSame(0, $membership->fresh()->remaining_sessions);
        $this->assertSame('completed', $membership->fresh()->status);
        $this->assertFalse($booking->fresh()->is_free);

        $page->call('openChangeCoachModal', $booking->id)->call('saveChangeCoach')->assertHasNoErrors();
        $this->assertSame(0, $membership->fresh()->remaining_sessions);
    }

    public function test_editing_unattended_booking_does_not_change_session_balance(): void
    {
        $booking = $this->createBooking();
        $page = Livewire::actingAs($this->createUser(['role' => 'admin']))
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->call('openChangeCoachModal', $booking->id)
            ->set('newIsFree', true)->call('saveChangeCoach')->assertHasNoErrors();
        $this->assertSame(10, $booking->membership->fresh()->remaining_sessions);
        $page->call('openChangeCoachModal', $booking->id)
            ->set('newIsFree', false)->call('saveChangeCoach')->assertHasNoErrors();
        $this->assertSame(10, $booking->membership->fresh()->remaining_sessions);
    }

    public function test_attended_free_booking_cannot_be_charged_when_no_sessions_remain(): void
    {
        $membership = $this->createMembership(['remaining_sessions' => 0, 'status' => 'completed']);
        $booking = $this->createBookingForMembership($membership, ['attendance' => 'attended', 'is_free' => true]);
        Livewire::actingAs($this->createUser(['role' => 'admin']))
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->call('openChangeCoachModal', $booking->id)
            ->set('newIsFree', false)->call('saveChangeCoach')->assertHasErrors('newIsFree');
        $this->assertSame(0, $membership->fresh()->remaining_sessions);
        $this->assertTrue($booking->fresh()->is_free);
    }

    public function test_refunding_an_expired_membership_does_not_reactivate_it(): void
    {
        $membership = $this->createMembership([
            'remaining_sessions' => 0,
            'status' => 'completed',
            'pt_end_date' => today()->subDay(),
        ]);
        $booking = $this->createBookingForMembership($membership, ['attendance' => 'attended']);
        Livewire::actingAs($this->createUser(['role' => 'admin']))
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->call('openChangeCoachModal', $booking->id)
            ->set('newIsFree', true)->call('saveChangeCoach')->assertHasNoErrors();
        $this->assertSame(1, $membership->fresh()->remaining_sessions);
        $this->assertSame('completed', $membership->fresh()->status);
    }

    public function test_admin_can_mark_an_approved_booking_as_attended(): void
    {
        $admin = $this->createUser(['role' => 'admin']);
        $booking = $this->createBooking();

        $this->actingAs($admin);

        Livewire::test('pages::dashboard.admin.booking-jadwal.index')
            ->call('openDetailModal', $booking->id)
            ->assertSee('Tandai Hadir')
            ->call('markAsAttended', $booking->id)
            ->assertSee('Booking berhasil ditandai hadir.')
            ->assertDontSee('Tandai Hadir');

        $this->assertSame('attended', $booking->fresh()->attendance);
        $this->assertSame(9, $booking->membership->fresh()->remaining_sessions);
    }

    public function test_attendance_button_is_hidden_and_action_is_denied_for_non_admin(): void
    {
        $headCoach = User::factory()->headCoach()->create();
        $booking = $this->createBooking();

        $this->actingAs($headCoach);

        Livewire::test('pages::dashboard.admin.booking-jadwal.index')
            ->call('openDetailModal', $booking->id)
            ->assertDontSee('Tandai Hadir')
            ->call('markAsAttended', $booking->id)
            ->assertSee('Anda tidak memiliki izin untuk melakukan tindakan ini.');

        $this->assertSame('not_yet', $booking->fresh()->attendance);
        $this->assertSame(10, $booking->membership->fresh()->remaining_sessions);
    }

    public function test_head_coach_email_can_approve_booking_but_legacy_role_cannot(): void
    {
        $headCoach = User::factory()->headCoach()->create();
        $headCoachBooking = $this->createBooking(['status' => 'pending']);
        $headCoachBooking->membership->ptPackage->update(['duration_months' => 1]);

        Livewire::actingAs($headCoach)
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->call('approveBooking', $headCoachBooking->id);

        $this->assertSame('approved', $headCoachBooking->fresh()->status);

        $legacyRoleUser = User::factory()->create(['role' => 'head_coach']);
        $legacyBooking = $this->createBooking(['status' => 'pending']);

        Livewire::actingAs($legacyRoleUser)
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->call('approveBooking', $legacyBooking->id)
            ->assertSee('Anda tidak memiliki izin untuk melakukan tindakan ini.');

        $this->assertSame('pending', $legacyBooking->fresh()->status);
    }

    public function test_first_approved_booking_sets_pt_dates_and_later_approvals_preserve_them(): void
    {
        Carbon::setTestNow('2026-08-01');
        $first = $this->createBooking(['status' => 'pending', 'booking_date' => '2026-08-02', 'is_free' => true]);
        $membership = $first->membership;
        $membership->ptPackage->update(['duration_months' => 2]);
        $this->createBooking();
        $next = $this->createBookingForMembership($membership, ['status' => 'pending', 'booking_date' => '2026-08-01']);

        $page = Livewire::actingAs(User::factory()->headCoach()->create())
            ->test('pages::dashboard.admin.booking-jadwal.index');
        $page->call('approveBooking', $first->id);

        $this->assertSame('approved', $first->fresh()->status);
        $this->assertSame('2026-08-02', $membership->fresh()->start_date->toDateString());
        $this->assertSame('2026-09-30', $membership->fresh()->pt_end_date->toDateString());

        $first->update(['attendance' => 'attended']);
        $page->call('approveBooking', $next->id);

        $this->assertSame('approved', $next->fresh()->status);
        $this->assertSame('2026-08-02', $membership->fresh()->start_date->toDateString());
        $this->assertSame('2026-09-30', $membership->fresh()->pt_end_date->toDateString());
    }

    public function test_booking_approval_recalculates_pt_dates_when_no_approved_booking_remains(): void
    {
        Carbon::setTestNow('2026-08-01');
        $cancelled = $this->createBooking(['status' => 'cancelled']);
        $membership = $cancelled->membership;
        $membership->ptPackage->update(['duration_months' => 1, 'duration_weeks' => 1, 'duration_days' => 2]);
        $deleted = $this->createBookingForMembership($membership, ['booking_date' => '2026-08-02']);
        $deleted->delete();
        $booking = $this->createBookingForMembership($membership, ['status' => 'pending', 'booking_date' => '2026-08-03']);

        Livewire::actingAs(User::factory()->headCoach()->create())
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->call('approveBooking', $booking->id);

        $this->assertSame('approved', $booking->fresh()->status);
        $this->assertSame('2026-08-03', $membership->fresh()->start_date->toDateString());
        $this->assertSame('2026-09-10', $membership->fresh()->pt_end_date->toDateString());
    }

    public function test_booking_approval_with_invalid_pt_duration_leaves_booking_and_dates_unchanged(): void
    {
        $booking = $this->createBooking(['status' => 'pending', 'booking_date' => today()->addDay()]);
        $membership = $booking->membership;

        Livewire::actingAs(User::factory()->headCoach()->create())
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->call('approveBooking', $booking->id)
            ->assertSee('Durasi paket belum diisi.');

        $this->assertSame('pending', $booking->fresh()->status);
        $this->assertEquals($membership->start_date, $membership->fresh()->start_date);
        $this->assertEquals($membership->pt_end_date, $membership->fresh()->pt_end_date);
    }

    public function test_booking_approval_for_bundle_preserves_membership_dates(): void
    {
        $membership = $this->createMembership(['type' => 'bundle_pt_membership', 'membership_end_date' => today()->addMonths(2)]);
        $booking = $this->createBookingForMembership($membership, ['status' => 'pending', 'booking_date' => today()->addDay()]);

        Livewire::actingAs(User::factory()->headCoach()->create())
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->call('approveBooking', $booking->id);

        $this->assertSame('approved', $booking->fresh()->status);
        $this->assertEquals($membership->start_date, $membership->fresh()->start_date);
        $this->assertEquals($membership->membership_end_date, $membership->fresh()->membership_end_date);
        $this->assertEquals($membership->pt_end_date, $membership->fresh()->pt_end_date);
    }

    public function test_inserted_booking_is_auto_approved_only_for_head_coach_email(): void
    {
        $headCoach = User::factory()->headCoach()->create();
        $headCoachTemplate = $this->createBooking();
        $headCoachMembership = $headCoachTemplate->membership;
        $headCoachTemplate->delete();
        $headCoachMembership->ptPackage->update(['duration_months' => 2]);
        $bookingDate = today()->addDays(2);

        Livewire::actingAs($headCoach)
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->set('insertMembershipId', $headCoachMembership->id)
            ->set('insertPtId', $headCoachMembership->pt_id)
            ->set('insertDate', $bookingDate->toDateString())
            ->set('insertTime', '11:00:00')
            ->set('studioType', 'regular')->call('saveInsertBooking');

        $this->assertSame(
            'approved',
            PtBooking::where('membership_id', $headCoachMembership->id)->firstOrFail()->status,
        );
        $this->assertSame($bookingDate->toDateString(), $headCoachMembership->fresh()->start_date->toDateString());
        $this->assertSame($bookingDate->copy()->addDays(59)->toDateString(), $headCoachMembership->fresh()->pt_end_date->toDateString());

        Livewire::actingAs($headCoach)
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->set('insertMembershipId', $headCoachMembership->id)
            ->set('insertPtId', $headCoachMembership->pt_id)
            ->set('insertDate', $bookingDate->copy()->addDay()->toDateString())
            ->set('insertTime', '11:00:00')
            ->set('studioType', 'regular')
            ->call('saveInsertBooking')
            ->assertHasNoErrors();

        $this->assertSame(2, $headCoachMembership->approvedPtBookings()->count());
        $this->assertSame($bookingDate->toDateString(), $headCoachMembership->fresh()->start_date->toDateString());
        $this->assertSame($bookingDate->copy()->addDays(59)->toDateString(), $headCoachMembership->fresh()->pt_end_date->toDateString());

        $legacyRoleUser = User::factory()->create(['role' => 'head_coach']);
        $legacyTemplate = $this->createBooking();
        $legacyMembership = $legacyTemplate->membership;
        $legacyTemplate->delete();

        Livewire::actingAs($legacyRoleUser)
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->set('insertMembershipId', $legacyMembership->id)
            ->set('insertPtId', $legacyMembership->pt_id)
            ->set('insertDate', today()->toDateString())
            ->set('insertTime', '13:00:00')
            ->set('studioType', 'regular')->call('saveInsertBooking');

        $this->assertSame(
            'pending',
            PtBooking::where('membership_id', $legacyMembership->id)->firstOrFail()->status,
        );
    }

    public function test_flexible_booking_persists_one_booking_with_its_selected_values(): void
    {
        $admin = $this->createUser(['role' => 'admin']);
        $membership = $this->createMembership(['remaining_sessions' => 5]);

        Livewire::actingAs($admin)
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->set('insertMembershipId', $membership->id)
            ->set('insertPtId', $membership->pt_id)
            ->set('insertType', 'fleksibel')
            ->set('insertDate', '2026-09-10')
            ->set('insertTime', '12:00:00')
            ->set('insertIsFree', true)
            ->set('studioType', 'regular')->call('saveInsertBooking')
            ->assertSee('Booking berhasil ditambahkan.');

        $booking = PtBooking::whereBelongsTo($membership)->sole();

        $this->assertSame('2026-09-10', $booking->booking_date->toDateString());
        $this->assertSame('12:00', $booking->booking_time->format('H:i'));
        $this->assertSame('fleksibel', $booking->type);
        $this->assertSame('pending', $booking->status);
        $this->assertTrue($booking->is_free);
    }

    public function test_keep_booking_requires_a_day_and_time_for_every_selected_day(): void
    {
        Carbon::setTestNow('2026-08-24 08:00:00');

        $admin = $this->createUser(['role' => 'admin']);
        $membership = $this->createMembership(['total_sessions' => 5]);
        $component = Livewire::actingAs($admin)
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->call('openInsertModal', 'senin', 9)
            ->set('insertMembershipId', $membership->id)
            ->set('insertPtId', $membership->pt_id)
            ->set('insertType', 'keep')
            ->set('studioType', 'regular')->call('saveInsertBooking')
            ->assertHasErrors('insertSelectedDays');

        $component
            ->set('insertSelectedDays', ['senin', 'selasa'])
            ->set('insertDayTimes', ['senin' => '09:00'])
            ->set('studioType', 'regular')->call('saveInsertBooking')
            ->assertHasErrors('insertDayTimes.selasa');

        foreach (['00:00', '06:00', '12:30', '23:00'] as $invalidTime) {
            $component->set('insertDayTimes', ['senin' => '08:00', 'selasa' => $invalidTime])
                ->call('saveInsertBooking')
                ->assertHasErrors(['insertDayTimes.selasa' => 'in']);
        }

        $this->assertSame(0, PtBooking::whereBelongsTo($membership)->count());
    }

    public function test_keep_reports_a_later_coach_conflict_and_saves_the_series_only_after_correction(): void
    {
        Carbon::setTestNow('2026-08-24 08:00:00');
        $membership = $this->createMembership(['total_sessions' => 2]);
        $other = $this->createMembership(['pt_id' => $membership->pt_id]);
        $this->createBookingForMembership($other, [
            'booking_date' => '2026-08-31',
            'booking_time' => '09:30:00',
            'status' => 'pending',
        ]);

        $component = Livewire::actingAs($this->createUser(['role' => 'admin']))
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->call('openInsertModal', 'senin', 9)
            ->set('insertMembershipId', $membership->id)
            ->set('insertPtId', $membership->pt_id)
            ->set('insertType', 'keep')
            ->set('studioType', 'regular')
            ->set('insertSelectedDays', ['senin'])
            ->set('insertDayTimes', ['senin' => '09:00'])
            ->call('saveInsertBooking')
            ->assertHasErrors('insertDayTimes.senin')
            ->assertSee('Jadwal Keep 31/08/2026 09:00 bentrok dengan sesi coach pukul 09:30');

        $this->assertSame(0, $membership->ptBookings()->count());
        $this->assertSame(1, $other->ptBookings()->count());

        $this->createBookingForMembership($this->createMembership(), [
            'booking_date' => '2026-08-31',
            'booking_time' => '11:00:00',
        ]);
        $component->set('insertDayTimes', ['senin' => '11:00'])->call('saveInsertBooking')->call('confirmKeepBooking')->assertHasNoErrors();
        $this->assertSame(2, $membership->ptBookings()->count());
        $this->assertSame(2, PtBooking::whereDate('booking_date', '2026-08-31')
            ->where('booking_time', '11:00:00')->distinct()->count('pt_id'));
    }

    public function test_keep_booking_creates_the_weekly_pattern_up_to_remaining_sessions(): void
    {
        Carbon::setTestNow('2026-08-24 08:00:00');

        $headCoach = User::factory()->headCoach()->create();
        $membership = $this->createMembership([
            'total_sessions' => 5,
            'pt_end_date' => '2026-10-31',
        ]);
        $membership->ptPackage->update(['duration_months' => 2]);

        Livewire::actingAs($headCoach)
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->call('openInsertModal', 'senin', 9)
            ->set('insertMembershipId', $membership->id)
            ->set('insertPtId', $membership->pt_id)
            ->set('insertType', 'keep')
            ->set('insertSelectedDays', ['senin', 'selasa'])
            ->set('insertDayTimes', [
                'senin' => '08:00',
                'selasa' => '22:00',
            ])
            ->set('studioType', 'regular')->call('saveInsertBooking')
            ->call('confirmKeepBooking')
            ->assertSee('5 booking Keep berhasil ditambahkan.');

        $bookings = PtBooking::whereBelongsTo($membership)
            ->orderBy('booking_date')
            ->orderBy('booking_time')
            ->get();

        $this->assertSame([
            ['2026-08-24', '08:00'],
            ['2026-08-25', '22:00'],
            ['2026-08-31', '08:00'],
            ['2026-09-01', '22:00'],
            ['2026-09-07', '08:00'],
        ], $bookings->map(fn (PtBooking $booking): array => [
            $booking->booking_date->toDateString(),
            $booking->booking_time->format('H:i'),
        ])->all());
        $this->assertTrue($bookings->every(fn (PtBooking $booking): bool => $booking->membership_id === $membership->id));
        $this->assertTrue($bookings->every(fn (PtBooking $booking): bool => $booking->member_id === $membership->user_id));
        $this->assertTrue($bookings->every(fn (PtBooking $booking): bool => $booking->pt_id === $membership->pt_id));
        $this->assertTrue($bookings->every(fn (PtBooking $booking): bool => $booking->type === 'keep'));
        $this->assertTrue($bookings->every(fn (PtBooking $booking): bool => $booking->status === 'approved'));
        $this->assertTrue($bookings->every(fn (PtBooking $booking): bool => $booking->attendance === 'not_yet'));
        $this->assertTrue($bookings->every(fn (PtBooking $booking): bool => $booking->is_free === false));
    }

    public function test_keep_booking_uses_the_complete_displayed_week_even_when_dates_are_in_the_past(): void
    {
        Carbon::setTestNow('2026-08-26 12:00:00');

        $admin = $this->createUser(['role' => 'admin']);
        $membership = $this->createMembership([
            'total_sessions' => 10,
            'pt_end_date' => '2026-10-31',
        ]);

        Livewire::actingAs($admin)
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->call('openInsertModal', 'rabu', 13)
            ->set('insertMembershipId', $membership->id)
            ->set('insertPtId', $membership->pt_id)
            ->set('insertType', 'keep')
            ->set('insertSelectedDays', ['senin', 'selasa', 'rabu'])
            ->set('insertDayTimes', [
                'senin' => '09:00',
                'selasa' => '09:00',
                'rabu' => '09:00',
            ])
            ->set('studioType', 'regular')->call('saveInsertBooking')
            ->call('confirmKeepBooking')
            ->assertSee('10 booking Keep berhasil ditambahkan.');

        $this->assertSame([
            '2026-08-24',
            '2026-08-25',
            '2026-08-26',
            '2026-08-31',
            '2026-09-01',
            '2026-09-02',
            '2026-09-07',
            '2026-09-08',
            '2026-09-09',
            '2026-09-14',
        ], PtBooking::whereBelongsTo($membership)
            ->orderBy('booking_date')
            ->get()
            ->map(fn (PtBooking $booking): string => $booking->booking_date->toDateString())
            ->all());
    }

    public function test_keep_booking_uses_a_historical_week_and_stops_inclusively_at_pt_end_date(): void
    {
        Carbon::setTestNow('2026-09-09 12:00:00');

        $admin = $this->createUser(['role' => 'admin']);
        $membership = $this->createMembership([
            'total_sessions' => 10,
            'pt_end_date' => '2026-08-25',
        ]);

        $page = Livewire::actingAs($admin)
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->set('dateFrom', '2026-08-24')
            ->set('dateTo', '2026-08-30')
            ->call('openInsertModal', 'senin', 9)
            ->set('insertMembershipId', $membership->id)
            ->set('insertPtId', $membership->pt_id)
            ->set('insertType', 'keep')
            ->set('insertSelectedDays', ['senin', 'selasa', 'rabu'])
            ->set('insertDayTimes', [
                'senin' => '09:00',
                'selasa' => '09:00',
                'rabu' => '09:00',
            ])
            ->set('studioType', 'regular')->call('saveInsertBooking')
            ->assertSee('Akan disimpan (2)')
            ->assertSee('booking di bawah ini tidak akan tersimpan karena Melewati tanggal akhir PT')
            ->assertCount('keepPreview.expired', 8)
            ->call('editKeepBooking')
            ->assertSet('insertSelectedDays', ['senin', 'selasa', 'rabu'])
            ->call('saveInsertBooking');
        $this->assertSame(0, $membership->ptBookings()->count());

        $membership->update(['total_sessions' => 4]);
        $page->call('confirmKeepBooking')
            ->assertSee('Jadwal berubah')
            ->assertSee('booking di bawah ini tidak akan tersimpan karena Melewati tanggal akhir PT')
            ->assertCount('keepPreview.expired', 2);
        $this->assertSame(0, $membership->ptBookings()->count());

        $page->call('confirmKeepBooking')
            ->assertSee('2 booking Keep berhasil ditambahkan sampai masa PT berakhir.');

        $this->assertSame([
            '2026-08-24',
            '2026-08-25',
        ], PtBooking::whereBelongsTo($membership)
            ->orderBy('booking_date')
            ->get()
            ->map(fn (PtBooking $booking): string => $booking->booking_date->toDateString())
            ->all());
    }

    public function test_keep_booking_creates_nothing_when_every_occurrence_is_after_pt_end_date(): void
    {
        Carbon::setTestNow('2026-08-24 08:00:00');

        $admin = $this->createUser(['role' => 'admin']);
        $membership = $this->createMembership([
            'total_sessions' => 3,
            'pt_end_date' => '2026-08-23',
        ]);

        Livewire::actingAs($admin)
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->call('openInsertModal', 'senin', 9)
            ->set('insertMembershipId', $membership->id)
            ->set('insertPtId', $membership->pt_id)
            ->set('insertType', 'keep')
            ->set('insertSelectedDays', ['senin'])
            ->set('insertDayTimes', ['senin' => '09:00'])
            ->set('studioType', 'regular')->call('saveInsertBooking')
            ->assertSee('booking di bawah ini tidak akan tersimpan karena Melewati tanggal akhir PT')
            ->assertCount('keepPreview.expired', 3)
            ->assertDontSee('Simpan 0 booking')
            ->call('confirmKeepBooking')
            ->assertSet('showInsertModal', true);

        $this->assertSame(0, PtBooking::whereBelongsTo($membership)->count());
    }

    public function test_auto_approved_keep_uses_new_pt_expiration_and_only_saves_dates_on_confirmation(): void
    {
        Carbon::setTestNow('2026-08-24 08:00:00');
        $membership = $this->createMembership([
            'total_sessions' => 3,
            'start_date' => '2026-08-22',
            'pt_end_date' => '2026-08-23',
        ]);
        $membership->ptPackage->update(['duration_weeks' => 1, 'duration_days' => 1]);

        $page = Livewire::actingAs(User::factory()->headCoach()->create())
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->call('openInsertModal', 'senin', 9)
            ->call('selectMembership', $membership->id)
            ->set('insertType', 'keep')
            ->set('insertSelectedDays', ['senin'])
            ->set('insertDayTimes', ['senin' => '09:00'])
            ->set('studioType', 'regular')
            ->call('saveInsertBooking')
            ->assertSet('keepPreview.end_date', '2026-08-31')
            ->assertCount('keepPreview.eligible', 2)
            ->assertCount('keepPreview.expired', 1);

        $this->assertSame('2026-08-23', $membership->fresh()->pt_end_date->toDateString());
        $this->assertSame(0, $membership->ptBookings()->count());

        $page->call('confirmKeepBooking')->assertHasNoErrors();

        $this->assertSame('2026-08-24', $membership->fresh()->start_date->toDateString());
        $this->assertSame('2026-08-31', $membership->fresh()->pt_end_date->toDateString());
        $this->assertSame(2, $membership->approvedPtBookings()->count());
    }

    public function test_keep_booking_reserves_only_active_non_free_sessions_and_skips_duplicates(): void
    {
        Carbon::setTestNow('2026-08-24 08:00:00');

        $admin = $this->createUser(['role' => 'admin']);
        $membership = $this->createMembership([
            'total_sessions' => 7,
            'pt_end_date' => '2026-10-31',
        ]);

        $this->createBookingForMembership($membership, [
            'booking_date' => '2026-08-24',
            'booking_time' => '09:00:00',
            'status' => 'pending',
        ]);
        $this->createBookingForMembership($membership, [
            'booking_date' => '2026-08-28',
            'booking_time' => '15:00:00',
            'status' => 'approved',
        ]);

        foreach ([
            ['status' => 'cancelled', 'attendance' => 'not_yet', 'is_free' => false],
            ['status' => 'rejected', 'attendance' => 'not_yet', 'is_free' => false],
            ['status' => 'approved', 'attendance' => 'attended', 'is_free' => false],
            ['status' => 'approved', 'attendance' => 'noshow', 'is_free' => false],
            ['status' => 'approved', 'attendance' => 'not_yet', 'is_free' => true],
        ] as $index => $attributes) {
            $this->createBookingForMembership($membership, [
                'booking_date' => Carbon::parse('2026-09-10')->addDays($index)->toDateString(),
                'booking_time' => '15:00:00',
                ...$attributes,
            ]);
        }

        Livewire::actingAs($admin)
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->call('openInsertModal', 'senin', 9)
            ->set('insertMembershipId', $membership->id)
            ->set('insertPtId', $membership->pt_id)
            ->set('insertType', 'keep')
            ->set('insertSelectedDays', ['senin', 'selasa'])
            ->set('insertDayTimes', [
                'senin' => '09:00',
                'selasa' => '10:00',
            ])
            ->set('studioType', 'regular')->call('saveInsertBooking')
            ->call('confirmKeepBooking')
            ->assertSee('3 booking Keep berhasil ditambahkan.');

        $keepBookings = PtBooking::whereBelongsTo($membership)
            ->where('type', 'keep')
            ->orderBy('booking_date')
            ->get();

        $this->assertSame([
            '2026-08-25',
            '2026-08-31',
            '2026-09-01',
        ], $keepBookings->map(fn (PtBooking $booking): string => $booking->booking_date->toDateString())->all());
        $this->assertSame(5, PtBooking::whereBelongsTo($membership)
            ->whereIn('status', ['pending', 'approved'])
            ->where('attendance', 'not_yet')
            ->where('is_free', false)
            ->count());
    }

    public function test_keep_booking_rejects_free_sessions_and_repeated_submit_cannot_overbook(): void
    {
        Carbon::setTestNow('2026-08-24 08:00:00');

        $admin = $this->createUser(['role' => 'admin']);
        $membership = $this->createMembership([
            'total_sessions' => 3,
            'pt_end_date' => '2026-10-31',
        ]);
        $component = Livewire::actingAs($admin)
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->call('openInsertModal', 'senin', 9)
            ->set('insertMembershipId', $membership->id)
            ->set('insertPtId', $membership->pt_id)
            ->set('insertType', 'keep')
            ->set('insertSelectedDays', ['senin'])
            ->set('insertDayTimes', ['senin' => '09:00'])
            ->set('insertIsFree', true)
            ->set('studioType', 'regular')->call('saveInsertBooking')
            ->assertHasErrors('insertIsFree');

        $component
            ->set('insertIsFree', false)
            ->set('studioType', 'regular')->call('saveInsertBooking')
            ->call('confirmKeepBooking')
            ->assertSee('3 booking Keep berhasil ditambahkan.')
            ->assertSet('showInsertModal', false)
            ->assertSet('insertSelectedDays', [])
            ->assertSet('insertDayTimes', []);

        $component
            ->call('openInsertModal', 'senin', 9)
            ->set('insertMembershipId', $membership->id)
            ->set('insertPtId', $membership->pt_id)
            ->set('insertType', 'keep')
            ->set('insertSelectedDays', ['senin'])
            ->set('insertDayTimes', ['senin' => '09:00'])
            ->set('studioType', 'regular')->call('saveInsertBooking')
            ->assertHasNoErrors('insertBooking')
            ->assertSet('showInsertModal', true)
            ->assertSet('showInsertErrorModal', true)
            ->assertSet('insertErrorMessage', 'Kuota booking paket PT sudah habis.')
            ->assertSet('insertMembershipId', $membership->id)
            ->assertSet('insertType', 'keep')
            ->assertSet('insertSelectedDays', ['senin'])
            ->assertSet('insertDayTimes', ['senin' => '09:00'])
            ->assertSee('Booking Tidak Dapat Dibuat')
            ->assertSee('Mengerti');

        $component
            ->call('closeInsertErrorModal')
            ->assertSet('showInsertErrorModal', false)
            ->assertSet('insertErrorMessage', '')
            ->assertSet('showInsertModal', true)
            ->assertSet('insertMembershipId', $membership->id)
            ->assertSet('insertSelectedDays', ['senin'])
            ->assertSet('insertDayTimes', ['senin' => '09:00']);

        $component
            ->set('insertType', 'fleksibel')
            ->set('insertDate', '2026-08-25')
            ->set('insertTime', '14:00:00')
            ->set('studioType', 'regular')->call('saveInsertBooking')
            ->assertHasNoErrors('insertBooking')
            ->assertSet('showInsertModal', true)
            ->assertSet('showInsertErrorModal', true)
            ->assertSet('insertErrorMessage', 'Kuota booking paket PT sudah habis.')
            ->assertSet('insertMembershipId', $membership->id)
            ->assertSet('insertType', 'fleksibel')
            ->assertSet('insertDate', '2026-08-25')
            ->assertSet('insertTime', '14:00:00')
            ->assertSee('Booking Tidak Dapat Dibuat');

        $component
            ->call('closeInsertErrorModal')
            ->call('closeInsertModal')
            ->assertSet('showInsertErrorModal', false)
            ->assertSet('insertErrorMessage', '')
            ->assertSet('showInsertModal', false)
            ->assertSet('insertMembershipId', null)
            ->assertSet('insertType', 'fleksibel')
            ->assertSet('insertSelectedDays', [])
            ->assertSet('insertDayTimes', []);

        $this->assertSame(3, PtBooking::whereBelongsTo($membership)->count());
    }

    public function test_admin_cannot_mark_a_non_approved_booking_as_attended(): void
    {
        $admin = $this->createUser(['role' => 'admin']);
        $booking = $this->createBooking(['status' => 'pending']);

        $this->actingAs($admin);

        Livewire::test('pages::dashboard.admin.booking-jadwal.index')
            ->call('markAsAttended', $booking->id)
            ->assertSee('Booking tidak valid untuk ditandai hadir.');

        $this->assertSame('not_yet', $booking->fresh()->attendance);
        $this->assertSame(10, $booking->membership->fresh()->remaining_sessions);
    }

    public function test_reopened_slots_show_bookings_and_allow_adding_in_daily_and_weekly_views(): void
    {
        Carbon::setTestNow('2026-08-26 09:00:00');
        $morning = $this->createBooking(['booking_time' => '07:00:00']);
        $noon = $this->createBooking(['booking_date' => today()->addDay(), 'booking_time' => '12:00:00']);
        $page = Livewire::actingAs($this->createUser(['role' => 'admin']))
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->assertSee('07:00 - 08:00')->assertSee('12:00 - 13:00')
            ->assertSeeHtml("openDetailModal({$morning->id})")->assertSeeHtml("openDetailModal({$noon->id})")
            ->assertSeeHtml("openInsertModal('rabu', 7)")->assertSeeHtml("openInsertModal('kamis', 12)")
            ->call('setDayView', 'today')->assertSee('12:00 - 13:00')->assertSee('07:00 - 08:00')
            ->set('ptFilter', $noon->pt_id)->assertSee('07:00 - 08:00')
            ->assertSee('08:00 - 09:00')->assertSee('13:00 - 14:00');
        $page->call('openInsertModal', 'rabu', 12)->assertSet('showInsertModal', true)
            ->assertSet('insertTime', '12:00:00');

    }

    public function test_manual_date_filter_in_today_view_filters_exact_selected_date_cards(): void
    {
        Carbon::setTestNow('2026-08-26 12:00:00');

        $admin = $this->createUser(['role' => 'admin']);
        $currentDateBooking = $this->createBooking(['booking_date' => '2026-08-26']);
        $currentDateBooking->member->update(['name' => 'Member Filter 26 Agustus']);
        $selectedDateBooking = $this->createBooking(['booking_date' => '2026-08-27']);
        $selectedDateBooking->member->update(['name' => 'Member Filter 27 Agustus']);

        Livewire::actingAs($admin)
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->assertSet('dayView', 'all')
            ->assertSet('dateFrom', '2026-08-26')
            ->call('setDayView', 'today')
            ->set('dateFrom', '2026-08-27')
            ->assertSet('dayView', 'today')
            ->assertSet('dateFrom', '2026-08-27')
            ->assertSet('dateTo', '2026-08-27')
            ->assertSee('Member Filter 27 Agustus')
            ->assertDontSee('Member Filter 26 Agustus')
            ->assertSee('Kamis, 27 Agustus 2026');
    }

    public function test_today_view_navigation_moves_between_yesterday_today_and_tomorrow(): void
    {
        Carbon::setTestNow('2026-08-24 12:00:00');

        $admin = $this->createUser(['role' => 'admin']);
        $yesterdayBooking = $this->createBooking(['booking_date' => '2026-08-23']);
        $yesterdayBooking->member->update(['name' => 'Member Navigasi 23 Agustus']);
        $todayBooking = $this->createBooking(['booking_date' => '2026-08-24']);
        $todayBooking->member->update(['name' => 'Member Navigasi 24 Agustus']);
        $tomorrowBooking = $this->createBooking(['booking_date' => '2026-08-25']);
        $tomorrowBooking->member->update(['name' => 'Member Navigasi 25 Agustus']);

        $component = Livewire::actingAs($admin)
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->call('setDayView', 'today')
            ->assertSet('dayView', 'today')
            ->assertSet('dateFrom', '2026-08-24')
            ->assertSet('dateTo', '2026-08-24')
            ->assertSee('Member Navigasi 24 Agustus')
            ->assertDontSee('Member Navigasi 23 Agustus')
            ->assertDontSee('Member Navigasi 25 Agustus');

        $component
            ->call('previousDay')
            ->assertSet('dateFrom', '2026-08-23')
            ->assertSet('dateTo', '2026-08-23')
            ->assertSee('Member Navigasi 23 Agustus')
            ->assertDontSee('Member Navigasi 24 Agustus')
            ->assertDontSee('Member Navigasi 25 Agustus')
            ->assertSee('Minggu, 23 Agustus 2026');

        $this->assertMatchesRegularExpression(
            '/<td data-date="2026-08-23"\s+class="(?!hidden(?:\s|"))[^"]*">/',
            $component->html(),
        );

        $component
            ->call('today')
            ->assertSet('dateFrom', '2026-08-24')
            ->assertSet('dateTo', '2026-08-24')
            ->assertSee('Member Navigasi 24 Agustus')
            ->assertDontSee('Member Navigasi 23 Agustus')
            ->assertDontSee('Member Navigasi 25 Agustus')
            ->assertSee('Senin, 24 Agustus 2026');

        $component
            ->call('nextDay')
            ->assertSet('dateFrom', '2026-08-25')
            ->assertSet('dateTo', '2026-08-25')
            ->assertSee('Member Navigasi 25 Agustus')
            ->assertDontSee('Member Navigasi 23 Agustus')
            ->assertDontSee('Member Navigasi 24 Agustus')
            ->assertSee('Selasa, 25 Agustus 2026');

        $this->assertMatchesRegularExpression(
            '/<td data-date="2026-08-25"\s+class="(?!hidden(?:\s|"))[^"]*">/',
            $component->html(),
        );
    }

    public function test_switching_day_views_preserves_the_selected_date_and_synchronizes_the_range_end(): void
    {
        Carbon::setTestNow('2026-08-26 12:00:00');

        $admin = $this->createUser(['role' => 'admin']);

        Livewire::actingAs($admin)
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->set('dateFrom', '2026-08-27')
            ->assertSet('dayView', 'all')
            ->assertSet('dateFrom', '2026-08-27')
            ->assertSet('dateTo', '2026-08-30')
            ->call('setDayView', 'today')
            ->assertSet('dayView', 'today')
            ->assertSet('dateFrom', '2026-08-27')
            ->assertSet('dateTo', '2026-08-27')
            ->call('setDayView', 'all')
            ->assertSet('dayView', 'all')
            ->assertSet('dateFrom', '2026-08-27')
            ->assertSet('dateTo', '2026-08-30');
    }

    public function test_clearing_filters_resets_the_date_without_changing_the_responsive_day_view(): void
    {
        Carbon::setTestNow('2026-08-26 12:00:00');

        $admin = $this->createUser(['role' => 'admin']);

        $component = Livewire::actingAs($admin)
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->call('setDayView', 'today')
            ->set('dateFrom', '2026-08-27')
            ->call('clearFilters')
            ->assertSet('dayView', 'today')
            ->assertSet('dateFrom', '2026-08-26')
            ->assertSet('dateTo', '2026-08-26');

        $component
            ->call('setDayView', 'all')
            ->set('dateFrom', '2026-08-27')
            ->call('clearFilters')
            ->assertSet('dayView', 'all')
            ->assertSet('dateFrom', '2026-08-26')
            ->assertSet('dateTo', '2026-08-30');
    }

    public function test_all_day_view_keeps_week_filtering_and_week_navigation(): void
    {
        Carbon::setTestNow('2026-08-26 12:00:00');

        $admin = $this->createUser(['role' => 'admin']);
        $mondayBooking = $this->createBooking(['booking_date' => '2026-08-24']);
        $mondayBooking->member->update(['name' => 'Member Minggu Aktif Senin']);
        $sundayBooking = $this->createBooking(['booking_date' => '2026-08-30']);
        $sundayBooking->member->update(['name' => 'Member Minggu Aktif Minggu']);
        $nextWeekBooking = $this->createBooking(['booking_date' => '2026-08-31']);
        $nextWeekBooking->member->update(['name' => 'Member Minggu Berikutnya']);

        $component = Livewire::actingAs($admin)
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->assertSet('dayView', 'all')
            ->assertSet('dateFrom', '2026-08-26')
            ->set('dateFrom', '2026-08-27')
            ->assertSet('dayView', 'all')
            ->assertSet('dateFrom', '2026-08-27')
            ->assertSet('dateTo', '2026-08-30')
            ->assertSee('Member Minggu Aktif Senin')
            ->assertSee('Member Minggu Aktif Minggu')
            ->assertDontSee('Member Minggu Berikutnya')
            ->assertSee('24 Agt 2026 - 30 Agt 2026');

        $component
            ->call('nextWeek')
            ->assertSet('dayView', 'all')
            ->assertSet('dateFrom', '2026-09-03')
            ->assertSee('Member Minggu Berikutnya')
            ->assertDontSee('Member Minggu Aktif Senin')
            ->assertDontSee('Member Minggu Aktif Minggu');

        $component
            ->call('previousWeek')
            ->assertSet('dayView', 'all')
            ->assertSet('dateFrom', '2026-08-27')
            ->assertSee('Member Minggu Aktif Senin')
            ->assertSee('Member Minggu Aktif Minggu')
            ->assertDontSee('Member Minggu Berikutnya');

        $component
            ->call('nextWeek')
            ->call('thisWeek')
            ->assertSet('dayView', 'all')
            ->assertSet('dateFrom', '2026-08-26')
            ->assertSee('Member Minggu Aktif Senin')
            ->assertSee('Member Minggu Aktif Minggu')
            ->assertDontSee('Member Minggu Berikutnya');
    }

    public function test_head_coach_whatsapp_links_use_each_members_number_and_confirmation_message(): void
    {
        $this->travelTo(Carbon::parse('2026-09-04 10:00:00'));
        $headCoach = User::factory()->headCoach()->create();
        $booking = $this->createBooking([
            'booking_date' => '2026-09-05',
            'booking_time' => '16:00:00',
        ]);
        $booking->pt->update(['name' => 'ADITYA']);
        $booking->member->update(['phone' => '081234567890']);
        $additionalMember = $this->createUser(['phone' => '+62 823-4567-8901']);
        $booking->membership->members()->attach([$booking->member_id, $additionalMember->id]);

        $message = "Halo Kak, ini jadwal PT Kakak:\n\nCoach: ADITYA\nTanggal: Sabtu, 5 September 2026\nWaktu: 16.00-17.00 WIB\n\nMohon konfirmasi kehadiran Kakak untuk sesi besok ya";

        Livewire::actingAs($headCoach)
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->assertSeeHtml('href="https://wa.me/6281234567890?text='.rawurlencode($message).'"')
            ->assertSeeHtml('href="https://wa.me/6282345678901?text='.rawurlencode($message).'"')
            ->assertDontSeeHtml('https://wa.me/6282373996912')
            ->assertDontSeeHtml('%F0%9F%99%8F')
            ->assertDontSeeHtml('%EF%BF%BD');
    }

    public function test_head_coach_does_not_get_a_whatsapp_link_for_a_missing_or_invalid_member_number(): void
    {
        $headCoach = User::factory()->headCoach()->create();

        foreach (['', '074123456789'] as $phone) {
            $booking = $this->createBooking();
            $booking->member->update(['phone' => $phone]);
        }

        Livewire::actingAs($headCoach)
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->assertDontSeeHtml('href="https://wa.me/');
    }

    public function test_booking_cards_send_to_the_fixed_whatsapp_recipient_regardless_of_member_number(): void
    {
        $admin = $this->createUser(['role' => 'admin']);
        $phoneNumbers = [
            '081234567890',
            '81234567891',
            '6281234567892',
            '+62 812-3456-7893',
            '',
        ];

        foreach ($phoneNumbers as $phoneNumber) {
            $booking = $this->createBooking();
            $booking->member->update(['phone' => $phoneNumber]);

            $this->assertSame($phoneNumber, $booking->member->fresh()->phone);
        }

        $component = Livewire::actingAs($admin)
            ->test('pages::dashboard.admin.booking-jadwal.index');

        preg_match_all('/href="https:\/\/wa\.me\/([^?]+)\?text=/', $component->html(), $links);

        $this->assertCount(count($phoneNumbers), $links[1]);
        $this->assertSame(['6282373996912'], array_values(array_unique($links[1])));
    }

    public function test_booking_card_renders_a_prefilled_whatsapp_link_for_each_member(): void
    {
        $admin = $this->createUser(['role' => 'admin']);
        $booking = $this->createBooking();
        $booking->member->update([
            'name' => 'Member Utama',
            'phone' => '081234567890',
        ]);

        $additionalMember = $this->createUser([
            'name' => 'Member Tambahan',
            'phone' => '082345678901',
        ]);

        $booking->membership->members()->attach([
            $booking->member_id,
            $additionalMember->id,
        ]);

        $booking->load(['member', 'pt']);
        $encodedDate = rawurlencode('Tanggal: '.$booking->booking_date->locale('id')->isoFormat('dddd, D MMMM YYYY'));
        $encodedTime = rawurlencode('Waktu: '.$booking->booking_time->format('H:i'));
        $encodedCoach = rawurlencode('Coach: '.$booking->pt->name);
        $encodedSession = rawurlencode('Sesi ke-1');

        $component = Livewire::actingAs($admin)
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->assertSeeHtml('href="https://wa.me/6282373996912?text=Halo%20Member%20Utama%2C%0A%0A')
            ->assertSeeHtml('href="https://wa.me/6282373996912?text=Halo%20Member%20Tambahan%2C%0A%0A')
            ->assertSeeHtml($encodedDate)
            ->assertSeeHtml($encodedTime)
            ->assertSeeHtml($encodedCoach)
            ->assertDontSeeHtml($encodedSession)
            ->assertSeeHtml('target="_blank"')
            ->assertSeeHtml('rel="noopener noreferrer"')
            ->assertSeeHtml('x-on:click.stop')
            ->assertSeeHtml('aria-label="Kirim jadwal Member Utama ke WhatsApp 6282373996912"')
            ->assertSeeHtml('aria-label="Kirim jadwal Member Tambahan ke WhatsApp 6282373996912"');

        $this->assertSame(0, substr_count($component->html(), $encodedSession));
    }

    public function test_booking_cards_show_full_member_names_and_the_second_word_of_coach_names(): void
    {
        $admin = $this->createUser(['role' => 'admin']);
        $booking = $this->createBooking();
        $booking->member->update(['name' => 'Andi Pratama']);
        $booking->pt->update(['name' => 'Coach   Tiwi Lestari']);
        $this->createBooking()->pt->update(['name' => 'Rina']);

        $additionalMember = $this->createUser(['name' => 'Budi Santoso']);

        $booking->membership->members()->attach([
            $booking->member_id,
            $additionalMember->id,
        ]);

        $html = Livewire::actingAs($admin)
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->html();

        $this->assertMatchesRegularExpression('/data-booking-card-name="coach"[^>]*>\s*Rina\s*<\/div>/', $html);
        $this->assertMatchesRegularExpression(
            '/data-booking-card-name="member"[^>]*>\s*Andi Pratama\s*<\/div>/',
            $html,
        );
        $this->assertMatchesRegularExpression(
            '/data-booking-card-name="member"[^>]*>\s*Budi Santoso\s*<\/div>/',
            $html,
        );
        $this->assertMatchesRegularExpression(
            '/data-booking-card-name="coach"[^>]*>\s*Tiwi\s*<\/div>/',
            $html,
        );
    }

    public function test_booking_cards_and_whatsapp_messages_hide_session_numbers(): void
    {
        $admin = $this->createUser(['role' => 'admin']);
        $firstBooking = $this->createBooking([
            'booking_time' => '09:00:00',
        ]);
        $firstBooking->member->update(['phone' => '081234567890']);

        $freeBooking = $firstBooking->replicate();
        $freeBooking->fill([
            'booking_time' => '10:00:00',
            'is_free' => true,
        ]);
        $freeBooking->save();

        $secondBooking = $firstBooking->replicate();
        $secondBooking->fill([
            'booking_time' => '11:00:00',
            'is_free' => false,
        ]);
        $secondBooking->save();

        $component = Livewire::actingAs($admin)
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->assertSee('Free')
            ->assertDontSeeHtml(rawurlencode('Sesi ke-1'))
            ->assertDontSeeHtml(rawurlencode('Sesi Free'))
            ->assertDontSeeHtml(rawurlencode('Sesi ke-2'));

        $this->assertStringNotContainsString('data-booking-card-session-number', $component->html());
    }

    public function test_booking_card_shows_whatsapp_link_even_when_member_number_is_invalid(): void
    {
        $admin = $this->createUser(['role' => 'admin']);
        $booking = $this->createBooking();
        $booking->member->update(['phone' => '074123456789']);

        Livewire::actingAs($admin)
            ->test('pages::dashboard.admin.booking-jadwal.index')
            ->assertSeeHtml('href="https://wa.me/6282373996912?text=');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createBooking(array $attributes = []): PtBooking
    {
        return $this->createBookingForMembership($this->createMembership(), $attributes);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createMembership(array $attributes = []): Membership
    {
        $member = $this->createUser();
        $personalTrainer = $this->createUser(['role' => 'pt']);

        return Membership::create([
            'user_id' => $member->id,
            'pt_package_id' => GymPackage::create([
                'type' => 'pt', 'name' => 'PT Single', 'category' => 'single',
                'max_members' => 1, 'price' => 500000, 'discount' => 0, 'is_active' => true,
            ])->id,
            'pt_id' => $personalTrainer->id,
            'type' => 'pt',
            'base_price' => 100000,
            'price_paid' => 100000,
            'total_paid' => 100000,
            'payment_status' => 'paid',
            'start_date' => today(),
            'pt_end_date' => today()->addMonth(),
            'total_sessions' => 10,
            'remaining_sessions' => 10,
            'status' => 'active',
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createBookingForMembership(Membership $membership, array $attributes = []): PtBooking
    {
        return PtBooking::create([
            'membership_id' => $membership->id,
            'member_id' => $membership->user_id,
            'pt_id' => $membership->pt_id,
            'booking_date' => today(),
            'booking_time' => '10:00:00',
            'status' => 'approved',
            'attendance' => 'not_yet',
            'is_free' => false,
            ...$attributes,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createUser(array $attributes = []): User
    {
        return User::factory()->create([
            'age' => 30,
            'gender' => 'Laki-laki',
            'phone' => fake()->unique()->numerify('08##########'),
            ...$attributes,
        ]);
    }
}
