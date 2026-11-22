<?php

namespace Tests\Feature;

use App\Actions\CancelMemberPtBooking;
use App\Actions\CreateMemberPtBooking;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\PtBooking;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class MemberPtScheduleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 9, 21)->setTime(6, 0));
    }

    public function test_calendar_has_sixteen_slots_each_day_and_navigates_weeks(): void
    {
        $membership = $this->membership();
        $page = $this->page($membership)->assertSee('07:00 - 08:00')->assertSee('12:00 - 13:00')->assertSee('08:00 - 09:00')->assertSee('22:00 - 23:00');
        $calendar = $page->get('calendar');
        $this->assertCount(7, $calendar);
        foreach ($calendar as $day) {
            $this->assertCount(16, $day['slots']);
        }
        $page->call('nextWeek')->assertSet('weekStart', '2026-09-28')
            ->call('previousWeek')->assertSet('weekStart', '2026-09-21')
            ->call('previousWeek')->call('thisWeek')->assertSet('weekStart', '2026-09-21');
    }

    public function test_noon_slot_shows_old_booking_details_and_allows_new_booking(): void
    {
        $membership = $this->membership();
        foreach (['12:00'] as $time) {
            $booking = $this->booking($membership, ['booking_time' => $time, 'status' => 'cancelled']);
            $page = $this->page($membership);
            $slot = collect($page->get('calendar')[1]['slots'])->firstWhere('time', $time);
            $this->assertSame($booking->id, $slot['ownBookings'][0]['id']);
            $this->assertTrue($slot['bookable']);
            $page->assertSeeHtml("openBookingModal('2026-09-22', '$time')")
                ->call('openBookingModal', '2026-09-22', $time)->assertSet('showBookingModal', true)
                ->set('studioType', 'regular')->call('book')->assertHasNoErrors();
            $this->assertDatabaseHas('pt_bookings', ['membership_id' => $membership->id, 'booking_time' => '12:00:00', 'status' => 'pending']);
        }
    }

    public function test_busy_coach_does_not_hide_another_packages_available_slot(): void
    {
        $older = $this->membership(['start_date' => '2026-09-01']);
        $latest = $this->membership(['user_id' => $older->user_id, 'start_date' => '2026-09-20']);
        $this->membership(['user_id' => $older->user_id, 'start_date' => '2026-09-21', 'is_active' => false]);
        $this->booking($this->membership(['pt_id' => $latest->pt_id]));
        $page = $this->page($older)->assertSet('selectedMembershipId', null);
        $this->assertFalse($page->get('calendar')[1]['slots'][1]['occupied']);
        $page->call('openBookingModal', '2026-09-22', '08:00')
            ->assertSet('selectedMembershipId', $older->id)->assertSet('showBookingModal', true);
    }

    #[DataProvider('unselectableMemberships')]
    public function test_only_active_memberships_can_be_selected(array $attributes): void
    {
        $active = $this->membership();
        $inactive = $this->membership(['user_id' => $active->user_id, ...$attributes]);
        $groupMembership = $this->membership($attributes);
        $groupMembership->members()->attach($active->user);

        $page = $this->page($active)->assertSet('selectedMembershipId', null);

        $this->assertSame([$active->id], $page->get('memberships')->modelKeys());
        $page->set('selectedMembershipId', $inactive->id)->assertForbidden();
        $this->page($active)->set('selectedMembershipId', $groupMembership->id)->assertForbidden();
    }

    public static function unselectableMemberships(): array
    {
        return [
            [['status' => 'pending']],
            [['status' => 'rejected']],
            [['status' => 'completed']],
            [['is_active' => false]],
        ];
    }

    public function test_member_with_only_nonactive_memberships_has_no_package_selected(): void
    {
        $membership = $this->membership(['status' => 'completed']);

        $page = $this->page($membership)
            ->assertSet('selectedMembershipId', null)
            ->assertSee('Tidak ada membership PT');

        $this->assertCount(0, $page->get('memberships'));
    }

    public function test_daily_navigation_and_date_picker_keep_the_week_in_sync(): void
    {
        $page = $this->page($this->membership())
            ->call('setDayView', 'today')->assertSet('dayView', 'today')
            ->call('previousDay')->assertSet('dateFrom', '2026-09-20')->assertSet('weekStart', '2026-09-14')
            ->call('nextDay')->assertSet('dateFrom', '2026-09-21')->assertSet('weekStart', '2026-09-21')
            ->set('dateFrom', '2026-10-04')->assertSet('weekStart', '2026-09-28')
            ->assertSee('Minggu, 4 Oktober 2026')
            ->call('nextDay')->assertSet('weekStart', '2026-10-05')
            ->call('today')->assertSet('dateFrom', '2026-09-21')
            ->call('setDayView', 'all')->assertSet('dayView', 'all');

        $page->set('dateFrom', '2026-02-30')->assertHasErrors('dateFrom');
    }

    public function test_member_calendar_uses_shared_admin_table_layout_and_date_controls(): void
    {
        $this->page($this->membership())
            ->assertSeeHtml('data-member-pt-calendar')
            ->assertDontSeeHtml('data-booking-schedule')
            ->assertDontSeeHtml('data-responsive-table')
            ->assertSee('Pilih tanggal jadwal')
            ->call('setDayView', 'today')->assertSee('Kemarin')->assertSee('Besok')
            ->assertDontSee('Pilih hari');
    }

    public function test_calendar_shows_selected_day_by_default_and_can_switch_to_weekly_view(): void
    {
        $page = $this->page($this->membership(), weekly: false)->assertSet('dayView', 'today')
            ->assertSeeHtml('data-date="2026-09-21"')
            ->assertDontSeeHtml('data-date="2026-09-22"')
            ->call('setDayView', 'all');

        foreach (range(21, 27) as $day) {
            $page->assertSeeHtml('data-date="2026-09-'.$day.'"');
        }

        $page->call('setDayView', 'today')
            ->assertSeeHtml('data-date="2026-09-21"')
            ->assertDontSeeHtml('data-date="2026-09-22"')
            ->call('nextDay')
            ->assertSeeHtml('data-date="2026-09-22"')
            ->assertDontSeeHtml('data-date="2026-09-21"')
            ->call('setDayView', 'all')
            ->assertSeeHtml('data-date="2026-09-21"')
            ->assertSeeHtml('data-date="2026-09-27"');
    }

    public function test_daily_booking_count_and_history_include_all_owned_packages(): void
    {
        $membership = $this->membership();
        $this->booking($membership, ['booking_time' => '07:30:00', 'status' => 'pending']);
        $this->booking($membership, ['booking_time' => '10:00:00']);
        $this->booking($membership, ['booking_time' => '12:00:00', 'cancellation_requested_at' => now()]);
        $this->booking($membership, ['booking_time' => '14:00:00', 'status' => 'cancelled']);
        $this->booking($membership, ['booking_time' => '15:00:00', 'status' => 'rejected']);
        $this->booking($membership, ['booking_date' => '2026-09-23']);
        $otherPackage = $this->membership(['user_id' => $membership->user_id, 'pt_id' => $membership->pt_id]);
        $this->booking($otherPackage, ['booking_time' => '16:00:00']);
        $this->booking($this->membership(['pt_id' => $membership->pt_id]), ['booking_time' => '18:00:00']);

        $page = $this->page($membership)->set('selectedMembershipId', $membership->id);
        $calendar = $page->get('calendar');
        $this->assertSame(0, $calendar[0]['bookingCount']);
        $this->assertSame(4, $calendar[1]['bookingCount']);
        $this->assertSame(1, $calendar[2]['bookingCount']);

        $page->set('selectedMembershipId', $otherPackage->id);
        $this->assertSame(4, $page->get('calendar')[1]['bookingCount']);
        $this->assertCount(7, $page->get('history'));
    }

    public function test_member_can_book_today_before_the_pt_package_start_date(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(6, 0));
        $membership = $this->membership(['start_date' => '2026-12-10', 'pt_end_date' => '2027-01-10']);
        $page = $this->page($membership);
        $page->call('openBookingModal', '2026-12-01', '08:00')->assertSet('selectedMembershipId', $membership->id)
            ->set('studioType', 'regular')->call('book')->assertHasNoErrors();
        $this->assertDatabaseHas('pt_bookings', ['membership_id' => $membership->id, 'booking_date' => '2026-12-01', 'status' => 'pending']);
    }

    public function test_booking_defaults_to_the_lowest_eligible_package_id_and_allows_switching(): void
    {
        $first = $this->membership();
        $second = $this->membership(['user_id' => $first->user_id, 'pt_id' => $first->pt_id]);
        $page = $this->page($first)->call('openBookingModal', '2026-09-22', '08:00')
            ->assertSet('showBookingModal', true)->assertSet('selectedMembershipId', $first->id)
            ->assertSee('Pilih paket PT dan coach')->assertSee('1 September 2026 – 21 Oktober 2026');
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $page->get('eligibleMemberships')->modelKeys());
        $this->assertDatabaseCount('pt_bookings', 0);
        $page->set('studioType', 'private_studio')
            ->set('selectedMembershipId', $second->id)->assertSet('studioType', '')
            ->assertSet('showBookingModal', true)->set('studioType', 'regular')->call('book')->assertHasNoErrors();
        $this->assertSame($second->id, PtBooking::sole()->membership_id);
    }

    public function test_package_selection_resets_when_modal_is_closed_or_another_slot_is_opened(): void
    {
        $first = $this->membership();
        $this->membership(['user_id' => $first->user_id]);
        $this->page($first)->call('openBookingModal', '2026-09-22', '08:00')
            ->set('selectedMembershipId', $first->id)->call('closeBookingModal')
            ->assertSet('selectedMembershipId', null)->assertSet('bookingDate', '')
            ->call('openBookingModal', '2026-09-23', '09:00')->assertSet('selectedMembershipId', $first->id);
    }

    public function test_eligibility_excludes_exhausted_expired_and_unassigned_packages(): void
    {
        $valid = $this->membership();
        foreach ([['remaining_sessions' => 0], ['pt_end_date' => '2026-09-21'], ['pt_id' => null]] as $attributes) {
            $this->membership(['user_id' => $valid->user_id, ...$attributes]);
        }
        $reserved = $this->membership(['user_id' => $valid->user_id, 'remaining_sessions' => 1]);
        $this->booking($reserved, ['booking_date' => '2026-09-24', 'status' => 'pending']);
        $page = $this->page($valid)->call('openBookingModal', '2026-09-22', '08:00');
        $this->assertEqualsCanonicalizing([$valid->id], $page->get('eligibleMemberships')->modelKeys());
        $page->assertSet('selectedMembershipId', $valid->id);
    }

    public function test_ineligible_owned_package_cannot_be_submitted_by_tampering_with_selection(): void
    {
        $valid = $this->membership();
        $exhausted = $this->membership(['user_id' => $valid->user_id, 'remaining_sessions' => 0]);
        $this->page($valid)->call('openBookingModal', '2026-09-22', '08:00')
            ->set('selectedMembershipId', $exhausted->id)->set('studioType', 'regular')->call('book')
            ->assertHasErrors('booking');
        $this->assertDatabaseCount('pt_bookings', 0);
    }

    public function test_member_submits_pending_booking_without_decrementing_sessions(): void
    {
        $membership = $this->membership();
        $this->page($membership)->call('openBookingModal', '2026-09-22', '08:00')
            ->assertSet('showBookingModal', true)->assertSee('Konfirmasi booking PT')
            ->set('studioType', 'regular')->call('book')->assertHasNoErrors()->assertSet('showBookingModal', false)
            ->assertSee('Booking Saya')->assertSee('Pending');
        $this->assertDatabaseHas('pt_bookings', [
            'membership_id' => $membership->id, 'member_id' => $membership->user_id,
            'pt_id' => $membership->pt_id, 'status' => 'pending', 'type' => 'fleksibel',
            'attendance' => 'not_yet', 'is_free' => false, 'booking_time' => '08:00:00',
        ]);
        $this->assertSame(10, $membership->fresh()->remaining_sessions);
    }

    public function test_group_member_can_book_and_open_shared_booking(): void
    {
        $membership = $this->membership();
        $member = User::factory()->create(['role' => 'member']);
        $membership->members()->attach($member);
        $page = Livewire::actingAs($member)->test('pages::dashboard.member.jadwal-pt.index');
        $page->call('openBookingModal', '2026-09-22', '08:00')->set('studioType', 'regular')->call('book')->assertHasNoErrors();
        $booking = PtBooking::sole();
        $this->assertSame($membership->user_id, $booking->member_id);
        $page->call('openDetailModal', $booking->id)->assertSee($membership->user->name);
    }

    public function test_other_members_booking_is_private_in_calendar_and_history(): void
    {
        $membership = $this->membership();
        $other = $this->membership(['pt_id' => $membership->pt_id]);
        $other->user->update(['name' => 'Private Other Member']);
        $booking = $this->booking($other, ['notes' => 'Private session note']);
        $page = $this->page($membership)->assertSee('Dibooking member lain')->assertDontSee('Private Other Member')->assertDontSee('Private session note');
        $this->assertCount(0, $page->get('history'));
        $this->assertSame([], $page->get('calendar')[1]['slots'][1]['ownBookings']);
        $snapshot = json_encode($page->snapshot);
        $this->assertStringNotContainsString('Private Other Member', $snapshot);
        $this->assertStringNotContainsString('Private session note', $snapshot);
        $page->call('openDetailModal', $booking->id)->assertNotFound();
    }

    public function test_foreign_membership_cannot_be_selected(): void
    {
        $membership = $this->membership();
        $foreign = $this->membership();
        $this->page($membership)->set('selectedMembershipId', $foreign->id)->assertForbidden();
    }

    public function test_foreign_membership_cannot_be_booked_directly(): void
    {
        $membership = $this->membership();
        $foreign = $this->membership();
        $this->expectException(HttpException::class);
        app(CreateMemberPtBooking::class)->execute($membership->user, $foreign->id, '2026-09-22', '08:00', 'regular');
    }

    #[DataProvider('blockingStatuses')]
    public function test_active_booking_blocks_member_submission(string $status, bool $pendingCancel): void
    {
        $membership = $this->membership();
        $this->booking($this->membership(['pt_id' => $membership->pt_id]), [
            'status' => $status, 'cancellation_requested_at' => $pendingCancel ? now() : null,
        ]);
        $this->page($membership)->call('openBookingModal', '2026-09-22', '08:00')->assertHasErrors('booking');
        $this->expectException(ValidationException::class);
        $this->submit($membership);
    }

    public static function blockingStatuses(): array
    {
        return [['pending', false], ['approved', false], ['approved', true]];
    }

    #[DataProvider('nonBlockingStatuses')]
    public function test_cancelled_or_rejected_booking_does_not_block(string $status): void
    {
        $membership = $this->membership();
        $this->booking($this->membership(['pt_id' => $membership->pt_id]), ['status' => $status]);
        $slot = $this->page($membership)->get('calendar')[1]['slots'][1];
        $this->assertSame([], $slot['ownBookings']);
        $this->assertFalse($slot['occupied']);
        $this->assertFalse($slot['otherBooked']);
        $this->assertModelExists($this->submit($membership));
    }

    #[DataProvider('nonBlockingStatuses')]
    public function test_own_cancelled_or_rejected_card_remains_visible_without_holding_slot(string $status): void
    {
        $membership = $this->membership();
        $booking = $this->booking($membership, ['status' => $status]);
        $page = $this->page($membership);
        $slot = $page->get('calendar')[1]['slots'][1];

        $this->assertSame([['id' => $booking->id, 'coach' => $membership->personalTrainer->name, 'studio' => '—', 'status' => ucfirst($status)]], $slot['ownBookings']);
        $this->assertFalse($slot['occupied']);
        $this->assertFalse($slot['otherBooked']);
        $page->call('openDetailModal', $booking->id)->assertSet('selectedBookingId', $booking->id);
        $this->assertModelExists($this->submit($membership));
    }

    public function test_own_cancelled_card_does_not_hide_another_members_active_booking(): void
    {
        $membership = $this->membership();
        $booking = $this->booking($membership, ['status' => 'cancelled']);
        $this->booking($this->membership(['pt_id' => $membership->pt_id]));
        $page = $this->page($membership)->assertSee('Dibooking member lain');
        $slot = $page->get('calendar')[1]['slots'][1];

        $this->assertSame([['id' => $booking->id, 'coach' => $membership->personalTrainer->name, 'studio' => '—', 'status' => 'Cancelled']], $slot['ownBookings']);
        $this->assertTrue($slot['occupied']);
        $this->assertTrue($slot['otherBooked']);
    }

    public static function nonBlockingStatuses(): array
    {
        return [['cancelled'], ['rejected']];
    }

    public function test_another_coach_can_be_booked_at_the_same_time(): void
    {
        $membership = $this->membership();
        $this->booking($this->membership());
        $this->assertModelExists($this->submit($membership));
    }

    public function test_half_hour_booking_blocks_both_overlapping_slots_but_not_adjacent_slot(): void
    {
        $membership = $this->membership();
        $this->booking($this->membership(['pt_id' => $membership->pt_id]), ['booking_time' => '08:30:00']);
        $page = $this->page($membership);
        $slots = $page->get('calendar')[1]['slots'];
        $this->assertTrue($slots[1]['occupied']);
        $this->assertTrue($slots[2]['occupied']);
        $this->assertFalse($slots[3]['occupied']);
        foreach (['08:00', '09:00'] as $time) {
            try {
                $this->submit($membership, $time);
                $this->fail('Overlapping booking was accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('booking', $exception->errors());
            }
        }
        $this->assertModelExists($this->submit($membership, '10:00'));
        $this->assertModelExists($this->submit($this->membership(['pt_id' => $membership->pt_id]), '11:00'));
    }

    public function test_slot_taken_after_confirmation_opens_is_rejected_and_refreshed(): void
    {
        $membership = $this->membership();
        $page = $this->page($membership)->call('openBookingModal', '2026-09-22', '08:00');
        $this->booking($this->membership(['pt_id' => $membership->pt_id]));
        $page->set('studioType', 'regular')->call('book')->assertHasErrors('booking')->assertSet('showBookingModal', false)->assertSee('Dibooking member lain');
        $this->assertDatabaseCount('pt_bookings', 1);
    }

    public function test_repeated_submission_does_not_create_duplicate(): void
    {
        $membership = $this->membership();
        $this->submit($membership);
        try {
            $this->submit($membership);
            $this->fail('Duplicate accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('booking', $exception->errors());
        }
        $this->assertDatabaseCount('pt_bookings', 1);
    }

    #[DataProvider('invalidTimes')]
    public function test_invalid_hour_or_date_is_rejected(string $date, string $time): void
    {
        $this->expectException(ValidationException::class);
        $this->submit($this->membership(), $time, $date);
    }

    public static function invalidTimes(): array
    {
        return [['2026-09-22', '06:00'], ['2026-09-22', '23:00'], ['2026-09-22', '07:30'], ['2026-09-22', '07:00:01'], ['2026-02-30', '08:00'], ['invalid', '08:00'], ['2026-09-20', '08:00']];
    }

    public function test_reopened_seven_oclock_slot_can_be_booked(): void
    {
        $membership = $this->membership();
        $this->page($membership)->call('openBookingModal', '2026-09-22', '07:00')
            ->assertSet('showBookingModal', true)->set('studioType', 'regular')
            ->call('book')->assertHasNoErrors();
        $this->assertDatabaseHas('pt_bookings', ['membership_id' => $membership->id, 'booking_time' => '07:00:00']);
    }

    public function test_last_slot_is_bookable(): void
    {
        $this->assertSame('22:00', $this->submit($this->membership(), '22:00')->booking_time->format('H:i'));
    }

    #[DataProvider('ineligibleMemberships')]
    public function test_ineligible_package_cannot_book(array $attributes): void
    {
        $this->expectException(ValidationException::class);
        $this->submit($this->membership($attributes));
    }

    public static function ineligibleMemberships(): array
    {
        return [[['is_active' => false]], [['status' => 'pending']], [['pt_id' => null]], [['remaining_sessions' => 0]], [['pt_end_date' => '2026-09-20']]];
    }

    public function test_reserved_capacity_is_shared_and_cancelled_or_free_sessions_do_not_consume_it(): void
    {
        $membership = $this->membership(['remaining_sessions' => 2]);
        $this->booking($membership, ['booking_time' => '10:00:00', 'status' => 'pending']);
        $this->booking($membership, ['booking_time' => '11:00:00', 'status' => 'cancelled']);
        $this->booking($membership, ['booking_time' => '12:00:00', 'is_free' => true]);
        $this->booking($membership, ['booking_time' => '13:00:00', 'attendance' => 'attended']);
        $this->assertModelExists($this->submit($membership, '08:00', '2026-09-23'));
        $this->expectException(ValidationException::class);
        $this->submit($membership, '08:00');
    }

    public function test_approved_bookings_exhaust_quota_and_block_new_bookings_on_other_days(): void
    {
        $membership = $this->membership(['remaining_sessions' => 1]);
        foreach (['10:00:00', '11:00:00', '12:00:00', '13:00:00'] as $time) {
            $this->booking($membership, ['booking_time' => $time, 'status' => 'approved', 'attendance' => 'not_yet']);
        }

        $page = $this->page($membership);
        $this->assertNotNull($page->get('unavailableReason'));
        $page->call('openBookingModal', '2026-09-23', '08:00')
            ->assertSet('showBookingModal', false)->assertHasErrors('booking');
        $page->set('selectedMembershipId', $membership->id)->set('studioType', 'regular')
            ->call('book')->assertHasErrors('booking');

        $this->assertDatabaseCount('pt_bookings', 4);
        $this->assertSame(1, $membership->fresh()->remaining_sessions);
    }

    public function test_end_date_is_inclusive_and_next_day_is_rejected(): void
    {
        $membership = $this->membership(['pt_end_date' => '2026-09-22']);
        $this->assertModelExists($this->submit($membership, '22:00'));
        $this->expectException(ValidationException::class);
        $this->travelTo(now()->addDay());
        $this->submit($membership, '08:00', '2026-09-23');
    }

    public function test_missing_package_and_coach_have_clear_unavailable_states(): void
    {
        Livewire::actingAs(User::factory()->create(['role' => 'member']))
            ->test('pages::dashboard.member.jadwal-pt.index')->assertSee('Tidak ada membership PT');
        $this->page($this->membership(['pt_id' => null]))->assertSee('Coach belum ditentukan');
    }

    public function test_booking_window_includes_today_through_seven_days_ahead(): void
    {
        $membership = $this->membership();
        $page = $this->page($membership)->assertSee('Booking tersedia mulai hari ini sampai 7 hari ke depan');
        $calendar = $page->get('calendar');
        foreach ($calendar as $day) {
            foreach ($day['slots'] as $slot) {
                $this->assertNull($slot['reason']);
            }
        }

        foreach (['2026-09-29', '2026-09-30'] as $date) {
            $page->call('openBookingModal', $date, '13:00')->assertHasErrors('booking')->assertSet('showBookingModal', false);
            try {
                $this->submit($membership, '13:00', $date);
                $this->fail('Booking beyond seven days was accepted.');
            } catch (ValidationException $exception) {
                $this->assertSame('Booking hanya bisa dibuat mulai hari ini sampai 7 hari ke depan.', $exception->errors()['booking'][0]);
            }
        }
        $this->assertDatabaseCount('pt_bookings', 0);
        $this->assertModelExists($this->submit($membership, '22:00', '2026-09-28'));
    }

    #[DataProvider('dailyLimitStatuses')]
    public function test_daily_limit_applies_across_memberships_and_coaches(string $status): void
    {
        $membership = $this->membership();
        $otherPackage = $this->membership(['user_id' => $membership->user_id]);
        $this->booking($otherPackage, ['status' => $status]);
        $page = $this->page($membership);
        $this->assertNotNull($page->get('calendar')[1]['slots'][2]['reason']);
        $page->call('openBookingModal', '2026-09-22', '08:00')->assertHasErrors('booking');
        $this->assertModelExists($this->submit($membership, '08:00', '2026-09-23'));
        $this->expectException(ValidationException::class);
        $this->submit($membership, '08:00');
    }

    public static function dailyLimitStatuses(): array
    {
        return [['pending'], ['approved']];
    }

    public function test_daily_limit_is_rechecked_when_confirmation_is_stale(): void
    {
        $membership = $this->membership();
        $page = $this->page($membership)->call('openBookingModal', '2026-09-22', '08:00');
        $this->submit($membership, '08:00');
        $page->set('studioType', 'regular')->call('book')->assertHasErrors('booking');
        $this->assertDatabaseCount('pt_bookings', 1);
    }

    public function test_tomorrow_confirmation_still_works_after_midnight(): void
    {
        $this->travelTo(now()->setTime(23, 59));
        $page = $this->page($this->membership())->call('openBookingModal', '2026-09-22', '08:00');
        $this->travelTo(now()->addMinute());
        $page->set('studioType', 'regular')->call('book')->assertHasNoErrors()->assertSet('showBookingModal', false);
        $this->assertDatabaseCount('pt_bookings', 1);
    }

    public function test_today_booking_succeeds_before_start_and_is_rejected_at_start(): void
    {
        $membership = $this->membership();
        $page = $this->page($membership)->call('openBookingModal', '2026-09-21', '08:00');
        $page->set('studioType', 'regular')->call('book')->assertHasNoErrors();
        $this->assertDatabaseHas('pt_bookings', ['membership_id' => $membership->id, 'booking_date' => '2026-09-21', 'status' => 'pending']);

        $page = $this->page($this->membership())->call('openBookingModal', '2026-09-21', '08:00');
        $this->travelTo(now()->setTime(8, 0));
        $page->set('studioType', 'regular')->call('book')->assertHasErrors('booking');
        $this->assertDatabaseCount('pt_bookings', 1);
        $this->expectException(ValidationException::class);
        $this->submit($membership, '08:00', '2026-09-21');
    }

    public function test_tomorrow_booking_works_across_a_month_boundary(): void
    {
        $this->travelTo(now()->setDate(2026, 9, 30)->setTime(23, 59));
        $membership = $this->membership();
        $this->assertModelExists($this->submit($membership, '08:00', '2026-10-01'));
    }

    public function test_pending_cancellation_immediately_releases_slot_and_quota(): void
    {
        $membership = $this->membership(['remaining_sessions' => 1]);
        $booking = $this->booking($membership, ['status' => 'pending']);
        $page = $this->page($membership)->call('openDetailModal', $booking->id)->assertSee('Batalkan Booking')
            ->call('openCancelModal', $booking->id)->assertSet('showCancelModal', true)
            ->set('cancelReason', 'Ada keperluan keluarga')->call('cancelBooking')->assertHasNoErrors()
            ->assertSet('showCancelModal', false);

        $booking->refresh();
        $this->assertSame('cancelled', $booking->status);
        $this->assertSame($membership->user_id, $booking->cancelled_by);
        $this->assertNotNull($booking->cancelled_at);
        $this->assertNull($booking->cancellation_requested_at);
        $this->assertSame(1, $membership->fresh()->remaining_sessions);
        $this->assertFalse($page->get('calendar')[1]['slots'][1]['occupied']);
        $this->assertModelExists($this->submit($membership));
    }

    public function test_approved_cancellation_immediately_releases_slot(): void
    {
        $membership = $this->membership();
        $booking = $this->booking($membership);
        $page = $this->page($membership)->call('openDetailModal', $booking->id)->assertSee('Batalkan Booking')
            ->call('openCancelModal', $booking->id)->set('cancelReason', 'Jadwal kerja berubah')
            ->call('cancelBooking')->assertHasNoErrors()->assertSee('Booking berhasil dibatalkan.')->assertDontSee('Pending Cancel');

        $booking->refresh();
        $this->assertSame('cancelled', $booking->status);
        $this->assertNull($booking->cancellation_requested_at);
        $this->assertNotNull($booking->cancelled_at);
        $this->assertSame('Jadwal kerja berubah', $booking->cancellation_reason);
        $this->assertSame($membership->user_id, $booking->cancelled_by);
        $this->assertSame(10, $membership->fresh()->remaining_sessions);
        $this->assertFalse($page->get('calendar')[1]['slots'][1]['occupied']);
        $page->call('openDetailModal', $booking->id)->assertDontSee('Batalkan Booking');
        $this->assertModelExists($this->submit($membership));
    }

    public function test_shared_package_member_can_cancel_approved_booking(): void
    {
        $membership = $this->membership();
        $member = User::factory()->create(['role' => 'member']);
        $membership->members()->attach($member);
        $booking = $this->booking($membership);
        app(CancelMemberPtBooking::class)->execute($member, $booking->id, 'Tidak bisa datang');
        $this->assertSame($member->id, $booking->fresh()->cancelled_by);
        $this->assertSame('cancelled', $booking->fresh()->status);
        $this->assertFalse($booking->fresh()->isCancellationPending());
    }

    public function test_foreign_booking_cannot_be_cancelled_or_opened(): void
    {
        $membership = $this->membership();
        $booking = $this->booking($this->membership());
        $this->page($membership)->call('openCancelModal', $booking->id)->assertNotFound();
        $this->expectException(HttpException::class);
        app(CancelMemberPtBooking::class)->execute($membership->user, $booking->id, 'Tidak bisa datang');
    }

    #[DataProvider('nonCancellableBookings')]
    public function test_attended_or_rejected_bookings_cannot_be_cancelled(array $attributes): void
    {
        $membership = $this->membership();
        $booking = $this->booking($membership, $attributes);
        $this->page($membership)->call('openCancelModal', $booking->id)->assertHasErrors('cancelReason');
        $this->expectException(ValidationException::class);
        app(CancelMemberPtBooking::class)->execute($membership->user, $booking->id, 'Tidak bisa datang');
    }

    public static function nonCancellableBookings(): array
    {
        return [[['attendance' => 'attended']], [['attendance' => 'noshow']], [['status' => 'rejected']]];
    }

    public function test_cancellation_reason_is_required_and_repeated_request_preserves_original_record(): void
    {
        $membership = $this->membership();
        $booking = $this->booking($membership);
        $page = $this->page($membership)->call('openCancelModal', $booking->id)
            ->set('cancelReason', '  ')->call('cancelBooking')->assertHasErrors('cancelReason');
        $page->set('cancelReason', 'Tidak bisa datang')->call('cancelBooking')->assertHasNoErrors();
        $firstCancelledAt = $booking->fresh()->cancelled_at;
        $this->travel(5)->minutes();
        app(CancelMemberPtBooking::class)->execute($membership->user, $booking->id, 'Alasan lain untuk duplikat');
        $this->assertSame('Tidak bisa datang', $booking->fresh()->cancellation_reason);
        $this->assertTrue($firstCancelledAt->equalTo($booking->fresh()->cancelled_at));
    }

    #[DataProvider('cancellationTimes')]
    public function test_cancellation_is_allowed_regardless_of_session_time(string $status, string $time): void
    {
        $membership = $this->membership();
        $booking = $this->booking($membership, ['status' => $status]);
        $this->travelTo(Carbon::parse($time));
        $page = $this->page($membership)->call('openDetailModal', $booking->id);

        $page->call('openCancelModal', $booking->id)->set('cancelReason', 'Tidak bisa datang')
            ->call('cancelBooking')->assertHasNoErrors();
        $this->assertSame('cancelled', $booking->fresh()->status);
        $this->assertFalse($booking->fresh()->isCancellationPending());
    }

    public static function cancellationTimes(): array
    {
        return [
            ['pending', '2026-09-22 03:59:59'], ['approved', '2026-09-22 03:59:59'],
            ['pending', '2026-09-22 04:00:00'], ['approved', '2026-09-22 04:00:00'],
            ['pending', '2026-09-22 06:59:59'], ['approved', '2026-09-22 06:59:59'],
            ['pending', '2026-09-22 07:00:00'], ['approved', '2026-09-22 07:00:00'],
            ['pending', '2026-09-22 08:30:00'], ['approved', '2026-09-22 08:30:00'],
            ['pending', '2026-09-23 12:00:00'], ['approved', '2026-09-23 12:00:00'],
        ];
    }

    public function test_cancellation_remains_available_when_session_starts_after_modal_was_opened(): void
    {
        $membership = $this->membership();
        $booking = $this->booking($membership, ['status' => 'pending']);
        $this->travelTo(now()->setDate(2026, 9, 22)->setTime(6, 59, 59));
        $page = $this->page($membership)->call('openCancelModal', $booking->id);
        $this->travel(1)->seconds();
        $page->set('cancelReason', 'Tidak bisa datang')->call('cancelBooking')->assertHasNoErrors();
        $this->assertSame('cancelled', $booking->fresh()->status);
        $this->assertNotNull($booking->fresh()->cancelled_at);
    }

    public function test_cancellation_rechecks_attendance_after_modal_was_opened(): void
    {
        $membership = $this->membership();
        $booking = $this->booking($membership);
        $page = $this->page($membership)->call('openCancelModal', $booking->id);
        $booking->update(['attendance' => 'attended']);
        $page->set('cancelReason', 'Tidak bisa datang')->call('cancelBooking')->assertHasErrors('cancelReason');
        $this->assertNull($booking->fresh()->cancellation_requested_at);
    }

    public function test_booking_approved_while_cancel_modal_is_open_is_cancelled_immediately(): void
    {
        $membership = $this->membership();
        $booking = $this->booking($membership, ['status' => 'pending']);
        $page = $this->page($membership)->call('openCancelModal', $booking->id);
        $booking->update(['status' => 'approved']);

        $page->set('cancelReason', 'Tidak bisa datang')->call('cancelBooking')->assertHasNoErrors();

        $this->assertSame('cancelled', $booking->fresh()->status);
        $this->assertFalse($booking->fresh()->isCancellationPending());
        $this->assertNotNull($booking->fresh()->cancelled_at);
    }

    private function page(Membership $membership, bool $weekly = true): Testable
    {
        $page = Livewire::actingAs($membership->user)->test('pages::dashboard.member.jadwal-pt.index');

        return $weekly ? $page->call('setDayView', 'all') : $page;
    }

    private function submit(Membership $membership, string $time = '08:00', string $date = '2026-09-22'): PtBooking
    {
        return app(CreateMemberPtBooking::class)->execute($membership->user, $membership->id, $date, $time, 'regular');
    }

    /** @param array<string, mixed> $attributes */
    private function membership(array $attributes = []): Membership
    {
        return Membership::create([
            'pt_package_id' => GymPackage::create([
                'type' => 'pt', 'name' => 'PT', 'category' => 'single', 'max_members' => 1,
                'price' => 300000, 'discount' => 0, 'is_active' => true,
            ])->id,
            'user_id' => User::factory()->create(['role' => 'member'])->id,
            'pt_id' => User::factory()->create(['role' => 'pt'])->id,
            'type' => 'pt', 'base_price' => 300000, 'price_paid' => 300000,
            'total_paid' => 300000, 'payment_status' => 'paid',
            'start_date' => '2026-09-01', 'pt_end_date' => '2026-10-21',
            'status' => 'active', 'is_active' => true, 'total_sessions' => 10, 'remaining_sessions' => 10,
            ...$attributes,
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function booking(Membership $membership, array $attributes = []): PtBooking
    {
        return PtBooking::create([
            'membership_id' => $membership->id, 'member_id' => $membership->user_id,
            'pt_id' => $membership->pt_id, 'booking_date' => '2026-09-22', 'booking_time' => '08:00:00',
            'status' => 'approved', 'type' => 'fleksibel', 'attendance' => 'not_yet', 'is_free' => false,
            ...$attributes,
        ]);
    }
}
