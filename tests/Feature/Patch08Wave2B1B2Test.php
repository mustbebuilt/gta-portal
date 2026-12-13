<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\ApprenticeSetupDraft68;
use App\Models\AttendanceMark;
use App\Models\DeliveryPlanQualitySample;
use App\Models\Employer;
use App\Models\EmployerApprenticeGrant;
use App\Models\IndividualDeliveryPlan;
use App\Models\LearningBlockControl;
use App\Models\LearningTask;
use App\Models\Programme;
use App\Models\ProgrammeSetupTemplate68;
use App\Models\ProgressReviewDraft;
use App\Models\RegisterTrainingRecord;
use App\Models\RolReviewAction;
use App\Models\ScheduledEmployerTransfer;
use App\Models\SignedReviewRecord;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Models\User;
use App\Models\WeeklyRetentionReminder;
use App\Support\ApprenticeIntakes;
use App\Support\AttendanceMath;
use App\Support\DeliveryPlan;
use App\Support\EmployerActions;
use App\Support\EmployerTransferService;
use App\Support\GuidedSetup68;
use App\Support\OtjPosition;
use App\Support\RegisterFollowup;
use App\Support\RegisterTraining;
use App\Support\ReviewSnapshot;
use App\Support\Rpl68;
use App\Support\StaffHandover;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesOperationalPlan;
use Tests\TestCase;

class Patch08Wave2B1B2Test extends TestCase
{
    use CreatesOperationalPlan, LazilyRefreshDatabase;

