<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\LearningTask;
use App\Models\Programme;
use App\Models\RegisterTrainingRecord;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\SchemeOfWork120;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class RegisterArea3Pack120Test extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_register_displays_scheme_of_work_selector_progress_indicator_and_ed_prompts(): void
    {
        $tutor = User::factory()->create(['role' => 'tutor']);
        $programme = Programme::create(['name' => 'Autocare Level 2', 'standard_code' => 'ST0499', 'level' => 'Level 2', 'version' => '1.3', 'active' => true]);
        $group = TutorGroup::factory()->create(['tutor_id' => $tutor->id, 'programme_id' => $programme->id, 'name' => 'Autocare Year 1']);
        $a = Apprentice::factory()->create(['tutor_id' => $tutor->id, 'tutor_group_id' => $group->id, 'programme_id' => $programme->id]);
        LearningTask::factory()->create(['apprentice_id' => $a->id, 'reference' => 'b1-t1', 'status' => 'Approved', 'due_date' => today()->subDays(5)]);

        $session = TrainingSession::create([
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'name' => 'Autocare Year 1 Monday',
            'session_date' => today()->subDay(),
            'start_time' => '09:00',
            'end_time' => '16:00',
            'planned_learning' => 'Block 1 workshop',
            'breaks' => [['start' => '12:00', 'end' => '13:00']],
            'members' => [$a->id],
        ]);

        $this->actingAs($tutor)
            ->get(route('attendance.show', $session))
            ->assertOk()
            ->assertSee('Scheme of work block and week')
            ->assertSee('Planned progress: On track')
            ->assertSee('Mark unmarked as Attended')
            ->assertSee('Suggest two discussion prompts');
    }

    public function test_scheme_of_work_delivery_saves_versioned_reference_and_advances_suggestion(): void
    {
        $tutor = User::factory()->create(['role' => 'tutor']);
        $programme = Programme::create(['name' => 'Autocare Level 2', 'standard_code' => 'ST0499', 'level' => 'Level 2', 'version' => '1.3', 'active' => true]);
        $group = TutorGroup::factory()->create(['tutor_id' => $tutor->id, 'programme_id' => $programme->id]);
        $a = Apprentice::factory()->create(['tutor_id' => $tutor->id, 'tutor_group_id' => $group->id, 'programme_id' => $programme->id]);

        $session1 = TrainingSession::create([
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'name' => 'Week 1',
            'session_date' => today()->subDays(8),
            'start_time' => '09:00',
            'end_time' => '16:00',
            'planned_learning' => 'Block 1',
            'breaks' => [],
            'members' => [$a->id],
        ]);

        $catalogue = SchemeOfWork120::catalogue($group, collect([$a]));
        $week1 = $catalogue['weeks'][0];
        $week2 = $catalogue['weeks'][1];

        // Partial delivery without reason is rejected.
        $this->actingAs($tutor)
            ->post(route('attendance.save', $session1), [
                'version' => $session1->version,
                'weekly_confirmed' => '1',
                'marks' => [$a->id => ['code' => 'O', 'arrival' => '09:00', 'departure' => '16:00', 'otj_confirmed' => '1']],
                'training' => ['sow_week' => $week1['id'], 'sow_outcome' => 'partial', 'sow_reason' => ''],
            ])
            ->assertSessionHasErrors('training.sow_reason');

        // Full delivery saves cleanly and advances suggested next week to week 2.
        $this->actingAs($tutor)
            ->post(route('attendance.save', $session1), [
                'version' => $session1->version,
                'weekly_confirmed' => '1',
                'delivered_learning' => 'Block 1 workshop delivery',
                'marks' => [$a->id => ['code' => 'O', 'arrival' => '09:00', 'departure' => '16:00', 'otj_confirmed' => '1']],
                'training' => ['sow_week' => $week1['id'], 'sow_outcome' => 'full'],
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $saved = RegisterTrainingRecord::findOrFail($session1->id);
        $this->assertSame($week1['id'], $saved->details['scheme_of_work']['week_id']);
        $this->assertSame('full', $saved->details['scheme_of_work']['outcome']);

        $next = SchemeOfWork120::suggestedNext($catalogue, $group->id);
        $this->assertSame($week2['id'], $next['id']);
    }
}
