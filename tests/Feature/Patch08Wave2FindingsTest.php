<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\ApprenticeSetupDraft68;
use App\Models\AttendanceMark;
use App\Models\Employer;
use App\Models\EntryContextEvent;
use App\Models\IndividualDeliveryPlan;
use App\Models\Programme;
use App\Models\ProgrammeOutcome;
use App\Models\ProgrammeSetupTemplate68;
use App\Models\RegisterTrainingRecord;
use App\Models\TrainingSession;
use App\Models\TrainingTopic;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\DeliveryPlan;
use App\Support\FunctionalSkillsSetup82;
use App\Support\JourneyEvents;
use App\Support\JourneyOverview;
use App\Support\ReviewFacts83;
use App\Support\ReviewProgress121;
use App\Support\ReviewSnapshot;
use App\Support\Rpl68;
use App\Support\TaskCatalogue;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class Patch08Wave2FindingsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function makeProgrammeAndTemplate(): array
    {
        $programme = Programme::firstOrCreate(
            ['standard_code' => 'ST0499', 'version' => '1.3'],
            ['name' => 'Autocare Technician L2', 'level' => 2, 'active' => true]
        );
        $source = json_decode(
            (string) file_get_contents(resource_path('data/setup68-templates/ST0499_v1.3_autocare.json')),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $template = ProgrammeSetupTemplate68::firstOrCreate(
            ['programme_id' => $programme->id],
            ['template' => $source, 'source_hash' => Rpl68::templateHash($source), 'active' => true]
        );

        return [$programme, $template];
    }

    public function test_f05_shows_original_confirmation_and_later_provider_approval_separately_plus_current_reconciliation_warning(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        [$programme] = $this->makeProgrammeAndTemplate();
        $employer1 = Employer::create(['reference' => 'EMP-F05-A', 'name' => 'Fictional Original Motors']);
        $employer2 = Employer::create(['reference' => 'EMP-F05-B', 'name' => 'Fictional New Motors']);

        $apprentice = Apprentice::factory()->create([
            'reference' => 'FICT-F05-01',
            'first_name' => 'Fictional',
            'last_name' => 'TwoSixOne',
            'programme_id' => $programme->id,
            'employer_id' => $employer1->id,
            'employer' => $employer1->name,
            'tutor_id' => $tutor->id,
            'start_date' => '2026-11-18',
            'planned_end_date' => '2028-05-18',
        ]);

        // Original confirmation in November, later provider re-approval on 11 Dec 2026
        $blocks = collect(DeliveryPlan::blocks($apprentice))
            ->map(fn ($b, $i) => [
                ...$b,
                'start' => Carbon::parse('2026-11-18')->addWeeks($i * 4)->toDateString(),
                'end' => Carbon::parse('2026-11-18')->addWeeks(($i + 1) * 4)->subDay()->toDateString(),
                'hours' => $b['number'] === 12 ? '0' : ($b['number'] === 11 ? '26.5' : '60'),
            ])->all();
        $draft = [
            'identity' => DeliveryPlan::identity($apprentice),
            'catalogue_hash' => DeliveryPlan::catalogueHash('autocare'),
            'blocks' => $blocks,
            'details' => [
                'target_hours' => 626.5,
                'basis' => 'Full training retained',
                'source_ref' => 'ST0499 v1.3 Approved Source',
                'ksb_ref' => 'ST0499 KSB v1.3',
                'qualifications_ref' => 'FS Maths/English',
                'release_ref' => 'EMP-AGREE-F05',
            ],
            'authors' => [$admin->id],
        ];
        $approved = [
            ...$draft,
            'draft_hash' => DeliveryPlan::draftHash($draft),
            'approved_by' => $admin->id,
            'approved_at' => '2026-12-11T10:15:00+00:00',
            'hash' => hash('sha256', 'f05-approved-dec-11'),
        ];
        IndividualDeliveryPlan::create([
            'apprentice_id' => $apprentice->id,
            'version' => 3,
            'active' => true,
            'draft' => $draft,
            'approved' => $approved,
            'history' => [
                ['event' => 'setup68_plan_confirmed', 'by' => $admin->id, 'at' => '2026-11-20T09:00:00+00:00'],
                ['event' => 'delivery_plan_approved', 'by' => $admin->id, 'at' => '2026-12-11T10:15:00+00:00'],
            ],
        ]);

        // Part A: Journey & Delivery Plan show original confirmation AND 11 Dec provider approval separately
        $this->actingAs($admin)->get(route('journey.show', $apprentice))
            ->assertOk()
            ->assertSee('20/11/2026')
            ->assertSee('11/12/2026')
            ->assertSee('Original plan confirmation')
            ->assertSee('Provider plan approval');

        $this->actingAs($admin)->get(route('delivery.show', $apprentice))
            ->assertOk()
            ->assertSee('20 Nov 2026')
            ->assertSee('11 Dec 2026');

        // Part B: Employer changes -> historic confirmation stays visible AND reconciliation warning appears across Profile, Journey & Delivery Plan
        ApprenticeSetupDraft68::create([
            'id' => (string) Str::uuid(),
            'owner_id' => $admin->id,
            'apprentice_id' => $apprentice->id,
            'state' => 'Complete',
            'version' => 2,
            'payload' => ['details' => ['first_name' => 'Fictional', 'last_name' => 'TwoSixOne']],
            'history' => [],
        ]);
        $apprentice->employer_id = $employer2->id;
        $apprentice->employer = $employer2->name;
        $apprentice->save();

        $this->actingAs($admin)->get(route('apprentices.show', $apprentice))
            ->assertOk()
            ->assertSee('Requires reconciliation');

        $this->actingAs($admin)->get(route('journey.show', $apprentice))
            ->assertOk()
            ->assertSee('20/11/2026')
            ->assertSee('Requires reconciliation');

        $this->actingAs($admin)->get(route('delivery.show', $apprentice))
            ->assertOk()
            ->assertSee('Requires reconciliation');
    }

    public function test_f06_setup_next_action_reflects_completed_and_assigned_subjects_without_duplicate_entry(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        [$programme, $template] = $this->makeProgrammeAndTemplate();
        $apprentice = Apprentice::factory()->create([
            'reference' => 'FICT-F06-01',
            'programme_id' => $programme->id,
        ]);

        $englishTopic = TrainingTopic::create([
            'apprentice_id' => $apprentice->id,
            'subject' => 'english',
            'level' => 'Level 1',
            'area' => 'Reading',
            'topic' => 'Comparing Texts',
            'planned_hours' => 4,
        ]);
        $englishTopic->forceFill([
            'status' => 'Completed',
            'completion_date' => '2026-12-01',
        ])->save();
        TrainingTopic::create([
            'apprentice_id' => $apprentice->id,
            'subject' => 'maths',
            'level' => 'Level 1',
            'area' => 'Number',
            'topic' => 'Fractions, Decimals and Percentages',
            'planned_hours' => 3,
            'status' => 'Not Started',
        ]);

        ProgrammeOutcome::create([
            'apprentice_id' => $apprentice->id,
            'version' => 1,
            'context' => [
                'functional_skills_setup82' => [
                    'maths' => [
                        'state' => 'recorded',
                        'qualification_status' => 'required',
                        'target_level' => 'Level 1',
                        'exemption_reason' => null,
                        'owner_id' => $admin->id,
                        'next_action' => 'Assign topics and planned hours',
                        'initial_assessment' => 'IA-F06-M',
                        'diagnostic' => 'DIAG-F06-M',
                    ],
                    'english' => [
                        'state' => 'recorded',
                        'qualification_status' => 'required',
                        'target_level' => 'Level 1',
                        'exemption_reason' => null,
                        'owner_id' => $admin->id,
                        'next_action' => 'Assign topics and planned hours',
                        'initial_assessment' => 'IA-F06-E',
                        'diagnostic' => 'DIAG-F06-E',
                    ],
                ],
            ],
        ]);

        $draft = ApprenticeSetupDraft68::create([
            'id' => (string) Str::uuid(),
            'owner_id' => $admin->id,
            'apprentice_id' => $apprentice->id,
            'state' => 'Draft',
            'version' => 1,
            'payload' => [
                'details' => ['reference' => 'FICT-F06-01', 'first_name' => 'Alex', 'last_name' => 'Fictional'],
                'programme' => ['template_id' => $template->id, 'template_hash' => $template->source_hash],
            ],
            'history' => [],
        ]);

        $response = $this->actingAs($admin)->get(route('setup68.show', [$draft, 6]))->assertOk();

        // Next actions must reflect subject states rather than stale "Assign topics and planned hours"
        $response->assertDontSee('value="Assign topics and planned hours"', false);
        // Existing topics must render without a duplicate input for that topic
        $response->assertSee('3.00 planned hours (Not Started)');
        $response->assertSee('4.00 planned hours (Completed)');
    }

    public function test_f12_review_preparation_deduplicates_identical_subject_per_session_and_keeps_distinct_subjects(): void
    {
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        [$programme] = $this->makeProgrammeAndTemplate();
        $group = TutorGroup::factory()->create(['tutor_id' => $tutor->id, 'programme_id' => $programme->id]);
        $apprentice = Apprentice::factory()->create([
            'reference' => 'FICT-F12-01',
            'programme_id' => $programme->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutor->id,
            'start_date' => '2026-11-01',
        ]);

        $sowSubject = 'FS01 — Health, Safety and Housekeeping';
        $sowWeekId = 'autocare:b1:w1';

        $session = TrainingSession::create([
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'name' => $sowSubject,
            'session_date' => '2026-12-08',
            'start_time' => '09:00:00',
            'end_time' => '15:30:00',
            'breaks' => [['start' => '12:00', 'end' => '12:30']],
            'members' => [$apprentice->id],
            'planned_learning' => $sowSubject,
        ]);
        $session->forceFill(['delivered_learning' => $sowSubject])->save();
        AttendanceMark::create([
            'training_session_id' => $session->id,
            'apprentice_id' => $apprentice->id,
            'code' => 'O',
            'arrival' => '09:00',
            'departure' => '15:30',
            'parts' => [[540, 720], [750, 930]],
            'otj_minutes' => 360,
            'otj_confirmed' => true,
            'recorded_by' => $tutor->id,
        ]);
        RegisterTrainingRecord::forceCreate([
            'training_session_id' => $session->id,
            'recorded_by' => $tutor->id,
            'register_version' => $session->version,
            'version' => 1,
            'history' => [],
            'details' => [
                'scheme_of_work' => [
                    'week_id' => $sowWeekId,
                    'catalogue' => 'autocare',
                    'block' => 1,
                    'week' => 1,
                    'subject' => 'FS01 — Health, Safety and Housekeeping',
                    'outcome' => 'full',
                ],
                'items' => [
                    [
                        'subjectId' => $sowWeekId,
                        'label' => 'Block 1 · Week 1 · FS01 — Health, Safety and Housekeeping',
                        'area' => 'vocational',
                        'coverage' => 'delivered',
                    ],
                ],
                'exceptions' => [],
            ],
        ]);

        // Multi-subject session with two distinct subjects must retain both
        $session2 = TrainingSession::create([
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'name' => 'Tuesday Workshop',
            'session_date' => '2026-12-09',
            'start_time' => '09:00:00',
            'end_time' => '15:30:00',
            'breaks' => [['start' => '12:00', 'end' => '12:30']],
            'members' => [$apprentice->id],
            'planned_learning' => 'FS02 + Workshop Diagnostics',
        ]);
        $session2->forceFill(['delivered_learning' => 'FS02 — Tools and Equipment'])->save();
        AttendanceMark::create([
            'training_session_id' => $session2->id,
            'apprentice_id' => $apprentice->id,
            'code' => 'O',
            'arrival' => '09:00',
            'departure' => '15:30',
            'parts' => [[540, 720], [750, 930]],
            'otj_minutes' => 360,
            'otj_confirmed' => true,
            'recorded_by' => $tutor->id,
        ]);
        RegisterTrainingRecord::forceCreate([
            'training_session_id' => $session2->id,
            'recorded_by' => $tutor->id,
            'register_version' => $session2->version,
            'version' => 1,
            'history' => [],
            'details' => [
                'scheme_of_work' => [
                    'week_id' => 'autocare:b1:w2',
                    'catalogue' => 'autocare',
                    'block' => 1,
                    'week' => 2,
                    'subject' => 'FS02 — Tools and Equipment',
                    'outcome' => 'full',
                ],
                'items' => [
                    [
                        'subjectId' => 'autocare:b1:w2',
                        'label' => 'Block 1 · Week 2 · FS02 — Tools and Equipment',
                        'area' => 'vocational',
                        'coverage' => 'delivered',
                    ],
                    [
                        'subjectId' => 'custom:diag',
                        'label' => 'Safe Jacking and Support Stands',
                        'area' => 'vocational',
                        'coverage' => 'delivered',
                    ],
                ],
                'exceptions' => [],
            ],
        ]);

        $fields = [
            'trainingFrom' => '2026-12-01',
            'reviewDate' => '2026-12-10',
        ];
        $snapshot = ReviewSnapshot::capture($apprentice, $fields);
        $filled = ReviewFacts83::fill($fields, $snapshot);

        // Session 1 row in pack121 deliveredTraining must not repeat FS01 in both topic_label and session_context
        $s1Row = collect($snapshot['sow_delivered']['sessions'])->firstWhere('session_id', $session->id);
        $this->assertNotNull($s1Row);
        $this->assertTrue(array_key_exists('session_context', $s1Row));
        $this->assertNull($s1Row['session_context']);

        // Rendered Review creation page must show FS01 only once inside the session 1 row and once in Supporting figures
        $page = $this->actingAs($tutor)
            ->get(route('reviews.create', [$apprentice, 'training_from' => '2026-12-01', 'review_date' => '2026-12-10']))
            ->assertOk();

        $html = $page->getContent();
        $row1Html = Str::before(Str::after($html, '2026-12-08'), '2026-12-09');
        $this->assertSame(1, substr_count($row1Html, 'FS01 — Health, Safety and Housekeeping'), 'Expected FS01 once per session row, got: '.$row1Html);

        // Both distinct subjects in session 2 remain visible
        $this->assertStringContainsString('FS02 — Tools and Equipment', $filled['learning']);
        $this->assertStringContainsString('Safe Jacking and Support Stands', $filled['learning']);
        // Original raw records untouched
        $this->assertSame($sowSubject, $session->fresh()->delivered_learning);
    }

    public function test_f17_admin_home_links_drafts_only_and_handles_zero_ready_cleanly(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);

        foreach (['Draft', 'Draft', 'Complete'] as $i => $state) {
            ApprenticeSetupDraft68::create([
                'id' => (string) Str::uuid(),
                'owner_id' => $admin->id,
                'state' => $state,
                'version' => 1,
                'payload' => ['details' => ['first_name' => 'Setup'.$i, 'last_name' => $state]],
                'history' => [],
            ]);
        }

        $response = $this->actingAs($admin)->get('/home')->assertOk();
        $bars = collect($response->viewData('home')['chart']['bars'])->keyBy('label');

        $this->assertSame(2, $bars['Setup in progress']['count']);
        $this->assertSame(route('setup68.index', ['state' => 'Draft']), $bars['Setup in progress']['href']);
        $this->assertSame(0, $bars['Ready to confirm']['count']);
        $this->assertNull($bars['Ready to confirm']['href']);

        // Filtered Draft view shows only the 2 Drafts
        $this->actingAs($admin)->get(route('setup68.index', ['state' => 'Draft']))
            ->assertOk()
            ->assertSee('Setup0')
            ->assertSee('Setup1')
            ->assertDontSee('Setup2');

        // Filtered Ready view shows clean empty state
        $this->actingAs($admin)->get(route('setup68.index', ['state' => 'Ready']))
            ->assertOk()
            ->assertSee('No setups ready to confirm')
            ->assertDontSee('Setup0');
    }

    public function test_f18_admin_home_puts_ended_unmarked_register_in_needs_attention_and_future_in_due_soon(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        [$programme] = $this->makeProgrammeAndTemplate();
        $group = TutorGroup::factory()->create(['tutor_id' => $tutor->id, 'programme_id' => $programme->id]);

        // Unlinked apprentice exists — must NOT hide an ended unmarked register from Needs attention
        $a1 = Apprentice::factory()->create(['user_id' => null, 'tutor_group_id' => $group->id, 'tutor_id' => $tutor->id]);
        $a2 = Apprentice::factory()->create(['tutor_group_id' => $group->id, 'tutor_id' => $tutor->id]);

        Carbon::setTestNow(Carbon::parse('2026-12-10 15:25:00', config('app.timezone')));

        $session = TrainingSession::create([
            'tutor_group_id' => $group->id,
            'created_by' => $admin->id,
            'name' => 'Session 5 Workshop',
            'session_date' => '2026-12-10',
            'start_time' => '09:00:00',
            'end_time' => '15:30:00',
            'breaks' => [],
            'members' => [$a1->id, $a2->id],
            'planned_learning' => 'Workshop',
        ]);

        // 1. Before session end: not yet ended -> NOT in do_now (login setup stays do_now, session in due_soon)
        $beforeEnd = $this->actingAs($admin)->get('/home')->assertOk()->viewData('home');
        $this->assertSame('Set up apprentice login', $beforeEnd['do_now']['title']);
        $this->assertSame(route('attendance.show', $session), $beforeEnd['due_soon']['href']);

        // 2. After session end: moves to Needs attention / do_now with date + missing count
        Carbon::setTestNow(Carbon::parse('2026-12-10 15:35:00', config('app.timezone')));
        $afterEnd = $this->actingAs($admin)->get('/home')->assertOk()->viewData('home');
        $this->assertSame(route('attendance.show', $session), $afterEnd['do_now']['href']);
        $this->assertStringContainsString('10 Dec 2026', $afterEnd['do_now']['detail']);
        $this->assertStringContainsString('2 of 2 attendance codes missing', $afterEnd['do_now']['detail']);

        Carbon::setTestNow();
    }

    public function test_f20_same_day_employer_transfers_preserve_recorded_order_and_current_marker(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $demo = Employer::create(['reference' => 'EMP-DEMO-WS', 'name' => 'Demo Workshop']);
        $dapple = Employer::create(['reference' => 'EMP-DAPPLE', 'name' => 'Fictional · Dapple Fen Commercials']);

        $apprentice = Apprentice::factory()->create([
            'reference' => 'DEMO-001',
            'employer_id' => $demo->id,
            'employer' => $demo->name,
            'start_date' => '2026-10-01',
        ]);

        // First transfer on 2026-12-08 to Dapple Fen, then back to Demo Workshop on the same day
        EntryContextEvent::create([
            'apprentice_id' => $apprentice->id,
            'actor_id' => $admin->id,
            'kind' => 'Employment',
            'effective_on' => '2026-12-08',
            'revision' => 1,
            'payload' => ['after' => ['entry_employer_id' => $dapple->id], 'reason' => 'First transfer'],
        ]);
        EntryContextEvent::create([
            'apprentice_id' => $apprentice->id,
            'actor_id' => $admin->id,
            'kind' => 'Employment',
            'effective_on' => '2026-12-08',
            'revision' => 1,
            'payload' => ['after' => ['entry_employer_id' => $demo->id], 'reason' => 'Returned to Demo Workshop'],
        ]);

        $overview = JourneyOverview::for($admin, $apprentice);
        $empEvents = array_values(array_filter($overview['events'], fn ($e) => $e['type'] === 'Employer change'));

        $this->assertCount(2, $empEvents);
        $this->assertSame('Employer changed: Fictional · Dapple Fen Commercials', $empEvents[0]['title']);
        $this->assertSame('Employer changed: Demo Workshop', $empEvents[1]['title']);

        $last = end($overview['events']);
        $this->assertSame('Employer changed: Demo Workshop', $last['title']);
    }
}
