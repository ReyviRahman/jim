<?php

namespace Tests\Feature;

use App\Models\AttendanceEmployee;
use App\Models\Membership;
use App\Models\PtSchedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class HeadCoachAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_head_coach_identity_survives_email_changes_and_can_be_granted_independently(): void
    {
        $headCoach = User::factory()->headCoach()->create([
            'email' => 'HEADCOACHFG@GMAIL.COM',
        ]);
        $headCoach->update(['email' => 'frans-new@example.test']);
        $other = User::factory()->headCoach()->create();
        $oldEmail = User::factory()->create(['role' => 'pt', 'email' => 'HeadcoachFG@gmail.com']);
        $this->assertFalse($oldEmail->isHeadCoach());
        $other->is_head_coach = false;
        $other->save();
        $this->assertFalse($other->fresh()->isHeadCoach());
        $this->assertTrue($headCoach->fresh()->isHeadCoach());
        $legacyRoleUser = User::factory()->make([
            'email' => 'legacy-head-coach@example.com',
            'role' => 'head_coach',
        ]);

        $this->assertTrue($headCoach->isHeadCoach());
        $this->assertFalse($legacyRoleUser->isHeadCoach());
    }

    public function test_only_admin_manages_head_coach_designations_on_staff_forms(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $actor = User::factory()->headCoach()->create();
        $form = Livewire::actingAs($actor)->test('pages::dashboard.admin.akun.admin.create')
            ->set('role', 'pt')->assertDontSeeHtml('wire:model="is_head_coach"')
            ->set('name', 'Trainer Baru')->set('age', 27)->set('phone', '08123456789')
            ->set('alamat', 'Alamat trainer')->set('email', 'new-trainer@example.test')
            ->set('password', 'password')->set('is_head_coach', true);
        $form->call('store')->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'new-trainer@example.test']);

        Livewire::actingAs($admin)->test('pages::dashboard.admin.akun.admin.create')
            ->set('role', 'pt')->assertSeeHtml('wire:model="is_head_coach"')
            ->set('name', 'Trainer Baru')->set('age', 27)->set('phone', '08123456789')
            ->set('alamat', 'Alamat trainer')->set('email', 'new-trainer@example.test')
            ->set('password', 'password')->set('is_head_coach', true)->call('store')->assertHasNoErrors();
        $target = User::where('email', 'new-trainer@example.test')->firstOrFail();
        $this->assertTrue($target->isHeadCoach());

        Livewire::actingAs($actor)->test('pages::dashboard.admin.akun.admin.edit', ['user' => $target])
            ->set('role', 'sales')->call('update')->assertForbidden();
        Livewire::actingAs($actor)->test('pages::dashboard.admin.akun.admin.edit', ['user' => $target])
            ->set('is_head_coach', false)->call('update')->assertForbidden();
        Livewire::actingAs($admin)->test('pages::dashboard.admin.akun.admin.edit', ['user' => $target])
            ->set('role', 'sales')->call('update')->assertHasNoErrors();
        $this->assertFalse($target->fresh()->is_head_coach);
        $this->assertTrue($actor->fresh()->isHeadCoach());
    }

    public function test_designated_head_coach_can_access_pt_and_head_coach_routes(): void
    {
        $headCoach = User::factory()->headCoach()->create();

        $this->actingAs($headCoach)
            ->get(route('pt.absensi'))
            ->assertOk();

        $this->get(route('admin.cicilan.index'))
            ->assertOk();

        $this->get(route('admin.sesi-pt.index'))
            ->assertOk();
    }

    public function test_regular_pt_and_legacy_head_coach_role_cannot_access_head_coach_routes(): void
    {
        $regularPt = User::factory()->create(['role' => 'pt']);
        $legacyRoleUser = User::factory()->create(['role' => 'head_coach']);

        foreach ([$regularPt, $legacyRoleUser] as $user) {
            $this->actingAs($user)
                ->get(route('admin.cicilan.index'))
                ->assertRedirect(route('home'));

            $this->get(route('admin.sesi-pt.index'))
                ->assertRedirect(route('home'));

            $this->get(route('admin.absensi-karyawan.index'))->assertRedirect(route('home'));
        }
    }

    public function test_head_coach_can_open_membership_history_from_sidebar_and_read_details(): void
    {
        $headCoach = User::factory()->headCoach()->create();
        $member = User::factory()->create(['role' => 'member']);

        $this->actingAs($headCoach)->get(route('admin.cicilan.index'))
            ->assertOk()
            ->assertSee('Riwayat Member')
            ->assertSeeHtml('href="'.route('admin.riwayat.index').'"')
            ->assertDontSeeHtml('href="'.route('admin.penjualan.index').'"')
            ->assertDontSeeHtml('href="'.route('admin.pengeluaran.index').'"');

        $this->get(route('admin.riwayat.index'))
            ->assertOk()->assertSee('Data Riwayat Membership')->assertDontSee('Approval Membership');
        $this->get(route('admin.riwayat.index', ['approval' => 'pending']))->assertOk();
        $this->get(route('admin.riwayat.detail', $member))->assertOk()->assertSee($member->name);

        Livewire::test('pages::dashboard.admin.riwayat.index')
            ->assertOk()->assertDontSeeLivewire('dashboard.membership-operational-approvals')
            ->set('search', $member->name)->assertOk()
            ->call('setFilterTime', 'month')->assertOk();

        Livewire::test('dashboard.membership-operational-approvals')->assertForbidden();
    }

    public function test_admin_and_gym_cashier_keep_membership_history_navigation(): void
    {
        foreach (['admin', 'kasir_gym'] as $role) {
            $user = User::factory()->create(['role' => $role]);

            $this->actingAs($user)->get(route('admin.riwayat.index'))
                ->assertOk()
                ->assertSee('Riwayat Member')
                ->assertSee('Approval Membership')
                ->assertSeeHtml('href="'.route('admin.riwayat.index').'"')
                ->assertSeeHtml('href="'.route('admin.penjualan.index').'"')
                ->assertSeeHtml('href="'.route('admin.pengeluaran.index').'"');
        }
    }

    public function test_regular_pt_and_legacy_head_coach_cannot_access_membership_history(): void
    {
        $member = User::factory()->create(['role' => 'member']);

        foreach (['pt', 'head_coach'] as $role) {
            $user = User::factory()->create(['role' => $role]);

            $this->actingAs($user)->get(route('admin.riwayat.index'))
                ->assertRedirect(route('home'));
            $this->get(route('admin.riwayat.detail', $member))
                ->assertRedirect(route('home'));
        }
    }

    public function test_head_coach_can_open_employee_attendance_from_sidebar_and_read_details(): void
    {
        $headCoach = User::factory()->headCoach()->create();
        $employee = User::factory()->create(['role' => 'pt']);
        $attendance = AttendanceEmployee::factory()->create(['user_id' => $employee->id]);

        $this->actingAs($headCoach)->get(route('admin.cicilan.index'))
            ->assertOk()->assertSee('Absensi Karyawan')->assertSee(route('admin.absensi-karyawan.index'), false);
        $this->get(route('admin.absensi-karyawan.index'))->assertOk()->assertSee('Absensi karyawan');

        $page = Livewire::test('pages::dashboard.admin.absensi.index', ['employeesOnly' => true])
            ->assertDontSee('Pilih beberapa sel')
            ->call('openAttendanceCell', $employee->id, $attendance->attendance_date->toDateString())
            ->assertSet('cellEmployeeId', $employee->id)->assertSet('editingCell', false)
            ->assertSee($employee->name)->assertDontSee('Simpan absensi');
        $page->call('editAttendanceCell')->assertForbidden();
        Livewire::test('pages::dashboard.admin.absensi.index', ['employeesOnly' => true])
            ->call('beginBulkAttendance')->assertForbidden();
    }

    public function test_gym_cashier_can_view_employee_attendance_but_only_late_totals_and_cannot_mutate(): void
    {
        $cashier = User::factory()->create(['role' => 'kasir_gym']);

        $this->actingAs($cashier)->get(route('admin.absensi.index'))
            ->assertOk()
            ->assertSeeHtml('href="'.route('admin.absensi-karyawan.index').'"');

        $this->get(route('admin.absensi-karyawan.index'))->assertOk()->assertSee('Total Jam Telat');

        AttendanceEmployee::factory()->create(['user_id' => $cashier->id]);
        $page = Livewire::test('pages::dashboard.admin.absensi.index', ['employeesOnly' => true])
            ->assertSee('Total Jam Telat')->assertDontSee('Scanner QR')->assertDontSee('Pilih beberapa sel');
        $this->assertFalse($page->instance()->with()['showAttendanceCounts']);
        $this->assertDoesNotMatchRegularExpression('/<th\\b[^>]*>(Hadir|Off|Izin\/Sakit|All)<\/th>/', $page->html());
        $this->assertDoesNotMatchRegularExpression('/<dt\\b[^>]*>(Hadir|Off|Izin\/Sakit|All)<\/dt>/', $page->html());
        $page->call('openAttendanceCell', $cashier->id, today()->toDateString())
            ->assertSee($cashier->name)->assertDontSee('Simpan absensi')->assertDontSee('>Edit<', false)->assertDontSee('>Hapus<', false);

        foreach (['editAttendanceCell', 'saveAttendanceCell', 'confirmDeleteAttendanceCell', 'deleteAttendanceCell', 'beginBulkAttendance', 'saveBulkAttendance', 'processScan'] as $action) {
            Livewire::test('pages::dashboard.admin.absensi.index', ['employeesOnly' => true])
                ->call($action)->assertForbidden();
        }
        $this->assertDatabaseCount('attendance_employee', 1);

    }

    public function test_admin_can_access_employee_attendance_and_see_its_navigation(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->get(route('admin.absensi-karyawan.index'))
            ->assertOk()
            ->assertSeeHtml('href="'.route('admin.absensi-karyawan.index').'"');
    }

    public function test_manager_offline_cannot_open_restricted_gym_management_pages(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'manager_offline']));

        $sidebar = $this->get(route('admin.absensi-karyawan.index'))
            ->assertOk()
            ->assertSeeHtml('href="'.route('admin.absensi.index').'"')
            ->assertSeeHtml('href="'.route('admin.operasional-pengeluaran.index').'"');
        foreach (['admin.dashboard', 'admin.akun.member.index', 'admin.penjualan.index', 'admin.pt-berjalan.index'] as $route) {
            $this->get(route($route))->assertForbidden();
            $sidebar->assertDontSeeHtml('href="'.route($route).'"');
        }

        $this->get(route('admin.pt-berjalan.unassigned'))->assertForbidden();
        $this->get(route('admin.pt-berjalan.coach', 1))->assertForbidden();
        $this->get(route('admin.riwayat.index'))->assertOk();
    }

    public function test_employee_attendance_requires_login(): void
    {
        $this->get(route('admin.absensi-karyawan.index'))->assertRedirect(route('login'));
    }

    public function test_head_coach_is_redirected_to_head_coach_dashboard_after_login(): void
    {
        $headCoach = User::factory()->headCoach()->create();

        Livewire::test('pages::login')
            ->set('email', $headCoach->email)
            ->set('password', 'password')
            ->call('login')
            ->assertRedirect(route('admin.cicilan.index'));
    }

    public function test_head_coach_dashboard_links_prioritize_the_head_coach_dashboard(): void
    {
        $headCoach = User::factory()->headCoach()->create();

        $this->actingAs($headCoach)
            ->get(route('home'))
            ->assertRedirect(route('admin.cicilan.index'));

        Livewire::actingAs($headCoach)
            ->test('navbar')
            ->assertSeeHtml(route('admin.cicilan.index'));
    }

    public function test_head_coach_remains_blocked_from_admin_only_settings(): void
    {
        $headCoach = User::factory()->headCoach()->create();

        $this->actingAs($headCoach)
            ->get(route('admin.whatsapp.settings'))
            ->assertRedirect(route('home'));
    }

    public function test_pt_schedule_is_auto_approved_only_for_head_coaches(): void
    {
        $headCoach = User::factory()->headCoach()->create();
        $headCoachMembership = $this->createPtMembership();

        Livewire::actingAs($headCoach)
            ->test('pages::dashboard.admin.jadwal-pt.index')
            ->set('scheduleMembershipId', $headCoachMembership->id)
            ->set('scheduleType', 'fleksibel')
            ->call('saveSchedule');

        $headCoachSchedule = PtSchedule::where('membership_id', $headCoachMembership->id)->firstOrFail();
        $this->assertSame('approved', $headCoachSchedule->status);
        $this->assertSame($headCoach->id, $headCoachSchedule->approved_by);

        $legacyRoleUser = User::factory()->create(['role' => 'head_coach']);
        $legacyMembership = $this->createPtMembership();

        $legacyComponent = Livewire::actingAs($legacyRoleUser)
            ->test('pages::dashboard.admin.jadwal-pt.index')
            ->set('scheduleMembershipId', $legacyMembership->id)
            ->set('scheduleType', 'fleksibel')
            ->call('saveSchedule');

        $legacySchedule = PtSchedule::where('membership_id', $legacyMembership->id)->firstOrFail();
        $this->assertSame('pending', $legacySchedule->status);
        $this->assertNull($legacySchedule->approved_by);

        $legacyComponent->call('approveSchedule', $legacyMembership->id);

        $this->assertSame('pending', $legacySchedule->fresh()->status);
    }

    private function createPtMembership(): Membership
    {
        $member = User::factory()->create(['role' => 'member']);
        $personalTrainer = User::factory()->create(['role' => 'pt']);

        return Membership::create([
            'user_id' => $member->id,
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
        ]);
    }
}
