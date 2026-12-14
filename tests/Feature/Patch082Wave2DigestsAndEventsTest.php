<?php

namespace Tests\Feature;

use App\Mail\PortalCommunicationMail;
use App\Models\Apprentice;
use App\Models\CommunicationDelivery;
use App\Models\DailyPriorityDigest;
use App\Models\Employer;
use App\Models\EmployerApprenticeGrant;
use App\Models\LearningTask;
use App\Models\Programme;
use App\Models\ProgrammeOutcome;
use App\Models\RolScore;
use App\Models\SmartAction;
use App\Models\StaffDuty;
use App\Models\SupportConcern;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Models\User;
use App\Models\WeeklyApprenticeSummary;
use App\Support\EmployerActions;
use App\Support\LifecycleCommunicationEvents;
use App\Support\MondayApprenticeSummaryService;
use App\Support\RiskOfLeaving;
use App\Support\StaffPriorityDigestService;
use App\Support\UkWorkingCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\CreatesOperationalPlan;
use Tests\TestCase;

class Patch082Wave2DigestsAndEventsTest extends TestCase
{
    use CreatesOperationalPlan, LazilyRefreshDatabase;

    private function enableWave2Comms(): void
    {
        config([
            'communications.enabled' => true,
            'communications.monday_summary' => true,
            'communications.staff_priorities' => true,
            'communications.review_reminders' => true,
            'communications.lifecycle_events' => true,
        ]);
    }

