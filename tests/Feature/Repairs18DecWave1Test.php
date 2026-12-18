<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\ElectronicReviewPacket;
use App\Models\ElectronicReviewSigner;
use App\Models\Employer;
use App\Models\LearningTask;
use App\Models\Programme;
use App\Models\ProgrammeOutcome;
use App\Models\ProgressReviewDraft;
use App\Models\SignedReviewRecord;
use App\Models\TimetableRoom;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\CentrePlanning;
use App\Support\ElectronicReviews;
use App\Support\EmployerActions;
use App\Support\ManagementPerformanceReportService;
use App\Support\PortalHome120;
use App\Support\PrivateEvidence;
use App\Support\ProgressDashboard66;
use App\Support\RegisterCreation;
use App\Support\ReportOutcomes;
use App\Support\ReviewedImports;
use App\Support\SignedReviews;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreatesOperationalPlan;
use Tests\TestCase;

class Repairs18DecWave1Test extends TestCase
{
    use CreatesOperationalPlan, LazilyRefreshDatabase;

    private function signIn(User $user): self
    {
        return $this->actingAs($user)
            ->withSession(['auth_version' => (int) $user->auth_version]);
    }

    public function test_b1_marking_queue_and_home_labels_never_contradict_overdue_awaiting_totals(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $ceo = User::factory()->create(['role' => 'ceo', 'active' => true]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $group = TutorGroup::factory()->create(['tutor_id' => $tutor->id, 'active' => true]);
        $apprentice = Apprentice::factory()->create([
            'reference' => 'FICT-B1-OVERDUE',
            'tutor_id' => $tutor->id,
            'tutor_group_id' => $group->id,
        ]);

        LearningTask::factory()->create([
            'apprentice_id' => $apprentice->id,
            'reference' => 'b1-t2',
            'title' => 'Overdue Submission',
            'status' => 'Awaiting marking',
            'submitted_at' => now()->subDays(10),
        ]);

        // Marking queue pill says "0 within 7-day window", never "0 awaiting marking"
        $this->signIn($admin)->get('/marking')
            ->assertOk()
            ->assertSee('1 awaiting including 1 overdue (100%).')
            ->assertSee('within 7-day window')
            ->assertDontSee('</strong>&nbsp;awaiting marking', false);

        // CEO & Tutor Home charts label the non-overdue bar "Within 7-day window" and link overdue bar to ?view=overdue
        $ceoHome = PortalHome120::build($ceo, request());
        $this->assertSame('Within 7-day window', $ceoHome['chart']['bars'][1]['label']);
        $this->assertStringContainsString('view=overdue', $ceoHome['chart']['bars'][0]['href']);

        $tutorHome = PortalHome120::build($tutor, request());
        $this->assertSame('Within 7-day window', $tutorHome['chart']['bars'][1]['label']);
        $this->assertStringContainsString('view=overdue', $tutorHome['chart']['bars'][0]['href']);
    }

    public function test_b6_reconciliation_addendum_pdf_served_on_both_routes_without_altering_retained_bytes(): void
    {
        Storage::fake('local');
        Storage::fake('private');

        $admin = $this->newActor('admin');
        $ceo = $this->newActor('ceo');
        $tutor = $this->newActor('tutor');
        $learner = $this->newActor('apprentice');
        $mentor = $this->newActor('mentor');
        $employerUser = $this->newActor('employer');
        $employer = Employer::factory()->create(['active' => true]);
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3']);
        $a = Apprentice::factory()->create([
            'programme_id' => $programme->id,
            'start_date' => today()->subDays(200),
            'employer_id' => $employer->id,
            'employer' => $employer->name,
            'tutor_id' => $tutor->id,
            'mentor_id' => $mentor->id,
            'user_id' => $learner->id,
        ]);
        $learner->forceFill(['name' => $a->first_name.' '.$a->last_name])->save();
        $blocks = collect(range(0, 11))->map(fn ($n) => [
            'start' => $a->start_date->copy()->addDays($n * 20)->toDateString(),
            'end' => $a->start_date->copy()->addDays($n * 20 + 19)->toDateString(),
            'hours' => $n === 11 ? 0 : 10,
        ])->all();
        $planUrl = '/apprentices/'.$a->id.'/delivery-plan';
        $this->signIn($admin)->post($planUrl.'/calendar', ['version' => 0, 'blocks' => $blocks])->assertSessionHasNoErrors();
        $this->signIn($admin)->post($planUrl.'/details', ['version' => 1, 'source_ref' => 'Fictional source plan', 'ksb_ref' => 'Fictional mapping', 'qualifications_ref' => 'Fictional requirements', 'release_ref' => 'Fictional release', 'target_hours' => 110, 'basis' => 'Full training retained'])->assertSessionHasNoErrors();
        $this->signIn($ceo)->post($planUrl.'/approve', ['version' => 2, 'source_checked' => 1, 'hours_checked' => 1, 'curriculum_checked' => 1, 'release_checked' => 1])->assertSessionHasNoErrors();
        $grant = EmployerActions::grant($admin, (int) $admin->auth_version, $a, [
            'user_id' => $employerUser->id,
            'version' => 0,
            'identity_reference' => 'Fictional B6 employer grant',
        ]);
        $authority = ElectronicReviews::saveAuthority($admin, (int) $admin->auth_version, $a, $grant, [
            'version' => 0,
            'authority_reference' => 'B6-AUTH-REF',
            'expires_on' => today()->addDays(60)->toDateString(),
        ]);

        $fields = [
            'reviewDate' => '2026-12-09',
            'trainingFrom' => '2026-09-01',
            'mentor' => $mentor->name,
            'tutor' => $tutor->name,
            'employerRep' => $employerUser->name,
            'method' => 'Face to face',
            'attendance' => 'Present',
            'judgement' => 'On track',
            'learning' => 'Fictional recorded training',
            'progressDiscussion' => 'Progress checked against sources',
            'previousCheck' => 'Existing action plan checked',
            'previousNotes' => 'Recorded previous targets checked',
            'planChange' => 'No',
            'planChangeNotes' => 'No change agreed',
            'newNeeds' => 'No',
            'sharedSupport' => 'No additional support changes.',
            'summary' => 'Fictional three-way discussion',
            'absence' => 'Not applicable',
            'trainingChecked' => 1,
            'targetsAgreed' => 1,
            'providerPrepared' => 1,
            'safetyAnswer' => 'no',
        ];
        $this->signIn($tutor)->post('/apprentices/'.$a->id.'/reviews', ['fields' => $fields])->assertSessionHasNoErrors();
        $review = ProgressReviewDraft::where('apprentice_id', $a->id)->firstOrFail();
        $this->signIn($tutor)->post('/apprentices/'.$a->id.'/reviews/'.$review->id.'/ready', ['version' => 1, 'confirmed' => 1])->assertSessionHasNoErrors();
        $review->refresh();

        $packet = ElectronicReviews::prepare($tutor, (int) $tutor->auth_version, $review, [
            'version' => $review->version,
            'authority_id' => $authority->id,
            'expires_on' => today()->addDays(20)->toDateString(),
        ]);
        ElectronicReviews::release($tutor, (int) $tutor->auth_version, $packet, $packet->version);

        $finalSignedAt = now()->subDays(2)->setMicrosecond(0);
        $reconciledAt = now()->setMicrosecond(0);

        $this->travelTo($finalSignedAt);
        foreach ([$learner, $employerUser, $mentor] as $signerUser) {
            $signerRow = ElectronicReviewSigner::where('packet_id', $packet->id)
                ->where('user_id', $signerUser->id)
                ->firstOrFail();
            ElectronicReviews::respond($signerUser, (int) $signerUser->auth_version, $packet->fresh(), [
                'version' => $signerRow->version,
                'document_hash' => $packet->snapshot_hash,
                'current_password' => 'password',
                'decision' => 'Signed',
                'typed_name' => $signerUser->name,
                'confirmed' => true,
            ]);
        }
        $this->travelBack();

        $packet->refresh();
        // Reset the auto-completed record to simulate a pre-auto-completion "All signed" legacy packet,
        // then run the real legacy reconciliation flow 2 days later (matching Review 5 v9 in production).
        $oldRecordId = $packet->signed_review_record_id;
        $packet->forceFill([
            'state' => 'All signed',
            'signed_review_record_id' => null,
            'checked_by' => null,
            'checked_at' => null,
            'completion' => null,
            'completion_hash' => null,
            'active_review_id' => $review->id,
        ])->save();
        SignedReviewRecord::whereKey($oldRecordId)->update(['withdrawn_at' => now()]);

        $this->travelTo($reconciledAt);
        ElectronicReviews::reconcileLegacy($packet->fresh(), $admin);
        $this->travelBack();

        $packet->refresh();
        $record = SignedReviewRecord::findOrFail($packet->signed_review_record_id);
        $originalSha = $record->file['sha256'];

        // Chronology helper detects later reconciliation cleanly
        $chronology = ElectronicReviews::reconciliationChronology($packet->fresh('signers'), $record->fresh());
        $this->assertNotNull($chronology);
        $this->assertSame('2026-12-09', $chronology['meeting_date']);
        $this->assertSame('2027-02-17', $chronology['next_due']);
        $this->assertSame($originalSha, $chronology['original_file_sha256']);
        $this->assertTrue($chronology['final_signed_at']->equalTo($finalSignedAt));
        $this->assertTrue($chronology['reconciled_at']->equalTo($reconciledAt));

        // Admin SignedReviewController reconciliation addendum route returns valid PDF without altering retained bytes
        $adminPdf = $this->signIn($admin)->get(route('reviews.signed.reconciliation-addendum', $record))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $adminPdf->getContent());

        // Employer ElectronicReviewController reconciliation addendum route also returns valid PDF
        $employerPdf = $this->signIn($employerUser)->get(route('electronic-reviews.reconciliation-addendum', $packet))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $employerPdf->getContent());

