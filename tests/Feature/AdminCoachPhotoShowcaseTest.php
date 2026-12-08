<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminCoachPhotoShowcaseTest extends TestCase
{
    use RefreshDatabase;

    private const COMPONENT = 'pages::dashboard.admin.foto-coach.index';

    public function test_admin_can_toggle_active_coach_photo_visibility_without_deactivating_coach_account(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $member = User::factory()->create(['role' => 'member']);
        $coachA = User::factory()->create([
            'role' => 'pt',
            'name' => 'Coach Alpha',
            'is_active' => true,
            'photo' => 'profile-photos/alpha.webp',
        ]);
        $coachB = User::factory()->create([
            'role' => 'pt',
            'name' => 'Coach Beta',
            'is_active' => true,
            'photo' => 'profile-photos/beta.webp',
        ]);
        $inactiveCoach = User::factory()->create([
            'role' => 'pt',
            'name' => 'Coach Nonaktif',
            'is_active' => false,
            'show_in_member_coaches' => true,
        ]);

        $this->assertTrue($coachA->fresh()->show_in_member_coaches);
        $this->assertTrue($coachB->fresh()->show_in_member_coaches);

        Livewire::actingAs($member)
            ->test('pages::dashboard.member.home')
            ->assertSee('Coach Alpha')
            ->assertSee('Coach Beta')
            ->assertDontSee('Coach Nonaktif');

        $this->actingAs($admin)
            ->get(route('admin.foto-coach.index'))
            ->assertOk()
            ->assertSee('Foto Kenali Coach Kami')
            ->assertSee('Coach Alpha')
            ->assertSee('Coach Beta')
            ->assertDontSee('Coach Nonaktif');

        Livewire::actingAs($admin)
            ->test(self::COMPONENT)
            ->assertSet('summary', ['total_active' => 2, 'visible' => 2, 'hidden' => 0])
            ->call('togglePhotoVisibility', $coachA->id)
            ->assertSet('summary', ['total_active' => 2, 'visible' => 1, 'hidden' => 1])
            ->assertSee('Aktifkan Foto');

        $coachA->refresh();
        $this->assertTrue((bool) $coachA->is_active);
        $this->assertFalse($coachA->show_in_member_coaches);

        Livewire::actingAs($member)
            ->test('pages::dashboard.member.home')
            ->assertDontSee('Coach Alpha')
            ->assertSee('Coach Beta');

        Livewire::actingAs($admin)
            ->test(self::COMPONENT)
            ->call('togglePhotoVisibility', $coachA->id)
            ->assertSet('summary', ['total_active' => 2, 'visible' => 2, 'hidden' => 0]);

        $this->assertTrue($coachA->fresh()->show_in_member_coaches);

        Livewire::actingAs($member)
            ->test('pages::dashboard.member.home')
            ->assertSee('Coach Alpha')
            ->assertSee('Coach Beta');
    }

    public function test_member_coach_section_is_hidden_when_all_active_coach_photos_are_disabled(): void
    {
        $member = User::factory()->create(['role' => 'member']);
        User::factory()->create([
            'role' => 'pt',
            'name' => 'Coach Hidden',
            'is_active' => true,
            'show_in_member_coaches' => false,
        ]);

        Livewire::actingAs($member)
            ->test('pages::dashboard.member.home')
            ->assertCount('coaches', 0)
            ->assertDontSee('Coach Hidden')
            ->assertDontSeeHtml('id="member-coaches-heading"');
    }

    public function test_search_visibility_filter_and_priority_ordering_work_as_expected(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $member = User::factory()->create(['role' => 'member']);

        $other = User::factory()->create(['role' => 'pt', 'name' => 'Zaki Coach', 'is_active' => true, 'show_in_member_coaches' => true]);
        $tiwi = User::factory()->create(['role' => 'pt', 'name' => 'Coach Tiwi', 'is_active' => true, 'show_in_member_coaches' => true]);
        $head = User::factory()->headCoach()->create(['name' => 'Coach Leader', 'is_active' => true, 'show_in_member_coaches' => true]);
        $hidden = User::factory()->create(['role' => 'pt', 'name' => 'Coach Bintang', 'is_active' => true, 'show_in_member_coaches' => false]);

        Livewire::actingAs($member)
            ->test('pages::dashboard.member.home')
            ->assertSet('coaches', fn ($coaches): bool => $coaches->modelKeys() === [$head->id, $tiwi->id, $other->id]);

        Livewire::actingAs($admin)
            ->test(self::COMPONENT)
            ->assertSet('coaches', fn ($coaches): bool => $coaches->modelKeys() === [$head->id, $tiwi->id, $hidden->id, $other->id])
            ->call('setVisibilityFilter', 'hidden')
            ->assertSee('Coach Bintang')
            ->assertDontSee('Coach Tiwi')
            ->call('setVisibilityFilter', 'visible')
            ->assertSee('Coach Tiwi')
            ->assertDontSee('Coach Bintang')
            ->call('setVisibilityFilter', 'invalid')
            ->assertSet('visibilityFilter', 'all')
            ->set('search', 'Zaki')
            ->assertSee('Zaki Coach')
            ->assertDontSee('Coach Tiwi');
    }

    public function test_toggle_rejects_inactive_coaches_and_non_pt_users(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $inactiveCoach = User::factory()->create(['role' => 'pt', 'is_active' => false, 'show_in_member_coaches' => true]);
        $member = User::factory()->create(['role' => 'member', 'is_active' => true, 'show_in_member_coaches' => true]);

        foreach ([$inactiveCoach, $member] as $target) {
            try {
                Livewire::actingAs($admin)
                    ->test(self::COMPONENT)
                    ->call('togglePhotoVisibility', $target->id);
                $this->fail('Expected ModelNotFoundException for user '.$target->id);
            } catch (ModelNotFoundException) {
                $this->assertTrue($target->fresh()->show_in_member_coaches);
            }
        }
    }

    public function test_head_coach_can_access_and_toggle_coach_photo_visibility(): void
    {
        $headCoach = User::factory()->headCoach()->create(['name' => 'Head Coach Utama']);
        $coach = User::factory()->create([
            'role' => 'pt',
            'name' => 'Coach Dikelola',
            'is_active' => true,
            'show_in_member_coaches' => true,
        ]);

        $this->actingAs($headCoach)
            ->get(route('admin.foto-coach.index'))
            ->assertOk()
            ->assertSee('Foto Kenali Coach Kami')
            ->assertSee('Coach Dikelola');

        Livewire::actingAs($headCoach)
            ->test(self::COMPONENT)
            ->call('togglePhotoVisibility', $coach->id);

        $this->assertFalse($coach->fresh()->show_in_member_coaches);
        $this->assertTrue((bool) $coach->fresh()->is_active);
    }

    #[DataProvider('deniedRoles')]
    public function test_guests_and_unauthorized_roles_cannot_access_page_or_component(string $role): void
    {
        $this->get(route('admin.foto-coach.index'))->assertRedirect(route('login'));

        $user = User::factory()->create(['role' => $role]);

        $this->actingAs($user)
            ->get(route('admin.foto-coach.index'))
            ->assertRedirect(route('home'));

        Livewire::actingAs($user)
            ->test(self::COMPONENT)
            ->assertForbidden();
    }

    public function test_non_admin_cannot_invoke_toggle_after_component_loads(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $coach = User::factory()->create(['role' => 'pt', 'is_active' => true, 'show_in_member_coaches' => true]);

        $component = Livewire::actingAs($admin)->test(self::COMPONENT);

        $this->actingAs(User::factory()->create(['role' => 'kasir_gym']));
        $component->call('togglePhotoVisibility', $coach->id)->assertForbidden();

        $this->assertTrue($coach->fresh()->show_in_member_coaches);
    }

    public function test_sidebar_link_is_visible_only_for_admin_and_head_coach(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Foto Coach')
            ->assertSee('href="'.route('admin.foto-coach.index').'"', false);

        $this->actingAs(User::factory()->headCoach()->create())
            ->get(route('admin.cicilan.index'))
            ->assertOk()
            ->assertSee('Foto Coach')
            ->assertSee('href="'.route('admin.foto-coach.index').'"', false);

        $this->actingAs(User::factory()->create(['role' => 'kasir_gym']))
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertDontSee('href="'.route('admin.foto-coach.index').'"', false);
    }

    /** @return array<int, array{string}> */
    public static function deniedRoles(): array
    {
        return array_map(
            fn (string $role): array => [$role],
            ['member', 'pt', 'kasir_gym', 'kasir_minum', 'sales', 'head_coach']
        );
    }
}
