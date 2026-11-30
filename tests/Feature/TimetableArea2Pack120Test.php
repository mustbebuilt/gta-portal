<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\TimetableRoom;
use App\Models\TutorGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class TimetableArea2Pack120Test extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_editor_sees_view_and_edit_status_quick_filters_and_mobile_day_list(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $tutor = User::factory()->create(['role' => 'tutor', 'name' => 'Jamie Carter']);

        $this->actingAs($admin)
            ->get(route('centre-planning.index'))
            ->assertOk()
            ->assertSee('View and edit')
            ->assertSee('Quick centre and resource filter', false)
            ->assertSee('Timetable by day', false)
            ->assertSee('Jamie Carter');
    }

    public function test_view_only_tutor_sees_view_only_status_and_is_blocked_from_editing(): void
    {
        $tutor = User::factory()->create(['role' => 'tutor']);

        $this->actingAs($tutor)
            ->get(route('centre-planning.index'))
            ->assertOk()
            ->assertSee('View only · published sessions')
            ->assertDontSee('Plan an activity');

        $this->actingAs($tutor)
            ->get(route('centre-planning.form'))
            ->assertForbidden();

        $this->actingAs($tutor)
            ->post(route('centre-planning.save'), [])
            ->assertForbidden();
    }

    public function test_apprentice_cannot_access_timetable_planning_routes(): void
    {
        $learner = User::factory()->create(['role' => 'apprentice']);
        Apprentice::factory()->create(['user_id' => $learner->id]);

        $this->actingAs($learner)
            ->get(route('centre-planning.index'))
            ->assertForbidden();
    }

    public function test_site_and_tutor_filters_apply_cleanly(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $tutor = User::factory()->create(['role' => 'tutor', 'name' => 'Rowan Patel']);
        TimetableRoom::create(['site' => 'Doncaster', 'name' => 'Main workshop 1', 'capacity' => 16, 'uses' => ['Teaching'], 'active' => true, 'version' => 1]);
        TutorGroup::factory()->create(['tutor_id' => $tutor->id, 'name' => 'Autocare Year 1']);

        $this->actingAs($admin)
            ->get(route('centre-planning.index', ['site' => 'Doncaster', 'mode' => 'staff', 'resource_mode' => 'staff', 'resource' => $tutor->id]))
            ->assertOk()
            ->assertSee('View and edit · Doncaster')
            ->assertSee('Rowan Patel');
    }
}
