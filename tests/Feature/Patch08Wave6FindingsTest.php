<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\AttendanceMark;
use App\Models\DataImportBatch;
use App\Models\ElectronicReviewPacket;
use App\Models\Employer;
use App\Models\HistoricalOtjRecord;
use App\Models\IndividualDeliveryPlan;
use App\Models\LearningTask;
use App\Models\Programme;
use App\Models\ProgrammeOutcome;
use App\Models\ProgressReviewDraft;
use App\Models\SignedReviewRecord;
use App\Models\TrainingSession;
use App\Models\TrainingTopic;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\HistoricalOtj;
use App\Support\OtjPosition;
use App\Support\ReviewedImports;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesOperationalPlan;
use Tests\TestCase;

class Patch08Wave6FindingsTest extends TestCase
{
    use CreatesOperationalPlan, LazilyRefreshDatabase;

    public function test_f01_monthly_retention_insights_progress_and_export_cut_off_confirmed_otj_and_stage_at_selected_month_end(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'Europe/London'));

        $admin = $this->newActor('admin');
        $ceo = $this->newActor('ceo');
        $tutor = $this->newActor('tutor');
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'name' => 'Autocare L2', 'active' => true]);
        $group = TutorGroup::factory()->create(['name' => 'Fictional Block 7/8 Group', 'programme_id' => $programme->id, 'tutor_id' => $tutor->id, 'active' => true]);

        $apprentice = Apprentice::factory()->create([
            'reference' => 'P08-F01-001',
            'first_name' => 'Fictional',
            'last_name' => 'October Cutoff',
            'programme_id' => $programme->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutor->id,
            'employer' => 'Fictional F01 Employer',
            'start_date' => '2026-04-01',
            'planned_end_date' => '2027-04-01',
        ]);

        // 12-block plan where Block 7 = Oct 2026 and Block 8 = Nov 2026.
        $blocks = [];
        for ($i = 0; $i < 12; $i++) {
            $monthStart = Carbon::parse('2026-04-01', 'Europe/London')->addMonths($i);
            $blocks[] = [
                'start' => $monthStart->copy()->startOfMonth()->toDateString(),
                'end' => $monthStart->copy()->endOfMonth()->toDateString(),
                'hours' => $i === 11 ? 0 : 40,
            ];
        }
        $url = '/apprentices/'.$apprentice->id.'/delivery-plan';
        $this->actingAs($admin)->post($url.'/calendar', ['version' => 0, 'blocks' => $blocks])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url.'/details', [
            'version' => 1,
            'source_ref' => 'F01 reviewed plan',
            'ksb_ref' => 'F01 KSB mapping',
            'qualifications_ref' => 'F01 qual ref',
            'release_ref' => 'F01 release ref',
            'target_hours' => 440,
            'basis' => 'Full training retained',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($ceo)->post($url.'/approve', [
            'version' => 2,
            'source_checked' => 1,
            'hours_checked' => 1,
            'curriculum_checked' => 1,
            'release_checked' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();

        // Historical OTJ before October: 333 hours (19980 mins) + Oct confirmed session 9 hours (540 mins) = 342h by 2026-10-31.
        $batch = DataImportBatch::create([
            'kind' => 'otj',
            'prepared_by' => $admin->id,
            'applied_by' => $admin->id,
            'source_name' => 'f01-seed.csv',
            'source_reference' => 'HIST-F01',
            'source_hash' => hash('sha256', 'HIST-F01-src'),
            'preview_hash' => hash('sha256', 'HIST-F01-prev'),
            'rows' => [],
            'state' => 'Applied',
            'applied_at' => now()->subMonth(),
        ]);

        HistoricalOtjRecord::create([
            'data_import_batch_id' => $batch->id,
            'apprentice_id' => $apprentice->id,
            'programme_identity' => HistoricalOtj::identity($apprentice),
            'training_date' => '2026-09-15',
            'start_time' => '09:00',
            'end_time' => '17:00',
            'excluded_minutes' => 0,
            'minutes' => 19980,
            'topic' => 'Prior confirmed blocks',
            'evidence_reference' => 'HIST-F01-333H',
            'fingerprint' => hash('sha256', 'HIST-F01-333'),
            'history' => [],
        ]);

        $octSession = TrainingSession::factory()->create([
            'created_by' => $tutor->id,
            'tutor_group_id' => $group->id,
            'name' => 'October OTJ Block 7',
            'session_date' => '2026-10-14',
            'start_time' => '09:00',
            'end_time' => '18:00',
            'members' => [$apprentice->id],
        ]);
        AttendanceMark::create([
            'training_session_id' => $octSession->id,
            'apprentice_id' => $apprentice->id,
            'recorded_by' => $tutor->id,
            'code' => 'O',
            'otj_confirmed' => true,
            'otj_minutes' => 540,
        ]);

        // Two November sessions (4 Nov & 11 Nov, 4.5h each = +9h => 351h cumulative in November, Block 8).
        foreach (['2026-11-04', '2026-11-11'] as $novDate) {
            $novSession = TrainingSession::factory()->create([
                'created_by' => $tutor->id,
                'tutor_group_id' => $group->id,
                'name' => 'November OTJ Block 8 '.$novDate,
                'session_date' => $novDate,
                'start_time' => '09:00',
                'end_time' => '13:30',
                'members' => [$apprentice->id],
            ]);
            AttendanceMark::create([
                'training_session_id' => $novSession->id,
                'apprentice_id' => $apprentice->id,
                'recorded_by' => $tutor->id,
                'code' => 'O',
                'otj_confirmed' => true,
                'otj_minutes' => 270,
            ]);
        }

        // Selecting October must cut off at 2026-10-31: 342h confirmed OTJ and Block 7 (NOT 351h / Block 8).
        $octResponse = $this->actingAs($admin)
            ->get(route('retention.monthly-insights', [
                'month' => '2026-10',
                'compare' => '2026-09',
                'scope' => 'fictional',
                'tab' => 'progress',
            ]))
            ->assertOk();
        $octProgress = $octResponse->viewData('apprenticeProgress');
        $octRow = collect($octProgress['rows'] ?? [])->firstWhere('reference', 'P08-F01-001');
        $this->assertNotNull($octRow);
        $this->assertSame(342.0, (float) $octRow['confirmed_hours']);
        $this->assertStringContainsString('Block 7', $octRow['planned_stage']);

        $octCsvResponse = $this->actingAs($admin)
            ->get(route('retention.monthly-insights', ['month' => '2026-10', 'compare' => '2026-09', 'scope' => 'fictional', 'export' => 'csv']))
            ->assertOk();
        $octCsv = $octCsvResponse->streamedContent();
        $this->assertStringContainsString('P08-F01-001', $octCsv);
        $this->assertStringContainsString('342', $octCsv);
        $this->assertStringContainsString('Block 7', $octCsv);
        $this->assertStringNotContainsString('351', $octCsv);

        // OTJ position & ledger with as_of=2026-10-31 must match 342h exactly.
        $octPosition = OtjPosition::forApprentice($apprentice, '2026-10-31');
        $this->assertSame(20520, $octPosition['summary']['recorded_minutes']);
        $this->actingAs($admin)
            ->get(route('otj.show', ['apprentice' => $apprentice, 'as_of' => '2026-10-31']))
            ->assertOk()
            ->assertSee('342');

        // Selecting November must include the November sessions: 351h and Block 8.
        $novResponse = $this->actingAs($admin)
            ->get(route('retention.monthly-insights', [
                'month' => '2026-11',
                'compare' => '2026-10',
                'scope' => 'fictional',
                'tab' => 'progress',
            ]))
            ->assertOk();
        $novProgress = $novResponse->viewData('apprenticeProgress');
        $novRow = collect($novProgress['rows'] ?? [])->firstWhere('reference', 'P08-F01-001');
        $this->assertNotNull($novRow);
        $this->assertSame(351.0, (float) $novRow['confirmed_hours']);
        $this->assertStringContainsString('Block 8', $novRow['planned_stage']);
    }

    public function test_f04_maths_english_topic_drilldown_and_kept_at_work_date_filter_preserve_context_until_cleared(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'Europe/London'));

        $admin = $this->newActor('admin');
        $mathsTutor = $this->newActor('functional_skills_tutor');
        $mathsTutor->subject_scope = 'both';
        $mathsTutor->save();
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'name' => 'Autocare L2', 'active' => true]);
        $employerA = Employer::create(['reference' => 'SILVERQUAY', 'name' => 'Silver Quay', 'active' => true]);
        $employerB = Employer::create(['reference' => 'GOLDCOAST', 'name' => 'Gold Coast Motors', 'active' => true]);

        $apprentice = Apprentice::factory()->create([
            'reference' => 'P08-F04-001',
            'programme_id' => $programme->id,
            'tutor_id' => $this->newActor('tutor')->id,
            'maths_tutor_id' => $mathsTutor->id,
            'english_tutor_id' => $mathsTutor->id,
            'employer_id' => $employerA->id,
            'employer' => $employerA->name,
        ]);

        // Part A: Maths & English topic drill-down preserves ?subject=maths until cleared.
        $mathsTopic = TrainingTopic::create([
            'apprentice_id' => $apprentice->id,
            'subject' => 'maths',
            'level' => 'Level 2',
            'topic' => 'Percentages and ratios',
            'area' => 'Number',
            'planned_hours' => 4,
        ]);
        TrainingTopic::create([
            'apprentice_id' => $apprentice->id,
            'subject' => 'english',
            'level' => 'Level 2',
            'topic' => 'Reading comprehension',
            'area' => 'Reading',
            'planned_hours' => 4,
        ]);

        $indexResponse = $this->actingAs($mathsTutor)
            ->get(route('em.index', ['apprentice' => $apprentice, 'subject' => 'maths']))
            ->assertOk();
        $expectedTopicUrl = route('topics.show', ['topic' => $mathsTopic, 'subject' => 'maths']);
        $indexResponse->assertSee($expectedTopicUrl, false);

        $topicResponse = $this->actingAs($mathsTutor)
            ->get($expectedTopicUrl)
            ->assertOk();
        $expectedBackUrl = route('em.index', ['apprentice' => $apprentice, 'subject' => 'maths']);
        $topicResponse->assertSee($expectedBackUrl, false);

        $updateResponse = $this->actingAs($mathsTutor)
            ->from($expectedTopicUrl)
            ->post(route('topics.update', $mathsTopic), [
                'version' => $mathsTopic->version,
                'status' => 'In Progress',
                'feedback' => 'Completed percentage exercises in workshop calculations.',
                'return_subject' => 'maths',
            ])
            ->assertRedirect();
        $this->assertStringContainsString('subject=maths', (string) $updateResponse->headers->get('Location'));

        // Part B: Kept at work (employer-attendance) retains Silver Quay across date filter changes until cleared.
        $apprenticeB = Apprentice::factory()->create([
            'reference' => 'P08-F04-002',
            'programme_id' => $programme->id,
            'tutor_id' => $mathsTutor->id,
            'employer_id' => $employerB->id,
            'employer' => $employerB->name,
        ]);

        $octSession = TrainingSession::factory()->create([
            'created_by' => $mathsTutor->id,
            'session_date' => '2026-10-15',
            'start_time' => '09:00',
            'end_time' => '16:00',
            'members' => [$apprentice->id],
        ]);
        AttendanceMark::create([
            'training_session_id' => $octSession->id,
            'apprentice_id' => $apprentice->id,
            'recorded_by' => $mathsTutor->id,
            'code' => 'W',
        ]);

        $septSession = TrainingSession::factory()->create([
            'created_by' => $mathsTutor->id,
            'session_date' => '2026-09-15',
            'start_time' => '09:00',
            'end_time' => '16:00',
            'members' => [$apprenticeB->id],
        ]);
        AttendanceMark::create([
            'training_session_id' => $septSession->id,
            'apprentice_id' => $apprenticeB->id,
            'recorded_by' => $mathsTutor->id,
            'code' => 'W',
        ]);

        $keptOct = $this->actingAs($admin)
            ->get(route('retention.employer-attendance', [
                'from' => '2026-10-01',
                'to' => '2026-10-31',
                'employer' => (string) $employerA->id,
            ]))
            ->assertOk()
            ->assertSee('Silver Quay')
            ->assertSee('<input type="hidden" name="employer" value="'.$employerA->id.'">', false)
            ->assertSee('Clear');

        // Changing date range to September where Silver Quay has 0 kept-at-work marks must NOT 404 or silently clear Silver Quay!
        $keptSept = $this->actingAs($admin)
            ->get(route('retention.employer-attendance', [
                'from' => '2026-09-01',
                'to' => '2026-09-30',
                'employer' => (string) $employerA->id,
            ]))
            ->assertOk()
            ->assertSee('Silver Quay')
            ->assertDontSee('P08-F04-002');
        $this->assertSame((string) $employerA->id, $keptSept->viewData('selected'));
    }

    public function test_f07_f19_cohort_insights_management_packs_and_staff_overview_run_without_n_plus_1_or_timeout(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'Europe/London'));

        $admin = $this->newActor('admin');
        $tutor = $this->newActor('tutor');
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'name' => 'Autocare L2', 'active' => true]);
        $group = TutorGroup::factory()->create(['name' => 'Scale Benchmark Group', 'programme_id' => $programme->id, 'tutor_id' => $tutor->id, 'active' => true]);

        $seedChunk = function (int $count, int $offset) use ($programme, $group, $tutor, $admin): void {
            $batch = Apprentice::factory()->count($count)->create([
                'programme_id' => $programme->id,
                'tutor_group_id' => $group->id,
                'tutor_id' => $tutor->id,
                'start_date' => '2026-09-01',
                'planned_end_date' => '2027-09-01',
            ]);

            foreach ($batch as $idx => $a) {
                $i = $offset + $idx;
                LearningTask::factory()->create([
                    'apprentice_id' => $a->id,
                    'status' => $i % 3 === 0 ? 'Awaiting marking' : 'Approved',
                    'submitted_at' => now()->subDays(10),
                    'template' => ['kind' => 'task', 'catalogueId' => 'AT01'],
                ]);
                TrainingTopic::create([
                    'apprentice_id' => $a->id,
                    'subject' => $i % 2 === 0 ? 'maths' : 'english',
                    'level' => 'Level 2',
                    'topic' => 'Topic '.$i,
                    'area' => 'Core',
                    'planned_hours' => 3,
                ]);
                ProgrammeOutcome::create([
                    'apprentice_id' => $a->id,
                    'version' => 1,
                    'context' => ['status' => 'Active', 'sourceRef' => 'SCALE-'.$i],
                ]);
                $draft = ProgressReviewDraft::create([
                    'apprentice_id' => $a->id,
                    'author_id' => $tutor->id,
                    'state' => 'Signed',
                    'fields' => ['reviewDate' => '2026-11-01', 'mentor' => 'Tutor Mentor', 'employerRep' => 'Emp Rep'],
                    'source_snapshot' => [],
                    'version' => 1,
                    'history' => [],
                ]);
                $snap = ['origin' => 'electronic', 'electronic_packet_id' => 900000 + $i];
                SignedReviewRecord::create([
                    'apprentice_id' => $a->id,
                    'progress_review_draft_id' => $draft->id,
                    'review_version' => 1,
                    'meeting_date' => '2026-11-01',
                    'snapshot' => $snap,
                    'snapshot_hash' => ReviewedImports::hash($snap),
                    'file' => ['disk' => 'private', 'path' => 'signed/mock-'.$i.'.pdf', 'sha256' => hash('sha256', 'f-'.$i), 'size' => 100],
                    'prepared_by' => $admin->id,
                    'checked_by' => $admin->id,
                    'checked_at' => now()->subDays(5),
                    'history' => [],
                ]);
            }
        };

        $seedChunk(5, 0);

        $measure = function () use ($admin): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $t0 = microtime(true);
            $this->actingAs($admin)->get(route('cohort-insights.index'))->assertOk();
            $cQueries = count(DB::getQueryLog());
            $cTime = microtime(true) - $t0;

            DB::flushQueryLog();
            $t1 = microtime(true);
            $this->actingAs($admin)->post(route('management.capture'), [
                'title' => 'Fictional Scale Management Pack',
                'confirmed' => 1,
            ])->assertRedirect();
            $pQueries = count(DB::getQueryLog());
            $pTime = microtime(true) - $t1;

            DB::flushQueryLog();
            $t2 = microtime(true);
            $this->actingAs($admin)->get(route('dashboard.index'))->assertOk();
            $this->actingAs($admin)->get(route('dashboard.index', ['focus' => 'overdue']))->assertOk();
            $dQueries = count(DB::getQueryLog());
            $dTime = microtime(true) - $t2;
            DB::disableQueryLog();

            return ['cohort' => $cQueries, 'cohort_s' => $cTime, 'pack' => $pQueries, 'pack_s' => $pTime, 'dash' => $dQueries, 'dash_s' => $dTime];
        };

        $small = $measure();
        $seedChunk(50, 5);
        $large = $measure();

        $this->assertLessThan(5.0, $large['cohort_s']);
        $this->assertLessThan(5.0, $large['pack_s']);
        $this->assertLessThan(5.0, $large['dash_s']);
        $this->assertLessThanOrEqual($small['cohort'] + 5, $large['cohort'], "Cohort insights queries grew from {$small['cohort']} to {$large['cohort']} with +50 apprentices.");
        $this->assertLessThanOrEqual($small['pack'] + 5, $large['pack'], "ManagementPack capture queries grew from {$small['pack']} to {$large['pack']} with +50 apprentices.");
        $this->assertLessThanOrEqual($small['dash'] + 10, $large['dash'], "Dashboard overview+overdue queries grew from {$small['dash']} to {$large['dash']} with +50 apprentices.");
    }
}
