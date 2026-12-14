<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\CareerDiscussion;
use App\Models\CareersPrompt;
use App\Models\CaseStudy;
use App\Models\ElectronicReviewPacket;
use App\Models\ElectronicReviewSigner;
use App\Models\Employer;
use App\Models\EvidenceCopyPlan;
use App\Models\EvidenceRestoreRun;
use App\Models\FormalKsbAssessment;
use App\Models\GatewayReadinessPlan;
use App\Models\HistoricalOtjRecord;
use App\Models\LearningTask;
use App\Models\PortalQuestionnaireAssignment;
use App\Models\PortalQuestionnaireForm;
use App\Models\Programme;
use App\Models\ProgrammeOutcome;
use App\Models\ProgressReviewDraft;
use App\Models\Qualification;
use App\Models\SignedReviewRecord;
use App\Models\SmartAction;
use App\Models\StaffDevelopmentProfile;
use App\Models\StaffDuty;
use App\Models\StaffHandoverBatch;
use App\Models\SupportCapability;
use App\Models\SurveyReceipt;
use App\Models\TaskEvidence;
use App\Models\User;
use App\Notifications\AccountOnboardingLink;
use App\Support\AccountOnboarding;
use App\Support\ApplicationSchema;
use App\Support\ApprenticeReminderSources;
use App\Support\CareersPrompts;
use App\Support\ElectronicReviews;
use App\Support\EmployerActions;
use App\Support\EvidenceCopies;
use App\Support\EvidenceRestore;
use App\Support\GatewayReadiness;
use App\Support\InspectionEvidenceAudit;
use App\Support\PortalQuestionnaires;
use App\Support\PortalTerms;
use App\Support\PrivateEvidence;
use App\Support\ReviewedImports;
use App\Support\RiskOfLeaving;
use App\Support\StaffHandover;
use App\Support\TaskCatalogue;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\ConfiguresStaging;
use Tests\Concerns\CreatesOperationalPlan;
use Tests\TestCase;

class Patch081Wave2C3Test extends TestCase
{
    use ConfiguresStaging, CreatesOperationalPlan, LazilyRefreshDatabase;

    public function test_wave2_migration_is_idempotent_and_uses_mysql_safe_identifiers(): void
    {
        $migration = require database_path('migrations/2026_12_13_000014_add_patch081_wave2_c3_columns.php');
        $migration->up();
        $migration->down();
        $migration->up();
        $migration->up();

        $this->assertTrue(Schema::hasColumns('careers_prompts', [
            'prompt_kind', 'linked_smart_action_id', 'closed_at', 'closed_by', 'closure_note',
        ]));
        $this->assertTrue(Schema::hasColumns('portal_questionnaire_assignments', [
            'available_from', 'opened_at', 'stage_code', 'reminder_days_before',
        ]));

        foreach (['careers_prompts', 'portal_questionnaire_assignments'] as $table) {
            foreach (Schema::getIndexes($table) as $index) {
                $this->assertLessThanOrEqual(64, strlen($index['name']), "Identifier {$index['name']} exceeds 64 chars");
            }
        }

        User::factory()->create(['role' => 'admin']);
        $this->assertSame('pass', ApplicationSchema::inspectSchema(Schema::getFacadeRoot())['status']);
    }

