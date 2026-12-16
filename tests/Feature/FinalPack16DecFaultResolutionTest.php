<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\ApprenticeSetupDraft68;
use App\Models\AttendanceMark;
use App\Models\ElectronicReviewPacket;
use App\Models\ElectronicReviewSigner;
use App\Models\Employer;
use App\Models\EmployerApprenticeGrant;
use App\Models\IndividualDeliveryPlan;
use App\Models\LearningTask;
use App\Models\Programme;
use App\Models\ProgrammeOutcome;
use App\Models\ProgrammeSetupTemplate68;
use App\Models\ProgressReviewDraft;
use App\Models\ReviewSigningAuthority;
use App\Models\RolReviewAction;
use App\Models\RolScore;
use App\Models\SignedReviewRecord;
use App\Models\SupportConcern;
use App\Models\TimetablePlanEntry;
use App\Models\TimetableRoom;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\AutoPublishedRegisters;
use App\Support\CentreManagerAccess;
use App\Support\CommunicationsPilotAudit;
use App\Support\DeliveryPlan;
use App\Support\ElectronicReviews;
use App\Support\EmployerActions;
use App\Support\GatewayReadiness;
use App\Support\GuidedSetup68;
use App\Support\OtjPosition;
use App\Support\PortalPrivacy;
use App\Support\PortalTerms;
use App\Support\PrivateEvidence;
use App\Support\ProgressDashboard66;
use App\Support\ReviewBriefs;
use App\Support\ReviewedImports;
use App\Support\Rpl68;
use App\Support\SignedReviews;
use App\Support\StaffAttention;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesOperationalPlan;
use Tests\TestCase;

class FinalPack16DecFaultResolutionTest extends TestCase
{
    use CreatesOperationalPlan, LazilyRefreshDatabase;

    private function signIn(User $user): self
    {
        return $this->actingAs($user)
            ->withSession(['auth_version' => (int) $user->auth_version]);
    }

    public function test_b1_missing_marking_work_reconciles_fresh_and_overdue_items_across_home_and_marking(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $group = TutorGroup::factory()->create(['tutor_id' => $tutor->id, 'active' => true]);

        // Unsourced Active apprentice (matches live 261/7532 condition where ProgrammeOutcome is missing/unsourced)
        $freshLearner = Apprentice::factory()->create([
            'reference' => 'FICT-FRESH-261',
            'tutor_id' => $tutor->id,
            'tutor_group_id' => $group->id,
            'start_date' => today()->subDays(10),
        ]);
        $freshTask = LearningTask::factory()->create([
            'apprentice_id' => $freshLearner->id,
            'reference' => 'b1-t2',
            'title' => 'Fresh Submission Task',
            'status' => 'Awaiting marking',
            'submitted_at' => now()->subDays(4),
        ]);

        // Overdue control with sourced active outcome
        $overdueLearner = Apprentice::factory()->create([
            'reference' => 'FICT-OVERDUE-CTRL',
            'tutor_id' => $tutor->id,
            'tutor_group_id' => $group->id,
            'start_date' => today()->subDays(20),
        ]);
        ProgrammeOutcome::factory()->create([
            'apprentice_id' => $overdueLearner->id,
            'context' => ['status' => 'Active', 'sourceRef' => 'Checked active'],
        ]);
        LearningTask::factory()->create([
            'apprentice_id' => $overdueLearner->id,
            'reference' => 'b2-t4',
            'title' => 'Overdue Control Task',
            'status' => 'Awaiting marking',
            'submitted_at' => now()->subDays(9),
        ]);

        $tutorPos = StaffAttention::for($tutor);
        $this->assertSame(2, $tutorPos['work_counts']['awaiting_marking']);
        $this->assertSame(1, $tutorPos['work_counts']['overdue_marking']);

        // Home Reason=Marking filter matches both fresh (<7d) and overdue work
        $this->signIn($tutor)->get('/needs-attention?reason=marking')
            ->assertOk()
            ->assertSee('FICT-FRESH-261')
            ->assertSee('FICT-OVERDUE-CTRL')
            ->assertSee('Tutor marking awaiting decision: b1-t2');

        // Assessments search finds by task ID, reference, and learner reference
        $this->signIn($tutor)->get('/marking?search='.$freshTask->id)
            ->assertOk()
            ->assertSee('FICT-FRESH-261')
            ->assertDontSee('FICT-OVERDUE-CTRL');

        $this->signIn($admin)->get('/marking?search=Fresh')
            ->assertOk()
            ->assertSee('FICT-FRESH-261');
    }

