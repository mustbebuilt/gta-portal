<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\LearningTask;
use App\Models\User;
use App\Support\FriendlyTheme117;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PortalHome120Test extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/home')->assertRedirect('/login');
    }

    #[TestWith(['admin', 'Home'])]
    #[TestWith(['ceo', 'Home'])]
    #[TestWith(['tutor', 'Home'])]
    #[TestWith(['apprentice', 'My next step'])]
    #[TestWith(['employer', 'Home'])]
    #[TestWith(['mentor', 'Home'])]
    #[TestWith(['inclusion_lead', 'Home'])]
    #[TestWith(['inclusion_member', 'Home'])]
    #[TestWith(['functional_skills_tutor', 'Home'])]
    #[TestWith(['careers_adviser', 'Home'])]
    #[TestWith(['manager', 'Home'])]
    #[TestWith(['staff', 'Home'])]
    public function test_every_supported_role_loads_home_with_authorised_area_tiles(string $role, string $heading): void
    {
        $user = User::factory()->create(['role' => $role]);
        if ($role === 'apprentice') {
            Apprentice::factory()->create(['user_id' => $user->id]);
        }

        $response = $this->actingAs($user)
            ->get('/home')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('<h1>'.$heading.'</h1>', false)
            ->assertSee('home120.css', false)
            ->assertSee('home120-menu-toggle', false);

        $menu = FriendlyTheme117::menu($user, Request::create('/home'));
        $allowedUrls = collect($menu['daily'])->pluck('href')->all();
        foreach ($response->viewData('home')['areas'] as $area) {
            $this->assertContains($area['href'], $allowedUrls, "Tile {$area['label']} for {$role} must match an authorised sidebar destination.");
        }
    }

    public function test_tutor_chart_counts_match_only_assigned_apprentices_and_exclude_other_tutors(): void
    {
        $tutor = User::factory()->create(['role' => 'tutor']);
        $otherTutor = User::factory()->create(['role' => 'tutor']);
        $own = Apprentice::factory()->create(['tutor_id' => $tutor->id, 'first_name' => 'Alex', 'last_name' => 'Taylor']);
        $foreign = Apprentice::factory()->create(['tutor_id' => $otherTutor->id, 'first_name' => 'Hidden', 'last_name' => 'Learner']);

        LearningTask::factory()->create([
            'apprentice_id' => $own->id,
            'reference' => 'b1-t1',
            'status' => 'Awaiting marking',
            'submitted_at' => now()->subDays(10),
        ]);
        LearningTask::factory()->create([
            'apprentice_id' => $own->id,
            'reference' => 'b1-t2',
            'status' => 'Approved',
        ]);
        LearningTask::factory()->create([
            'apprentice_id' => $foreign->id,
            'reference' => 'b1-t1',
            'status' => 'Awaiting marking',
            'submitted_at' => now()->subDays(12),
        ]);

        $response = $this->actingAs($tutor)->get('/home')->assertOk()->assertDontSee('Hidden Learner');
        $bars = collect($response->viewData('home')['chart']['bars'])->keyBy('label');

        $this->assertSame(1, $bars['Overdue (>7 days)']['count']);
        $this->assertSame(0, $bars['Awaiting marking']['count']);
        $this->assertSame(1, $bars['Approved']['count']);
        $this->assertSame(route('marking.index'), $bars['Overdue (>7 days)']['href']);
    }

    public function test_admin_home_surfaces_unlinked_login_action_and_exact_setup_counts(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $unlinked = Apprentice::factory()->create(['user_id' => null, 'first_name' => 'Sam', 'last_name' => 'Reed']);

        $response = $this->actingAs($admin)->get('/home')->assertOk();
        $home = $response->viewData('home');

        $this->assertSame('Set up apprentice login', $home['do_now']['title']);
        $this->assertSame(route('apprentice-onboarding.show', $unlinked), $home['do_now']['href']);
        $bars = collect($home['chart']['bars'])->keyBy('label');
        $this->assertSame(1, $bars['Need a login link']['count']);
    }

    public function test_empty_state_renders_when_mentor_has_no_assigned_work(): void
    {
        $mentor = User::factory()->create(['role' => 'mentor']);

        $this->actingAs($mentor)
            ->get('/home')
            ->assertOk()
            ->assertSee('You’re all caught up');
    }
}