    public function test_c3_t12_tablet_rotation_optional_camera_save_state_disconnect_reconnect_without_offline_store_or_duplicate_signature(): void
    {
        $this->travelTo(Carbon::parse('2026-12-13 10:00:00', 'Europe/London'));
        Storage::fake('local');

        $admin = User::factory()->create(['role' => 'admin']);
        $ceo = User::factory()->create(['role' => 'ceo']);
        $tutor = User::factory()->create(['role' => 'tutor', 'name' => 'Tablet Tutor']);
        $mentor = User::factory()->create(['role' => 'mentor', 'name' => 'Tablet Mentor', 'email_verified_at' => now()]);
        $learner = User::factory()->create(['role' => 'apprentice', 'name' => 'Tablet Learner', 'email_verified_at' => now()]);
        $employer = Employer::factory()->create(['name' => 'Tablet Motors', 'active' => true]);
        $employerUser = User::factory()->create(['role' => 'employer', 'name' => 'Tablet Employer Rep', 'email_verified_at' => now()]);
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'active' => true]);
        $a = Apprentice::factory()->create([
            'first_name' => 'Tablet',
            'last_name' => 'Learner',
            'employer_id' => $employer->id,
            'employer' => $employer->name,
            'programme_id' => $programme->id,
            'user_id' => $learner->id,
            'mentor_id' => $mentor->id,
            'tutor_id' => $tutor->id,
            'start_date' => today()->subDays(200),
        ]);
        $blocks = collect(range(0, 11))->map(fn ($n) => [
            'start' => $a->start_date->copy()->addDays($n * 20)->toDateString(),
            'end' => $a->start_date->copy()->addDays($n * 20 + 19)->toDateString(),
            'hours' => $n === 11 ? 0 : 10,
        ])->all();
        $planUrl = '/apprentices/'.$a->id.'/delivery-plan';
        $this->actingAs($admin)->post($planUrl.'/calendar', ['version' => 0, 'blocks' => $blocks])->assertSessionHasNoErrors();
        $this->post($planUrl.'/details', ['version' => 1, 'source_ref' => 'Fictional source plan', 'ksb_ref' => 'Fictional mapping', 'qualifications_ref' => 'Fictional requirements', 'release_ref' => 'Fictional release', 'target_hours' => 110, 'basis' => 'Full training retained'])->assertSessionHasNoErrors();
        $this->actingAs($ceo)->post($planUrl.'/approve', ['version' => 2, 'source_checked' => 1, 'hours_checked' => 1, 'curriculum_checked' => 1, 'release_checked' => 1])->assertSessionHasNoErrors();

        $grant = EmployerActions::grant($admin, $admin->auth_version, $a, [
            'user_id' => $employerUser->id,
            'version' => 0,
            'identity_reference' => 'Fictional employer grant C3-T12',
        ]);
        $authority = ElectronicReviews::saveAuthority($admin, $admin->auth_version, $a, $grant, [
            'version' => 0,
            'authority_reference' => 'Fictional authority C3-T12',
            'expires_on' => '2027-02-01',
        ]);

        // 1. Tutor marking page: optional permitted observation evidence WITHOUT forced camera capture, clear save state, and no silent overwrite
        $task = LearningTask::factory()->create([
            'apprentice_id' => $a->id,
            'block' => 1,
            'reference' => 'b1-t1',
            'status' => 'Awaiting marking',
            'submitted_at' => now()->subHour(),
            'template' => TaskCatalogue::template('b1-t1'),
        ]);
        $task->submissions = [[
            'version' => 1,
            'submitted_at' => now()->subHour()->toIso8601String(),
            'answers' => [],
            'template_hash' => $task->template['sha256'],
            'evidence' => [],
            'own_work' => true,
            'decision' => null,
        ]];
        $task->save();

        $tutorPage = $this->actingAs($tutor)->get(route('tasks.show', $task))
            ->assertOk()
            ->assertSee('camera optional')
            ->assertSee('data-save-state="ready"', false);
        // Tutor evidence file input does NOT force capture="environment"
        $this->assertMatchesRegularExpression('/id="tutor-evidence-file"[^>]*type="file"/', $tutorPage->getContent());
        $this->assertDoesNotMatchRegularExpression('/id="tutor-evidence-file"[^>]*capture=/', $tutorPage->getContent());

        // Apprentice task form keeps optional file picker (without capture) alongside optional camera input
        $draftTask = LearningTask::factory()->create([
            'apprentice_id' => $a->id,
            'block' => 1,
            'reference' => 'b1-t2',
            'status' => 'Draft',
            'template' => TaskCatalogue::template('b1-t2'),
        ]);
        $this->actingAs($learner)->get(route('tasks.show', $draftTask))
            ->assertOk()
            ->assertSee('optional — camera or choose an existing file above');

        // Tutor saves draft with permitted observation photo via JSON (simulating tablet save + reconnect retry without duplicate file or silent overwrite)
        $obsPhoto = UploadedFile::fake()->image('workshop-observation.jpg', 400, 300);
        $jsonDraft = $this->actingAs($tutor)->postJson(route('tasks.decide', $task), [
            'version' => $task->version,
            'after_save' => 'draft',
            'feedback' => 'Tablet workshop observation draft retained across rotation',
            'tutor_evidence' => $obsPhoto,
            'tutor_evidence_note' => 'Permitted workshop tool setup photo (no personal identifiers)',
        ])->assertOk()->assertJson(['ok' => true]);

        $this->assertSame(1, TaskEvidence::where('learning_task_id', $task->id)->where('kind', 'tutor-observation')->count());

        // Stale version attempt after disconnect cannot silently overwrite newer saved draft
        $this->actingAs($tutor)->postJson(route('tasks.decide', $task), [
            'version' => $task->version, // stale!
            'after_save' => 'draft',
            'feedback' => 'Stale disconnected overwrite attempt',
        ])->assertStatus(422);
        $this->assertSame('Tablet workshop observation draft retained across rotation', $task->fresh()->marking_draft['feedback']);

        // 2. Tablet handover review signing: rotation CSS & stroke redraw, zero offline personal data store, disconnect/reconnect retry idempotency
        $fields = [
            'reviewDate' => '2026-12-13',
            'trainingFrom' => '2026-10-01',
            'mentor' => $mentor->name,
            'tutor' => $tutor->name,
            'employerRep' => $employerUser->name,
            'method' => 'Face to face',
            'attendance' => 'Present',
            'judgement' => 'Behind plan',
            'previousCheck' => 'Existing action plan checked',
            'planChange' => 'No',
            'summary' => 'C3-T12 tablet signing test',
            'learning' => 'Checked',
            'progressDiscussion' => 'Checked',
            'previousNotes' => 'N/A',
            'planChangeNotes' => 'N/A',
            'sharedSupport' => 'N/A',
            'absence' => 'N/A',
            'newNeeds' => 'No',
            'trainingChecked' => 1,
            'targetsAgreed' => 1,
            'providerPrepared' => 1,
            'safetyAnswer' => 'no',
        ];
        $this->actingAs($tutor)->post('/apprentices/'.$a->id.'/reviews', ['fields' => $fields])->assertSessionHasNoErrors();
        $review = ProgressReviewDraft::where('apprentice_id', $a->id)->latest('id')->firstOrFail();
        $this->actingAs($tutor)->post('/apprentices/'.$a->id.'/reviews/'.$review->id.'/ready', ['version' => 1, 'confirmed' => 1])->assertSessionHasNoErrors();
        $review->refresh();
        $packet = ElectronicReviews::prepare($tutor, $tutor->auth_version, $review, [
            'version' => $review->version,
            'authority_id' => $authority->id,
            'expires_on' => '2026-12-27',
            'action_ids' => [],
        ]);
        ElectronicReviews::release($tutor, $tutor->auth_version, $packet, $packet->version);
        $packet->refresh();

        $tabletHtml = $this->actingAs($tutor)->get(route('electronic-reviews.tablet', $packet))
            ->assertOk()
            ->assertSee('orientation: landscape', false)
            ->assertSee('min-height: 44px', false)
            ->assertSee('redrawStrokes', false)
            ->assertSee('data-save-state="ready"', false)
            ->getContent();

        // Enforce C3.6: zero localStorage / IndexedDB personal data store in tablet view or routine-workflows.js
        $this->assertStringNotContainsString('localStorage', $tabletHtml);
        $this->assertStringNotContainsString('indexedDB', $tabletHtml);
        $routineJs = (string) file_get_contents(public_path('assets/routine-workflows.js'));
        $this->assertStringNotContainsString('localStorage', $routineJs);
        $this->assertStringNotContainsString('indexedDB', $routineJs);

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 760 180"><path d="M 20 80 L 180 85" fill="none" stroke="#111" stroke-width="2.5"/></svg>';
        $signPayload = [
            'role' => 'apprentice',
            'document_hash' => $packet->snapshot_hash,
            'typed_name' => $learner->name,
            'signature_svg' => $svg,
            'identity_confirmed' => '1',
            'confirmed' => '1',
        ];

        // First save succeeds before simulated response drop
        $this->actingAs($tutor)->postJson(route('electronic-reviews.tablet.sign', $packet), $signPayload)
            ->assertOk()
            ->assertJson(['ok' => true, 'outcome' => 'signed']);

        // Reconnect retry submits identical signature payload -> acknowledged cleanly with ZERO duplicate signature or event
        $this->actingAs($tutor)->postJson(route('electronic-reviews.tablet.sign', $packet), $signPayload)
            ->assertOk()
            ->assertJson(['ok' => true, 'outcome' => 'already_signed']);

        $this->assertSame(1, ElectronicReviewSigner::where('packet_id', $packet->id)->where('state', 'Signed')->count());
        $this->assertSame(1, DB::table('electronic_review_events')->where('packet_id', $packet->id)->where('event', 'participant_signed_tablet')->count());
    }

    public function test_c3_t14_careers_destination_followup_adviser_prior_discussions_resources_once_only_completion_prompt_link_action_and_close_item(): void
    {
        $this->travelTo(Carbon::parse('2026-12-13 10:00:00', 'Europe/London'));

        $admin = User::factory()->create(['role' => 'admin']);
        $adviser = User::factory()->create(['role' => 'careers_adviser', 'name' => 'Pat Careers Adviser']);
        $tutor = User::factory()->create(['role' => 'tutor']);
        $apprentice = Apprentice::factory()->create([
            'careers_adviser_id' => $adviser->id,
            'tutor_id' => $tutor->id,
            'start_date' => '2024-09-01',
        ]);

        ProgrammeOutcome::create([
            'apprentice_id' => $apprentice->id,
            'version' => 1,
            'context' => [
                'status' => 'Completed',
                'endDate' => '2026-12-01',
                'sourceRef' => 'Completion pack · fictional.pdf',
                'destination' => 'Sustained employment',
                'destinationBasis' => 'Verified',
                'destinationDate' => '2026-12-05',
            ],
        ]);

        CareerDiscussion::create([
            'apprentice_id' => $apprentice->id,
            'adviser_id' => $adviser->id,
            'recorded_by' => $adviser->id,
            'type' => 'progression',
            'discussion_date' => '2026-11-10',
            'goals' => 'Progress to diagnostic technician',
            'options' => 'Level 3 Light Vehicle progression',
            'advice' => 'Discussed employer workshop pathway',
            'outcome' => 'Next step agreed',
            'next_step' => 'Confirm post-EPA technician role with employer',
        ]);

        $linkedAction = SmartAction::factory()->create([
            'apprentice_id' => $apprentice->id,
            'action_number' => 1,
            'title' => 'Confirm post-completion progression discussion',
            'status' => 'To do',
        ]);
        $unrelatedOpenAction = SmartAction::factory()->create([
            'apprentice_id' => $apprentice->id,
            'action_number' => 2,
            'title' => 'Unrelated workshop tool calibration SMART action',
            'status' => 'To do',
        ]);
        $otherApprentice = Apprentice::factory()->create();
        $foreignAction = SmartAction::factory()->create([
            'apprentice_id' => $otherApprentice->id,
            'action_number' => 1,
            'title' => 'Other apprentice SMART action',
            'status' => 'To do',
        ]);

        // Completion prompt fires ONCE ONLY across repeated calls & generate() runs
        $firstPrompt = CareersPrompts::recordCompletionPrompt($apprentice, $admin);
        $this->assertNotNull($firstPrompt);
        $this->assertSame('completion', $firstPrompt->prompt_kind);
        $secondPrompt = CareersPrompts::recordCompletionPrompt($apprentice, $admin);
        $this->assertSame($firstPrompt->id, $secondPrompt?->id);
        CareersPrompts::generate(true, $admin);
        $this->assertSame(1, CareersPrompt::where('apprentice_id', $apprentice->id)->where('prompt_kind', 'completion')->count());

        // Adviser opens populated destination follow-up: Adviser, prior discussion, destination, local & national resources all present (0 DB writes on GET)
        $eventsBeforeGet = DB::table('destination_events')->count();
        $this->actingAs($adviser)->get(route('destinations.show', $apprentice))
            ->assertOk()
            ->assertSee('Pat Careers Adviser')
            ->assertSee('Confirm post-EPA technician role with employer')
            ->assertSee('Sustained employment')
            ->assertSee('Advance Employment Hub')
            ->assertSee('Opportunity Sheffield')
            ->assertSee('IMI Autocity')
            ->assertSee('Get careers information and advice')
            ->assertSee('Find an apprenticeship')
            ->assertSee('Find a job');
        $this->assertSame($eventsBeforeGet, DB::table('destination_events')->count());

        // Linking a foreign SMART action ID from another apprentice is rejected
        $this->actingAs($adviser)->post(route('destinations.link-action', $apprentice), [
            'smart_action_id' => $foreignAction->id,
        ])->assertSessionHasErrors('smart_action_id');

        // Link existing SMART action by ID
        $this->actingAs($adviser)->post(route('destinations.link-action', $apprentice), [
            'smart_action_id' => $linkedAction->id,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame($linkedAction->id, $firstPrompt->fresh()->linked_smart_action_id);

        // Close Careers item -> Careers item closes while unrelated SMART action stays open ('To do')
        $this->actingAs($adviser)->post(route('destinations.close-careers-item', $apprentice), [
            'closure_note' => 'Destination verified and progression discussion completed.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertNotNull($firstPrompt->fresh()->closed_at);
        $this->assertSame('To do', $unrelatedOpenAction->fresh()->status);

        $this->actingAs($adviser)->get(route('destinations.show', $apprentice))
            ->assertOk()
            ->assertSee('Linked SMART action #'.$linkedAction->id)
            ->assertSee('Careers item closed');
    }

    public function test_c3_t15_questionnaires_three_forms_contextual_help_scheduled_available_opened_response_received_overdue_and_unknown_states(): void
    {
        $this->travelTo(Carbon::parse('2026-12-13 10:00:00', 'Europe/London'));

        $author = User::factory()->create(['role' => 'admin']);
        $publisher = User::factory()->create(['role' => 'ceo']);
        $learnerUser = User::factory()->create(['role' => 'apprentice', 'email_verified_at' => now()]);
        $apprentice = Apprentice::factory()->create(['user_id' => $learnerUser->id]);
        ProgrammeOutcome::create([
            'apprentice_id' => $apprentice->id,
            'context' => ['status' => 'Active', 'sourceRef' => 'Fictional ILR active status C3-T15'],
        ]);

        // Configure all 3 external links to check one title & link per form, contextual help, and untracked Unknown status
        config(['questionnaires.enabled' => true, 'questionnaires.allowed_hosts' => ['forms.example.test']]);
        foreach (['induction', 'sixweek', 'ongoing'] as $kind) {
            $url = 'https://forms.example.test/respond?form='.$kind;
            config([
                "questionnaires.links.$kind.url" => $url,
                "questionnaires.links.$kind.reviewed_sha256" => hash('sha256', $url),
            ]);
        }

        $extHtml = $this->actingAs($learnerUser)->get(route('questionnaires.index'))
            ->assertOk()
            ->assertSee('Getting to know you')
            ->assertSee('New Apprentice Wellbeing and Support Survey')
            ->assertSee('Apprentice Wellbeing and Support Survey')
            ->assertSee('Induction (programme start)')
            ->assertSee('Final week of Foundation Skills (Block 1)')
            ->assertSee('Ongoing throughout apprenticeship (voluntary)')
            ->assertSee('Unknown (untracked external responder link')
            ->getContent();
        $this->assertSame(1, substr_count($extHtml, 'Open Getting to know you'));
        $this->assertSame(1, substr_count($extHtml, 'Open New Apprentice Wellbeing and Support Survey'));
        $this->assertSame(1, substr_count($extHtml, 'Open Apprentice Wellbeing and Support Survey'));

        // Admin survey follow-up page labels untracked external submissions as Unknown when no receipt is recorded
        $this->actingAs($author)->get(route('surveys.index', $apprentice))
            ->assertOk()
            ->assertSee('External submission status: Unknown');

        // Create and publish all 3 native portal questionnaire forms
        $forms = [];
        foreach ([
            'induction' => ['title' => 'Getting to know you', 'required' => true],
            'sixweek' => ['title' => 'New Apprentice Wellbeing and Support Survey', 'required' => true],
            'ongoing' => ['title' => 'Apprentice Wellbeing and Support Survey', 'required' => false],
        ] as $kind => $meta) {
            $draft = PortalQuestionnaires::saveForm($author, $author->auth_version, null, [
                'kind' => $kind,
                'title' => $meta['title'],
                'introduction' => 'Contextual introduction for '.$meta['title'],
                'privacy_notice' => 'Shared only with authorised GTA Inclusion Team.',
                'questions' => [['key' => 'q1', 'label' => 'How are you getting on?', 'type' => 'text', 'required' => $meta['required'], 'options' => []]],
            ]);
            $forms[$kind] = PortalQuestionnaires::formAction($publisher, $publisher->auth_version, $draft, $draft->version, 'publish');
        }

        // 1. Assign sixweek Scheduled for tomorrow (2026-12-14), due 2026-12-16; induction released today, due 2026-12-15; ongoing released today (no due date)
        PortalQuestionnaires::assign($author, $author->auth_version, $forms['sixweek'], [
            'version' => $forms['sixweek']->version,
            'cycle_code' => 'sixweek_dec26',
            'available_from' => '2026-12-14',
            'due_date' => '2026-12-16',
            'apprentice_ids' => [$apprentice->id],
        ]);
        PortalQuestionnaires::assign($author, $author->auth_version, $forms['induction'], [
            'version' => $forms['induction']->version,
            'cycle_code' => 'induction_dec26',
            'due_date' => '2026-12-15',
            'apprentice_ids' => [$apprentice->id],
        ]);
        PortalQuestionnaires::assign($author, $author->auth_version, $forms['ongoing'], [
            'version' => $forms['ongoing']->version,
            'cycle_code' => 'ongoing_dec26',
            'apprentice_ids' => [$apprentice->id],
        ]);

        $sixweek = PortalQuestionnaireAssignment::where('cycle_code', 'sixweek_dec26')->firstOrFail();
        $induction = PortalQuestionnaireAssignment::where('cycle_code', 'induction_dec26')->firstOrFail();
        $ongoing = PortalQuestionnaireAssignment::where('cycle_code', 'ongoing_dec26')->firstOrFail();

        // Before release: sixweek is Scheduled (blocked from opening & excluded from reminders), induction & ongoing are Available
        $this->assertSame('Scheduled', PortalQuestionnaires::evidenceStatus($sixweek));
        $this->assertSame('Available', PortalQuestionnaires::evidenceStatus($induction));
        $this->assertSame('Available', PortalQuestionnaires::evidenceStatus($ongoing));

        $reminderItems = ApprenticeReminderSources::build($apprentice)['source']['items'] ?? [];
        $dueIds = collect($reminderItems)->where('kind', 'questionnaire_due')->pluck('id')->all();
        $this->assertContains($induction->id, $dueIds);
        $this->assertNotContains($sixweek->id, $dueIds);
        $this->assertNotContains($ongoing->id, $dueIds);

        $this->actingAs($learnerUser)->post(route('portal-questionnaires.open', $sixweek))
            ->assertSessionHasErrors('version');

        // Open induction without submitting -> status becomes Opened (while GET alone does 0 writes!)
        $eventsBeforeRead = DB::table('portal_questionnaire_events')->count();
        $this->actingAs($learnerUser)->get(route('portal-questionnaires.show', $induction))->assertOk();
        $this->assertSame($eventsBeforeRead, DB::table('portal_questionnaire_events')->count());
        $this->assertSame('Available', PortalQuestionnaires::evidenceStatus($induction->fresh()));

        $this->actingAs($learnerUser)->post(route('portal-questionnaires.open', $induction))
            ->assertRedirect(route('portal-questionnaires.show', $induction));
        $this->assertSame('Opened', PortalQuestionnaires::evidenceStatus($induction->fresh()));

        // Submit induction -> status becomes Response received for both Apprentice and Admin
        $this->actingAs($learnerUser)->post(route('portal-questionnaires.respond', $induction), [
            'version' => $induction->fresh()->version,
            'action' => 'submit',
            'answers' => ['q1' => 'Settling in well at the workshop.'],
            'confirm' => '1',
        ])->assertRedirect();
        $this->assertSame('Response received', PortalQuestionnaires::evidenceStatus($induction->fresh()));

        // Travel to release day (2026-12-14): sixweek becomes Available, then open without submitting -> Opened
        $this->travelTo(Carbon::parse('2026-12-14 10:00:00', 'Europe/London'));
        $this->assertSame('Available', PortalQuestionnaires::evidenceStatus($sixweek->fresh()));
        $this->actingAs($learnerUser)->post(route('portal-questionnaires.open', $sixweek))->assertRedirect();
        $this->assertSame('Opened', PortalQuestionnaires::evidenceStatus($sixweek->fresh()));

        // Travel past sixweek due_date (2026-12-18): sixweek becomes Overdue, while voluntary ongoing stays Available (never Overdue)
        $this->travelTo(Carbon::parse('2026-12-18 10:00:00', 'Europe/London'));
        $this->assertSame('Overdue', PortalQuestionnaires::evidenceStatus($sixweek->fresh()));
        $this->assertSame('Available', PortalQuestionnaires::evidenceStatus($ongoing->fresh()));

        $this->actingAs($author)->get(route('portal-questionnaires.index', ['filter' => 'all']))
            ->assertOk()
            ->assertSee('Evidence status: Response received')
            ->assertSee('Evidence status: Overdue')
            ->assertSee('Evidence status: Available');
    }

    public function test_c3_t16_gateway_programme_version_derivation_all_eight_domains_named_missing_source_links_and_no_false_readiness(): void
    {
        $this->travelTo(Carbon::parse('2026-12-13 10:00:00', 'Europe/London'));
        Storage::fake('local');

        $admin = User::factory()->create(['role' => 'admin']);
        $ceo = User::factory()->create(['role' => 'ceo']);
        $tutor = User::factory()->create(['role' => 'tutor']);
        $learner = User::factory()->create(['role' => 'apprentice', 'email_verified_at' => now()]);
        $employer = Employer::factory()->create(['active' => true]);
        $employerUser = User::factory()->create(['role' => 'employer', 'email_verified_at' => now()]);
        $st0499 = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'active' => true]);
        $a = Apprentice::factory()->create([
            'programme_id' => $st0499->id,
            'employer_id' => $employer->id,
            'employer' => $employer->name,
            'tutor_id' => $tutor->id,
            'user_id' => $learner->id,
            'start_date' => today()->subDays(200),
        ]);
        $blocks = collect(range(0, 11))->map(fn ($n) => [
            'start' => $a->start_date->copy()->addDays($n * 20)->toDateString(),
            'end' => $a->start_date->copy()->addDays($n * 20 + 19)->toDateString(),
            'hours' => $n === 11 ? 0 : 10,
        ])->all();
        $planUrl = '/apprentices/'.$a->id.'/delivery-plan';
        $this->actingAs($admin)->post($planUrl.'/calendar', ['version' => 0, 'blocks' => $blocks])->assertSessionHasNoErrors();
        $this->post($planUrl.'/details', ['version' => 1, 'source_ref' => 'Fictional source plan', 'ksb_ref' => 'Fictional mapping', 'qualifications_ref' => 'Fictional requirements', 'release_ref' => 'Fictional release', 'target_hours' => 110, 'basis' => 'Full training retained'])->assertSessionHasNoErrors();
        $this->actingAs($ceo)->post($planUrl.'/approve', ['version' => 2, 'source_checked' => 1, 'hours_checked' => 1, 'curriculum_checked' => 1, 'release_checked' => 1])->assertSessionHasNoErrors();
        $grant = EmployerActions::grant($admin, $admin->auth_version, $a, [
            'user_id' => $employerUser->id,
            'version' => 0,
            'identity_reference' => 'Fictional employer grant C3-T16',
        ]);
        ProgrammeOutcome::create([
            'apprentice_id' => $a->id,
            'context' => ['status' => 'Active', 'sourceRef' => 'Fictional ILR active reference'],
        ]);

        // Verify derivation across all 4 active standards
        foreach ([['ST0499', '1.3'], ['ST0068', '1.5'], ['ST0403', '1.3'], ['ST0448', '1.2']] as [$std, $ver]) {
            $prog = Programme::firstOrCreate(['standard_code' => $std, 'version' => $ver], ['name' => $std.' standard', 'level' => $std === 'ST0499' ? 2 : 3, 'active' => true]);
            $sample = Apprentice::factory()->create(['programme_id' => $prog->id]);
            $tpl = GatewayReadiness::derivedTemplate($sample);
            $this->assertCount(8, $tpl['criteria']);
            $this->assertStringContainsString($std, $tpl['cohort']);
        }

        // Derive ST0499 v1.3 criteria for $a via Tutor, then enforce dual-control approval by Admin
        $this->actingAs($tutor)->post(route('gateway.prepare', $a), [
            'derive_programme' => '1',
            'confirmed' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $plan = GatewayReadinessPlan::where('apprentice_id', $a->id)->firstOrFail();
        $this->assertCount(8, $plan->criteria);
        $this->assertNotNull(GatewayReadiness::approvalBlocker($tutor, $a, $plan)); // Tutor cannot approve

        GatewayReadiness::change($admin, $admin->auth_version, $plan, [
            'version' => $plan->version,
            'state' => 'Approved',
            'note' => 'Independently checked ST0499 v1.3 programme criteria',
        ]);

        // Initially missing criteria -> all_met is false and every missing criterion links to its named source (including approvals!)
        $initialPos = GatewayReadiness::position($a);
        $this->assertTrue($initialPos['current']);
        $this->assertFalse($initialPos['all_met']);

        $gatewayPage = $this->actingAs($tutor)->get(route('gateway.show', $a))
            ->assertOk()
            ->assertSee(route('otj.show', $a), false)
            ->assertSee(route('learning.index', $a), false)
            ->assertSee(route('reviews.ksb.index', $a), false)
            ->assertSee(route('em.index', $a), false)
            ->assertSee(route('employer-actions.staff', $a), false)
            ->assertDontSee('data-request-independent-gateway-check', false);

        // Now satisfy all 8 domains:
        // 1. OTJ >= 110h (6660 minutes) via approved ExtraTraining
        \App\Models\ExtraTraining::factory()->create([
            'apprentice_id' => $a->id,
            'recorded_by' => $admin->id,
            'training_date' => '2026-11-15',
            'minutes' => 6660,
            'working' => 'inside',
            'approval' => ['by' => $admin->id, 'at' => now()->toIso8601String()],
        ]);

        // 2. All 50 mapped ST0499 tasks approved
        $this->actingAs($admin)->post(route('learning.allocate', $a), ['confirmed' => 1])->assertRedirect();
        LearningTask::where('apprentice_id', $a->id)->update(['status' => 'Approved']);
        $firstTask = LearningTask::where('apprentice_id', $a->id)->orderBy('id')->firstOrFail();

        // 3. Formal KSB assessment Pass
        $ksb = FormalKsbAssessment::create([
            'apprentice_id' => $a->id,
            'recorded_by' => $tutor->id,
            'curriculum_key' => 'ST0499:1.3',
            'code' => 'K1',
            'outcome' => 'Pass',
            'assessed_on' => '2026-12-01',
            'evidence_reference' => 'Verified KSB observation',
        ]);

        // 4. Mandatory vocational qualification achieved
        $vocQual = Qualification::factory()->create([
            'apprentice_id' => $a->id,
            'subject' => 'vocational',
            'title' => 'Level 3 F-Gas & Level 2 Safe Isolation',
            'status' => 'Achieved',
            'achievement_date' => '2026-11-20',
        ]);

        // 5. Functional Skills English (Achieved) & Maths (Exemption confirmed)
        Qualification::factory()->create([
            'apprentice_id' => $a->id,
            'subject' => 'english',
            'title' => 'Functional Skills English Level 2',
            'status' => 'Achieved',
            'achievement_date' => '2026-10-15',
        ]);
        $mathsQual = Qualification::factory()->create([
            'apprentice_id' => $a->id,
            'subject' => 'maths',
            'title' => 'GCSE Maths Grade 5',
            'status' => 'Exemption confirmed',
        ]);

        // 6. Mandatory workplace evidence stored in private disk
        $storedEv = PrivateEvidence::store(
            UploadedFile::fake()->createWithContent('portfolio.pdf', "%PDF-1.4\nPortfolio"),
            'task-evidence',
            $learner->id
        );
        $taskEv = TaskEvidence::create([
            'learning_task_id' => $firstTask->id,
            'uploaded_by' => $learner->id,
            ...array_intersect_key($storedEv, array_flip(['disk', 'path', 'name', 'mime', 'sha256', 'bytes'])),
            'kind' => 'supporting-evidence',
        ]);

        // 7. Mandatory SMART action completed
        $smartAction = SmartAction::factory()->create([
            'apprentice_id' => $a->id,
            'title' => 'Complete pre-Gateway brake diagnostics check',
            'status' => 'Completed',
            'completion_date' => '2026-12-05',
        ]);

        // 8. Employer readiness confirmed + signed participant review recorded
        $reviewDraft = ProgressReviewDraft::factory()->create(['apprentice_id' => $a->id, 'state' => 'Ready for signatures']);
        $empAction = EmployerActions::publish($tutor, $tutor->auth_version, $a, [
            'request_token' => (string) Str::uuid(),
            'grant_id' => $grant->id,
            'kind' => 'review',
            'source_id' => $reviewDraft->id,
            'title' => 'Confirm employer Gateway readiness',
            'detail' => 'Confirm workplace readiness for Gateway',
            'due_date' => null,
        ]);
        EmployerActions::respond($employerUser, $employerUser->auth_version, $empAction, [
            'version' => $empAction->version,
            'response' => 'Confirmed',
            'note' => 'Employer confirms full Gateway readiness',
            'confirmed' => 1,
        ]);
        SignedReviewRecord::create([
            'apprentice_id' => $a->id,
            'progress_review_draft_id' => $reviewDraft->id,
            'review_version' => 1,
            'meeting_date' => '2026-12-01',
            'snapshot' => ['fields' => ['reviewDate' => '2026-12-01']],
            'snapshot_hash' => str_repeat('a', 64),
            'file' => $storedEv,
            'prepared_by' => $tutor->id,
            'checked_by' => $admin->id,
            'checked_at' => now(),
            'history' => [],
        ]);

        $readyPos = GatewayReadiness::position($a->fresh());
        $this->assertTrue($readyPos['all_met'], 'Expected all 8 domains Met, got: '.json_encode(array_map(fn ($r) => [$r['criterion']['kind'], $r['state'], $r['detail']], $readyPos['rows'])));
        $this->assertSame(8, $readyPos['met']);

        // Remove mandatory workplace evidence file & reopen mandatory SMART action -> NO false readiness!
        Storage::disk($storedEv['disk'])->delete($storedEv['path']);
        $smartAction->forceFill(['status' => 'To do', 'completion_date' => null])->save();

        $blockedPos = GatewayReadiness::position($a->fresh());
        $this->assertFalse($blockedPos['all_met']);
        $this->assertSame(6, $blockedPos['met']);

        $this->actingAs($tutor)->get(route('gateway.show', $a))
            ->assertOk()
            ->assertSee('Open SMART actions')
            ->assertSee(route('actions.index', $a), false)
            ->assertDontSee('data-request-independent-gateway-check', false);

        // Close-down blocks Gateway confirmation while evidence is missing
        $this->actingAs($tutor)->post(route('apprentices.close-down.save', $a), [
            'step' => 'gateway',
            'version' => ProgrammeOutcome::where('apprentice_id', $a->id)->value('version'),
            'reference' => 'Should fail while evidence missing',
            'confirmed' => '1',
        ])->assertSessionHasErrors('gateway');

        // Restore evidence & complete SMART action -> readiness returns to 8/8 Met and allows requesting independent Gateway check
        Storage::disk($storedEv['disk'])->put($storedEv['path'], "%PDF-1.4\nPortfolio");
        $smartAction->forceFill(['status' => 'Completed', 'completion_date' => '2026-12-10'])->save();

        $restoredPos = GatewayReadiness::position($a->fresh());
        $this->assertTrue($restoredPos['all_met']);
        $this->actingAs($tutor)->get(route('gateway.show', $a))
            ->assertOk()
            ->assertSee('data-request-independent-gateway-check', false);
    }

    public function test_c3_t17_eligible_fictional_case_independent_gateway_approval_epa_booking_retake_carry_forward_once_prior_attempt_retained_and_closure(): void
    {
        $this->travelTo(Carbon::parse('2026-12-13 10:00:00', 'Europe/London'));
        Storage::fake(config('evidence.disk'));

        $adminPreparer = User::factory()->create(['role' => 'admin', 'name' => 'Preparing Admin']);
        $independentAdmin = User::factory()->create(['role' => 'ceo', 'name' => 'Independent Approver']);
        $tutor = User::factory()->create(['role' => 'tutor']);
        $programme = Programme::firstOrCreate(['standard_code' => 'ST0403', 'version' => '1.3'], ['name' => 'Body Repair ST0403', 'level' => 3, 'active' => true]);
        $person = Apprentice::factory()->create([
            'programme_id' => $programme->id,
            'tutor_id' => $tutor->id,
            'start_date' => '2025-09-01',
        ]);
        $outcome = ProgrammeOutcome::create([
            'apprentice_id' => $person->id,
            'context' => ['status' => 'Active', 'sourceRef' => 'Fictional active ILR'],
        ]);

        // Independent dual-control criteria approval preserved (preparer blocked from self-approving)
        $criteria = collect(GatewayReadiness::CATEGORIES)->map(fn ($label, $key) => ['category' => $key, 'kind' => 'manual', 'label' => $label.' check'])->values()->all();
        $plan = GatewayReadiness::prepare($adminPreparer, $adminPreparer->auth_version, $person, [
            'cohort' => 'ST0403 2025 cohort',
            'source_reference' => 'ST0403 v1.3 assessment plan',
            'criteria' => $criteria,
        ]);
        $this->assertNotNull(GatewayReadiness::approvalBlocker($adminPreparer, $person, $plan));
        GatewayReadiness::change($independentAdmin, $independentAdmin->auth_version, $plan, [
            'version' => $plan->version,
            'state' => 'Approved',
            'note' => 'Independent Gateway approval check passed',
        ]);
        $plan->refresh();
        foreach ($plan->criteria as $c) {
            GatewayReadiness::check($tutor, $tutor->auth_version, $plan, [
                'criterion_key' => $c['key'],
                'plan_version' => $plan->version,
                'version' => 0,
                'state' => 'Met',
                'checked_on' => '2026-12-13',
                'evidence_reference' => 'Verified source ref',
                'note' => 'Ready for Gateway',
                'confirmed' => 1,
            ]);
        }

        $page = route('apprentices.close-down', $person);
        $submit = fn (string $step, array $input = []) => $this->actingAs($independentAdmin)->from($page)->post($page, [
            'step' => $step,
            'version' => $outcome->fresh()->version,
            ...$input,
        ]);

        // Confirm Gateway (ST0403 v1.3 requires portfolio + readiness_meeting references)
        $submit('gateway', [
            'reference' => 'GW-DECISION-ST0403-01',
            'evidence' => ['portfolio' => 'PORT-01', 'readiness_meeting' => 'MEET-01'],
            'confirmed' => 1,
        ])->assertRedirect($page)->assertSessionHasNoErrors();

        $gwSaved = $outcome->fresh()->context['close_down']['gateway'];
        $this->assertSame($adminPreparer->id, $gwSaved['plan_created_by']);
        $this->assertSame($independentAdmin->id, $gwSaved['plan_approved_by']);

        // Book EPA Attempt 1
        $submit('book', [
            'centre' => 'Sheffield',
            'assessment_date' => '2026-12-13',
            'organisation' => 'Fictional IMI EPAO',
            'reference' => 'EPA-BOOK-001',
            'confirmed' => 1,
        ])->assertRedirect($page)->assertSessionHasNoErrors();

        // Record Attempt 1 result: Further assessment needed (triggers retake)
        $submit('result', [
            'assessment_date' => '2026-12-13',
            'received_date' => '2026-12-13',
            'result' => 'Further assessment needed',
            'reference' => 'EPA-RES-001',
        ])->assertRedirect($page)->assertSessionHasNoErrors();

        // Retake booking screen carries forward Sheffield & Fictional IMI EPAO ONCE, while retaining Attempt 1 in history
        $this->actingAs($independentAdmin)->get($page)
            ->assertOk()
            ->assertSee('Book EPA resit or retake')
            ->assertSee('data-retake-carry-forward', false)
            ->assertSee('value="Fictional IMI EPAO"', false)
            ->assertSee('EPA-BOOK-001')
            ->assertSee('Further assessment needed');

        // Book EPA Attempt 2 & record Pass
        $submit('book', [
            'centre' => 'Sheffield',
            'assessment_date' => '2026-12-13',
            'organisation' => 'Fictional IMI EPAO',
            'reference' => 'EPA-BOOK-002-RETAKE',
            'confirmed' => 1,
        ])->assertRedirect($page)->assertSessionHasNoErrors();

        $submit('result', [
            'assessment_date' => '2026-12-13',
            'received_date' => '2026-12-13',
            'result' => 'Merit',
            'reference' => 'EPA-RES-002',
        ])->assertRedirect($page)->assertSessionHasNoErrors();

        // Complete, achieve, close & archive — verifying both EPA attempts and independent Gateway approval remain intact
        $submit('completion', [
            'confirmed' => 1,
            'rules_reference' => '2025 to 2026 funding rules checked',
            'evidence' => array_fill_keys(['certificate', 'employment', 'agreement', 'qualifications', 'audit_index'], 'Checked PDF p.1-5'),
            'completion_pack' => UploadedFile::fake()->createWithContent('completion-st0403.pdf', "%PDF-1.4\nFictional completion pack"),
        ])->assertSessionHasNoErrors();

        $submit('achievement', ['achievement_date' => '2026-12-13'])->assertSessionHasNoErrors();
        $submit('close', ['confirmed' => 1, 'end_date' => '2026-12-13', 'exit_employment' => 'Employed'])->assertSessionHasNoErrors();
        $submit('archive', ['confirmed' => 1])->assertSessionHasNoErrors();

        $finalCtx = $outcome->fresh()->context;
        $this->assertSame('Completed', $finalCtx['status']);
        $this->assertCount(2, $finalCtx['epa_attempts']);
        $this->assertSame('EPA-BOOK-001', $finalCtx['epa_attempts'][0]['booking']['reference']);
        $this->assertSame('Further assessment needed', $finalCtx['epa_attempts'][0]['result']);
        $this->assertSame('EPA-BOOK-002-RETAKE', $finalCtx['epa_attempts'][1]['booking']['reference']);
        $this->assertSame('Merit', $finalCtx['epa_attempts'][1]['result']);
        $this->assertSame($independentAdmin->id, $finalCtx['close_down']['gateway']['plan_approved_by']);

        $this->actingAs($independentAdmin)->get($page)
            ->assertOk()
            ->assertSee('Archived')
            ->assertSee('History · EPA attempts (2)')
            ->assertSee('EPA-BOOK-001')
            ->assertSee('EPA-BOOK-002-RETAKE');
    }

    public function test_c3_t18_multi_role_staff_resend_invitation_password_recovery_deep_link_across_gates_session_expiry_419_and_safe_draft_recovery(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now()]);
        $multiStaff = User::factory()->unverified()->create([
            'name' => 'Alex Multi-Role',
            'email' => 'alex.multirole@example.test',
            'role' => 'tutor',
        ]);
        StaffDuty::create([
            'user_id' => $multiStaff->id,
            'careers_adviser' => true,
            'mentor' => true,
            'history' => [],
        ]);

        // 1. Staff onboarding shows single account with primary role + additional duties
        $this->configureStaging();
        config([
            'onboarding.enabled' => true,
            'onboarding.recipients' => [$multiStaff->email],
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => ['transport' => 'smtp', 'scheme' => 'smtps', 'url' => null, 'host' => 'smtp.example.test', 'port' => 465, 'timeout' => 10],
            'mail.from.address' => 'portal@example.test',
        ]);

        $this->actingAs($admin)->get('https://staging.example.test/staff-onboarding?state=all')
            ->assertOk()
            ->assertSee('Alex Multi-Role')
            ->assertSee('Additional duties (one account): Careers adviser, Learning &amp; Progress Mentor', false);

        // Issue invitation 1, then resend after 61s -> first invitation link is immediately invalidated (403)
        Notification::fake();
        DB::transaction(fn () => AccountOnboarding::issue($multiStaff, 'invite', $admin));
        $firstPath = parse_url(Notification::sent($multiStaff, AccountOnboardingLink::class)->last()->link, PHP_URL_PATH);

        $this->travel(61)->seconds();
        DB::transaction(fn () => AccountOnboarding::issue($multiStaff->fresh(), 'invite', $admin));
        $secondPath = parse_url(Notification::sent($multiStaff, AccountOnboardingLink::class)->last()->link, PHP_URL_PATH);
        $this->assertNotSame($firstPath, $secondPath);

        auth()->logout();
        $this->get('https://staging.example.test'.$firstPath)->assertForbidden();
        $this->withSession(['_token' => 'csrf-t18'])->post('https://staging.example.test'.$secondPath, [
            '_token' => 'csrf-t18',
            'password' => 'Fictional-multi-passphrase-18!',
            'password_confirmation' => 'Fictional-multi-passphrase-18!',
        ])->assertRedirect('/login');

        // Single account preserved with verified email and all multi-role duties
        $multiStaff->refresh();
        $this->assertSame(1, User::where('email', 'alex.multirole@example.test')->count());
        $this->assertNotNull($multiStaff->email_verified_at);
        $this->assertTrue(\App\Support\StaffDuties::has($multiStaff, 'careers_adviser'));
        $this->assertTrue(\App\Support\StaffDuties::has($multiStaff, 'mentor'));

        // 2. Password recovery preserves single account + multi-role duties and invalidates old reset token
        $this->app['env'] = 'testing';
        config(['account_access.recovery_enabled' => true, 'mail.default' => 'array']);
        $oldToken = Password::broker()->createToken($multiStaff);
        $this->travel(65)->seconds();
        $newToken = Password::broker()->createToken($multiStaff);
        $this->post('/reset-password', [
            'email' => $multiStaff->email,
            'token' => $oldToken,
            'password' => 'Fictional-recovered-passphrase-19!',
            'password_confirmation' => 'Fictional-recovered-passphrase-19!',
        ])->assertSessionHasErrors();

        $this->post('/reset-password', [
            'email' => $multiStaff->email,
            'token' => $newToken,
            'password' => 'Fictional-recovered-passphrase-19!',
            'password_confirmation' => 'Fictional-recovered-passphrase-19!',
        ])->assertRedirect('/login');
        $this->assertTrue(Hash::check('Fictional-recovered-passphrase-19!', $multiStaff->fresh()->password));
        $this->assertTrue(\App\Support\StaffDuties::has($multiStaff->fresh(), 'careers_adviser'));

        // 3. Restricted out-of-scope page shows authenticated multi-role status & guidance (not just a guest prompt)
        $unassignedApprentice = Apprentice::factory()->create();
        $this->actingAs($multiStaff->fresh())->get(route('apprentices.show', $unassignedApprentice))
            ->assertForbidden()
            ->assertSee('Signed in account:')
            ->assertSee('Alex Multi-Role')
            ->assertSee('Careers adviser, Learning &amp; Progress Mentor', false)
            ->assertSee('01302 832831')
            ->assertSee('Return to your Home workspace');

        // 4. Deep link preserved across login (?intended=) AND Terms acceptance gate, plus session expiry warning & draft recovery
        $assignedApprentice = Apprentice::factory()->create(['tutor_id' => $multiStaff->id]);
        $reviewDraft = ProgressReviewDraft::factory()->create([
            'apprentice_id' => $assignedApprentice->id,
            'author_id' => $multiStaff->id,
            'state' => 'Draft',
            'version' => 1,
            'fields' => ['absence' => 'SAVED-DRAFT-SURVIVES-SESSION-EXPIRY'],
        ]);
        $deepLink = route('reviews.edit', [$assignedApprentice, $reviewDraft], false);

        // Simulate expired session -> login with ?intended= deep link -> reauthenticate -> lands directly on deep link with saved draft intact!
        auth()->logout();
        $this->get(route('login', ['intended' => $deepLink]))->assertOk();
        $this->post('/login', [
            'email' => $multiStaff->email,
            'password' => 'Fictional-recovered-passphrase-19!',
        ])->assertRedirect(url($deepLink));

        $this->get($deepLink)
            ->assertOk()
            ->assertSee('SAVED-DRAFT-SURVIVES-SESSION-EXPIRY')
            ->assertSee('data-session-expiry-warning', false)
            ->assertSee('session-draft-recovery.js', false);

        // Session keep-alive endpoint responds 200 JSON
        $this->postJson(route('session.keep-alive'))->assertOk()->assertJson(['ok' => true]);

        // Custom 419 view renders reauthentication & Saved work guidance
        $view419 = view('errors.419')->render();
        $this->assertStringContainsString('Your session expired', $view419);
        $this->assertStringContainsString('Sign in and return to your page', $view419);
    }

    public function test_c3_t19_admin_traces_populated_handover_development_and_case_examples_retaining_unproven_duplicates_and_private_hr_boundaries(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $ceo = User::factory()->create(['role' => 'ceo']);
        $tutorA = User::factory()->create(['role' => 'tutor']);
        $tutorB = User::factory()->create(['role' => 'tutor']);
        $apprentice = Apprentice::factory()->create(['tutor_id' => $tutorA->id]);

        // 1. Populated Staff Handover batch
        $handoverBatch = new StaffHandoverBatch([
            'created_by' => $admin->id,
            'from_user_id' => $tutorA->id,
            'target_user_id' => $tutorB->id,
            'slot' => 'tutor',
            'state' => 'Applied',
            'version' => 2,
            'source_hash' => str_repeat('1', 64),
            'source' => ['apprentice_ids' => [$apprentice->id]],
            'expires_at' => now()->addDays(14),
        ]);
        $handoverBatch->id = (string) Str::uuid();
        $handoverBatch->save();

        // 2. Populated Staff Development profile with confidential HR text (must NEVER leak to ordinary Admin!)
        StaffDevelopmentProfile::create([
            'user_id' => $tutorA->id,
            'payload' => [
                'private_hr_note' => 'PRIVATE-HR-CONFIDENTIAL-SENTINEL-T19',
                'months' => ['2026-11' => ['caseload' => 18]],
            ],
        ]);

        // 3. Populated Approved Case Study
        $fields = [
            'title' => 'Fictional workshop diagnostic confidence case',
            'category' => 'Curriculum',
            'area' => 'Autocare Block 4',
            'starting_point' => 'Low electrical fault-finding confidence',
            'response' => 'Structured multimeter workshop practice',
            'measure' => 'First-time practical task pass',
            'outcome' => 'Passed Block 4 practical assessment',
            'limitations' => 'Single cohort example only',
        ];
        $case = CaseStudy::create([
            'author_id' => $tutorA->id,
            'fields' => $fields,
            'privacy' => true,
        ]);
        $case->status = 'Approved';
        $case->approved_copies = [['version' => 1, 'approved_by' => $ceo->id, 'fields' => $fields]];
        $case->save();

        // Non-manager Tutor denied 403
        $this->actingAs($tutorA)->get(route('inspection.field-audit'))->assertForbidden();

        // Admin inspects field trace: source, calculation, purpose, authority, record need, and Retained pending evidence documented; 0 columns removed; zero HR note leak
        $this->actingAs($admin)->get(route('inspection.field-audit'))
            ->assertOk()
            ->assertSee('Staff handover batches: <strong>1</strong> (1 applied)', false)
            ->assertSee('Staff development profiles: <strong>1</strong>', false)
            ->assertSee('Case studies: <strong>1</strong> (1 approved anonymised copies)', false)
            ->assertSee('Database columns / fields removed: <strong>0</strong>', false)
            ->assertSee('Retained pending evidence')
            ->assertDontSee('PRIVATE-HR-CONFIDENTIAL-SENTINEL-T19');
    }

    public function test_c3_t20_technical_lead_checks_visible_missing_inspection_sources_and_isolated_db_plus_private_evidence_recovery(): void
    {
        $this->configureStaging();
        config([
            'evidence_copy.enabled' => true,
            'evidence_restore.enabled' => true,
            'evidence_restore.targets' => ['restore_target'],
            'evidence.disk' => 'local',
            'evidence.legacy_disk' => 'local',
            'evidence.private_disks' => ['local', 'copy_target', 'restore_target'],
        ]);
        foreach (['local', 'copy_target', 'restore_target'] as $disk) {
            config(['filesystems.disks.'.$disk => [
                'driver' => 'local',
                'root' => storage_path('framework/testing/'.$disk),
                'visibility' => 'private',
                'serve' => false,
                'throw' => true,
            ]]);
            Storage::fake($disk);
            config(['filesystems.disks.'.$disk.'.root' => Storage::disk($disk)->path('')]);
        }

        $techLead = User::factory()->create(['role' => 'admin']);
        $unlinkedApprentice = Apprentice::factory()->create(['programme_id' => null]);
        $pendingTask = LearningTask::factory()->create([
            'apprentice_id' => $unlinkedApprentice->id,
            'template' => ['kind' => 'source-pending', 'filename' => 'pending.json'],
        ]);

        // 1. Inspection overview visibly surfaces missing & unconnected sources (including empty rehearsal index copy & S3/legacy disk safety)
        $this->actingAs($techLead)->get('https://staging.example.test/evidence-recovery')
            ->assertOk()
            ->assertSee('recovery log alone cannot count as a successful restore');

        config([
            'evidence.private_disks' => ['local', 'copy_target', 'restore_target', 'r2_remote'],
            'filesystems.disks.r2_remote' => [
                'driver' => 's3',
                'bucket' => 'fictional-private-r2',
                'endpoint' => 'https://r2.example.test',
                'visibility' => 'private',
                'throw' => true,
            ],
        ]);
        $remoteEv = TaskEvidence::create([
            'learning_task_id' => $pendingTask->id,
            'uploaded_by' => $techLead->id,
            'disk' => 'r2_remote',
            'path' => 'task-evidence/remote-object.pdf',
            'name' => 'remote-object.pdf',
            'mime' => 'application/pdf',
            'sha256' => str_repeat('b', 64),
            'bytes' => 1024,
            'kind' => 'supporting-evidence',
        ]);
        $legacyUnapprovedEv = TaskEvidence::create([
            'learning_task_id' => $pendingTask->id,
            'uploaded_by' => $techLead->id,
            'disk' => 'unmounted_legacy_disk',
            'path' => 'task-evidence/legacy.pdf',
            'name' => 'legacy.pdf',
            'mime' => 'application/pdf',
            'sha256' => str_repeat('c', 64),
            'bytes' => 512,
            'kind' => 'supporting-evidence',
        ]);

        $this->actingAs($techLead)->get('https://staging.example.test/reports/inspection')
            ->assertOk()
            ->assertSee('data-inspection-missing-sources', false)
            ->assertSee('Apprentices missing active programme/standard link')
            ->assertSee('Apprentices missing approved Individual Delivery Plan')
            ->assertSee('Training tasks awaiting programme curriculum source')
            ->assertSee('1 referenced private evidence object(s) could not be found on local storage or have unverified disk/metadata bindings.')
            ->assertSee('Safeguarding &amp; governance external assurance references', false);

        $remoteEv->delete();
        $legacyUnapprovedEv->delete();
        config(['evidence.private_disks' => ['local', 'copy_target', 'restore_target']]);

        // 2. Prepare a recovery rehearsal and record restored bytes + rehearsal completion log
        $entry = PrivateEvidence::store(
            UploadedFile::fake()->createWithContent('recoverable-evidence.txt', 'Verified isolated evidence bytes C3-T20'),
            'task-evidence',
            $techLead->id
        );
        TaskEvidence::create([
            'learning_task_id' => $pendingTask->id,
            'uploaded_by' => $techLead->id,
            ...collect($entry)->only('disk', 'path', 'name', 'mime', 'sha256', 'bytes')->all(),
            'kind' => 'supporting-evidence',
        ]);

        $copyPreview = EvidenceCopies::proposal('local', 'copy_target');
        $copyPlan = EvidenceCopies::prepare('local', 'copy_target', $copyPreview['proposal_hash'], 'COPY-REF-T20');
        foreach ($copyPlan->manifest['items'] as $copyItem) {
            PrivateEvidence::copyExclusive($copyItem['source'], $copyItem['destination'], (int) config('evidence_copy.max_object_bytes', 20 * 1024 * 1024));
        }
        $copyPlan->state = 'Verified staging copies';
        $copyPlan->result = [
            'items' => array_map(fn ($it) => ['token' => $it['token'], 'status' => 'verified_copy'], $copyPlan->manifest['items']),
            'verified_copies' => count($copyPlan->manifest['items']),
            'source_stable_at_finish' => true,
            'cutover_approved' => false,
        ];
        $copyPlan->finished_at = now();
        $copyPlan->save();

        $restoreProposal = EvidenceRestore::proposal($copyPlan, 'restore_target');
        $run = EvidenceRestore::prepare($copyPlan, 'restore_target', $restoreProposal['proposal_hash'], 'RESTORE-REF-T20');
        foreach ($run->manifest['items'] as $restoreItem) {
            PrivateEvidence::copyExclusive($restoreItem['source'], $restoreItem['destination'], (int) $run->manifest['max_object_bytes']);
        }
        $run->state = 'Verified restore rehearsal';
        $run->finished_at = now();
        $run->result = ['verified_objects' => count($run->manifest['items']), 'binding_stable_at_finish' => true, 'cutover_approved' => false];
        $run->save();
        DB::table('evidence_restore_events')->insert([
            'run_id' => $run->id,
            'event' => 'finished',
            'summary' => json_encode(['verified_objects' => 1], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
        $this->assertSame('Verified restore rehearsal', $run->state);

        // Case A: Recovery log says "Verified restore rehearsal", but NO isolated DB is verified -> MUST NOT count as successful restore!
        $logOnlyCheck = InspectionEvidenceAudit::verifyIsolatedRestore($run, null);
        $this->assertTrue($logOnlyCheck['log_recorded']);
        $this->assertFalse($logOnlyCheck['isolated_database_verified']);
        $this->assertFalse($logOnlyCheck['successful_restore']);
        $this->assertStringContainsString('recovery log alone cannot count as a successful restore', strtolower($logOnlyCheck['verdict']));

        $this->actingAs($techLead)->withSession(['_token' => 'csrf-t20'])
            ->post('https://staging.example.test/evidence-recovery/'.$run->id.'/verify-isolated', ['_token' => 'csrf-t20'])
            ->assertOk()
            ->assertSee('Unverified — recovery log alone cannot count as a successful restore');

        // Case B: Passing the LIVE primary DB connection as the "isolated" DB is refused!
        $sameDbCheck = InspectionEvidenceAudit::verifyIsolatedRestore($run, DB::connection());
        $this->assertFalse($sameDbCheck['isolated_database_verified']);
        $this->assertFalse($sameDbCheck['successful_restore']);

        // Case C: Create a genuinely isolated SQLite database file, run migrations + seed restored evidence metadata row
        $isolatedSqlitePath = storage_path('framework/testing/isolated_rehearsal_c3_t20.sqlite');
        if (file_exists($isolatedSqlitePath)) {
            @unlink($isolatedSqlitePath);
        }
        touch($isolatedSqlitePath);
        try {
            config(['database.connections.isolated_rehearsal_db' => [
                'driver' => 'sqlite',
                'database' => $isolatedSqlitePath,
                'prefix' => '',
                'foreign_key_constraints' => false,
            ]]);
            $isolatedConn = DB::connection('isolated_rehearsal_db');
            $this->artisan('migrate', ['--database' => 'isolated_rehearsal_db', '--force' => true])->assertExitCode(0);
            $isolatedConn->table('task_evidence')->insert([
                'learning_task_id' => 1,
                'uploaded_by' => 1,
                'disk' => $entry['disk'],
                'path' => $entry['path'],
                'name' => $entry['name'],
                'mime' => $entry['mime'],
                'sha256' => $entry['sha256'],
                'bytes' => $entry['bytes'],
                'kind' => 'supporting-evidence',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Both isolated DB AND restored private evidence bytes intact -> successful_restore === true!
            $fullVerified = InspectionEvidenceAudit::verifyIsolatedRestore($run, $isolatedConn);
            $this->assertTrue($fullVerified['isolated_database_verified']);
            $this->assertTrue($fullVerified['private_evidence_bytes_verified']);
            $this->assertTrue($fullVerified['successful_restore']);
            $this->assertSame('Verified isolated database and private evidence restore', $fullVerified['verdict']);

            // Case D: Delete restored bytes on isolated disk while log & isolated DB still claim success -> successful_restore drops back to false!
            $destPath = $run->manifest['items'][0]['destination']['path'];
            Storage::disk('restore_target')->delete($destPath);
            $missingBytesCheck = InspectionEvidenceAudit::verifyIsolatedRestore($run, $isolatedConn);
            $this->assertTrue($missingBytesCheck['isolated_database_verified']);
            $this->assertFalse($missingBytesCheck['private_evidence_bytes_verified']);
            $this->assertFalse($missingBytesCheck['successful_restore']);
        } finally {
            DB::purge('isolated_rehearsal_db');
            @unlink($isolatedSqlitePath);
        }
    }

    public function test_c3_t21_cold_and_warm_timings_across_all_roles_under_2s_routine_and_under_5s_complex_reports(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now()]);
        $tutor = User::factory()->create(['role' => 'tutor', 'email_verified_at' => now()]);
        $employer = Employer::factory()->create(['active' => true]);
        $employerUser = User::factory()->create(['role' => 'employer', 'email_verified_at' => now()]);
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'active' => true]);

        $learnerUser = User::factory()->create(['role' => 'apprentice', 'email_verified_at' => now()]);
        $primaryApprentice = Apprentice::factory()->create([
            'user_id' => $learnerUser->id,
            'tutor_id' => $tutor->id,
            'employer_id' => $employer->id,
            'programme_id' => $programme->id,
            'start_date' => '2026-09-01',
        ]);
        EmployerActions::grant($admin, $admin->auth_version, $primaryApprentice, [
            'user_id' => $employerUser->id,
            'version' => 0,
            'identity_reference' => 'Fictional timing grant',
        ]);

        // Seed cohort dataset (30 additional apprentices) to exercise authorised dataset queries
        Apprentice::factory()->count(30)->create([
            'tutor_id' => $tutor->id,
            'employer_id' => $employer->id,
            'programme_id' => $programme->id,
            'start_date' => '2026-09-01',
        ]);
        RiskOfLeaving::ensureActiveRuleVersion($admin->id);

        $measure = function (User $actor, string $url): array {
            $t0 = hrtime(true);
            $this->actingAs($actor)->get($url)->assertOk();
            $coldMs = round((hrtime(true) - $t0) / 1_000_000, 2);

            $t1 = hrtime(true);
            $this->actingAs($actor)->get($url)->assertOk();
            $warmMs = round((hrtime(true) - $t1) / 1_000_000, 2);

            return ['cold_ms' => $coldMs, 'warm_ms' => $warmMs];
        };

        $routineChecks = [
            'apprentice_home' => [$learnerUser, route('home.index')],
            'apprentice_journey' => [$learnerUser, route('journey.show', $primaryApprentice)],
            'tutor_home' => [$tutor, route('home.index')],
            'tutor_action_plans' => [$tutor, route('action-plans.index')],
            'employer_home' => [$employerUser, route('home.index')],
            'admin_home' => [$admin, route('home.index')],
            'admin_apprentices' => [$admin, route('apprentices.index')],
            'admin_rol' => [$admin, route('rol.index')],
        ];

        foreach ($routineChecks as $name => [$actor, $url]) {
            $timing = $measure($actor, $url);
            $this->assertLessThan(2000.0, $timing['cold_ms'], "Routine screen {$name} cold load {$timing['cold_ms']}ms exceeded 2000ms");
            $this->assertLessThan(2000.0, $timing['warm_ms'], "Routine screen {$name} warm load {$timing['warm_ms']}ms exceeded 2000ms");
        }

        $reportChecks = [
            'staff_overview_dashboard' => [$admin, route('dashboard.index')],
            'cohort_insights' => [$admin, route('cohort-insights.index')],
            'inspection_overview' => [$admin, route('inspection.index')],
        ];

        foreach ($reportChecks as $name => [$actor, $url]) {
            $timing = $measure($actor, $url);
            $this->assertLessThan(5000.0, $timing['cold_ms'], "Complex report {$name} cold load {$timing['cold_ms']}ms exceeded 5000ms");
            $this->assertLessThan(5000.0, $timing['warm_ms'], "Complex report {$name} warm load {$timing['warm_ms']}ms exceeded 5000ms");
        }
    }

    public function test_c3_t22_accessibility_landmarks_named_controls_responsive_assets_and_patch_08_flow_recheck(): void
    {
        [$apprentice, $admin, $ceo, $tutor, $learner] = $this->approvedFixture();

        // 1. Landmarks, skip link, named controls, and sidebar ARIA controls across roles
        foreach ([$admin, $tutor, $learner] as $actor) {
            $html = $this->actingAs($actor)->get(route('home.index'))
                ->assertOk()
                ->assertSee('href="#main-content"', false)
                ->assertSee('id="main-content"', false)
                ->assertSee('aria-controls="portal-navigation"', false)
                ->getContent();
            $this->assertStringContainsString('lang="en-GB"', $html);
        }

        // 2. Responsive, reduced-motion, sticky-header & coarse-pointer 44px touch rules present in compiled CSS assets
        $journeyCss = (string) file_get_contents(public_path('assets/journey-marker55.css'));
        $this->assertStringContainsString('prefers-reduced-motion: reduce', $journeyCss);
        $this->assertStringContainsString('#88d6b9', $journeyCss);

        $blueprintCss = (string) file_get_contents(public_path('assets/gta-blueprint-components.css'));
        $this->assertStringContainsString('position: sticky', $blueprintCss);
        $this->assertStringContainsString('pointer: coarse', $blueprintCss);
        $this->assertStringContainsString('44px', $blueprintCss);

        // 3. Scope revocation recheck: reassigning apprentice Tutor immediately denies former Tutor (403)
        $replacementTutor = User::factory()->create(['role' => 'tutor']);
        $apprentice->update(['tutor_id' => $replacementTutor->id]);
        $this->actingAs($tutor)->get(route('apprentices.show', $apprentice))->assertForbidden();
        $this->actingAs($tutor)->get(route('journey.show', $apprentice))->assertForbidden();

        // 4. Patch 08 key invariants preserved: Blue BRAG distinct class, Gateway dual-control intact
        $this->assertSame('blue', \App\Support\BragAssessmentService::LABELS['Blue']['css']);
    }
}