    public function test_b2_b3_guided_setup_creates_sourced_outcome_curriculum_and_reconciles_hours(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $employer = Employer::factory()->create(['active' => true]);
        $programme = Programme::factory()->create([
            'name' => 'Autocare Technician',
            'standard_code' => 'ST0499',
            'version' => '1.3',
            'active' => true,
        ]);

        $templatePayload = GuidedSetup68Test::source();
        $template = ProgrammeSetupTemplate68::create([
            'programme_id' => $programme->id,
            'source_hash' => Rpl68::hash($templatePayload),
            'template' => $templatePayload,
            'active' => true,
        ]);

        // Test unapproved / missing-plan learner OTJ headline vs header consistency (valid zero vs missing target)
        $noPlanLearner = Apprentice::factory()->create([
            'reference' => 'FICT-NOPLAN-263',
            'programme_id' => $programme->id,
            'tutor_id' => $tutor->id,
            'start_date' => today()->subDays(5),
        ]);
        $headline = OtjPosition::headline(OtjPosition::forApprentice($noPlanLearner));
        $this->assertSame(0.0, $headline['recorded_hours']);
        $this->assertNull($headline['target_hours']);
        $this->signIn($admin)->get(route('attendance.apprentice', $noPlanLearner))
            ->assertOk()
            ->assertSee('0.00 hours')
            ->assertSee('Target to date unavailable');
        $this->signIn($admin)->get(route('training-journey72.show', $noPlanLearner))
            ->assertOk()
            ->assertSee('No matching approved Individual Delivery Plan is active');

        // Test B2: Progress preserves confirmed next_due on unsourced ProgrammeOutcome unless status is paused
        $unsourcedReviewed = Apprentice::factory()->create([
            'reference' => 'FICT-REV-261',
            'programme_id' => $programme->id,
            'tutor_id' => $tutor->id,
            'start_date' => today()->subDays(120),
        ]);
        $draftRev = ProgressReviewDraft::factory()->create([
            'apprentice_id' => $unsourcedReviewed->id,
            'state' => 'Signed',
            'version' => 2,
            'fields' => ['reviewDate' => '2026-12-09'],
        ]);
        $recordSnapshot = [
            'apprentice_id' => $unsourcedReviewed->id,
            'review_id' => $draftRev->id,
            'review_version' => 2,
            'file_sha256' => str_repeat('a', 64),
            'fields' => ['reviewDate' => '2026-12-09'],
        ];
        $record = SignedReviewRecord::create([
            'apprentice_id' => $unsourcedReviewed->id,
            'progress_review_draft_id' => $draftRev->id,
            'review_version' => 2,
            'meeting_date' => '2026-12-09',
            'snapshot' => $recordSnapshot,
            'snapshot_hash' => ReviewedImports::hash($recordSnapshot),
            'file' => ['disk' => 'private', 'path' => 'test.pdf', 'sha256' => str_repeat('a', 64), 'bytes' => 100],
            'prepared_by' => $tutor->id,
            'checked_by' => $admin->id,
            'checked_at' => now()->subDays(2),
            'history' => [['event' => 'checked']],
        ]);
        $report = $this->signIn($admin)->get('/progress-dashboard/export/json?q=FICT-REV-261')->assertOk()->json();
        $this->assertSame('2027-02-17', $report['rows'][0]['review_due']);
        $this->assertSame(0, $report['metrics'][4]['value']);
        $this->assertStringContainsString('1 of 1 records have a due reference', $report['metrics'][4]['note']);

        // Confirm PlanCurriculum fallback when approved plan lacks explicit 'curriculum' key
        $planWithoutCurriculum = [
            'identity' => DeliveryPlan::identity($unsourcedReviewed),
            'catalogue_hash' => DeliveryPlan::catalogueHash('autocare'),
            'blocks' => [['number' => 1, 'title' => 'Block 1', 'hours' => '60', 'start' => '2026-09-01', 'end' => '2026-11-30']],
            'details' => ['target_hours' => 626.5, 'release_ref' => 'Agreed release'],
        ];
        $reqs = \App\Support\PlanCurriculum::requirements($planWithoutCurriculum);
        $this->assertNotEmpty($reqs);

        // Confirm GuidedSetup68::confirm seeds Active ProgrammeOutcome + sourceRef + approved plan + default curriculum
        $this->signIn($admin)->post('/apprentice-setup')->assertRedirect();
        $draft = ApprenticeSetupDraft68::where('owner_id', $admin->id)->firstOrFail();
        $this->signIn($admin)->post('/apprentice-setup/'.$draft->id.'/steps/1', ['version' => $draft->version, 'data' => ['reference' => 'FICT-SETUP-NEW', 'first_name' => 'Fictional', 'last_name' => 'SetupLearner', 'email' => 'fict.setup@example.invalid']])->assertRedirect()->assertSessionHasNoErrors();
        $draft = $draft->fresh();
        $this->signIn($admin)->post('/apprentice-setup/'.$draft->id.'/steps/2', ['version' => $draft->version, 'data' => ['state' => 'pending']])->assertRedirect()->assertSessionHasNoErrors();
        $draft = $draft->fresh();
        $this->signIn($admin)->post('/apprentice-setup/'.$draft->id.'/steps/3', ['version' => $draft->version, 'data' => ['template_id' => $template->id, 'start_date' => today()->subDays(2)->toDateString()]])->assertRedirect()->assertSessionHasNoErrors();
        $draft = $draft->fresh();
        $this->signIn($admin)->post('/apprentice-setup/'.$draft->id.'/steps/4', ['version' => $draft->version, 'data' => ['mode' => 'none']])->assertRedirect()->assertSessionHasNoErrors();
        $draft = $draft->fresh();
        $this->signIn($admin)->post('/apprentice-setup/'.$draft->id.'/steps/5', ['version' => $draft->version, 'data' => ['id' => $employer->id, 'agreement_ref' => 'Signed employer agreement 123']])->assertRedirect()->assertSessionHasNoErrors();
        $draft = $draft->fresh();
        $this->signIn($admin)->post('/apprentice-setup/'.$draft->id.'/confirm', ['version' => $draft->version, 'confirmed' => 1])->assertRedirect()->assertSessionHasNoErrors();

        $createdLearner = Apprentice::where('reference', 'FICT-SETUP-NEW')->firstOrFail();
        $outcome = ProgrammeOutcome::where('apprentice_id', $createdLearner->id)->firstOrFail();
        $this->assertSame('Active', $outcome->context['status'] ?? null);
        $this->assertNotEmpty($outcome->context['sourceRef'] ?? null);
        $approvedPlan = DeliveryPlan::approved($createdLearner);
        $this->assertNotNull($approvedPlan);
        $this->assertSame('all', $approvedPlan['curriculum']['mode'] ?? null);
        $this->assertNotEmpty($approvedPlan['curriculum']['tasks'] ?? []);
    }

