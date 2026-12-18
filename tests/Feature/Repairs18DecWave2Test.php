<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\LearningBlockControl;
use App\Models\LearningTask;
use App\Models\Programme;
use App\Models\ProgrammeOutcome;
use App\Models\SupportConcern;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\FunctionalSkillsSetup82;
use App\Support\PortalHome120;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class Repairs18DecWave2Test extends TestCase
{
    use LazilyRefreshDatabase;

    private function signIn(User $user): self
    {
        return $this->actingAs($user)
            ->withSession(['auth_version' => (int) $user->auth_version]);
    }

    public function test_fs02_add_subject_training_links_to_topic_assignment_and_assign_redirects_to_assigned_topics(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $apprentice = Apprentice::factory()->create();

        $this->signIn($admin)->get(route('em.index', $apprentice))
            ->assertOk()
            ->assertSee('#em-topic-assignment', false);

        $catalogue = FunctionalSkillsSetup82::catalogue();
        $firstId = array_key_first($catalogue);

        $this->signIn($admin)->post(route('topics.assign', $apprentice), [
            'catalogue_id' => $firstId,
            'planned_hours' => 2,
        ])->assertRedirectContains('#assigned-topics')
            ->assertSessionHasNoErrors();
    }

    public function test_nt01_unset_alerts_enabled_does_not_silently_default_to_on_for_existing_apprentice(): void
    {
        $learner = User::factory()->create(['role' => 'apprentice', 'active' => true]);
        Apprentice::factory()->create([
            'user_id' => $learner->id,
            'alerts_enabled' => null,
            'alert_channel' => null,
        ]);

        $res = $this->signIn($learner)->get(route('alerts.index'))
            ->assertOk()
            ->assertSee('Choose On or Off');

        $html = $res->getContent();
        $this->assertMatchesRegularExpression('/<option value=""\s+selected/i', $html);
    }

    public function test_cal01_and_cal02_calendar_renders_plain_validation_error_and_direct_task_and_progress_links(): void
    {
        $learner = User::factory()->create(['role' => 'apprentice', 'active' => true]);
        $apprentice = Apprentice::factory()->create(['user_id' => $learner->id]);

        $task = LearningTask::factory()->create([
            'apprentice_id' => $apprentice->id,
            'block' => 1,
            'reference' => 'b1-t1',
            'title' => 'Cal02 Direct Task',
            'status' => 'Draft',
            'due_date' => today()->addDays(5),
            'template' => ['kind' => 'standard', 'fields' => []],
        ]);

        // CAL-01: range > 93 days renders calendar.index cleanly with plain message (no raw 422 crash, no "to93" typo)
        $this->signIn($learner)->get(route('calendar.index', [
            'from' => today()->toDateString(),
            'to' => today()->addDays(120)->toDateString(),
        ]))
            ->assertStatus(422)
            ->assertSee('Choose up to 93 days within one year of today.')
            ->assertDontSee('up to93');

        // CAL-02: task deadline links directly to tasks.show
        $this->signIn($learner)->get(route('calendar.index', [
            'from' => today()->toDateString(),
            'to' => today()->addDays(30)->toDateString(),
        ]))
            ->assertOk()
            ->assertSee(route('tasks.show', $task), false);
    }

    public function test_task01_apprentice_home_separates_released_tasks_from_locked_future_blocks_and_filters_learning_index(): void
    {
        $learner = User::factory()->create(['role' => 'apprentice', 'active' => true]);
        $apprentice = Apprentice::factory()->create(['user_id' => $learner->id]);
        LearningBlockControl::create(['apprentice_id' => $apprentice->id, 'enabled' => true, 'exceptions' => [], 'history' => []]);

        $b1t1 = LearningTask::factory()->create(['apprentice_id' => $apprentice->id, 'block' => 1, 'reference' => 'b1-t1', 'title' => 'Block 1 Open Task', 'status' => 'Draft']);
        $b2t1 = LearningTask::factory()->create(['apprentice_id' => $apprentice->id, 'block' => 2, 'reference' => 'b2-t1', 'title' => 'Block 2 Locked Task', 'status' => 'Draft']);

        $home = PortalHome120::build($learner, request());
        $bars = collect($home['chart']['bars'])->keyBy('label');
        $this->assertSame(1, $bars['Open to work on']['count']);
        $this->assertSame(1, $bars['Future blocks (locked)']['count']);
        $this->assertStringContainsString('scope=released', $bars['Open to work on']['href']);

        // ?scope=released shows only open Block 1 task
        $this->signIn($learner)->get(route('learning.index', ['apprentice' => $apprentice, 'scope' => 'released']))
            ->assertOk()
            ->assertSee('Block 1 Open Task')
            ->assertDontSee('Block 2 Locked Task');
    }

    public function test_task02_submission_validation_uses_plain_english_file_and_own_work_messages(): void
    {
        $learner = User::factory()->create(['role' => 'apprentice', 'active' => true]);
        $apprentice = Apprentice::factory()->create(['user_id' => $learner->id]);
        $task = LearningTask::factory()->create([
            'apprentice_id' => $apprentice->id,
            'block' => 1,
            'reference' => 'b1-t1',
            'status' => 'Draft',
            'version' => 1,
            'template' => [
                'kind' => 'standard',
                'sha256' => str_repeat('a', 64),
                'fields' => [
                    ['role' => 'apprentice', 'type' => 'text', 'key' => 'apprentice_name', 'name' => 'apprentice_name'],
                ],
            ],
        ]);

        // Missing own_work checkbox gives plain-English message
        $this->signIn($learner)->post(route('tasks.save', $task), [
            'version' => 1,
            'intent' => 'submit',
            'answers' => ['apprentice_name' => $learner->name],
        ])->assertSessionHasErrors(['own_work' => 'Tick "I confirm this is my own work." before submitting to your tutor.']);

        // Unsupported file extension gives "File 1" plain-English message (never raw "files.0")
        $badFile = UploadedFile::fake()->create('script.txt', 10, 'text/plain');
        $res = $this->signIn($learner)->post(route('tasks.save', $task), [
            'version' => 1,
            'intent' => 'upload',
            'kind' => 'supporting-evidence',
            'files' => [$badFile],
        ]);
        $res->assertSessionHasErrors('files.0');
        $err = session('errors')->first('files.0');
        $this->assertStringContainsString('File 1', $err);
        $this->assertStringNotContainsString('files.0', $err);
    }

    public function test_exp01_progress_json_export_strips_all_nested_portal_urls(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $group = TutorGroup::factory()->create(['tutor_id' => $tutor->id, 'active' => true]);
        $apprentice = Apprentice::factory()->create(['tutor_id' => $tutor->id, 'tutor_group_id' => $group->id]);

        $res = $this->signIn($admin)->get(route('progress66.export', [
            'format' => 'json',
            'from' => today()->subDays(14)->toDateString(),
            'to' => today()->toDateString(),
            'apprentice' => $apprentice->id,
        ]))->assertOk();

        $json = $res->getContent();
        $this->assertStringNotContainsString('"url":', $json);
        $this->assertStringNotContainsString('"next_url":', $json);
        $this->assertStringNotContainsString('"review_url":', $json);
        $this->assertStringNotContainsString('"href":', $json);
    }

    public function test_sr01_support_report_links_open_markers_to_all_view_and_csv_includes_first_marker_review(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $apprentice = Apprentice::factory()->create();
        SupportConcern::factory()->create([
            'apprentice_id' => $apprentice->id,
            'status' => 'Open',
            'code' => 'IM36',
        ]);

        $this->signIn($admin)->get(route('support.report'))
            ->assertOk()
            ->assertSee('view=all', false)
            ->assertSee('View learners with IM36');

        $csv = $this->signIn($admin)->get(route('support.report', ['export' => 'csv']))
            ->assertOk()
            ->streamedContent();
        $this->assertStringContainsString('First marker review', $csv);
    }

    public function test_exit01_destinations_summary_matches_active_show_filter(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $programme = Programme::factory()->create(['active' => true]);

        $a1 = Apprentice::factory()->create(['programme_id' => $programme->id, 'start_date' => '2025-01-01', 'planned_end_date' => '2026-12-31']);
        ProgrammeOutcome::factory()->create([
            'apprentice_id' => $a1->id,
            'context' => ['status' => 'Withdrawn', 'endDate' => '2026-11-20', 'sourceRef' => 'Fictional exit 1'],
        ]);

        $a2 = Apprentice::factory()->create(['programme_id' => $programme->id, 'start_date' => '2025-01-01', 'planned_end_date' => '2026-12-31']);
        ProgrammeOutcome::factory()->create([
            'apprentice_id' => $a2->id,
            'context' => [
                'status' => 'Completed',
                'achievement' => 'Achieved',
                'endDate' => '2026-11-20',
                'achievementDate' => '2026-11-20',
                'destination' => 'Same employer',
                'destinationBasis' => 'Reported',
                'destinationDate' => '2026-11-25',
                'destinationRef' => 'Fictional destination check',
                'sourceRef' => 'Fictional exit 2',
            ],
        ]);

        $res = $this->signIn($admin)->get(route('destinations.index', ['show' => 'unknown']))->assertOk();
        $summary = $res->viewData('summary');
        $rows = $res->viewData('rows');
        $this->assertSame($rows->count(), $summary['all']);
        $this->assertSame(1, $summary['all']);
        $this->assertSame(0, $summary['reported']);
    }
}