    public function test_qa02_cn08_monday_summary_bank_holiday_deferral_refresh_guard_break_skip_and_no_sensitive_leaks(): void
    {
        $this->enableWave2Comms();
        Mail::fake();

        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'name' => 'Sam Tutor']);
        $learnerUser = User::factory()->create(['role' => 'apprentice', 'active' => true]);
        $breakUser = User::factory()->create(['role' => 'apprentice', 'active' => true]);
        $endedUser = User::factory()->create(['role' => 'apprentice', 'active' => true]);
        $otherLearner = User::factory()->create(['role' => 'apprentice', 'active' => true]);

        $prog = Programme::factory()->create(['active' => true]);
        $group = TutorGroup::factory()->create(['tutor_id' => $tutor->id, 'programme_id' => $prog->id, 'name' => 'Doncaster Group A']);

        $activeApp = Apprentice::factory()->create([
            'user_id' => $learnerUser->id,
            'tutor_id' => $tutor->id,
            'tutor_group_id' => $group->id,
            'programme_id' => $prog->id,
            'first_name' => 'Alex',
            'start_date' => '2026-01-10',
        ]);
        $breakApp = Apprentice::factory()->create(['user_id' => $breakUser->id, 'tutor_id' => $tutor->id]);
        $endedApp = Apprentice::factory()->create(['user_id' => $endedUser->id, 'tutor_id' => $tutor->id]);

        ProgrammeOutcome::create(['apprentice_id' => $breakApp->id, 'version' => 1, 'context' => ['status' => 'Break in learning']]);
        ProgrammeOutcome::create(['apprentice_id' => $endedApp->id, 'version' => 1, 'context' => ['status' => 'Completed']]);

        // Seed upcoming session + released action + sensitive SupportConcern & RolScore sentinels that MUST stay private.
        TrainingSession::factory()->create([
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'name' => 'Wednesday Workshop Session',
            'session_date' => '2026-05-06',
            'start_time' => '09:00',
            'end_time' => '16:00',
            'members' => [$activeApp->id, $breakApp->id, $endedApp->id],
        ]);
        SmartAction::factory()->create([
            'apprentice_id' => $activeApp->id,
            'created_by' => $tutor->id,
            'title' => 'Complete inspection job card',
            'owner' => 'Apprentice',
            'due_date' => '2026-05-08',
            'action_number' => 1,
        ]);
        SupportConcern::factory()->create([
            'apprentice_id' => $activeApp->id,
            'initial_note' => 'CONFIDENTIAL-SAFEGUARDING-SENTINEL-082',
        ]);
        $rule = RiskOfLeaving::ensureActiveRuleVersion();
        RolScore::create([
            'apprentice_id' => $activeApp->id,
            'rule_version_id' => $rule->id,
            'rule_version_code' => $rule->version_code,
            'source_period_start' => '2026-04-01',
            'source_period_end' => '2026-04-30',
            'run_key' => '2026-W18',
            'trigger_source' => 'weekly',
            'score' => 78,
            'band' => RolScore::BAND_PRIORITY,
            'assessed' => true,
            'points_by_factor' => [],
            'reasons' => ['Fictional sentinel reason'],
            'missing_inputs' => [],
            'inputs_snapshot' => [],
            'calculated_at' => now(),
        ]);

        // 1. Bank Holiday Monday 2026-05-04 09:30 -> deferred (target Tuesday 2026-05-05), 0 sends.
        $bankHolidayMon = CarbonImmutable::parse('2026-05-04 09:30:00', UkWorkingCalendar::TIMEZONE);
        $this->travelTo($bankHolidayMon);
        $rHol1 = MondayApprenticeSummaryService::run($bankHolidayMon);
        $rHol2 = MondayApprenticeSummaryService::run($bankHolidayMon);
        $this->assertSame('deferred_not_target_working_day', $rHol1['status']);
        $this->assertSame('2026-05-05', $rHol1['target_date']);
        $this->assertSame(0, $rHol2['sent']);
        Mail::assertNothingSent();

        // 2. Next working day Tuesday 2026-05-05 09:30 before weekly refresh completes -> deferred + Admin portal alert!
        $tuesday = CarbonImmutable::parse('2026-05-05 09:30:00', UkWorkingCalendar::TIMEZONE);
        $this->travelTo($tuesday);
        // Remove RolScore calculated_at from this week check temporarily by wiping rol_scores so refresh pending triggers.
        RolScore::query()->update(['calculated_at' => '2026-04-20 09:00:00']);
        $rDelayed = MondayApprenticeSummaryService::run($tuesday);
        $this->assertSame('deferred_refresh_pending', $rDelayed['status']);
        Mail::assertNothingSent();
        $this->assertDatabaseHas('communication_deliveries', [
            'event_code' => 'CN-08',
            'channel' => 'portal',
            'recipient_user_id' => $admin->id,
        ]);

        // 3. Record 09:00 refresh completion & run twice on Tuesday -> exact 1 summary for activeApp, skip break & ended!
        MondayApprenticeSummaryService::recordRefreshCompleted($tuesday);
        $rTue1 = MondayApprenticeSummaryService::run($tuesday);
        $rTue2 = MondayApprenticeSummaryService::run($tuesday);

        $this->assertSame('completed', $rTue1['status']);
        $this->assertSame(1, $rTue1['sent']);
        $this->assertSame(1, $rTue1['skipped_break']);
        $this->assertSame(1, $rTue1['skipped_ended']);
        $this->assertSame(0, $rTue2['sent']);
        $this->assertSame(1, $rTue2['already_recorded']);
        Mail::assertSent(PortalCommunicationMail::class, 1);

        $summary = WeeklyApprenticeSummary::where('apprentice_id', $activeApp->id)->sole();
        $this->actingAs($learnerUser)->get(route('my-week.show'))
            ->assertOk()
            ->assertSee('Your week at GTA – 5 May 2026')
            ->assertSee('Wednesday Workshop Session')
            ->assertDontSee('CONFIDENTIAL-SAFEGUARDING-SENTINEL-082')
            ->assertDontSee('Priority')
            ->assertDontSee('78');
        $this->assertNotNull($summary->fresh()->viewed_at);

        // Another learner cannot open this summary.
        $this->actingAs($otherLearner)->get(route('my-week.version', $summary))->assertForbidden();
    }

    public function test_cn09_cn11_staff_priorities_deduplicate_duties_skip_holidays_and_handle_missing_marks(): void
    {
        $this->enableWave2Comms();
        Mail::fake();

        $tutorAndMentor = User::factory()->create(['role' => 'tutor', 'active' => true, 'name' => 'Multi Duty Staff']);
        StaffDuty::create(['user_id' => $tutorAndMentor->id, 'mentor' => true, 'careers_adviser' => false, 'maths_tutor' => false, 'english_tutor' => false, 'version' => 1, 'history' => []]);
        $group = TutorGroup::factory()->create(['tutor_id' => $tutorAndMentor->id]);
        $apprentice = Apprentice::factory()->create([
            'tutor_id' => $tutorAndMentor->id,
            'mentor_id' => $tutorAndMentor->id,
            'tutor_group_id' => $group->id,
        ]);

        // Submitted task awaiting marking + ended unmarked session yesterday.
        LearningTask::factory()->create([
            'apprentice_id' => $apprentice->id,
            'status' => 'Awaiting marking',
            'submitted_at' => now()->subDays(9),
        ]);
        $ended = TrainingSession::factory()->create([
            'tutor_group_id' => $group->id,
            'created_by' => $tutorAndMentor->id,
            'name' => 'Ended Thursday Session',
            'session_date' => '2026-12-10',
            'start_time' => '09:00',
            'end_time' => '12:00',
            'members' => [$apprentice->id],
        ]);

        // Sunday -> skipped cleanly.
        $sunday = CarbonImmutable::parse('2026-12-13 09:00:00', UkWorkingCalendar::TIMEZONE);
        $this->assertSame('skipped_non_working_day', StaffPriorityDigestService::run($sunday)['status']);
        Mail::assertNothingSent();

        // Monday 09:00 -> exact ONE combined digest email + portal snapshot even with multiple duties.
        $monday = CarbonImmutable::parse('2026-12-14 09:00:00', UkWorkingCalendar::TIMEZONE);
        $this->travelTo($monday);
        $res1 = StaffPriorityDigestService::run($monday);
        $res2 = StaffPriorityDigestService::run($monday);

        $this->assertSame(1, $res1['sent']);
        $this->assertSame(0, $res2['sent']);
        Mail::assertSent(PortalCommunicationMail::class, 1);

        $digest = DailyPriorityDigest::where('user_id', $tutorAndMentor->id)->sole();
        $this->assertGreaterThanOrEqual(2, $digest->item_count);
        $this->actingAs($tutorAndMentor)->get(route('staff-priorities.show'))
            ->assertOk()
            ->assertSee('Your staff priorities')
            ->assertSee('awaiting marking')
            ->assertSee('missing attendance marks');

        // CN-11: Missing marks prompt goes to Tutor/cover, NEVER alerts apprentice.
        $learnerUser = User::factory()->create(['role' => 'apprentice', 'active' => true]);
        $apprentice->update(['user_id' => $learnerUser->id]);
        LifecycleCommunicationEvents::processIncompleteRegisterPrompts($monday);
        $this->assertSame(0, CommunicationDelivery::where('event_code', 'CN-11')->where('recipient_user_id', $learnerUser->id)->count());
        $this->assertGreaterThanOrEqual(1, CommunicationDelivery::where('event_code', 'CN-11')->where('recipient_user_id', $tutorAndMentor->id)->count());
    }

    public function test_cn05_cn06_cn07_and_cn15_to_cn22_assessment_events(): void
    {
        $this->enableWave2Comms();
        Mail::fake();

        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $mentor = User::factory()->create(['role' => 'mentor', 'active' => true]);
        $learnerUser = User::factory()->create(['role' => 'apprentice', 'active' => true]);
        $empUser = User::factory()->create(['role' => 'employer', 'active' => true]);
        $employer = Employer::factory()->create();
        $apprentice = Apprentice::factory()->create([
            'user_id' => $learnerUser->id,
            'tutor_id' => $tutor->id,
            'mentor_id' => $mentor->id,
            'employer_id' => $employer->id,
        ]);
        EmployerApprenticeGrant::create([
            'employer_id' => $employer->id,
            'apprentice_id' => $apprentice->id,
            'user_id' => $empUser->id,
            'identity_hash' => EmployerActions::identity($empUser),
            'employer_version' => $employer->record_version,
            'identity_reference' => 'EMP-GRANT-01',
            'verified_by' => $tutor->id,
            'active' => true,
            'version' => 1,
            'history' => [],
        ]);

        // CN-05 late booking (1 wd ahead) skips extra 2-working-day reminder.
        $this->travelTo(CarbonImmutable::parse('2026-12-14 09:00:00', UkWorkingCalendar::TIMEZONE));
        $cn05 = LifecycleCommunicationEvents::notifyFirstTrainingDay($apprentice, '2026-12-15', '09:00', 'Doncaster', ['Safety boots']);
        $this->assertCount(4, $cn05); // portal+email for learner + employer, 0 2wd reminder

        // CN-06 Training plan informational -> 0 email; actionRequired -> email.
        LifecycleCommunicationEvents::notifyTrainingPlan($apprentice, 1, false);
        $this->assertSame(0, CommunicationDelivery::where('event_code', 'CN-06')->where('channel', 'email')->count());
        LifecycleCommunicationEvents::notifyTrainingPlan($apprentice, 2, true);
        $this->assertSame(2, CommunicationDelivery::where('event_code', 'CN-06')->where('channel', 'email')->count());

        // CN-07 Voluntary questionnaire never sends 3d reminder or overdue owner chase.
        $this->assertSame([], LifecycleCommunicationEvents::notifyQuestionnaire($apprentice, 10, 'Voluntary Wellbeing', true, '2026-12-20', true, false, $tutor));

        // CN-15 Work released due before next Monday digest -> sends direct email; normal uses portal only.
        $earlyTask = LearningTask::factory()->create(['apprentice_id' => $apprentice->id, 'due_date' => '2026-12-16']);
        $nextMonday = CarbonImmutable::parse('2026-12-21 09:30:00', UkWorkingCalendar::TIMEZONE);
        LifecycleCommunicationEvents::notifyWorkReleased($earlyTask, 'Block 1 – Engine Fundamentals', $nextMonday);
        $this->assertSame(1, CommunicationDelivery::where('event_code', 'CN-15')->where('channel', 'email')->count());

        // CN-18 Approved uses summary portal; Referred emails immediately with revised date.
        $referred = LearningTask::factory()->create(['apprentice_id' => $apprentice->id, 'reference' => 'b1-t4', 'status' => 'Referred', 'resit_date' => '2026-12-23']);
        LifecycleCommunicationEvents::notifyMarkingOutcome($referred);
        $this->assertSame(1, CommunicationDelivery::where('event_code', 'CN-18')->where('channel', 'email')->count());

        // CN-21 Maintaining skills suppresses exam prompts cleanly.
        $this->assertSame([], LifecycleCommunicationEvents::notifyFunctionalSkills($apprentice, 'Maths', 'Maintaining skills', '2026-12-22', 'Room 4', $tutor));

        // CN-22 Declined stretch sends 0 prompts or chases.
        $this->assertSame([], LifecycleCommunicationEvents::notifyRecognitionOrStretch($apprentice, 55, 'stretch', true, declined: true));
    }

    public function test_cn23_to_cn35_reviews_otj_10pct_transfers_gateway_and_epa_events(): void
    {
        $this->enableWave2Comms();
        Mail::fake();

        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $newTutor = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $learnerUser = User::factory()->create(['role' => 'apprentice', 'active' => true]);
        $formerEmp = User::factory()->create(['role' => 'employer', 'active' => true]);
        $newEmp = User::factory()->create(['role' => 'employer', 'active' => true]);
        $prog = Programme::factory()->create(['active' => true]);
        $group = TutorGroup::factory()->create(['tutor_id' => $tutor->id, 'programme_id' => $prog->id]);
        $apprentice = Apprentice::factory()->create([
            'user_id' => $learnerUser->id,
            'tutor_id' => $tutor->id,
            'tutor_group_id' => $group->id,
            'programme_id' => $prog->id,
        ]);

        // CN-24 Appointment cancel clears pending deliveries cleanly.
        $booked = LifecycleCommunicationEvents::notifyReviewAppointment(401, 1, 'Published', [$learnerUser, $tutor], '18 Dec 10:00');
        $this->assertNotEmpty($booked);
        $this->assertSame([], LifecycleCommunicationEvents::notifyReviewAppointment(401, 2, 'Cancelled', [$learnerUser, $tutor], '18 Dec 10:00'));

        // CN-25 Tablet signature skips remote chase; remote signer receives CN-25 once.
        $this->assertSame([], LifecycleCommunicationEvents::notifySignatureNeeded('11111111-1111-1111-1111-111111111111', 1, $learnerUser, true));
        $remoteRelease = LifecycleCommunicationEvents::notifySignatureNeeded('11111111-1111-1111-1111-111111111111', 1, $learnerUser, false);
        $this->assertCount(2, $remoteRelease);

        // CN-23 Unbooked review due prompts on 14d, 7d, and due escalation; booking clears.
        $due14 = now()->addDays(14)->toDateString();
        $this->assertCount(1, LifecycleCommunicationEvents::processReviewDueUnbooked($apprentice, $due14, false, $tutor));
        $this->assertSame([], LifecycleCommunicationEvents::processReviewDueUnbooked($apprentice, $due14, true, $tutor));

        // CN-32 Gateway preparation within 4 weeks sends open items per owner; closed items omitted.
        $prep = LifecycleCommunicationEvents::processGatewayPreparation($apprentice, now()->addDays(14)->toDateString(), [$tutor->id => ['OTJ check'], $learnerUser->id => []], $admin);
        $this->assertCount(1, $prep);

        // CN-34 EPA booking reschedule cancels prior reminders cleanly.
        $epa1 = LifecycleCommunicationEvents::notifyEpaBooking($apprentice, 501, 1, now()->addDays(10)->toDateString(), 'Doncaster EPA', [$learnerUser, $tutor]);
        $this->assertGreaterThanOrEqual(4, count($epa1));
        LifecycleCommunicationEvents::notifyEpaBooking($apprentice, 501, 2, now()->addDays(12)->toDateString(), 'Sheffield EPA', [$learnerUser, $tutor]);
        $this->assertSame(0, CommunicationDelivery::where('source_type', 'epa_booking')->where('source_id', 501)->where('source_version', 1)->whereIn('status', ['queued', 'held'])->count());

        // CN-28: 9.99% OTJ gap stays silent; >=10.0% fires; recovery <10% clears.
        $this->assertFalse(LifecycleCommunicationEvents::evaluateOtjShortfall($apprentice, 90.01, 100.0));
        $this->assertTrue(LifecycleCommunicationEvents::evaluateOtjShortfall($apprentice, 90.0, 100.0));
        $this->assertGreaterThanOrEqual(1, CommunicationDelivery::where('event_code', 'CN-28')->count());
        $this->assertFalse(LifecycleCommunicationEvents::evaluateOtjShortfall($apprentice, 95.0, 100.0));

        // CN-30: Employer change notifies apprentice & new employer once.
        LifecycleCommunicationEvents::notifyEmployerOrTutorChange($apprentice, 'employer', $newEmp, '2026-12-20', $formerEmp);
        $this->assertSame(0, CommunicationDelivery::where('event_code', 'CN-30')->where('recipient_user_id', $formerEmp->id)->count());
        $this->assertSame(1, CommunicationDelivery::where('event_code', 'CN-30')->where('channel', 'email')->where('recipient_user_id', $newEmp->id)->count());

        // CN-33: Deferred Gateway decision NEVER runs without independent check and omits approval wording.
        $this->assertSame([], LifecycleCommunicationEvents::notifyGatewayDecision($apprentice, 1, true, false, [$learnerUser]));
        $deferred = LifecycleCommunicationEvents::notifyGatewayDecision($apprentice, 1, false, true, [$learnerUser]);
        $this->assertStringContainsString('deferred', strtolower($deferred[0]->subject));

        // CN-35: EPA retake notifies Tutor for 2-working-day follow-up and keeps unshared outcome from employer.
        LifecycleCommunicationEvents::notifyEpaResult($apprentice, 901, 'Further assessment needed', true, true, $newTutor, $newEmp, shareWithEmployer: false);
        $this->assertSame(0, CommunicationDelivery::where('event_code', 'CN-35')->where('recipient_user_id', $newEmp->id)->count());
        $this->assertDatabaseHas('communication_deliveries', [
            'event_code' => 'CN-35',
            'stage' => 'tutor_retake_2wd',
            'recipient_user_id' => $newTutor->id,
        ]);
    }
}