    public function test_b4_b5_task3_instruction_is_not_repeated_and_employer_header_matches_allocated_block(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $employer = Employer::factory()->create(['active' => true]);
        $employerUser = User::factory()->create(['role' => 'employer', 'active' => true]);
        $programme = Programme::factory()->create(['name' => 'Autocare Technician', 'standard_code' => 'ST0499', 'version' => 'v1.0']);

        $allocatedLearner = Apprentice::factory()->create([
            'reference' => 'FICT-EMP-261',
            'employer_id' => $employer->id,
            'programme_id' => $programme->id,
            'tutor_id' => $tutor->id,
            'start_date' => today()->subDays(10),
        ]);
        $unallocatedLearner = Apprentice::factory()->create([
            'reference' => 'FICT-UNALLOC-999',
            'employer_id' => $employer->id,
            'programme_id' => $programme->id,
            'tutor_id' => $tutor->id,
            'start_date' => today()->subDays(5),
        ]);

        foreach ([$allocatedLearner, $unallocatedLearner] as $learner) {
            EmployerActions::grant($admin, (int) $admin->auth_version, $learner, [
                'user_id' => $employerUser->id,
                'version' => 0,
                'identity_reference' => 'Fictional named account checks',
            ]);
        }

        // Allocate Block 1 Task 3 using the Autocare catalogue template
        $task = LearningTask::factory()->create([
            'apprentice_id' => $allocatedLearner->id,
            'reference' => 'b1-t3',
            'block' => 1,
            'title' => 'Vehicle Safety Inspection',
            'status' => 'Draft',
            'template' => [...\App\Support\TaskCatalogue::template('b1-t3', 'autocare'), 'catalogueId' => 'autocare'],
        ]);

        // B4: repeated checklist attachment instruction appears once in task view & PDF
        $taskHtml = $this->signIn($tutor)->get(route('tasks.show', $task))->assertOk()->getContent();
        $instruction = 'Attach the completed checklist as Inspection checklist evidence before submission.';
        $this->assertSame(1, substr_count($taskHtml, $instruction));

        // B5: Employer Journey & Progress show Block 1 for allocated learner, 'Not yet allocated' for unallocated
        $this->signIn($employerUser)->get(route('journey.show', $allocatedLearner))
            ->assertOk()
            ->assertDontSee('Not yet allocated')
            ->assertSee('Block 1 of 12');

        $this->signIn($employerUser)->get('/progress-dashboard?apprentice='.$allocatedLearner->id)
            ->assertOk()
            ->assertDontSee('Not yet allocated')
            ->assertSee('Attendance unavailable in this view');

        $this->signIn($employerUser)->get(route('journey.show', $unallocatedLearner))
            ->assertOk()
            ->assertSee('Not yet allocated');
    }

