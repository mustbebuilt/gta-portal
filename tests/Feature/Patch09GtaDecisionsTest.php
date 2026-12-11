<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\LearningTask;
use App\Models\Programme;
use App\Models\ProgrammeSetupTemplate68;
use App\Models\User;
use App\Support\CohortInsights;
use App\Support\GuidedSetup68;
use App\Support\ManagementSnapshot;
use App\Support\Rpl68;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class Patch09GtaDecisionsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_task2_tutor_sees_separate_mentor_status_and_approves_without_reentering_mentor_fields(): void
    {
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'active' => true]);
        $apprentice = Apprentice::factory()->create(['tutor_id' => $tutor->id, 'programme_id' => $programme->id, 'start_date' => today()->subDays(30)]);
        $hash = str_repeat('b', 64);

        $task = LearningTask::create([
            'apprentice_id' => $apprentice->id,
            'reference' => 'b1-t2',
            'block' => 1,
            'title' => 'Block 1 Task 2 Job Card',
            'theme' => 'Foundation',
            'template' => [
                'kind' => 'jobcard',
                'catalogue' => 'autocare',
                'filename' => 'b1-t2.pdf',
                'version' => '2.2',
                'sha256' => $hash,
                'instructions' => 'Job card instructions',
                'fields' => [
                    ['name' => 'sign_mentor_name', 'key' => 'sign_mentor_name', 'label' => 'Mentor name', 'role' => 'trainer', 'section' => 'Sign off', 'type' => 'text'],
                    ['name' => 'sign_mentor_date', 'key' => 'sign_mentor_date', 'label' => 'Mentor date', 'role' => 'trainer', 'section' => 'Sign off', 'type' => 'date'],
                ],
            ],
        ]);
        $task->status = 'Awaiting marking';
        $task->submitted_at = now()->subDay();
        $task->submissions = [[
            'version' => 1,
            'submitted_at' => now()->subDay()->toIso8601String(),
            'answers' => [],
            'template_hash' => $hash,
            'evidence' => [],
            'decision' => null,
        ]];
        $task->save();

        // Indexed columns populated automatically by model hook
        $this->assertSame('jobcard', $task->fresh()->template_kind);
        $this->assertSame($hash, $task->fresh()->template_sha256);

        // Tutor sees separate mentor verification status and does NOT see sign_mentor_name input
        $this->actingAs($tutor)->get(route('tasks.show', $task))
            ->assertOk()
            ->assertSee('Workplace mentor verification:')
            ->assertSee('Not yet recorded')
            ->assertDontSee('answers[sign_mentor_name]', false);

        // Tutor approves cleanly without mentor name/date
        $this->actingAs($tutor)->post(route('tasks.decide', $task), [
            'version' => $task->version,
            'decision' => 'Approved',
            'decision_date' => today()->toDateString(),
            'feedback' => 'Good job card evidence.',
            'confirmed' => '1',
        ])->assertSessionHasNoErrors();

        $this->assertSame('Approved', $task->fresh()->status);
    }

    public function test_rpl_zero_percent_records_assessed_zero_reduction_requires_comment_and_keeps_planned_hours(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'name' => 'Autocare Level 2', 'active' => true]);

        $tplData = [
            'standard_code' => 'ST0499',
            'standard_version' => '1.3',
            'full_hours' => 626.5,
            'source_ref' => 'Controlled ST0499 v1.3',
            'ksb_ref' => 'Controlled KSB map',
            'qualifications_ref' => 'Controlled qualifications',
            'release_ref' => 'Controlled release',
            'blocks' => array_map(fn (int $n) => [
                'number' => $n,
                'hours' => $n === 1 ? 60.0 : ($n === 2 ? 126.5 : ($n >= 11 ? 0.0 : 55.0)),
                'start_day' => ($n - 1) * 30,
                'end_day' => ($n * 30) - 1,
            ], range(1, 12)),
            'ksbs' => [
                ['code' => 'K1', 'description' => 'Sample K1', 'blocks' => [1, 2]],
            ],
        ];
        $template = ProgrammeSetupTemplate68::create([
            'programme_id' => $programme->id,
            'version' => 1,
            'active' => true,
            'template' => $tplData,
            'source_hash' => Rpl68::templateHash($tplData),
        ]);

        $draft = GuidedSetup68::start($admin, $admin->auth_version);
        $draft = GuidedSetup68::save($admin, $admin->auth_version, $draft, $draft->version, 3, [
            'template_id' => $template->id,
            'start_date' => today()->toDateString(),
        ]);

        // 1. Assessed 0% WITHOUT comment is blocked in review with clear message
        $draft = GuidedSetup68::save($admin, $admin->auth_version, $draft, $draft->version, 4, [
            'mode' => 'applies',
            'assessment_ref' => 'RPL-ZERO-2026',
            'adjustments' => ['K1' => 0],
            'remaining_confirmed' => true,
        ]);
        $reviewWithoutComment = GuidedSetup68::review($draft);
        $messages = collect($reviewWithoutComment['issues'])->pluck('message')->implode(' ');
        $this->assertStringContainsString('Assessed — 0% reduction requires a comment', $messages);
        $this->assertSame(626.5, $reviewWithoutComment['calculation']['revised_hours']);

        // 2. Assessed 0% WITH comment clears Step 4 issues, keeps 626.50h, and displays "Assessed — 0% reduction"
        $draft = GuidedSetup68::save($admin, $admin->auth_version, $draft, $draft->version, 4, [
            'mode' => 'applies',
            'assessment_ref' => 'RPL-ZERO-2026',
            'zero_reduction_reason' => 'Prior workshop experience reviewed; full structured programme still required.',
            'adjustments' => ['K1' => 0],
            'remaining_confirmed' => true,
        ]);
        $reviewWithComment = GuidedSetup68::review($draft);
        $step4Issues = collect($reviewWithComment['issues'])->where('step', 4);
        $this->assertTrue($step4Issues->isEmpty());
        $this->assertSame(626.5, $reviewWithComment['calculation']['revised_hours']);

        $this->actingAs($admin)->get(route('setup68.show', [$draft, 4]))
            ->assertOk()
            ->assertSee('Assessed — 0% reduction')
            ->assertSee('626.50 hours');
    }

    public function test_cohort_insights_and_management_snapshot_read_indexed_template_columns(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'active' => true]);
        $apprentice = Apprentice::factory()->create(['programme_id' => $programme->id, 'start_date' => today()->subDays(10)]);
        $hash = str_repeat('c', 64);

        $task = LearningTask::create([
            'apprentice_id' => $apprentice->id,
            'reference' => 'b1-t1',
            'block' => 1,
            'title' => 'Knowledge Test',
            'theme' => 'Foundation',
            'template' => ['kind' => 'knowledge', 'sha256' => $hash, 'filename' => 'b1-t1.pdf', 'fields' => []],
        ]);
        $task->status = 'Approved';
        $task->save();

        $cohort = CohortInsights::report($admin, today()->subYear()->toDateString(), today()->toDateString());
        $this->assertSame(1, $cohort['aggregate']['counts']['assigned_tasks']);
        $this->assertSame(1, $cohort['aggregate']['counts']['approved_tasks']);
        $this->assertSame(0, $cohort['aggregate']['counts']['source_pending_tasks']);

        $snapshot = ManagementSnapshot::capture(collect([$apprentice]));
        $this->assertSame($hash, $snapshot['apprentices'][0]['source_versions']['tasks'][0]['template_hash']);
    }
}
