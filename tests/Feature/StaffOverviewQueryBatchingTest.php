<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\AttendanceMark;
use App\Models\LearningTask;
use App\Models\ProgrammeOutcome;
use App\Models\ProgressReviewDraft;
use App\Models\ReviewReminder;
use App\Models\SignedReviewRecord;
use App\Models\StaffDuty;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\RegisterFollowup;
use App\Support\ReportRead85;
use App\Support\ReviewedImports;
use App\Support\ReviewReminders;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Staff Overview must batch per-apprentice reads and avoid template JSON scans. */
class StaffOverviewQueryBatchingTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function queriesFor(User $admin): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($admin)->get(route('dashboard.index'))->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    private function addApprentices(int $n): void
    {
        Apprentice::factory()->count($n)->create()->each(function (Apprentice $a): void {
            ProgrammeOutcome::create(['apprentice_id' => $a->id, 'context' => ['status' => 'Active', 'sourceRef' => 'Fictional source']]);
        });
    }

    public function test_dashboard_query_count_does_not_grow_with_apprentice_count(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->addApprentices(5);
        $small = $this->queriesFor($admin);
        $this->addApprentices(25);
        $large = $this->queriesFor($admin);

        $this->assertLessThanOrEqual($small + 5, $large, "Staff Overview queries grew from {$small} to {$large} when 25 apprentices were added.");
    }

    public function test_dashboard_executes_no_template_json_extract_and_preserves_metrics_and_chart(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $tutor = User::factory()->create(['role' => 'tutor']);
        $a = Apprentice::factory()->create(['tutor_id' => $tutor->id]);
        $b = Apprentice::factory()->create(['tutor_id' => $tutor->id]);

        $approved = LearningTask::factory()->create([
            'apprentice_id' => $a->id, 'reference' => 'b1-t1', 'status' => 'Approved',
            'template' => ['kind' => 'practical', 'catalogueId' => 'heavy-vehicle'],
        ]);
        $futureDraft = LearningTask::factory()->create([
            'apprentice_id' => $a->id, 'reference' => 'b1-t2', 'status' => 'Draft', 'due_date' => today()->addDays(10),
            'template' => ['kind' => 'jobcard', 'catalogueId' => 'autocare'],
        ]);
        $dueDraft = LearningTask::factory()->create([
            'apprentice_id' => $b->id, 'reference' => 'b1-t3', 'status' => 'Draft', 'due_date' => today()->subDay(),
            'template' => ['kind' => 'knowledge', 'catalogueId' => 'panel'],
        ]);
        $awaiting = LearningTask::factory()->create([
            'apprentice_id' => $b->id, 'reference' => 'b1-t4', 'status' => 'Awaiting marking', 'submitted_at' => now()->subDays(2),
            'template' => ['kind' => 'practical', 'catalogueId' => 'paint'],
        ]);
        $referred = LearningTask::factory()->create([
            'apprentice_id' => $a->id, 'reference' => 'b2-t1', 'status' => 'Referred', 'due_date' => today()->addDays(5),
            'template' => ['kind' => 'practical', 'catalogueId' => 'autocare'],
        ]);
        $sourcePending = LearningTask::factory()->create([
            'apprentice_id' => $a->id, 'reference' => 'b2-t2', 'status' => 'Draft', 'due_date' => today()->addDays(12),
            'template' => ['kind' => 'source-pending', 'catalogueId' => 'autocare'],
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->actingAs($admin)->get(route('dashboard.index'))->assertOk();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        foreach ($queries as $q) {
            $sql = strtolower($q['query']);
            $this->assertStringNotContainsString('json_extract', $sql, 'Dashboard executed a JSON_EXTRACT query: '.$q['query']);
            $this->assertStringNotContainsString('template->', $sql, 'Dashboard executed a template JSON path query: '.$q['query']);
        }

        $metrics = $response->viewData('metrics');
        $this->assertSame(6, $metrics['tasks']);
        $this->assertSame(1, $metrics['approved']);
        $this->assertSame(1, $metrics['awaiting']);

        $chartRows = collect($response->viewData('taskChart')['rows'])->pluck('value', 'label')->all();
        $this->assertSame([
            'Approved' => 1,
            'Awaiting marking' => 1,
            'Referred' => 1,
            'Draft / other' => 2,
            'Source needs checking' => 1,
        ], $chartRows);

        $loadedIds = $response->viewData('tasks')->pluck('id')->sort()->values()->all();
        $expectedActionable = collect([$dueDraft->id, $awaiting->id, $referred->id, $sourcePending->id])->sort()->values()->all();
        $this->assertSame($expectedActionable, $loadedIds);
        $this->assertNotContains($approved->id, $loadedIds);
        $this->assertNotContains($futureDraft->id, $loadedIds);
        $this->assertSame(['kind' => 'knowledge', 'catalogueId' => 'panel'], $response->viewData('tasks')->firstWhere('id', $dueDraft->id)->template);
    }

    public function test_register_followup_without_mark_hydration_matches_hydrated_results(): void
    {
        $this->travelTo(Carbon::parse('2026-11-13 12:00:00', config('app.timezone')));
        $admin = User::factory()->create(['role' => 'admin']);
        $tutor = User::factory()->create(['role' => 'tutor']);
        $group = TutorGroup::factory()->create(['tutor_id' => $tutor->id]);
        $a = Apprentice::factory()->create(['tutor_id' => $tutor->id, 'tutor_group_id' => $group->id]);
        $b = Apprentice::factory()->create(['tutor_id' => $tutor->id, 'tutor_group_id' => $group->id]);

        TrainingSession::factory()->create(['tutor_group_id' => $group->id, 'session_date' => today()->subDay(), 'members' => [$a->id]]);
        $recorded = TrainingSession::factory()->create(['tutor_group_id' => $group->id, 'session_date' => today()->subDays(2), 'members' => [$a->id]]);
        AttendanceMark::create(['training_session_id' => $recorded->id, 'apprentice_id' => $a->id, 'code' => 'O', 'recorded_by' => $admin->id]);
        TrainingSession::factory()->create(['tutor_group_id' => $group->id, 'session_date' => today()->addDay(), 'members' => [$a->id]]);
        TrainingSession::factory()->create(['tutor_group_id' => $group->id, 'session_date' => today(), 'start_time' => '13:00', 'end_time' => '16:00', 'members' => [$a->id]]);
        TrainingSession::factory()->create(['tutor_group_id' => $group->id, 'session_date' => today(), 'start_time' => '09:00', 'end_time' => '10:00', 'members' => [$a->id]]);
        TrainingSession::factory()->create(['tutor_group_id' => $group->id, 'session_date' => today()->subDay(), 'end_time' => 'xx:xx', 'members' => [$a->id]]);
        $broken = TrainingSession::factory()->create(['tutor_group_id' => $group->id, 'session_date' => today()->subDay(), 'members' => [$a->id]]);
        AttendanceMark::create(['training_session_id' => $broken->id, 'apprentice_id' => $a->id, 'code' => 'O', 'recorded_by' => $admin->id]);
        AttendanceMark::create(['training_session_id' => $broken->id, 'apprentice_id' => $b->id, 'code' => 'Z', 'recorded_by' => $admin->id]);

        $hydrated = RegisterFollowup::for(RegisterFollowup::visible($admin, hydrateMarks: true)['sessions']);
        $fastAccess = RegisterFollowup::visible($admin, hydrateMarks: false);
        $fast = RegisterFollowup::for($fastAccess['sessions'], $fastAccess['marksBySession']);

        $this->assertSame($hydrated['counts'], $fast['counts']);
        $strip = fn ($row) => [
            'id' => $row['session']->id,
            'bucket' => $row['bucket'],
            'roster' => $row['roster'],
            'coded' => $row['coded'],
            'missing_codes' => $row['missing_codes'],
            'outside_marks' => $row['outside_marks'],
            'can_open' => $row['can_open'],
            'ended' => $row['ended'],
            'issues' => $row['issues'],
        ];
        $this->assertSame($hydrated['rows']->map($strip)->all(), $fast['rows']->map($strip)->all());
    }

    public function test_review_reminders_position_in_report_read_matches_direct_lookup_and_stays_bounded(): void
    {
        $tutor = User::factory()->create(['role' => 'tutor']);
        $mentorPrimary = User::factory()->create(['role' => 'mentor']);
        $mentorViaDuty = User::factory()->create(['role' => 'tutor']);
        StaffDuty::create(['user_id' => $mentorViaDuty->id, 'mentor' => true, 'version' => 1, 'history' => []]);

        $people = collect();
        foreach ([$mentorPrimary, $mentorViaDuty, $mentorPrimary] as $i => $mentor) {
            $a = Apprentice::factory()->create(['tutor_id' => $tutor->id, 'mentor_id' => $mentor->id, 'start_date' => today()->subDays(120)]);
            $outcome = ProgrammeOutcome::create(['apprentice_id' => $a->id, 'context' => ['status' => 'Active', 'sourceRef' => 'Fictional source '.$i]]);
            $draft = ProgressReviewDraft::factory()->create(['apprentice_id' => $a->id, 'author_id' => $tutor->id]);
            $record = SignedReviewRecord::create([
                'apprentice_id' => $a->id,
                'progress_review_draft_id' => $draft->id,
                'review_version' => $draft->version,
                'meeting_date' => today()->subDays(80)->toDateString(),
                'snapshot' => ['origin' => 'electronic'],
                'snapshot_hash' => hash('sha256', 'snap-'.$i),
                'file' => ['path' => 'signed-reviews/fictional-'.$i.'.pdf', 'sha256' => hash('sha256', 'file-'.$i), 'size' => 100],
                'prepared_by' => $tutor->id,
                'checked_at' => now()->subDays(80)->startOfSecond(),
                'history' => [],
            ]);
            if ($i === 0) {
                $src = [
                    'outcome_id' => $outcome->id,
                    'status_binding' => ReviewedImports::hash(['status' => 'Active', 'sourceRef' => 'Fictional source '.$i]),
                    'apprentice_id' => $a->id,
                    'record_id' => $record->id,
                    'record_version' => $record->version,
                    'snapshot_hash' => $record->snapshot_hash,
                    'checked_at' => $record->checked_at->toIso8601String(),
                    'meeting_date' => $record->meeting_date->toDateString(),
                    'due_date' => $record->meeting_date->copy()->addDays(70)->toDateString(),
                    'recipient_id' => $tutor->id,
                    'recipient_role' => 'tutor',
                ];
                ReviewReminder::create([
                    'apprentice_id' => $a->id,
                    'signed_review_record_id' => $record->id,
                    'recipient_id' => $tutor->id,
                    'source' => $src,
                    'source_key' => ReviewedImports::hash($src),
                ]);
            }
            $people->push($a);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $direct = $people->map(fn (Apprentice $a) => ReviewReminders::position($a))->all();
        $directQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $batched = ReportRead85::run($people, fn () => $people->map(fn (Apprentice $a) => ReviewReminders::position($a))->all());
        $batchedQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(10, $batchedQueries);
        $this->assertLessThan($directQueries, $batchedQueries);
        $normalise = fn (array $p) => [
            'programme_status' => $p['programme_status'],
            'programme_check' => $p['programme_check'],
            'paused' => $p['paused'],
            'cycle' => $p['cycle'],
            'due' => $p['due'],
            'owner_checks' => $p['owner_checks'],
            'items' => array_map(fn ($item) => [
                'owner_id' => $item['owner']->id,
                'key' => $item['key'],
                'source' => $item['source'],
                'intact' => $item['intact'],
                'has_reminder' => $item['reminder'] !== null,
            ], $p['items']),
        ];
        $this->assertSame(array_map($normalise, $direct), array_map($normalise, $batched));
    }
}