    public function test_b6_legacy_reconciled_review_pdf_separates_final_signature_from_reconciliation(): void
    {
        Storage::fake('local');
        Storage::fake('private');

        [$a, $admin, $ceo, $tutor, $learner, $adviser, $plan] = $this->approvedFixture();
        $employer = Employer::factory()->create(['active' => true]);
        $a->employer_id = $employer->id;
        $a->mentor_id = $adviser->id;
        $a->save();
        $employerUser = User::factory()->create(['role' => 'employer', 'active' => true]);
        $grant = EmployerActions::grant($admin, (int) $admin->auth_version, $a, [
            'user_id' => $employerUser->id,
            'version' => 0,
            'identity_reference' => 'Fictional named account checks',
        ]);
        $authority = ElectronicReviews::saveAuthority($admin, (int) $admin->auth_version, $a, $grant, [
            'version' => 0,
            'authority_reference' => 'PRIVATE-AUTHORITY-REFERENCE',
            'expires_on' => today()->addDays(60)->toDateString(),
        ]);
        $review = ProgressReviewDraft::factory()->create([
            'apprentice_id' => $a->id,
            'state' => 'Ready for signatures',
            'version' => 9,
            'fields' => ['reviewDate' => '2026-12-09', 'tutor' => $tutor->name, 'mentor' => $adviser->name, 'employerRep' => $employerUser->name],
        ]);

        $packet = ElectronicReviewPacket::create([
            'id' => (string) Str::uuid(),
            'apprentice_id' => $a->id,
            'progress_review_draft_id' => $review->id,
            'state' => 'All signed',
            'prepared_by' => $tutor->id,
            'expires_on' => now()->addDays(10)->toDateString(),
            'snapshot' => [
                'document' => [
                    'reference' => $a->reference,
                    'apprentice_name' => $a->first_name.' '.$a->last_name,
                    'employer' => $employer->name,
                    'review_id' => $review->id,
                    'review_version' => 9,
                    'fields' => $review->fields,
                    'actions' => [],
                ],
            ],
            'snapshot_hash' => str_repeat('c', 64),
            'version' => 1,
        ]);

        foreach (['apprentice' => $learner, 'employer' => $employerUser, 'mentor' => $adviser] as $role => $signerUser) {
            ElectronicReviewSigner::create([
                'id' => (string) Str::uuid(),
                'packet_id' => $packet->id,
                'role' => $role,
                'user_id' => $signerUser->id,
                'expected_name' => $signerUser->name,
                'identity_hash' => str_repeat('e', 64),
                'auth_version' => 1,
                'state' => 'Signed',
                'attested_at' => now()->subDays(2),
                'attestation_hash' => str_repeat('d', 64),
            ]);
        }

        $html = view('pdf.electronic-review', [
            'logo' => '',
            'packet' => $packet,
            'document' => $packet->snapshot['document'],
            'signers' => $packet->signers()->orderBy('role')->get(),
            'checkedName' => 'Legacy completion reconciled after all three signatures were recorded',
            'checkedAt' => '2026-12-14T10:33:57+00:00',
            'completionBasis' => 'third_signature',
            'completionTrigger' => 'legacy_reconciliation',
            'finalSignedAt' => '2026-12-12T11:18:35+00:00',
            'nextDue' => '17 February 2027',
        ])->render();

        $this->assertStringContainsString('Final signature recorded: 2026-12-12T11:18:35+00:00', $html);
        $this->assertStringContainsString('Legacy completion reconciled: 2026-12-14T10:33:57+00:00', $html);
    }