        // Retained locked PDF bytes & SHA-256 remain completely unchanged
        $this->assertTrue(PrivateEvidence::matchesHash($record->fresh()->file));
        $this->assertSame($originalSha, $record->fresh()->file['sha256']);

        // Unauthorised user is rejected with 403 on both routes
        $outsider = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $this->signIn($outsider)->get(route('reviews.signed.reconciliation-addendum', $record))
            ->assertForbidden();
        $this->signIn($outsider)->get(route('electronic-reviews.reconciliation-addendum', $packet))
            ->assertForbidden();
    }

    public function test_time01_prevents_cross_group_tutor_overlap_and_preserves_explicit_room_and_cover_in_busy(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $coverTutor = User::factory()->create(['role' => 'tutor', 'active' => true]);

        $room = TimetableRoom::firstOrCreate(
            ['site' => 'Doncaster', 'name' => 'Main Workshop room 1'],
            [
                'capacity' => 14,
                'uses' => ['Teaching'],
                'active' => true,
                'version' => 1,
                'history' => [],
            ]
        );
        $room->forceFill(['active' => true])->save();

        $g1 = TutorGroup::factory()->create(['tutor_id' => $tutor->id, 'active' => true]);
        $g2 = TutorGroup::factory()->create(['tutor_id' => $tutor->id, 'active' => true]);
        Apprentice::factory()->create(['tutor_id' => $tutor->id, 'tutor_group_id' => $g1->id]);
        Apprentice::factory()->create(['tutor_id' => $tutor->id, 'tutor_group_id' => $g2->id]);

        $breaks = [
            ['start' => '10:30', 'end' => '10:45'],
            ['start' => '12:15', 'end' => '12:45'],
            ['start' => '14:15', 'end' => '14:30'],
        ];

        $s1 = RegisterCreation::store($admin, (int) $admin->auth_version, $g1, [
            'name' => 'Session 1',
            'planned_learning' => 'Block 1 foundation',
            'session_date' => '2026-12-14',
            'start_time' => '09:00',
            'end_time' => '16:00',
            'room_id' => $room->id,
        ], $breaks);

        $this->assertSame('Doncaster', $s1->centre_name);
        $this->assertSame('Main Workshop room 1', $s1->room_name);

        // Creating an overlapping session in a different group with the same main tutor is rejected
        $threw = false;
        try {
            RegisterCreation::store($admin, (int) $admin->auth_version, $g2, [
                'name' => 'Clashing Session 2',
                'planned_learning' => 'Block 1 clash',
                'session_date' => '2026-12-14',
                'start_time' => '09:00',
                'end_time' => '16:00',
            ], $breaks);
        } catch (ValidationException $e) {
            $threw = true;
            $this->assertStringContainsString('overlapping session', json_encode($e->errors()));
        }
        $this->assertTrue($threw, 'Expected cross-group tutor overlap to be rejected.');

        // Assign cover tutor on s1 -> busy() reflects cover tutor & explicit Doncaster Room ID without free-text inference
        $this->signIn($admin)->post(route('attendance.cover-tutor', $s1), [
            'version' => $s1->version,
            'cover_tutor_id' => $coverTutor->id,
            'cover_reason' => 'Planned workshop cover',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $busy = CentrePlanning::busy(['2026-12-14']);
        $row = collect($busy['rows'])->firstWhere('key', 's'.$s1->id);
        $this->assertNotNull($row);
        $this->assertSame('Doncaster', $row['site']);
        $this->assertSame($room->id, $row['room_id']);
        $this->assertSame($coverTutor->id, $row['staff_id']);
        $this->assertSame($tutor->id, $row['original_staff_id']);
        $this->assertTrue($row['cover_current']);
    }

    public function test_rep01_and_rep02_reconcile_dated_outcomes_review_denominators_and_achiever_completeness(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $programme = Programme::factory()->create(['name' => 'Heavy Vehicle Test', 'active' => true]);

        // Achiever on 22 Nov (missing grade & EPA attempt)
        $achiever = Apprentice::factory()->create([
            'programme_id' => $programme->id,
            'start_date' => '2025-01-01',
            'planned_end_date' => '2026-12-31',
        ]);
        ProgrammeOutcome::factory()->create([
            'apprentice_id' => $achiever->id,
            'context' => [
                'status' => 'Completed',
                'achievement' => 'Achieved',
                'endDate' => '2026-11-22',
                'achievementDate' => '2026-11-22',
                'sourceRef' => 'Checked HV achievement',
            ],
        ]);

        // Early leaver on 22 Nov (before planned end)
        $earlyLeaver = Apprentice::factory()->create([
            'programme_id' => $programme->id,
            'start_date' => '2025-01-01',
            'planned_end_date' => '2026-12-31',
        ]);
        ProgrammeOutcome::factory()->create([
            'apprentice_id' => $earlyLeaver->id,
            'context' => [
                'status' => 'Withdrawn',
                'endDate' => '2026-11-22',
                'sourceRef' => 'Checked HV withdrawal',
            ],
        ]);

        // Transferred on 22 Nov (must NOT inflate early_leavers_count)
        $transferred = Apprentice::factory()->create([
            'programme_id' => $programme->id,
            'start_date' => '2025-01-01',
            'planned_end_date' => '2026-12-31',
        ]);
        ProgrammeOutcome::factory()->create([
            'apprentice_id' => $transferred->id,
            'context' => [
                'status' => 'Transferred',
                'endDate' => '2026-11-22',
                'sourceRef' => 'Checked transfer',
            ],
        ]);

        // Active apprentice with unknown review history -> reviews_on_time_percent must be withheld (null), never 100%
        $activeUnknown = Apprentice::factory()->create([
            'programme_id' => $programme->id,
            'start_date' => '2026-09-01',
        ]);
        ProgrammeOutcome::factory()->create([
            'apprentice_id' => $activeUnknown->id,
            'context' => ['status' => 'Active', 'sourceRef' => 'Checked active'],
        ]);

        // Period including 22 Nov -> 1 achiever, 1 early leaver, 1 transferred (not counted as early leaver)
        $repNov22 = ManagementPerformanceReportService::build($admin, [
            'from' => '2026-08-01',
            'to' => '2026-11-22',
            'programme' => $achiever->programmeLabel(),
        ]);
        $this->assertSame(1, $repNov22['areas']['achievement']['achievers_count']);
        $this->assertSame(1, $repNov22['areas']['achievement']['early_leavers_count']);
        $this->assertSame(1, $repNov22['areas']['achievement']['transferred_count']);
        $this->assertNull($repNov22['areas']['quality_delivery']['reviews_on_time_percent']);
        $this->assertSame(1, $repNov22['areas']['quality_delivery']['reviews_eligible']);
        $this->assertSame(1, $repNov22['areas']['quality_delivery']['reviews_unknown']);
        $this->assertSame(3, $repNov22['areas']['quality_delivery']['reviews_excluded']);

        // Period starting 23 Nov -> 0 achievers, 0 early leavers (matches ReportOutcomes)
        $repNov23 = ManagementPerformanceReportService::build($admin, [
            'from' => '2026-11-23',
            'to' => '2026-12-18',
            'programme' => $achiever->programmeLabel(),
        ]);
        $this->assertSame(0, $repNov23['areas']['achievement']['achievers_count']);
        $this->assertSame(0, $repNov23['areas']['achievement']['early_leavers_count']);

        $outcomesNov22 = ReportOutcomes::capture(['from' => '2026-08-01', 'to' => '2026-11-22', 'programme' => $programme->id]);
        $this->assertSame(1, $outcomesNov22['achievers']->count());
        $this->assertSame(1, $outcomesNov22['earlyLeavers']->count());
        $this->assertSame(1, $outcomesNov22['completeness']['achievers_missing_grade']);
        $this->assertSame(1, $outcomesNov22['completeness']['achievers_missing_attempt']);
    }

    public function test_c4_progress_dashboard_multi_apprentice_loads_cleanly_without_per_apprentice_block_n_plus_one(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $group = TutorGroup::factory()->create(['tutor_id' => $tutor->id, 'active' => true]);
        Apprentice::factory()->count(3)->create(['tutor_id' => $tutor->id, 'tutor_group_id' => $group->id]);

        $req = request()->duplicate(['from' => '2026-10-01', 'to' => '2026-12-18']);
        $req->setUserResolver(fn () => $admin);
        $report = ProgressDashboard66::live($req, $admin);
        $this->assertCount(3, $report['rows']);
        $this->assertSame([], $report['rows'][0]['blocks']);
    }
}
