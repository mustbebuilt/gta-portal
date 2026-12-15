<?php

namespace Tests\Feature;

use App\Mail\CompletedProgressReviewMail;
use App\Mail\PortalCommunicationMail;
use App\Models\Apprentice;
use App\Models\AttendanceMark;
use App\Models\CommunicationDelivery;
use App\Models\ElectronicReviewPacket;
use App\Models\ElectronicReviewSigner;
use App\Models\Employer;
use App\Models\EmployerApprenticeGrant;
use App\Models\LearningTask;
use App\Models\Programme;
use App\Models\ProgressReviewDraft;
use App\Models\ReviewPdfDelivery;
use App\Models\RolReviewAction;
use App\Models\SignedReviewRecord;
use App\Models\SupportCapability;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\AttendanceFollowup;
use App\Support\CommunicationDispatcher;
use App\Support\ElectronicReviews;
use App\Support\EmployerActions;
use App\Support\LifecycleCommunicationEvents;
use App\Support\MarkingSla;
use App\Support\ReviewPdfDistribution;
use App\Support\StaffPriorityDigestService;
use App\Support\UkWorkingCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class Patch082PilotIsolationAndSlaTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function enableComms(?array $pilotAllowed = null, bool $pilotOnly = false): void
    {
        config([
            'communications.enabled' => true,
            'communications.access_reminders' => true,
            'communications.monday_summary' => true,
            'communications.staff_priorities' => true,
            'communications.session_changes' => true,
            'communications.confidential_support' => true,
            'communications.breaks_return' => true,
            'communications.completion_destination' => true,
            'communications.review_reminders' => true,
            'communications.lifecycle_events' => true,
            'communications.sms_enabled' => false,
            'communications.pilot_only' => $pilotOnly,
            'communications.pilot_allowed_recipients' => $pilotAllowed ?? [],
        ]);
    }

    public function test_cn12_unexplained_absence_same_day_tutor_followup_deduped_and_cancelled_on_correction(): void
    {
        $this->enableComms();
        Mail::fake();

        $now = CarbonImmutable::parse('2026-12-15 11:00:00', UkWorkingCalendar::TIMEZONE);
        $this->travelTo($now);

        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $learnerUser = User::factory()->create(['role' => 'apprentice', 'active' => true]);
        $group = TutorGroup::factory()->create(['tutor_id' => $tutor->id]);
        $apprentice = Apprentice::factory()->create([
            'user_id' => $learnerUser->id,
            'tutor_id' => $tutor->id,
            'tutor_group_id' => $group->id,
        ]);
        $session = TrainingSession::factory()->create([
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'session_date' => '2026-12-15',
            'start_time' => '09:00',
            'end_time' => '16:00',
            'members' => [$apprentice->id],
        ]);

        AttendanceMark::create([
            'training_session_id' => $session->id,
            'apprentice_id' => $apprentice->id,
            'code' => 'A',
            'otj_confirmed' => false,
            'otj_minutes' => 0,
            'parts' => [],
            'recorded_by' => $tutor->id,
        ]);

        AttendanceFollowup::syncAfterRegisterSave($session, $tutor);
        // Repeat save creates zero duplicates.
        AttendanceFollowup::syncAfterRegisterSave($session, $tutor);

        $tutorAlert = CommunicationDelivery::where('event_code', 'CN-12')
            ->where('recipient_user_id', $tutor->id)
            ->sole();

        $this->assertSame('tutor_same_day_followup', $tutorAlert->stage);
        $this->assertSame('provider_accepted', $tutorAlert->status);
        $this->assertSame('2026-12-15', UkWorkingCalendar::toUk($tutorAlert->scheduled_for)->toDateString());
        $this->assertStringContainsString('Same-day follow-up', $tutorAlert->subject);

        // Correct mark away from A -> cancels both queued learner email AND unacknowledged same-day Tutor follow-up.
        AttendanceMark::where('training_session_id', $session->id)->update(['code' => 'O']);
        AttendanceFollowup::syncAfterRegisterSave($session, $tutor);

        $this->assertSame('cancelled', $tutorAlert->fresh()->status);
        $this->assertSame(
            'cancelled',
            CommunicationDelivery::where('event_code', 'CN-12')
                ->where('recipient_user_id', $learnerUser->id)
                ->where('channel', 'email')
                ->value('status')
        );
    }

    public function test_cn13_and_cn11_remove_duplicate_alerts_for_inclusion_lead_and_tutor_fallback(): void
    {
        $this->enableComms();
        Mail::fake();

        $tutorAdmin = User::factory()->create(['role' => 'admin', 'active' => true, 'name' => 'Tutor Admin']);
        $lead = User::factory()->create(['role' => 'inclusion_lead', 'active' => true, 'name' => 'Inclusion Lead']);
        SupportCapability::create([
            'user_id' => $lead->id,
            'duty' => 'lead',
            'scope' => 'all',
            'apprentice_ids' => [],
            'group_ids' => [],
            'version' => 1,
        ]);

        $group = TutorGroup::factory()->create(['tutor_id' => $tutorAdmin->id]);
        $apprentice = Apprentice::factory()->create([
            'tutor_id' => $tutorAdmin->id,
            'tutor_group_id' => $group->id,
        ]);

        $s1 = TrainingSession::factory()->create([
            'tutor_group_id' => $group->id,
            'created_by' => $tutorAdmin->id,
            'session_date' => '2026-12-08',
            'start_time' => '09:00',
            'end_time' => '16:00',
            'members' => [$apprentice->id],
        ]);
        $s2 = TrainingSession::factory()->create([
            'tutor_group_id' => $group->id,
            'created_by' => $tutorAdmin->id,
            'session_date' => '2026-12-10',
            'start_time' => '09:00',
            'end_time' => '16:00',
            'members' => [$apprentice->id],
        ]);

        // Unallocated repeated absence (A twice) -> Inclusion Lead receives EXACTLY ONE alert, not two.
        AttendanceMark::create(['training_session_id' => $s1->id, 'apprentice_id' => $apprentice->id, 'code' => 'A', 'otj_confirmed' => false, 'otj_minutes' => 0, 'parts' => [], 'recorded_by' => $tutorAdmin->id]);
        AttendanceMark::create(['training_session_id' => $s2->id, 'apprentice_id' => $apprentice->id, 'code' => 'A', 'otj_confirmed' => false, 'otj_minutes' => 0, 'parts' => [], 'recorded_by' => $tutorAdmin->id]);
        AttendanceFollowup::syncAfterRegisterSave($s2, $tutorAdmin);

        $this->assertSame(1, RolReviewAction::where('apprentice_id', $apprentice->id)->count());
        $this->assertSame(1, CommunicationDelivery::where('event_code', 'CN-13')->where('recipient_user_id', $lead->id)->count());

        // CN-11 missing mark where Tutor === Manager/Admin -> exact 1 portal alert per ended session.
        $ended = TrainingSession::factory()->create([
            'tutor_group_id' => $group->id,
            'created_by' => $tutorAdmin->id,
            'name' => 'Friday Workshop',
            'session_date' => '2026-12-11',
            'start_time' => '09:00',
            'end_time' => '16:00',
            'members' => [$apprentice->id],
        ]);
        LifecycleCommunicationEvents::processIncompleteRegisterPrompts(CarbonImmutable::parse('2026-12-14 09:30:00', UkWorkingCalendar::TIMEZONE));

        $this->assertSame(
            1,
            CommunicationDelivery::where('event_code', 'CN-11')
                ->where('source_id', $ended->id)
                ->where('recipient_user_id', $tutorAdmin->id)
                ->count()
        );
    }

    public function test_cn17_uses_5_uk_working_days_initial_and_3_uk_working_days_resubmission_and_dedupes_digest(): void
    {
        $this->enableComms();
        Mail::fake();

        // Admin/Tutor same person tests zero duplicate CN-17 alert + 5/3 working day math.
        $tutorManager = User::factory()->create(['role' => 'admin', 'active' => true]);
        $learnerUser = User::factory()->create(['role' => 'apprentice', 'active' => true]);
        $group = TutorGroup::factory()->create(['tutor_id' => $tutorManager->id]);
        $apprentice = Apprentice::factory()->create([
            'user_id' => $learnerUser->id,
            'tutor_id' => $tutorManager->id,
            'tutor_group_id' => $group->id,
        ]);

        // Initial submission on Thursday 2026-04-30 14:00 UK.
        // Fri 2026-05-01 = 1wd, Sat/Sun skipped, Mon 2026-05-04 (Early May Bank Holiday) skipped,
        // Tue 05-05 = 2wd, Wed 05-06 = 3wd, Thu 05-07 = 4wd, Fri 2026-05-08 = 5wd.
        $initialTask = LearningTask::factory()->create([
            'apprentice_id' => $apprentice->id,
            'status' => 'Awaiting marking',
            'submitted_at' => CarbonImmutable::parse('2026-04-30 14:00:00', UkWorkingCalendar::TIMEZONE)->utc(),
            'submissions' => [['version' => 1, 'decision' => null, 'submitted_at' => '2026-04-30T13:00:00Z']],
        ]);

        $at4wd = CarbonImmutable::parse('2026-05-07 15:00:00', UkWorkingCalendar::TIMEZONE);
        $this->assertFalse(MarkingSla::isLate($initialTask, $at4wd));
        $this->assertSame([], LifecycleCommunicationEvents::processLateMarkingPrompts($initialTask, $at4wd));

        $at5wd = CarbonImmutable::parse('2026-05-08 09:00:00', UkWorkingCalendar::TIMEZONE);
        $this->assertTrue(MarkingSla::isLate($initialTask, $at5wd));
        $this->assertSame('2026-05-08', MarkingSla::dueDate($initialTask)?->toDateString());

        $lateInitial = LifecycleCommunicationEvents::processLateMarkingPrompts($initialTask, $at5wd);
        // Deduplicated: Tutor === Admin/Manager receives exact 1 alert, and Apprentice receives 0.
        $this->assertCount(1, $lateInitial);
        $this->assertSame('late_5wd_initial_marking', $lateInitial[0]->stage);
        $this->assertSame(0, CommunicationDelivery::where('event_code', 'CN-17')->where('recipient_user_id', $learnerUser->id)->count());

        // Resubmission (prior decision 'Referred', version 2) submitted Tue 2026-05-05 10:00 UK -> late at 3wd (Fri 2026-05-08).
        $resubTask = LearningTask::factory()->create([
            'apprentice_id' => $apprentice->id,
            'reference' => 'b1-t4',
            'status' => 'Awaiting marking',
            'submitted_at' => CarbonImmutable::parse('2026-05-05 10:00:00', UkWorkingCalendar::TIMEZONE)->utc(),
            'submissions' => [
                ['version' => 1, 'decision' => 'Referred', 'submitted_at' => '2026-04-20T10:00:00Z'],
                ['version' => 2, 'decision' => null, 'submitted_at' => '2026-05-05T09:00:00Z'],
            ],
        ]);

        $at2wd = CarbonImmutable::parse('2026-05-07 15:00:00', UkWorkingCalendar::TIMEZONE);
        $this->assertFalse(MarkingSla::isLate($resubTask, $at2wd));
        $this->assertSame([], LifecycleCommunicationEvents::processLateMarkingPrompts($resubTask, $at2wd));

        $lateResub = LifecycleCommunicationEvents::processLateMarkingPrompts($resubTask, $at5wd);
        $this->assertCount(1, $lateResub);
        $this->assertSame('late_3wd_resubmission_marking', $lateResub[0]->stage);

        // StaffPriorityDigestService CN-09 uses 5/3 working-day rule too.
        $items = StaffPriorityDigestService::itemsForStaff($tutorManager, $at5wd);
        $markingItem = collect($items)->firstWhere('kind', 'marking');
        $this->assertNotNull($markingItem);
        $this->assertStringContainsString('5wd initial / 3wd resubmission', $markingItem['label']);
    }

    public function test_pilot_isolation_excludes_non_pilot_recipients_including_retries_fallback_staff_and_review_pdfs_then_switches_off(): void
    {
        Storage::fake('local');
        Mail::fake();

        $pilotLearner = User::factory()->create(['role' => 'apprentice', 'active' => true, 'email' => 'jonmace+p08-apprentice@doncastergta.co.uk', 'email_verified_at' => now()]);
        $pilotTutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email' => 'jonmace+p08-tutor@doncastergta.co.uk', 'email_verified_at' => now()]);
        $pilotEmployer = User::factory()->create(['role' => 'employer', 'active' => true, 'email' => 'jonmace+p08-employer@doncastergta.co.uk', 'email_verified_at' => now()]);

        $nonPilotLearner = User::factory()->create(['role' => 'apprentice', 'active' => true, 'email' => 'nonpilot.learner@example.test', 'email_verified_at' => now()]);
        $nonPilotEmployer = User::factory()->create(['role' => 'employer', 'active' => true, 'email' => 'nonpilot.employer@example.test', 'email_verified_at' => now()]);
        $nonPilotAdmin = User::factory()->create(['role' => 'admin', 'active' => true, 'email' => 'real.admin@example.test', 'email_verified_at' => now()]);
        $nonPilotManager = User::factory()->create(['role' => 'manager', 'active' => true, 'email' => 'real.manager@example.test', 'email_verified_at' => now()]);

        $this->enableComms(
            pilotAllowed: [
                'jonmace+p08-apprentice@doncastergta.co.uk',
                'jonmace+p08-tutor@doncastergta.co.uk',
                'jonmace+p08-employer@doncastergta.co.uk',
            ],
            pilotOnly: true
        );

        // 1. Direct and fallback staff selection strictly excludes nonPilotAdmin and nonPilotManager.
        $selectedStaff = CommunicationDispatcher::selectStaffRecipients([$nonPilotAdmin, $nonPilotManager, $pilotTutor]);
        $this->assertCount(1, $selectedStaff);
        $this->assertSame($pilotTutor->id, $selectedStaff[0]->id);

        // 2. Dispatch for pilot user succeeds; non-pilot user & non-pilot admin are suppressed before send.
        $pilotDelivery = CommunicationDispatcher::queue('CN-08', 'monday_summary', 'test_pilot', 1, 1, $pilotLearner, 'initial', 'email', ['subject' => 'Pilot test']);
        $nonPilotDelivery = CommunicationDispatcher::queue('CN-08', 'monday_summary', 'test_pilot', 1, 1, $nonPilotLearner, 'initial', 'email', ['subject' => 'Non-pilot blocked']);
        $fallbackDelivery = CommunicationDispatcher::queue('CN-08', 'monday_summary', 'test_pilot', 2, 1, $nonPilotAdmin, 'fallback_admin', 'portal', ['subject' => 'Fallback blocked']);

        $this->assertSame('provider_accepted', CommunicationDispatcher::dispatch($pilotDelivery)->status);
        $this->assertSame('excluded_outside_pilot', CommunicationDispatcher::dispatch($nonPilotDelivery)->failure_reason);
        $this->assertSame('excluded_outside_pilot', CommunicationDispatcher::dispatch($fallbackDelivery)->failure_reason);

        // 3. Retry of a previously failed/held delivery for nonPilotEmployer MUST ALSO remain suppressed.
        $retryBlocked = CommunicationDispatcher::queue('CN-14', 'lifecycle_events', 'test_retry', 9, 1, $nonPilotEmployer, 'retry', 'email', ['status' => 'failed', 'subject' => 'Retry blocked']);
        $retried = CommunicationDispatcher::retryFailed($retryBlocked, $pilotTutor);
        $this->assertSame('suppressed', $retried->status);
        $this->assertSame('excluded_outside_pilot', $retried->failure_reason);

        Mail::assertSent(PortalCommunicationMail::class, 1);
        Mail::assertSent(PortalCommunicationMail::class, fn (PortalCommunicationMail $m) => $m->hasTo('jonmace+p08-apprentice@doncastergta.co.uk'));
        Mail::assertNotSent(PortalCommunicationMail::class, fn (PortalCommunicationMail $m) => $m->hasTo('nonpilot.learner@example.test') || $m->hasTo('nonpilot.employer@example.test') || $m->hasTo('real.admin@example.test'));

        // 4. CN-27 ReviewPdfDistribution excludes nonPilotEmployer while delivering to pilotTutor & pilotLearner.
        $employer = Employer::factory()->create();
        $apprentice = Apprentice::factory()->create([
            'user_id' => $pilotLearner->id,
            'tutor_id' => $pilotTutor->id,
            'employer_id' => $employer->id,
        ]);
        $grant = EmployerApprenticeGrant::create([
            'employer_id' => $employer->id,
            'apprentice_id' => $apprentice->id,
            'user_id' => $nonPilotEmployer->id,
            'identity_hash' => EmployerActions::identity($nonPilotEmployer),
            'employer_version' => $employer->record_version,
            'identity_reference' => 'NON-PILOT-EMP',
            'verified_by' => $pilotTutor->id,
            'active' => true,
            'version' => 1,
            'history' => [],
        ]);
        $authority = ElectronicReviews::saveAuthority($nonPilotAdmin, (int) ($nonPilotAdmin->auth_version ?? 0), $apprentice->fresh(), $grant, [
            'version' => 0,
            'authority_reference' => 'Non-pilot employer signing authority check',
            'expires_on' => now()->addMonths(3)->toDateString(),
        ]);
        $draft = ProgressReviewDraft::create([
            'apprentice_id' => $apprentice->id,
            'author_id' => $pilotTutor->id,
            'fields' => ['reviewDate' => '2026-12-15'],
            'source_snapshot' => [],
            'history' => [],
            'version' => 1,
        ]);
        Storage::disk('local')->put('private/review-test.pdf', '%PDF-1.4 fictional');
        $fileMeta = ['disk' => 'local', 'path' => 'private/review-test.pdf', 'sha256' => hash('sha256', '%PDF-1.4 fictional')];
        $record = SignedReviewRecord::create([
            'apprentice_id' => $apprentice->id,
            'progress_review_draft_id' => $draft->id,
            'review_version' => 1,
            'meeting_date' => '2026-12-15',
            'file' => $fileMeta,
            'snapshot' => ['origin' => 'electronic', 'review_version' => 1],
            'snapshot_hash' => hash('sha256', 'snap'),
            'prepared_by' => $pilotTutor->id,
            'checked_by' => $pilotTutor->id,
            'checked_at' => now(),
            'history' => [],
        ]);
        $packet = ElectronicReviewPacket::create([
            'id' => (string) Str::uuid(),
            'apprentice_id' => $apprentice->id,
            'progress_review_draft_id' => $draft->id,
            'prepared_by' => $pilotTutor->id,
            'state' => 'Checked',
            'expires_on' => '2026-12-25',
            'signed_review_record_id' => $record->id,
            'snapshot' => ['binding' => ['review_version' => 1, 'authority_id' => $authority->id]],
            'snapshot_hash' => hash('sha256', 'pkt'),
        ]);
        ElectronicReviewSigner::create([
            'id' => (string) Str::uuid(),
            'packet_id' => $packet->id,
            'user_id' => $nonPilotEmployer->id,
            'role' => 'employer',
            'expected_name' => $nonPilotEmployer->name,
            'identity_hash' => EmployerActions::identity($nonPilotEmployer),
            'auth_version' => (int) ($nonPilotEmployer->auth_version ?? 0),
            'state' => 'Signed',
            'attested_at' => now(),
        ]);

        ReviewPdfDistribution::dispatchForCompleted($packet, $record, $pilotTutor);
        $this->assertSame('sent', ReviewPdfDelivery::where('recipient_role', 'tutor')->value('status'));
        $this->assertSame('sent', ReviewPdfDelivery::where('recipient_role', 'apprentice')->value('status'));
        $empPdfDelivery = ReviewPdfDelivery::where('recipient_role', 'employer')->sole();
        $this->assertSame('held', $empPdfDelivery->status);
        $this->assertStringContainsString('outside controlled pilot', (string) $empPdfDelivery->hold_reason);
        Mail::assertSent(CompletedProgressReviewMail::class, 2);
        Mail::assertNotSent(CompletedProgressReviewMail::class, fn (CompletedProgressReviewMail $m) => $m->hasTo('nonpilot.employer@example.test'));

        // Retry on packet still holds non-pilot employer!
        ReviewPdfDistribution::retryFailed($pilotTutor, (int) ($pilotTutor->auth_version ?? 0), $packet);
        $this->assertSame('held', $empPdfDelivery->fresh()->status);

        // 5. Fail-closed when pilot_only=true and empty allow-list, then returning switches to false holds external mail.
        config(['communications.pilot_allowed_recipients' => []]);
        $failClosed = CommunicationDispatcher::queue('CN-08', 'monday_summary', 'test_fc', 1, 1, $pilotLearner, 'fc', 'email', ['subject' => 'Fail closed']);
        $this->assertSame('excluded_outside_pilot', CommunicationDispatcher::dispatch($failClosed)->failure_reason);

        config(['communications.enabled' => false, 'communications.monday_summary' => false, 'communications.pilot_only' => false]);
        $switchedOff = CommunicationDispatcher::queue('CN-08', 'monday_summary', 'test_off', 1, 1, $pilotLearner, 'off', 'email', ['subject' => 'Switch off']);
        $this->assertSame('workflow_disabled', CommunicationDispatcher::dispatch($switchedOff)->failure_reason);
    }

    public function test_comms_pilot_check_command_reports_switches_migrations_scheduler_terms_and_cover_gaps_read_only(): void
    {
        TutorGroup::factory()->create(['reference' => 'GAP-GRP-01', 'name' => 'Gap Group Without Manager Grant']);

        $this->artisan('gta:comms-pilot-check')
            ->assertExitCode(0);

        $report = \App\Support\CommunicationsPilotAudit::inspect();
        $this->assertFalse($report['writes_performed']);
        $this->assertFalse($report['sends_performed']);
        $this->assertFalse($report['deployed_configuration']['communications_switches']['enabled']);
        $this->assertFalse($report['deployed_configuration']['communications_switches']['sms_enabled']);
        $this->assertSame('same_day', $report['deployed_configuration']['sla_rules']['cn12_tutor_followup']);
        $this->assertSame(5, $report['deployed_configuration']['sla_rules']['cn17_initial_working_days']);
        $this->assertSame(3, $report['deployed_configuration']['sla_rules']['cn17_resubmission_working_days']);
        $this->assertTrue($report['migrations']['all_present']);
        $this->assertNotEmpty($report['outstanding_terms_dates']['outstanding_items']);
        $this->assertGreaterThanOrEqual(1, $report['named_centre_cover_gaps']['groups_with_gaps_count']);
    }
}