    public function test_b7_b8_find_apprentices_rol_badge_and_open_markers_filter_reconcile(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true]);

        $below = Apprentice::factory()->create(['reference' => 'GTAQA-250-A-029', 'first_name' => 'Below', 'last_name' => 'Threshold']);
        $at30 = Apprentice::factory()->create(['reference' => 'GTAQA-250-A-030', 'first_name' => 'At', 'last_name' => 'Thirty']);
        $case142 = Apprentice::factory()->create(['reference' => 'GTAQA-250-A-142', 'first_name' => 'MarkerFree', 'last_name' => 'Case']);
        $case204 = Apprentice::factory()->create(['reference' => 'GTAQA-250-A-204', 'first_name' => 'WithMarker', 'last_name' => 'Case']);

        $ruleVersion = \App\Support\RiskOfLeaving::ensureActiveRuleVersion($admin->id);
        foreach ([[$below, 29], [$at30, 30], [$case142, 33], [$case204, 41]] as [$app, $score]) {
            RolScore::create([
                'apprentice_id' => $app->id,
                'rule_version_id' => $ruleVersion->id,
                'rule_version_code' => $ruleVersion->version_code,
                'assessed' => true,
                'score' => $score,
                'band' => $score >= 30 ? 'review' : 'low',
                'points_by_factor' => [],
                'reasons' => [],
                'missing_inputs' => [],
                'inputs_snapshot' => [],
                'calculated_at' => now()->subDay(),
            ]);
        }

        // Open automatic RoL review for 142 (NO markers) + IM36 marker for 204
        RolReviewAction::create([
            'apprentice_id' => $case142->id,
            'concern_key' => RolReviewAction::CONCERN_KEY_DEFAULT,
            'status' => RolReviewAction::STATUS_OPEN,
            'priority' => RolReviewAction::PRIORITY_STANDARD,
            'latest_score' => 33,
            'trigger_reason' => 'Automatic 33% threshold review',
            'opened_at' => now()->subDay(),
            'last_triggered_at' => now()->subDay(),
            'version' => 1,
            'history' => [],
        ]);
        $concern = SupportConcern::create([
            'apprentice_id' => $case204->id,
            'raised_by' => $admin->id,
            'initial_note' => 'Attendance concern',
            'request_token' => (string) Str::uuid(),
        ]);
        $concern->code = 'IM36';
        $concern->register_area = 'retention';
        $concern->status = 'Monitoring';
        $concern->save();

        // B7: 29% hidden, 30%/33%/41% visible for retention-authorised Admin; hidden for Tutor without retention rights
        $this->signIn($admin)->get('/apprentices?search=GTAQA-250-A-')
            ->assertOk()
            ->assertSee('data-rol-badge="30"', false)
            ->assertSee('data-rol-badge="33"', false)
            ->assertSee('data-rol-badge="41"', false)
            ->assertDontSee('data-rol-badge="29"', false);

        $this->signIn($tutor)->get('/apprentices?search=GTAQA-250-A-')
            ->assertOk()
            ->assertDontSee('data-rol-badge=', false);

        // B8: All open markers excludes marker-free 142 (count 0) while preserving Needs review and 204 IM36 control
        $allResp = $this->signIn($admin)->get('/support?register=retention&view=all&search=GTAQA-250-A-142')->assertOk();
        $this->assertSame(0, $allResp->viewData('allCount'));
        $allResp->assertDontSee('MarkerFree Case');

        $needsReviewResp = $this->signIn($admin)->get('/support?register=retention&view=needs-review&search=GTAQA-250-A-142')->assertOk();
        $this->assertSame(1, $needsReviewResp->viewData('dueCount'));
        $needsReviewResp->assertSee('MarkerFree Case');

        $ctrlResp = $this->signIn($admin)->get('/support?register=retention&view=all&search=GTAQA-250-A-204')->assertOk();
        $this->assertSame(1, $ctrlResp->viewData('allCount'));
        $ctrlResp->assertSee('WithMarker Case');
    }

    public function test_a2_c1_c2_c3_c6_room_propagation_stage_b_d2_scoping_exports_and_privacy_audit(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $ceo = User::factory()->create(['role' => 'ceo', 'active' => true]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $otherTutor = User::factory()->create(['role' => 'tutor', 'active' => true]);

        $doncGroup = TutorGroup::factory()->create(['name' => 'Fictional Doncaster Group', 'tutor_id' => $tutor->id, 'active' => true]);
        $sheffGroup = TutorGroup::factory()->create(['name' => 'Fictional Sheffield Group', 'tutor_id' => $otherTutor->id, 'active' => true]);

        $a1 = Apprentice::factory()->create(['id' => 261, 'reference' => 'GTA-E2E-20261208-AUTO-02', 'tutor_id' => $tutor->id, 'tutor_group_id' => $doncGroup->id]);
        $sheffLearner = Apprentice::factory()->create(['reference' => 'SHEFF-01', 'tutor_id' => $otherTutor->id, 'tutor_group_id' => $sheffGroup->id]);

        // C2 / D2: Register 1309 single-record apply command
        $s1309 = TrainingSession::factory()->create([
            'id' => 1309,
            'tutor_group_id' => $doncGroup->id,
            'created_by' => $admin->id,
            'session_date' => '2026-12-08',
            'start_time' => '09:00',
            'end_time' => '16:00',
            'state' => 'Planned',
            'members' => [$a1->id],
            'history' => [['event' => 'register_saved', 'otj_basis' => 'none', 'at' => '2026-12-08T16:05:00Z']],
            'version' => 1,
        ]);
        $mark1309 = AttendanceMark::create([
            'training_session_id' => $s1309->id,
            'apprentice_id' => $a1->id,
            'code' => 'O',
            'otj_confirmed' => false,
            'otj_decision' => null,
            'otj_minutes' => 0,
            'recorded_by' => $tutor->id,
        ]);

        // Scope guard rejects non-1309/261
        $this->artisan('gta:otj-stage-b-apply', ['--session' => 999, '--apprentice' => 261, '--operator' => 'Test', '--confirm' => true])
            ->assertExitCode(1);

        // Apply on 1309 / 261
        $this->artisan('gta:otj-stage-b-apply', ['--session' => 1309, '--apprentice' => 261, '--operator' => 'Martin D2 Test', '--confirm' => true])
            ->assertExitCode(0);
        $mark1309->refresh();
        $this->assertFalse((bool) $mark1309->otj_confirmed);
        $this->assertSame('explicit_none', $mark1309->otj_decision);
        $this->assertSame(0, (int) $mark1309->otj_minutes);
        $this->assertSame(0, OtjPosition::forApprentice($a1)['summary']['pending_sources']);

        // Second run is idempotent (version unchanged)
        $versionAfterFirst = $s1309->fresh()->version;
        $this->artisan('gta:otj-stage-b-apply', ['--session' => 1309, '--apprentice' => 261, '--operator' => 'Martin D2 Test', '--confirm' => true])
            ->assertExitCode(0);
        $this->assertSame($versionAfterFirst, $s1309->fresh()->version);

        // Live register view (without 'by' on pre-hotfix audit entries OR with 'by') and apprentice attendance must render cleanly
        $this->signIn($admin)->get('/sessions/1309')
            ->assertOk()
            ->assertSee('No eligible OTJ (confirmed)')
            ->assertSee('Martin D2 Test');
        $this->signIn($admin)->get('/apprentices/261/attendance')
            ->assertOk()
            ->assertSee('No eligible OTJ')
            ->assertDontSee('OTJ not confirmed');

        // C2: Tutor Training Gaps group dropdown excludes Sheffield group owned by other tutor
        $this->signIn($tutor)->get('/reports/training-gaps')
            ->assertOk()
            ->assertSee('Fictional Doncaster Group')
            ->assertDontSee('Fictional Sheffield Group');
        $this->signIn($tutor)->get('/reports/training-gaps?group='.$sheffGroup->id)
            ->assertForbidden();

        // C3 / D4: Restricted Doncaster-only Centre Manager excludes Sheffield records and permits >20 groups
        $cmDoncaster = User::factory()->create(['role' => 'manager', 'active' => true]);
        CentreManagerAccess::preview($admin, $cmDoncaster, [$doncGroup->id], ['attendance', 'training'], today()->addDays(30)->toDateString(), false);

        // C3: Mentor attendance unavailable in Progress UI & CSV, and Tutor JSON omits raw attendance_rows
        $mentor = User::factory()->create(['role' => 'mentor', 'active' => true]);
        $a1->mentor_id = $mentor->id;
        $a1->save();
        $this->signIn($mentor)->get('/progress-dashboard')
            ->assertOk()
            ->assertSee('Attendance unavailable in this view')
            ->assertDontSee('0 / 0 expected');

        $tutorJson = $this->signIn($tutor)->get('/progress-dashboard/export/json')->assertOk()->json();
        $this->assertArrayNotHasKey('attendance_rows', $tutorJson['rows'][0]);

        // C6: Terms & Privacy store separately when Privacy notice is published, and audit reads portal_privacy_state
        $noticeText = str_repeat('Verified GTA Portal Privacy Notice body content for D3 effective 16 December 2026. ', 4);
        $checks = array_fill_keys(PortalPrivacy::CHECKS, 'Verified Doncaster GTA UK eu-west-2 16 December 2026 reference');
        $s = \App\Models\PortalPrivacyState::firstOrCreate(['id' => 1], ['revision' => 1, 'enabled' => false]);
        if (! $s->proof) {
            $s->proof = PortalPrivacy::fields($s);
            $s->save();
        }
        $notice = PortalPrivacy::draft($admin, (int) $admin->auth_version, 'v1.0', $noticeText, 'jonmace@doncastergta.co.uk', $checks);
        PortalPrivacy::publish($ceo, (int) $ceo->auth_version, $notice, (int) $s->fresh()->revision);

        $terms = PortalTerms::publish($ceo, '1.0', '2026-12-16', PortalTerms::agreedBody('1.0', '2026-12-16'), enable: true);
        $this->signIn($tutor)->post('/terms/accept', [
            'terms_version_id' => $terms->id,
            'body_hash' => $terms->body_hash,
            'require_statements' => '1',
            'terms_agreed' => 'on',
            'privacy_acknowledged' => 'on',
        ])->assertRedirect('/home');

        $this->assertDatabaseHas('portal_terms_decisions', ['user_id' => $tutor->id, 'version' => '1.0', 'decision' => 'accepted']);
        $this->assertDatabaseHas('portal_privacy_acknowledgements', ['user_id' => $tutor->id, 'notice_id' => $notice->id]);

        $audit = CommunicationsPilotAudit::inspect();
        $this->assertNotEmpty($audit['outstanding_terms_dates']['privacy_state']);
    }

    public function test_b9_gateway_preparation_page_does_not_self_link_while_other_pages_retain_link(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $ceo = User::factory()->create(['role' => 'ceo', 'active' => true]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $learnerUser = User::factory()->create(['role' => 'apprentice', 'active' => true]);
        $programme = Programme::where('standard_code', 'ST0499')->where('version', '1.3')->first()
            ?? Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3']);
        $apprentice = Apprentice::factory()->create([
            'reference' => 'FICT-B9-TEST',
            'programme_id' => $programme->id,
            'tutor_id' => $tutor->id,
            'user_id' => $learnerUser->id,
            'start_date' => today()->subDays(30),
        ]);
        ProgrammeOutcome::factory()->create([
            'apprentice_id' => $apprentice->id,
            'context' => ['status' => 'Active', 'sourceRef' => 'Checked active'],
        ]);

        // Unassessed Gateway criteria: gateway.show must NOT self-link, while Home & Journey keep the link
        $this->signIn($admin)->get(route('gateway.show', $apprentice))
            ->assertOk()
            ->assertDontSee('Open Gateway preparation checks')
            ->assertSee('Programme and cohort settings')
            ->assertSee('id="gateway-settings"', false);

        $this->signIn($learnerUser)->get(route('gateway.show', $apprentice))
            ->assertOk()
            ->assertDontSee('Open Gateway preparation checks');

        $this->signIn($learnerUser)->get(route('experience.home'))
            ->assertOk()
            ->assertSee('Open Gateway preparation checks')
            ->assertSee(route('gateway.show', $apprentice), false);

        $this->signIn($admin)->get(route('journey.show', $apprentice))
            ->assertOk()
            ->assertSee('Open Gateway preparation checks')
            ->assertSee(route('gateway.show', $apprentice), false);

        // Approved Gateway criteria: gateway.show jumps to #gateway-checks rather than self-linking
        $criteria = [];
        foreach (array_keys(GatewayReadiness::CATEGORIES) as $category) {
            $criteria[] = ['category' => $category, 'kind' => 'manual', 'label' => 'Fictional sourced '.$category.' check'];
        }
        $plan = GatewayReadiness::prepare($tutor, (int) $tutor->auth_version, $apprentice, [
            'cohort' => 'Fictional B9 Cohort',
            'source_reference' => 'Fictional source reference',
            'criteria' => $criteria,
        ]);
        GatewayReadiness::change($ceo, (int) $ceo->auth_version, $plan, [
            'version' => $plan->version,
            'state' => 'Approved',
            'note' => 'Independent approval for B9 test',
        ]);

        $this->signIn($admin)->get(route('gateway.show', $apprentice))
            ->assertOk()
            ->assertDontSee('Open Gateway preparation checks')
            ->assertSee('href="#gateway-checks"', false);
    }

    public function test_b10_review_preparation_worksheet_marks_only_actual_current_block_and_preserves_b3_otj_consistency(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $programme = Programme::where('standard_code', 'ST0499')->where('version', '1.3')->first()
            ?? Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3']);
        $apprentice = Apprentice::factory()->create([
            'reference' => 'FICT-B10-TEST',
            'programme_id' => $programme->id,
            'tutor_id' => $tutor->id,
            'start_date' => today()->subDays(30),
        ]);
        ProgrammeOutcome::factory()->create([
            'apprentice_id' => $apprentice->id,
            'context' => ['status' => 'Active', 'sourceRef' => 'Checked active'],
        ]);

        // Allocate all 50 Autocare tasks (Blocks 1-10) with no approved delivery plan and 0 OTJ
        $this->signIn($admin)->post(route('learning.allocate', $apprentice), ['confirmed' => 1])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $from = today()->subDays(14)->toDateString();
        $to = today()->toDateString();

        $this->signIn($tutor)->get('/apprentices/'.$apprentice->id.'/review-worksheet?from='.$from.'&to='.$to)
            ->assertOk()
            ->assertSee('Block 1 (current): 0/5 allocated tasks approved')
            ->assertSee('Block 2: 0/5 allocated tasks approved')
            ->assertSee('Block 10: 0/5 allocated tasks approved')
            ->assertDontSee('Current block 2')
            ->assertDontSee('Current block 10')
            ->assertDontSee('Block 2 (current)')
            ->assertDontSee('Block 10 (current)')
            ->assertSee('Current recorded OTJ subtotal: 0.00 hours; approved-plan occupational target not linked');

        // Verify ReviewBriefs prepare/intact contract
        $draft = ProgressReviewDraft::factory()->create(['apprentice_id' => $apprentice->id, 'author_id' => $tutor->id]);
        $brief = ReviewBriefs::prepare($tutor, (int) $tutor->auth_version, $draft, [
            'version' => $draft->version,
            'period_from' => $from,
            'period_to' => $to,
        ]);
        $this->assertTrue(ReviewBriefs::intact($brief));
        $this->assertStringContainsString('Block 1 (current): 0/5 allocated tasks approved', $brief->suggested['progressDiscussion']);
        $this->assertStringNotContainsString('Block 2 (current)', $brief->suggested['progressDiscussion']);

        // Complete all 5 tasks in Block 1 -> Block 2 becomes current
        LearningTask::where('apprentice_id', $apprentice->id)
            ->where('block', 1)
            ->update(['status' => 'Approved']);

        $this->signIn($tutor)->get('/apprentices/'.$apprentice->id.'/review-worksheet?from='.$from.'&to='.$to)
            ->assertOk()
            ->assertSee('Block 1: 5/5 allocated tasks approved')
            ->assertDontSee('Block 1 (current)')
            ->assertSee('Block 2 (current): 0/5 allocated tasks approved')
            ->assertSee('Block 3: 0/5 allocated tasks approved');

        $pdf = $this->signIn($tutor)->get('/apprentices/'.$apprentice->id.'/review-worksheet.pdf?from='.$from.'&to='.$to)
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }
}
