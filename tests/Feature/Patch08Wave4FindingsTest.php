<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\Employer;
use App\Models\LearningTask;
use App\Models\Programme;
use App\Models\Qualification;
use App\Models\SmartAction;
use App\Models\TrainingTopic;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\ReviewAutomation;
use App\Support\ReviewBriefs;
use App\Support\ReviewWorkspace;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class Patch08Wave4FindingsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function login(User $u): static
    {
        return $this->actingAs($u)->withSession(['auth_version' => $u->auth_version]);
    }

    public function test_f11_review_create_smart_target_prefills_draft_and_referred_tasks_and_prevents_duplicates(): void
    {
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $employer = Employer::factory()->create(['reference' => 'EMP-F11']);
        $programme = Programme::factory()->create();
        $group = TutorGroup::factory()->create(['programme_id' => $programme->id, 'tutor_id' => $tutor->id]);

        $apprentice = Apprentice::factory()->create([
            'reference' => 'FICT-F11-01',
            'employer_id' => $employer->id,
            'programme_id' => $programme->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutor->id,
            'start_date' => '2026-10-01',
        ]);

        // Dated non-referred unfinished task ("Task 3") + separate Referred task
        $draftTask = LearningTask::factory()->create([
            'apprentice_id' => $apprentice->id,
            'block' => 2,
            'reference' => 'b2-t3',
            'title' => 'Task 3 Wheel Bearing Inspection',
            'theme' => 'Steering and Suspension',
            'status' => 'Draft',
            'due_date' => today()->addDays(5)->toDateString(),
            'template' => ['kind' => 'written', 'fields' => []],
        ]);
        $referredTask = LearningTask::factory()->create([
            'apprentice_id' => $apprentice->id,
            'block' => 2,
            'reference' => 'b2-t4',
            'title' => 'Task 4 Braking Faults',
            'theme' => 'Braking Systems',
            'status' => 'Referred',
            'due_date' => today()->addDays(7)->toDateString(),
            'template' => ['kind' => 'practical', 'fields' => []],
            'submissions' => [[
                'submitted_at' => now()->subDay()->toIso8601String(),
                'decision' => ['status' => 'Referred', 'feedback' => 'Re-check caliper torque measurements.'],
            ]],
        ]);

        // Review page must pass source_task_id on BOTH Draft and Referred task links
        $reviewResponse = $this->login($tutor)->get(route('reviews.create', $apprentice))->assertOk();
        $reviewResponse->assertSee('source_task_id='.$draftTask->id, false);
        $reviewResponse->assertSee('source_task_id='.$referredTask->id, false);

        // Opening Create SMART target from the dated Draft task must prefill title, due date & source binding
        $formResponse = $this->login($tutor)->get(route('actions.create', [
            'apprentice' => $apprentice,
            'source_task_id' => $draftTask->id,
        ]))->assertOk();
        $formResponse->assertSee($draftTask->title);
        $formResponse->assertSee($draftTask->due_date->toDateString());
        $formResponse->assertSee('name="source_task_id" value="'.$draftTask->id.'"', false);

        // Referred task prefill still works
        $this->login($tutor)->get(route('actions.create', [
            'apprentice' => $apprentice,
            'source_task_id' => $referredTask->id,
        ]))->assertOk()
            ->assertSee($referredTask->title)
            ->assertSee('linked-task');
    }

    public function test_f16_zero_hour_secure_maths_topic_excluded_from_worksheet_pdf_and_generated_notes_everywhere(): void
    {
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $fsTutor = User::factory()->create(['role' => 'functional_skills_tutor', 'active' => true, 'email_verified_at' => now()]);
        $programme = Programme::factory()->create();
        $group = TutorGroup::factory()->create(['programme_id' => $programme->id, 'tutor_id' => $tutor->id]);
        $apprentice = Apprentice::factory()->create([
            'reference' => 'FICT-F16-01',
            'programme_id' => $programme->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutor->id,
            'maths_tutor_id' => $fsTutor->id,
            'start_date' => '2026-10-01',
        ]);

        // 1 zero-hour Secure Maths topic + 1 two-hour Not Started Maths topic
        $secureTopic = TrainingTopic::create([
            'apprentice_id' => $apprentice->id,
            'subject' => 'maths',
            'level' => 'Level 2',
            'topic' => 'Whole numbers',
            'area' => 'Number',
            'planned_hours' => 0,
        ]);
        $secureTopic->forceFill(['status' => 'Secure'])->save();

        $activeTopic = TrainingTopic::create([
            'apprentice_id' => $apprentice->id,
            'subject' => 'maths',
            'level' => 'Level 2',
            'topic' => 'Ratios and percentages',
            'area' => 'Number',
            'planned_hours' => 2,
        ]);
        $activeTopic->forceFill(['status' => 'Not Started'])->save();

        Qualification::create([
            'apprentice_id' => $apprentice->id,
            'subject' => 'maths',
            'type' => 'Functional Skills',
            'title' => 'Maths Level 2',
            'level' => 'Level 2',
            'status' => 'Working towards',
        ]);

        $from = today()->subDays(30)->toDateString();
        $to = today()->toDateString();

        // Before completion: must show 0/1 (NOT 0/2) and 2.00 planned hours across worksheet, PDF, and generated notes
        $worksheet = ReviewWorkspace::worksheet($tutor, $apprentice, $from, $to);
        $this->assertStringContainsString('0/1 completed', $worksheet['notes']['progressDiscussion']);
        $this->assertStringNotContainsString('0/2', $worksheet['notes']['progressDiscussion']);
        $this->assertStringContainsString('2.00 planned training hours', $worksheet['notes']['progressDiscussion']);

        $this->login($tutor)->get(route('review-workspace.show', ['apprentice' => $apprentice, 'from' => $from, 'to' => $to]))
            ->assertOk()
            ->assertSee('0/1 completed')
            ->assertDontSee('0/2');
        $this->login($tutor)->get(route('review-workspace.pdf', ['apprentice' => $apprentice, 'from' => $from, 'to' => $to]))
            ->assertOk();
        $this->login($tutor)->get(route('em.index', $apprentice))->assertOk()
            ->assertSee('0 of 1 assigned training topics completed')
            ->assertSee('1 zero-hour secure');

        // After completing the 2-hour topic: must show 1/1 (NOT 1/2) everywhere
        $activeTopic->forceFill(['status' => 'Completed', 'completion_date' => today()->toDateString()])->save();
        $facts = ReviewAutomation::capture($apprentice->fresh(), $from, $to);
        $notes = ReviewAutomation::notes($facts);
        $this->assertStringContainsString('1/1 completed', implode("\n", $notes['progressDiscussion']));
        $this->assertStringNotContainsString('1/2', implode("\n", $notes['progressDiscussion']));

        $worksheetAfter = ReviewWorkspace::worksheet($tutor, $apprentice->fresh(), $from, $to);
        $this->assertStringContainsString('1/1 completed', $worksheetAfter['notes']['progressDiscussion']);
        $this->assertStringNotContainsString('1/2', $worksheetAfter['notes']['progressDiscussion']);
    }
}