    private function createProgrammeAndTemplate(string $code = 'ST0499'): array
    {
        $programme = Programme::firstOrCreate(
            ['standard_code' => $code, 'version' => '1.3'],
            ['name' => 'Autocare Technician Level 2', 'level' => 2, 'active' => true]
        );
        $data = json_decode(
            file_get_contents(resource_path('data/setup68-templates/ST0499_v1.3_autocare.json')),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $template = ProgrammeSetupTemplate68::firstOrCreate(
            ['programme_id' => $programme->id],
            [
                'template' => $data,
                'source_hash' => Rpl68::hash($data),
                'active' => true,
            ]
        );

        return [$programme, $template];
    }

    private function createDraftReadyForConfirmation(User $admin, Employer $employer, User $tutor): ApprenticeSetupDraft68
    {
        [$programme, $template] = $this->createProgrammeAndTemplate();
        $group = TutorGroup::factory()->create(['programme_id' => $programme->id, 'tutor_id' => $tutor->id]);

        $this->actingAs($admin)->post(route('setup68.create'))->assertRedirect();
        $draft = ApprenticeSetupDraft68::where('owner_id', $admin->id)->latest('id')->firstOrFail();

        $this->actingAs($admin)->post(route('setup68.save', [$draft, 1]), [
            'version' => $draft->version,
            'data' => [
                'reference' => 'FICT-W2-'.Str::upper(Str::random(5)),
                'first_name' => 'Jordan',
                'last_name' => 'Fictional',
                'email' => 'jordan.w2.'.Str::lower(Str::random(5)).'@example.test',
            ],
        ])->assertSessionHasNoErrors();
        $draft = $draft->fresh();

        $this->actingAs($admin)->post(route('setup68.save', [$draft, 2]), [
            'version' => $draft->version,
            'data' => ['state' => 'none'],
        ])->assertSessionHasNoErrors();
        $draft = $draft->fresh();

        $this->actingAs($admin)->post(route('setup68.save', [$draft, 3]), [
            'version' => $draft->version,
            'data' => [
                'template_id' => $template->id,
                'start_date' => '2026-10-01',
                'tutor_id' => $tutor->id,
                'tutor_group_id' => $group->id,
            ],
        ])->assertSessionHasNoErrors();
        $draft = $draft->fresh();

        $this->actingAs($admin)->post(route('setup68.save', [$draft, 4]), [
            'version' => $draft->version,
            'action' => 'none',
        ])->assertSessionHasNoErrors();
        $draft = $draft->fresh();

        $this->actingAs($admin)->post(route('setup68.save', [$draft, 5]), [
            'version' => $draft->version,
            'data' => [
                'id' => $employer->id,
                'agreement_ref' => 'AGREE-W2-16',
                'agreement_verified' => 1,
            ],
        ])->assertSessionHasNoErrors();

        return $draft->fresh();
    }

    public function test_t15_setup_draft_resume_edit_earlier_stage_and_duplicate_checks(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $employer = Employer::factory()->create(['reference' => 'EMP-W2-15']);
        [$programme] = $this->createProgrammeAndTemplate();
        $group = TutorGroup::factory()->create(['programme_id' => $programme->id, 'tutor_id' => $tutor->id]);

        $existing = Apprentice::factory()->create([
            'reference' => 'FICT-DUP-015',
            'email' => 'dup.learner15@example.test',
            'programme_id' => $programme->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutor->id,
            'employer_id' => $employer->id,
        ]);

        $this->actingAs($admin)->post(route('setup68.create'))->assertRedirect();
        $draft = ApprenticeSetupDraft68::where('owner_id', $admin->id)->latest('id')->firstOrFail();

        // Duplicate reference/email on step 1 must be flagged cleanly in setup review
        $this->actingAs($admin)->post(route('setup68.save', [$draft, 1]), [
            'version' => $draft->version,
            'data' => [
                'reference' => $existing->reference,
                'first_name' => 'Sam',
                'last_name' => 'Starter',
                'email' => $existing->email,
            ],
        ])->assertSessionHasNoErrors();

        $issues = GuidedSetup68::review($draft->fresh())['issues'];
        $this->assertTrue(
            collect($issues)->contains(fn (array $issue): bool => $issue['step'] === 1 && str_contains($issue['message'], $existing->reference))
        );

        // Resuming draft and editing step 1 with clean details updates version and clears duplicate issue
        $this->actingAs($admin)->post(route('setup68.save', [$draft, 1]), [
            'version' => $draft->fresh()->version,
            'data' => [
                'reference' => 'FICT-T15-EDITED',
                'first_name' => 'Sam',
                'last_name' => 'Updated',
                'email' => 'sam.updated15@example.test',
            ],
        ])->assertSessionHasNoErrors();

        $fresh = $draft->fresh();
        $this->assertSame('FICT-T15-EDITED', $fresh->payload['details']['reference']);
        $this->assertSame('Updated', $fresh->payload['details']['last_name']);
        $this->assertFalse(
            collect(GuidedSetup68::review($fresh)['issues'])->contains(fn (array $issue): bool => $issue['step'] === 1)
        );
    }

    public function test_t16_single_confirmation_rpl_zero_override_task_allocation_and_optional_quality_sample(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $ceo = User::factory()->create(['role' => 'ceo', 'active' => true, 'email_verified_at' => now()]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $employer = Employer::factory()->create(['reference' => 'EMP-W2-16']);
        $draft = $this->createDraftReadyForConfirmation($admin, $employer, $tutor);

        // Positive RPL reduction without assessment ref / adjustments must fail step 4 validation
        $reopenedDraft = ApprenticeSetupDraft68::create([
            'id' => (string) Str::uuid(),
            'owner_id' => $admin->id,
            'state' => 'Draft',
            'version' => 1,
            'payload' => $draft->payload,
            'history' => [],
        ]);
        $this->actingAs($admin)->post(route('setup68.save', [$reopenedDraft, 4]), [
            'version' => 1,
            'action' => 'record_rpl',
            'next' => 4,
            'data' => ['mode' => 'applies'],
            'reductions' => ['K1' => 15],
        ])->assertSessionHasErrors();

        // Single confirmation by one authorised staff confirms the delivery plan and allocates Block 1 tasks
        $this->actingAs($admin)->post(route('setup68.confirm', $draft), [
            'version' => $draft->version,
            'confirmed' => 1,
        ])->assertSessionHasNoErrors();

        $draft = $draft->fresh();
        $this->assertSame('Complete', $draft->state);
        $apprentice = Apprentice::findOrFail($draft->apprentice_id);

        $approvedPlan = DeliveryPlan::approved($apprentice);
        $this->assertNotNull($approvedPlan);
        $this->assertGreaterThan(0, LearningTask::where('apprentice_id', $apprentice->id)->count());
        $this->assertGreaterThan(0, LearningBlockControl::where('apprentice_id', $apprentice->id)->count());

        $planAfterConfirm = IndividualDeliveryPlan::where('apprentice_id', $apprentice->id)->latest('id')->firstOrFail();
        $originalApprovedHash = $planAfterConfirm->approved;
        $originalEndDate = $apprentice->planned_end_date?->toDateString();

        // Optional quality sampling preserves approval, dates, and allocated tasks
        $this->actingAs($ceo)->post(route('delivery.sample', $apprentice), [
            'finding' => 'satisfactory',
            'notes' => 'Fictional routine QA check passed.',
            'follow_up_action' => '',
        ])->assertSessionHasNoErrors();

        $sample = DeliveryPlanQualitySample::where('apprentice_id', $apprentice->id)->latest('id')->first();
        $this->assertNotNull($sample);
        $this->assertSame('satisfactory', $sample->finding);
        $this->assertSame($originalApprovedHash, IndividualDeliveryPlan::where('apprentice_id', $apprentice->id)->latest('id')->firstOrFail()->approved);
        $this->assertSame($originalEndDate, $apprentice->fresh()->planned_end_date?->toDateString());
    }

    public function test_t17_profile_shortcuts_and_employer_directory_states(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $contactEmail = 'contact.w2.17@example.test';
        $employer = Employer::factory()->create(['reference' => 'EMP-W2-17', 'contact_email' => $contactEmail]);
        [$programme] = $this->createProgrammeAndTemplate();
        $group = TutorGroup::factory()->create(['programme_id' => $programme->id, 'tutor_id' => $tutor->id]);

        $apprentice = Apprentice::factory()->create([
            'reference' => 'FICT-T17-01',
            'programme_id' => $programme->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutor->id,
            'employer_id' => $employer->id,
        ]);

        // 1) No employer user -> 'none'
        $stateNone = EmployerActions::directoryState($apprentice, $employer);
        $this->assertSame('none', $stateNone['state']);

        // 2) Unverified employer user matching contact_email -> 'invited'
        $empUser = User::factory()->create([
            'role' => 'employer',
            'email' => $contactEmail,
            'active' => true,
            'email_verified_at' => null,
        ]);
        $stateInvited = EmployerActions::directoryState($apprentice, $employer);
        $this->assertSame('invited', $stateInvited['state']);

        // 3) Verified employer user -> 'verified'
        $empUser->email_verified_at = now();
        $empUser->save();
        $stateVerified = EmployerActions::directoryState($apprentice, $employer);
        $this->assertSame('verified', $stateVerified['state']);

        // 4) Active EmployerApprenticeGrant -> 'assigned'
        EmployerActions::grant($admin, $admin->auth_version, $apprentice, [
            'user_id' => $empUser->id,
            'version' => 0,
            'identity_reference' => 'Fictional workplace verification 17',
        ]);
        $stateAssigned = EmployerActions::directoryState($apprentice, $employer);
        $this->assertSame('assigned', $stateAssigned['state']);

        // Profile exposes manager shortcuts directly
        $profileResponse = $this->actingAs($admin)->get(route('apprentices.show', $apprentice))->assertOk();
        $profileResponse->assertSee('Delivery plan');
        $profileResponse->assertSee('Transfer employer');
        $profileResponse->assertSee('Change teaching group');
        $profileResponse->assertSee('Set up workplace access');
        $profileResponse->assertSee('History');
    }

    public function test_t18_t19_scheduled_employer_transfer_cutoff_privacy_and_staff_handover_preview(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $ceo = User::factory()->create(['role' => 'ceo', 'active' => true, 'email_verified_at' => now()]);
        $tutorA = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $tutorB = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $employerA = Employer::factory()->create(['name' => 'Alpha Motors Ltd', 'reference' => 'EMP-ALPHA-18', 'contact_email' => 'alpha.emp18@example.test']);
        $employerB = Employer::factory()->create(['name' => 'Beta Garage Ltd', 'reference' => 'EMP-BETA-18']);
        [$programme] = $this->createProgrammeAndTemplate();
        $group = TutorGroup::factory()->create(['programme_id' => $programme->id, 'tutor_id' => $tutorA->id]);

        $apprentice = Apprentice::factory()->create([
            'reference' => 'FICT-T18-01',
            'programme_id' => $programme->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutorA->id,
            'employer_id' => $employerA->id,
            'employer' => $employerA->name,
        ]);
        $empUserA = User::factory()->create([
            'role' => 'employer',
            'email' => 'alpha.emp18@example.test',
            'active' => true,
            'email_verified_at' => now(),
        ]);
        $grantA = EmployerActions::grant($admin, $admin->auth_version, $apprentice, [
            'user_id' => $empUserA->id,
            'version' => 0,
            'identity_reference' => 'Fictional workplace verification 18',
        ]);

        // Schedule future transfer + verify preview & continued access before effective date
        $futureDate = today()->addDays(5)->toDateString();
        $preview = EmployerTransferService::preview($apprentice, $employerB, $futureDate);
        $this->assertTrue($preview['is_scheduled']);
        $this->assertSame(1, $preview['active_grants_count']);

        $privateReason = 'Confidential restructuring at old branch';
        $this->actingAs($admin)->post(route('employer68.change', $apprentice), [
            'version' => $apprentice->version,
            'employer_id' => $employerB->id,
            'employer_version' => $employerB->fresh()->record_version ?? 1,
            'effective_on' => $futureDate,
            'reason' => $privateReason,
        ])->assertSessionHasNoErrors();

        $scheduled = ScheduledEmployerTransfer::where('apprentice_id', $apprentice->id)->first();
        $this->assertNotNull($scheduled);
        $this->assertSame('scheduled', $scheduled->status);
        $this->assertSame($employerA->id, $apprentice->fresh()->employer_id);
        $this->assertTrue((bool) $grantA->fresh()->active);

        // Once effective_on arrives, applyDue() switches employer and revokes former employer grant
        $scheduled->forceFill(['effective_on' => today()->toDateString()])->save();
        EmployerTransferService::applyDue($apprentice->id);

        $this->assertSame('applied', $scheduled->fresh()->status);
        $this->assertSame($employerB->id, $apprentice->fresh()->employer_id);
        $this->assertFalse((bool) $grantA->fresh()->active);
        $this->actingAs($empUserA)->get(route('employer-actions.index'))->assertOk()->assertDontSee($apprentice->reference);

        // T19: Private transfer reason must not leak to apprentice-facing Journey view
        $learner = User::factory()->create([
            'role' => 'apprentice',
            'active' => true,
            'email_verified_at' => now(),
        ]);
        $apprentice->forceFill(['user_id' => $learner->id])->save();
        $this->actingAs($learner)->get(route('journey.show', $apprentice->fresh()))
            ->assertOk()
            ->assertDontSee($privateReason);

        // StaffHandover workload/conflict preview & open work handover
        ProgressReviewDraft::create([
            'apprentice_id' => $apprentice->id,
            'author_id' => $tutorA->id,
            'state' => 'Draft',
            'version' => 1,
            'fields' => ['tutor' => $tutorA->name],
            'source_snapshot' => [],
        ]);
        $batch = StaffHandover::prepare($admin, $admin->auth_version, 'tutor', $tutorA->id, $tutorB->id, [$apprentice->id], 'Fictional caseload balance');
        $this->assertArrayHasKey('workload_preview', $batch->source);
        $this->assertSame(1, $batch->source['workload_preview']['open_reviews_total']);

        StaffHandover::decide($ceo, $ceo->auth_version, $batch, $batch->version, 'apply', 'Approved for balance');
        $this->assertSame($tutorB->id, $apprentice->fresh()->tutor_id);
    }

    public function test_t20_drafts_only_csv_import_and_idempotence(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $employer = Employer::factory()->create(['reference' => 'EMP-CSV-20', 'active' => true]);
        [$programme] = $this->createProgrammeAndTemplate();
        $group = TutorGroup::factory()->create(['reference' => 'GRP-CSV-20', 'programme_id' => $programme->id, 'tutor_id' => $tutor->id, 'active' => true]);

        $csv = implode("\n", [
            implode(',', ApprenticeIntakes::HEADERS),
            "FICT-CSV-2001,Riley,Valid,riley.csv20@example.test,{$programme->standard_code},{$programme->version},{$employer->reference},{$group->reference},{$tutor->email},,,,,2026-10-01,2028-04-01",
            "FICT-CSV-BAD,Broken,Row,not-an-email,UNKNOWN,1.0,NOEMP,NOGROUP,missing@example.test,,,,,2026-10-01,2028-04-01",
        ]);

        $file = UploadedFile::fake()->createWithContent('fictional-intake.csv', $csv);
        $this->actingAs($admin)->post(route('intakes.drafts'), [
            'import_key' => 'wave2-batch-20',
            'file' => $file,
        ])->assertSessionHasNoErrors()
            ->assertSessionHas('draft_import_summary');

        $summary = session('draft_import_summary');
        $this->assertSame(1, count($summary['created_drafts']));
        $this->assertSame(1, count($summary['rejected_rows']));

        // Must create Draft only — no active apprentice row yet
        $this->assertSame(1, ApprenticeSetupDraft68::where('state', 'Draft')->count());
        $this->assertNull(Apprentice::where('reference', 'FICT-CSV-2001')->first());

        // Repeat import with identical CSV & key is idempotent
        $file2 = UploadedFile::fake()->createWithContent('fictional-intake.csv', $csv);
        $this->actingAs($admin)->post(route('intakes.drafts'), [
            'import_key' => 'wave2-batch-20',
            'file' => $file2,
        ])->assertSessionHasNoErrors();

        $summary2 = session('draft_import_summary');
        $this->assertSame(0, count($summary2['created_drafts']));
        $this->assertSame(1, count($summary2['skipped_existing']));
        $this->assertSame(1, ApprenticeSetupDraft68::where('state', 'Draft')->count());
    }

    public function test_t21_t22_register_draft_save_break_validation_and_three_otj_states(): void
    {
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        [$programme] = $this->createProgrammeAndTemplate();
        $group = TutorGroup::factory()->create(['programme_id' => $programme->id, 'tutor_id' => $tutor->id]);

        $a1 = Apprentice::factory()->create(['reference' => 'FICT-OTJ-21A', 'programme_id' => $programme->id, 'tutor_group_id' => $group->id, 'tutor_id' => $tutor->id]);
        $a2 = Apprentice::factory()->create(['reference' => 'FICT-OTJ-21B', 'programme_id' => $programme->id, 'tutor_group_id' => $group->id, 'tutor_id' => $tutor->id]);

        $session = TrainingSession::create([
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'name' => 'Weekly Workshop Cohort',
            'session_date' => today()->subDays(4)->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '16:00:00',
            'regular_week' => today()->subDays(4)->startOfWeek()->toDateString(),
            'breaks' => [['start' => '12:00', 'end' => '13:00']],
            'members' => [$a1->id, $a2->id],
            'planned_learning' => 'Safety checks',
        ]);

        // T21: Draft save with only 1 of 2 apprentices marked succeeds without polluting OTJ ledger
        $this->actingAs($tutor)->post(route('attendance.save', $session), [
            'save_mode' => 'draft',
            'version' => $session->version,
            'marks' => [
                $a1->id => ['code' => 'O', 'arrival' => '09:00', 'departure' => '16:00'],
                $a2->id => ['code' => null],
            ],
        ])->assertSessionHasNoErrors();

        $mark1Draft = AttendanceMark::where('training_session_id', $session->id)->where('apprentice_id', $a1->id)->firstOrFail();
        $this->assertFalse((bool) $mark1Draft->otj_confirmed);
        $this->assertNull($mark1Draft->otj_decision);
        $this->assertSame(0, OtjPosition::forApprentice($a1)['summary']['recorded_minutes']);

        // T22: Overlapping breaks rejected cleanly
        $this->actingAs($tutor)->post(route('attendance.save', $session->fresh()), [
            'save_mode' => 'submit',
            'version' => $session->fresh()->version,
            'weekly_confirmed' => 1,
            'correction_reason' => 'Confirm breaks',
            'otj_basis' => 'none',
            'breaks' => [
                ['start' => '12:00', 'end' => '13:00'],
                ['start' => '12:30', 'end' => '13:15'],
            ],
            'marks' => [
                $a1->id => ['code' => 'O', 'arrival' => '09:00', 'departure' => '16:00'],
                $a2->id => ['code' => 'A'],
            ],
        ])->assertSessionHasErrors('breaks');

        // T22: Explicitly no eligible training -> otj_decision = 'explicit_none', 0 pending sources
        $this->actingAs($tutor)->post(route('attendance.save', $session->fresh()), [
            'save_mode' => 'submit',
            'version' => $session->fresh()->version,
            'weekly_confirmed' => 1,
            'correction_reason' => 'Induction/non-OTJ day confirmed',
            'otj_basis' => 'none',
            'marks' => [
                $a1->id => ['code' => 'O', 'arrival' => '09:00', 'departure' => '16:00'],
                $a2->id => ['code' => 'T', 'arrival' => '09:00', 'departure' => '16:00'],
            ],
        ])->assertSessionHasNoErrors();

        $markExplicitNone = AttendanceMark::where('training_session_id', $session->id)->where('apprentice_id', $a1->id)->firstOrFail();
        $this->assertSame('explicit_none', $markExplicitNone->otj_decision);
        $posExplicitNone = OtjPosition::forApprentice($a1);
        $this->assertSame('No eligible OTJ', $posExplicitNone['rows'][0]['state']);
        $this->assertSame(0, $posExplicitNone['summary']['pending_sources']);

        // Compare with unconfirmed legacy row (otj_decision = null, otj_confirmed = false)
        $legacySession = TrainingSession::create([
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'name' => 'Unconfirmed Register Session',
            'session_date' => today()->subDays(10)->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '16:00:00',
            'breaks' => [['start' => '12:00', 'end' => '13:00']],
            'members' => [$a2->id],
            'planned_learning' => 'Unconfirmed session',
        ]);
        AttendanceMark::create([
            'training_session_id' => $legacySession->id,
            'apprentice_id' => $a2->id,
            'recorded_by' => $tutor->id,
            'code' => 'O',
            'otj_confirmed' => false,
            'otj_minutes' => 0,
            'otj_decision' => null,
        ]);
        $posA2 = OtjPosition::forApprentice($a2);
        $legacyRow = collect($posA2['rows'])->firstWhere('id', $legacySession->id);
        $this->assertSame('OTJ not confirmed', $legacyRow['state']);
        $this->assertSame(1, $posA2['summary']['pending_sources']);
    }

    public function test_t23_flexible_training_day_per_apprentice_activities_stay_isolated(): void
    {
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        [$programme] = $this->createProgrammeAndTemplate();
        $group = TutorGroup::factory()->create(['programme_id' => $programme->id, 'tutor_id' => $tutor->id]);
        $a1 = Apprentice::factory()->create(['reference' => 'FICT-FLEX-23A', 'programme_id' => $programme->id, 'tutor_group_id' => $group->id, 'tutor_id' => $tutor->id]);
        $a2 = Apprentice::factory()->create(['reference' => 'FICT-FLEX-23B', 'programme_id' => $programme->id, 'tutor_group_id' => $group->id, 'tutor_id' => $tutor->id]);

        $session = TrainingSession::create([
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'name' => 'Flexible Catch-Up Day',
            'session_date' => today()->subDays(2)->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '16:00:00',
            'breaks' => [['start' => '12:00', 'end' => '13:00']],
            'members' => [$a1->id, $a2->id],
            'planned_learning' => 'Individual block catch-up',
        ]);

        $this->actingAs($tutor)->post(route('attendance.save', $session), [
            'save_mode' => 'submit',
            'version' => $session->version,
            'weekly_confirmed' => 1,
            'delivered_learning' => 'Individual flexible day activities',
            'training' => [
                'flexible_day' => 1,
                'individual_activities' => [
                    $a1->id => ['subject' => 'Brakes overhaul', 'block' => 2, 'ksbs' => 'K4, S2', 'notes' => 'Apprentice 1 caliper rebuild'],
                    $a2->id => ['subject' => 'Electrical fault finding', 'block' => 4, 'ksbs' => 'K8, S5', 'notes' => 'Apprentice 2 wiring loom'],
                ],
            ],
            'marks' => [
                $a1->id => ['code' => 'O', 'arrival' => '09:00', 'departure' => '16:00', 'otj_confirmed' => 1, 'minutes' => 360],
                $a2->id => ['code' => 'O', 'arrival' => '09:00', 'departure' => '16:00', 'otj_confirmed' => 1, 'minutes' => 360],
            ],
        ])->assertSessionHasNoErrors();

        $receipts1 = RegisterTraining::receipts($a1->id);
        $receipts2 = RegisterTraining::receipts($a2->id);
        $this->assertNotEmpty($receipts1);
        $this->assertStringContainsString('Brakes overhaul', $receipts1[0]['label']);
        $this->assertStringNotContainsString('Electrical fault finding', json_encode($receipts1));
        $this->assertStringContainsString('Electrical fault finding', $receipts2[0]['label']);
        $this->assertStringNotContainsString('Brakes overhaul', json_encode($receipts2));

        $snap1 = ReviewSnapshot::capture($a1, [
            'trainingFrom' => today()->subDays(7)->toDateString(),
            'reviewDate' => today()->toDateString(),
        ]);
        $this->assertStringContainsString('Brakes overhaul', json_encode($snap1));
        $this->assertStringNotContainsString('Electrical fault finding', json_encode($snap1));
    }

    public function test_t24_attendance_thresholds_and_consecutive_missed_days_followup(): void
    {
        $this->assertSame('normal', AttendanceMath::attendanceBand(90.0));
        $this->assertSame('amber', AttendanceMath::attendanceBand(89.9));
        $this->assertSame('amber', AttendanceMath::attendanceBand(80.0));
        $this->assertSame('red', AttendanceMath::attendanceBand(79.9));

        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $retention = User::factory()->create(['role' => 'inclusion_lead', 'active' => true, 'email_verified_at' => now()]);
        [$programme] = $this->createProgrammeAndTemplate();
        $group = TutorGroup::factory()->create(['programme_id' => $programme->id, 'tutor_id' => $tutor->id]);
        $apprentice = Apprentice::factory()->create(['reference' => 'FICT-T24-01', 'programme_id' => $programme->id, 'tutor_group_id' => $group->id, 'tutor_id' => $tutor->id]);

        $day1 = TrainingSession::create([
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'name' => 'Day 1 Workshop',
            'session_date' => today()->subDays(3)->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '16:00:00',
            'breaks' => [['start' => '12:00', 'end' => '13:00']],
            'members' => [$apprentice->id],
            'planned_learning' => 'Workshop day 1',
        ]);
        $day2 = TrainingSession::create([
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'name' => 'Day 2 Workshop',
            'session_date' => today()->subDays(2)->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '16:00:00',
            'breaks' => [['start' => '12:00', 'end' => '13:00']],
            'members' => [$apprentice->id],
            'planned_learning' => 'Workshop day 2',
        ]);

        // Save Day 1 Kept at work ('W') then Day 2 Kept at work ('W')
        $this->actingAs($tutor)->post(route('attendance.save', $day1), [
            'version' => $day1->version,
            'marks' => [$apprentice->id => ['code' => 'W']],
        ])->assertSessionHasNoErrors();

        $this->actingAs($tutor)->post(route('attendance.save', $day2), [
            'version' => $day2->version,
            'marks' => [$apprentice->id => ['code' => 'W']],
        ])->assertSessionHasNoErrors();

        // Must create ONE open RolReviewAction and notify BOTH tutor and retention
        $actions = RolReviewAction::where('apprentice_id', $apprentice->id)
            ->where('status', RolReviewAction::STATUS_OPEN)
            ->get();
        $this->assertCount(1, $actions);
        $this->assertStringContainsString('Two consecutive missed training days', $actions[0]->trigger_reason);
        $this->assertStringContainsString('Repeated Kept at work', $actions[0]->trigger_reason);

        $remTutor = WeeklyRetentionReminder::whereHas('check', fn ($q) => $q->where('apprentice_id', $apprentice->id))
            ->where('user_id', $tutor->id)
            ->count();
        $remRet = WeeklyRetentionReminder::whereHas('check', fn ($q) => $q->where('apprentice_id', $apprentice->id))
            ->where('user_id', $retention->id)
            ->count();
        $this->assertSame(1, $remTutor);
        $this->assertSame(1, $remRet);

        // Saving Day 2 again reuses the open action and does not duplicate reminders
        $this->actingAs($tutor)->post(route('attendance.save', $day2->fresh()), [
            'version' => $day2->fresh()->version,
            'correction_reason' => 'Confirmed employer kept at work reason',
            'marks' => [$apprentice->id => ['code' => 'W', 'comment' => 'Confirmed']],
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, RolReviewAction::where('apprentice_id', $apprentice->id)->where('status', RolReviewAction::STATUS_OPEN)->count());
        $this->assertSame(
            1,
            WeeklyRetentionReminder::whereHas('check', fn ($q) => $q->where('apprentice_id', $apprentice->id))
                ->where('user_id', $tutor->id)
                ->count()
        );
        $this->assertSame(
            1,
            WeeklyRetentionReminder::whereHas('check', fn ($q) => $q->where('apprentice_id', $apprentice->id))
                ->where('user_id', $retention->id)
                ->count()
        );
    }

    public function test_t25_cover_tutor_session_scope_and_audited_otj_correction_sequence(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $ownerTutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $coverTutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        [$programme] = $this->createProgrammeAndTemplate();
        $group = TutorGroup::factory()->create(['programme_id' => $programme->id, 'tutor_id' => $ownerTutor->id]);
        $apprentice = Apprentice::factory()->create(['reference' => 'FICT-T25-01', 'programme_id' => $programme->id, 'tutor_group_id' => $group->id, 'tutor_id' => $ownerTutor->id]);

        // Historical frozen signed review record must stay immutable throughout register edits
        $frozenSnapshot = ReviewSnapshot::capture($apprentice, [
            'trainingFrom' => today()->subDays(90)->toDateString(),
            'reviewDate' => today()->subDays(30)->toDateString(),
        ]);
        $frozenHash = hash('sha256', json_encode($frozenSnapshot, JSON_THROW_ON_ERROR));
        $draft = ProgressReviewDraft::create([
            'apprentice_id' => $apprentice->id,
            'author_id' => $ownerTutor->id,
            'state' => 'Signed',
            'version' => 2,
            'fields' => ['reviewDate' => today()->subDays(30)->toDateString()],
            'source_snapshot' => $frozenSnapshot,
        ]);
        $signedRecord = SignedReviewRecord::create([
            'progress_review_draft_id' => $draft->id,
            'apprentice_id' => $apprentice->id,
            'review_version' => 2,
            'meeting_date' => today()->subDays(30)->toDateString(),
            'snapshot' => $frozenSnapshot,
            'snapshot_hash' => $frozenHash,
            'file' => ['name' => 'signed.pdf', 'path' => 'private/reviews/signed-t25.pdf', 'size' => 1234, 'hash' => $frozenHash],
            'prepared_by' => $admin->id,
            'history' => [],
        ]);
        $originalSnapshotHash = $signedRecord->snapshot_hash;

        // Create two 6h (360m after 60m break) sessions
        $s1 = TrainingSession::create([
            'tutor_group_id' => $group->id,
            'created_by' => $ownerTutor->id,
            'name' => 'T25 Session 1',
            'session_date' => today()->subDays(5)->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '16:00:00',
            'breaks' => [['start' => '12:00', 'end' => '13:00']],
            'members' => [$apprentice->id],
            'planned_learning' => 'Inspection module 1',
        ]);
        $s2 = TrainingSession::create([
            'tutor_group_id' => $group->id,
            'created_by' => $ownerTutor->id,
            'name' => 'T25 Session 2',
            'session_date' => today()->subDays(4)->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '16:00:00',
            'breaks' => [['start' => '12:00', 'end' => '13:00']],
            'members' => [$apprentice->id],
            'planned_learning' => 'Inspection module 2',
        ]);

        // Cover Tutor denied before authorisation
        $this->actingAs($coverTutor)->get(route('attendance.show', $s1))->assertForbidden();

        // Admin grants Cover Tutor access to Session 1 only
        $this->actingAs($admin)->post(route('attendance.cover-tutor', $s1), [
            'version' => $s1->version,
            'cover_tutor_id' => $coverTutor->id,
            'cover_reason' => 'Sickness cover for Session 1 only',
        ])->assertSessionHasNoErrors();

        $this->assertTrue(RegisterFollowup::canOpen($coverTutor, $s1->fresh()));
        $this->assertFalse(RegisterFollowup::canOpen($coverTutor, $s2->fresh()));
        $this->actingAs($coverTutor)->get(route('attendance.show', $s1))->assertOk();
        $this->actingAs($coverTutor)->get(route('attendance.show', $s2))->assertForbidden();
        $this->actingAs($coverTutor)->get(route('apprentices.show', $apprentice))->assertForbidden();

        // Sequence: 0 -> 6 (360) -> 12 (720) -> 6 (360) -> 12 (720) -> 12 (720 idempotent)
        $this->assertSame(0, OtjPosition::forApprentice($apprentice)['summary']['recorded_minutes']);

        // Cover Tutor confirms Session 1 (6h = 360m)
        $this->actingAs($coverTutor)->post(route('attendance.save', $s1->fresh()), [
            'version' => $s1->fresh()->version,
            'delivered_learning' => 'FS01 Workshop module',
            'marks' => [$apprentice->id => ['code' => 'O', 'arrival' => '09:00', 'departure' => '16:00', 'otj_confirmed' => 1, 'minutes' => 360]],
        ])->assertSessionHasNoErrors();
        $this->assertSame(360, OtjPosition::forApprentice($apprentice)['summary']['recorded_minutes']);

        // Owner Tutor confirms Session 2 (12h = 720m)
        $this->actingAs($ownerTutor)->post(route('attendance.save', $s2->fresh()), [
            'version' => $s2->fresh()->version,
            'delivered_learning' => 'FS02 Diagnostics module',
            'marks' => [$apprentice->id => ['code' => 'O', 'arrival' => '09:00', 'departure' => '16:00', 'otj_confirmed' => 1, 'minutes' => 360]],
        ])->assertSessionHasNoErrors();
        $this->assertSame(720, OtjPosition::forApprentice($apprentice)['summary']['recorded_minutes']);

        // Owner Tutor corrects Session 2 to Absent with reason (6h = 360m)
        $this->actingAs($ownerTutor)->post(route('attendance.save', $s2->fresh()), [
            'version' => $s2->fresh()->version,
            'correction_reason' => 'Apprentice sent home sick before start',
            'delivered_learning' => 'FS02 Diagnostics module',
            'marks' => [$apprentice->id => ['code' => 'A']],
        ])->assertSessionHasNoErrors();
        $this->assertSame(360, OtjPosition::forApprentice($apprentice)['summary']['recorded_minutes']);

        // Owner Tutor restores Session 2 to Attending + 360m with reason (12h = 720m)
        $this->actingAs($ownerTutor)->post(route('attendance.save', $s2->fresh()), [
            'version' => $s2->fresh()->version,
            'correction_reason' => 'Confirmed attendance on site',
            'delivered_learning' => 'FS02 Diagnostics module',
            'marks' => [$apprentice->id => ['code' => 'O', 'arrival' => '09:00', 'departure' => '16:00', 'otj_confirmed' => 1, 'minutes' => 360]],
        ])->assertSessionHasNoErrors();
        $this->assertSame(720, OtjPosition::forApprentice($apprentice)['summary']['recorded_minutes']);

        // Idempotent repeat submit stays at 720m
        $this->actingAs($ownerTutor)->post(route('attendance.save', $s2->fresh()), [
            'version' => $s2->fresh()->version,
            'delivered_learning' => 'FS02 Diagnostics module',
            'marks' => [$apprentice->id => ['code' => 'O', 'arrival' => '09:00', 'departure' => '16:00', 'otj_confirmed' => 1, 'minutes' => 360]],
        ])->assertSessionHasNoErrors();
        $this->assertSame(720, OtjPosition::forApprentice($apprentice)['summary']['recorded_minutes']);

        // Prior signed review snapshot remains unchanged
        $this->assertSame($originalSnapshotHash, $signedRecord->fresh()->snapshot_hash);
    }
}
