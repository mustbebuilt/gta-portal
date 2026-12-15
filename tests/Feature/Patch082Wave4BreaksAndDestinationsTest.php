<?php

namespace Tests\Feature;

use App\Mail\PortalCommunicationMail;
use App\Models\Apprentice;
use App\Models\ApprenticeBreak;
use App\Models\CareersPrompt;
use App\Models\CommunicationDelivery;
use App\Models\DestinationSurveyStage;
use App\Models\Employer;
use App\Models\EmployerApprenticeGrant;
use App\Models\LearningTask;
use App\Models\PostCompletionAccess;
use App\Models\Programme;
use App\Models\ProgrammeOutcome;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\BreakInLearningService;
use App\Support\ConfidentialSupportMessaging;
use App\Support\DestinationOutcomesReportService;
use App\Support\DestinationSurveyService;
use App\Support\EmployerActions;
use App\Support\LifecycleCommunicationEvents;
use App\Support\MondayApprenticeSummaryService;
use App\Support\SupportCapability;
use App\Support\UkWorkingCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreatesOperationalPlan;
use Tests\TestCase;

class Patch082Wave4BreaksAndDestinationsTest extends TestCase
{
    use CreatesOperationalPlan, LazilyRefreshDatabase;

    private function enableWave4Comms(): void
    {
        config([
            'communications.enabled' => true,
            'communications.breaks_return' => true,
            'communications.completion_destination' => true,
            'communications.monday_summary' => true,
            'communications.confidential_support' => true,
            'communications.lifecycle_events' => true,
            'communications.sms_enabled' => false,
        ]);
    }

    /** @return array{admin: User, tutor: User, adviser: User, learnerUser: User, empUser: User, programme: Programme, employer: Employer, group: TutorGroup, apprentice: Apprentice} */
    private function seedApprenticeFixture(string $suffix = 'A'): array
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'name' => 'Admin '.$suffix]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'name' => 'Tutor '.$suffix]);
        $adviser = User::factory()->create(['role' => 'careers_adviser', 'active' => true, 'name' => 'Careers '.$suffix]);
        $learnerUser = User::factory()->create(['role' => 'apprentice', 'active' => true, 'name' => 'Learner '.$suffix]);
        $empUser = User::factory()->create(['role' => 'employer', 'active' => true, 'name' => 'Employer '.$suffix]);

        $programme = Programme::factory()->create(['active' => true]);
        $employer = Employer::factory()->create();
        $group = TutorGroup::factory()->create(['tutor_id' => $tutor->id, 'programme_id' => $programme->id]);
        $apprentice = Apprentice::factory()->create([
            'user_id' => $learnerUser->id,
            'tutor_id' => $tutor->id,
            'careers_adviser_id' => $adviser->id,
            'tutor_group_id' => $group->id,
            'programme_id' => $programme->id,
            'employer_id' => $employer->id,
            'first_name' => 'Alex',
            'last_name' => 'Learner'.$suffix,
            'start_date' => '2026-01-05',
            'planned_end_date' => '2027-06-30',
        ]);
        EmployerApprenticeGrant::create([
            'employer_id' => $employer->id,
            'apprentice_id' => $apprentice->id,
            'user_id' => $empUser->id,
            'identity_hash' => EmployerActions::identity($empUser),
            'employer_version' => $employer->record_version,
            'identity_reference' => 'EMP-W4-'.$suffix,
            'verified_by' => $tutor->id,
            'active' => true,
            'version' => 1,
            'history' => [],
        ]);

        return compact('admin', 'tutor', 'adviser', 'learnerUser', 'empUser', 'programme', 'employer', 'group', 'apprentice');
    }

    public function test_qa08_cn31_break_encryption_routine_suspension_10_5_2_prompts_conflicts_and_admin_only_restart(): void
    {
        $this->enableWave4Comms();
        Mail::fake();

        $f = $this->seedApprenticeFixture('BRK');
        $supportOfficer = User::factory()->create(['role' => 'inclusion_member', 'active' => true]);
        $secretReason = 'RESTRICTED-MEDICAL-LEAVE-REASON-082';

        // 1. Unknown return date with neither expected_return nor next_contact rejected.
        try {
            BreakInLearningService::recordBreak($f['apprentice'], $f['admin'], [
                'start_date' => '2027-01-04',
                'restricted_reason' => $secretReason,
            ]);
            $this->fail('Expected ValidationException when both return and next contact dates are missing.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        // 2. Record break with next_contact_date when expected return unknown -> encrypted at rest, omitted from emails.
        $break = BreakInLearningService::recordBreak($f['apprentice'], $f['admin'], [
            'start_date' => '2027-01-04',
            'next_contact_date' => '2027-02-01', // Monday
            'restricted_reason' => $secretReason,
        ]);

        $rawReason = DB::table('apprentice_breaks')->where('id', $break->id)->value('restricted_reason');
        $this->assertNotSame($secretReason, $rawReason);
        $this->assertStringNotContainsString($secretReason, (string) $rawReason);

        $learnerMail = CommunicationDelivery::where('event_code', 'CN-31')
            ->where('recipient_user_id', $f['learnerUser']->id)
            ->where('channel', 'email')
            ->firstOrFail();
        $employerMail = CommunicationDelivery::where('event_code', 'CN-31')
            ->where('recipient_user_id', $f['empUser']->id)
            ->where('channel', 'email')
            ->firstOrFail();
        $this->assertStringNotContainsString($secretReason, json_encode($learnerMail->toArray()));
        $this->assertStringNotContainsString($secretReason, json_encode($employerMail->toArray()));

        // Employer view never exposes restricted reason.
        $this->actingAs($f['empUser'])->get(route('breaks.show', $f['apprentice']))->assertOk()->assertDontSee($secretReason);

        // Routine weekly & task prompts are suspended during break, while confidential Support contact still works!
        $task = LearningTask::factory()->create(['apprentice_id' => $f['apprentice']->id, 'due_date' => '2027-01-12']);
        $this->assertCount(0, LifecycleCommunicationEvents::notifyWorkReleased($task, 'Block 2', CarbonImmutable::parse('2027-01-11 09:30:00', UkWorkingCalendar::TIMEZONE)));
        MondayApprenticeSummaryService::recordRefreshCompleted(CarbonImmutable::parse('2027-01-11 09:00:00', UkWorkingCalendar::TIMEZONE));
        $this->assertSame(1, MondayApprenticeSummaryService::run(CarbonImmutable::parse('2027-01-11 09:30:00', UkWorkingCalendar::TIMEZONE))['skipped_break']);

        $msg = ConfidentialSupportMessaging::send($supportOfficer, $f['apprentice'], 'Private check-in during break');
        $this->assertNotNull($msg->id);

        // 3. Set confirmed expected_return_date = 2027-02-15 -> cancels stale prompts & resets 10/5/2 working-day cadence.
        $break = BreakInLearningService::updateReturnPlan($break, $f['admin'], ['expected_return_date' => '2027-02-15']);
        $this->assertSame(2, $break->version);

        // 10 working days before 2027-02-15 is 2027-02-01.
        $at10wd = BreakInLearningService::processPreReturnChecks(CarbonImmutable::parse('2027-02-01 09:10:00', UkWorkingCalendar::TIMEZONE));
        $this->assertSame(1, $at10wd['sent_10d']);

        // Learner confirms planned return, Employer requests revised date -> conflicting replies stored on one record, flagged to Admin, NEVER auto-restarts!
        $this->actingAs($f['learnerUser'])->post(route('breaks.reply', $break->id), ['choice' => 'confirm_planned'])->assertRedirect();
        $this->actingAs($f['empUser'])->post(route('breaks.reply', $break->id), [
            'choice' => 'request_revised_date',
            'proposed_date' => '2027-02-22',
        ])->assertRedirect();

        $break->refresh();
        $this->assertSame('confirm_planned', $break->apprentice_reply);
        $this->assertSame('request_revised_date', $break->employer_reply);
        $this->assertNotNull($break->conflict_flagged_at);
        $this->assertSame('active', $break->status);

        // 5 working days before 2027-02-15 is 2027-02-08 -> both already replied, so 0 duplicate reminder sent;
        // 2 working days before 2027-02-15 is 2027-02-11 -> conflict remains unresolved -> alerts Admin & Tutor.
        $at2wd = BreakInLearningService::processPreReturnChecks(CarbonImmutable::parse('2027-02-11 09:10:00', UkWorkingCalendar::TIMEZONE));
        $this->assertSame(1, $at2wd['alerts_2d']);

        // Seed missed training session during break to verify missed-learning summary on return.
        TrainingSession::factory()->create([
            'tutor_group_id' => $f['group']->id,
            'created_by' => $f['tutor']->id,
            'name' => 'Chassis Inspection Session',
            'session_date' => '2027-01-20',
            'members' => [$f['apprentice']->id],
        ]);

        // Tutor, learner, and employer get 403 trying to restart training; ONLY Admin confirms actual return once.
        $this->actingAs($f['tutor'])->post(route('breaks.confirm-return', $break->id), ['actual_return_date' => '2027-02-22'])->assertForbidden();
        $this->actingAs($f['learnerUser'])->post(route('breaks.confirm-return', $break->id), ['actual_return_date' => '2027-02-22'])->assertForbidden();
        $this->actingAs($f['empUser'])->post(route('breaks.confirm-return', $break->id), ['actual_return_date' => '2027-02-22'])->assertForbidden();

        $this->actingAs($f['admin'])->post(route('breaks.confirm-return', $break->id), ['actual_return_date' => '2027-02-22'])->assertRedirect();
        // Repeat confirm is idempotent without duplicate restart emails.
        $returned = BreakInLearningService::confirmActualReturn($break->fresh(), $f['admin'], '2027-02-22');

        $this->assertSame('returned', $returned->status);
        $this->assertSame('2027-02-22', $returned->actual_return_date->toDateString());
        $this->assertCount(1, $returned->missed_learning_summary);
        $this->assertNotNull($returned->suggested_revised_end_date);
        // Agreed planned_end_date stays preserved until formal amendment.
        $this->assertSame('2027-06-30', $f['apprentice']->fresh()->planned_end_date->toDateString());
        // Journey break_events & returnDate updated.
        $outcome = ProgrammeOutcome::where('apprentice_id', $f['apprentice']->id)->firstOrFail();
        $this->assertSame('Active', $outcome->context['status']);
        $this->assertSame('2027-02-22', $outcome->context['returnDate']);
        $this->assertSame('2027-02-22', $outcome->context['break_events'][0]['return_date']);
        // Tutor notified with missed learning count.
        $this->assertSame(1, CommunicationDelivery::where('event_code', 'CN-31')->where('recipient_user_id', $f['tutor']->id)->where('stage', 'return_confirmed_tutor')->where('channel', 'email')->count());
    }

    public function test_qa10_cn36_completion_vs_early_leaver_notices_and_12_month_read_only_boundary(): void
    {
        $this->enableWave4Comms();
        Mail::fake();

        $completer = $this->seedApprenticeFixture('CMP');
        $early = $this->seedApprenticeFixture('EL');

        // Break cannot be recorded as a destination exit while still active.
        BreakInLearningService::recordBreak($early['apprentice'], $early['admin'], [
            'start_date' => '2026-08-01',
            'next_contact_date' => '2026-09-01',
            'restricted_reason' => 'Short break',
        ]);
        try {
            DestinationSurveyService::recordExitAndSchedule($early['apprentice'], $early['admin'], 'early_leaver', '2026-08-15');
            $this->fail('Break must not be accepted as a destination exit.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
        BreakInLearningService::confirmActualReturn(ApprenticeBreak::firstOrFail(), $early['admin'], '2026-09-01');

        // 1. Record verified completer (2026-08-31 -> month-end calendar check + 12 months read-only = 2027-08-31).
        $accessComp = DestinationSurveyService::recordExitAndSchedule(
            $completer['apprentice'],
            $completer['admin'],
            DestinationSurveyService::OUTCOME_COMPLETER,
            '2026-08-31',
            ['certificate_arrangements' => 'Posted via Royal Mail Signed For']
        );
        $this->assertSame('2027-08-31', $accessComp->read_only_until->toDateString());

        $compMail = CommunicationDelivery::where('event_code', 'CN-36')
            ->where('recipient_user_id', $completer['learnerUser']->id)
            ->where('channel', 'email')
            ->firstOrFail();
        $this->assertStringContainsString('Congratulations', implode(' ', $compMail->payload['lines'] ?? []));
        $this->assertSame(1, CommunicationDelivery::where('event_code', 'CN-36')->where('recipient_user_id', $completer['empUser']->id)->where('channel', 'email')->count());

        // 2. Record early leaver -> supportive careers wording, ZERO congratulations, ZERO completer employer notice.
        DestinationSurveyService::recordExitAndSchedule(
            $early['apprentice'],
            $early['admin'],
            DestinationSurveyService::OUTCOME_EARLY_LEAVER,
            '2026-08-31'
        );
        $elMail = CommunicationDelivery::where('event_code', 'CN-36')
            ->where('recipient_user_id', $early['learnerUser']->id)
            ->where('channel', 'email')
            ->firstOrFail();
        $elBody = implode(' ', $elMail->payload['lines'] ?? []);
        $this->assertStringNotContainsString('Congratulations', $elBody);
        $this->assertStringContainsString('Careers', $elBody);
        $this->assertSame(0, CommunicationDelivery::where('event_code', 'CN-36')->where('recipient_user_id', $early['empUser']->id)->count());

        // 3. QA-10 Read-only boundary: Day ON 12-month boundary (2027-08-31) -> GET personal records allowed, POST mutations 403!
        $this->travelTo(CarbonImmutable::parse('2027-08-31 10:00:00', UkWorkingCalendar::TIMEZONE));
        $this->actingAs($completer['learnerUser'])->get(route('home.index'))->assertOk();
        $this->actingAs($completer['learnerUser'])->post(route('my-private-messages.reply'), ['body' => 'Trying write in read-only'])->assertForbidden();

        // Day AFTER 12-month boundary (2027-09-01) -> Portal AND direct links return 403, WHILE public 12-month destination token still works!
        $dayAfter = CarbonImmutable::parse('2027-09-01 10:00:00', UkWorkingCalendar::TIMEZONE);
        $this->travelTo($dayAfter);
        $this->actingAs($completer['learnerUser'])->get(route('home.index'))->assertForbidden();
        $this->actingAs($completer['learnerUser'])->get(route('apprentices.show', $completer['apprentice']))->assertForbidden();

        // Issue & send 12-month destination survey after portal expiry (due 2027-08-31) -> public login-free link still returns 200 and submits!
        $stage12m = DestinationSurveyStage::where('apprentice_id', $completer['apprentice']->id)->where('stage', '12_month')->firstOrFail();
        DestinationSurveyStage::where('apprentice_id', $completer['apprentice']->id)->whereIn('stage', ['30_day', '6_month'])->update(['status' => 'responded', 'responded_at' => now()]);
        $dispatchRes = DestinationSurveyService::processDueStages($dayAfter);
        $token12m = $dispatchRes['issued_tokens'][$stage12m->id];

        $this->get(route('destination-update.show', $token12m))->assertOk()->assertSee('What are you doing now?');
        $this->post(route('destination-update.submit', $token12m), [
            'now' => 'same',
            'industry' => 'yes',
            'promoted' => '1',
        ])->assertOk()->assertSee('Thank you for your update');
        $this->assertSame('responded', $stage12m->fresh()->status);
    }

    public function test_qa09_cn37_stages_month_end_single_reminder_superseded_link_discarded_hidden_fields_replay_and_opt_out(): void
    {
        $this->enableWave4Comms();
        Mail::fake();

        $f = $this->seedApprenticeFixture('STG');
        // Month-end 2026-08-31 -> 30d: 2026-09-30, 6m: 2027-02-28 (no overflow to March!), 12m: 2027-08-31
        DestinationSurveyService::recordExitAndSchedule($f['apprentice'], $f['admin'], 'early_leaver', '2026-08-31');

        $s30 = DestinationSurveyStage::where('apprentice_id', $f['apprentice']->id)->where('stage', '30_day')->firstOrFail();
        $s6 = DestinationSurveyStage::where('apprentice_id', $f['apprentice']->id)->where('stage', '6_month')->firstOrFail();
        $s12 = DestinationSurveyStage::where('apprentice_id', $f['apprentice']->id)->where('stage', '12_month')->firstOrFail();
        $this->assertSame('2026-09-30', $s30->due_date->toDateString());
        $this->assertSame('2027-02-28', $s6->due_date->toDateString());
        $this->assertSame('2027-08-31', $s12->due_date->toDateString());

        // 1. At 30d (2026-09-30), send initial link. Opening link (GET) never submits!
        $d30 = CarbonImmutable::parse('2026-09-30 09:20:00', UkWorkingCalendar::TIMEZONE);
        $this->travelTo($d30);
        $r1 = DestinationSurveyService::processDueStages($d30);
        $initialToken30 = $r1['issued_tokens'][$s30->id];
        $this->get(route('destination-update.show', $initialToken30))->assertOk();
        $this->assertSame('sent', $s30->fresh()->status);

        // 2. At +14 days (2026-10-14), send single reminder -> invalidates initial link! Running again sends NO second reminder!
        $d44 = $d30->addDays(14);
        $this->travelTo($d44);
        $r2 = DestinationSurveyService::processDueStages($d44);
        $this->assertSame(1, $r2['reminded']);
        $reminderToken30 = $r2['issued_tokens'][$s30->id];
        $r2Again = DestinationSurveyService::processDueStages($d44->addDays(7));
        $this->assertSame(0, $r2Again['reminded']);

        // Old superseded link returns 410 invalid state.
        $this->get(route('destination-update.show', $initialToken30))->assertStatus(410);

        // 3. Submit via reminder link choosing 'seeking' while posting stale hidden work answers -> stale fields discarded, single Careers referral opened!
        $this->post(route('destination-update.submit', $reminderToken30), [
            'now' => 'seeking',
            'industry' => 'yes',
            'promoted' => '1',
        ])->assertOk();

        $s30->refresh();
        $this->assertSame('responded', $s30->status);
        $this->assertNull($s30->in_motor_industry);
        $this->assertFalse($s30->promoted);
        $this->assertNotNull($s30->careers_prompt_id);
        $this->assertSame(1, CareersPrompt::where('apprentice_id', $f['apprentice']->id)->where('prompt_kind', 'destination_support')->count());

        // Safe replay/retry: re-opening or re-POSTing shows thank-you without exposing prior answers or creating duplicate Careers referral.
        $this->post(route('destination-update.submit', $reminderToken30), ['now' => 'same'])
            ->assertOk()
            ->assertSee('previously submitted answers are never shown again');
        $this->assertSame('seeking', $s30->fresh()->main_activity);
        $this->assertSame(1, CareersPrompt::where('apprentice_id', $f['apprentice']->id)->where('prompt_kind', 'destination_support')->count());

        // 4. At 6m (2027-02-28), learner clicks global opt-out -> marks 6m declined and 12m opted_out!
        $d6m = CarbonImmutable::parse('2027-02-28 09:20:00', UkWorkingCalendar::TIMEZONE);
        $this->travelTo($d6m);
        $r6 = DestinationSurveyService::processDueStages($d6m);
        $token6m = $r6['issued_tokens'][$s6->id];

        $this->post(route('destination-update.opt-out', $token6m))->assertOk()->assertSee('opted out');
        $this->assertSame('declined', $s6->fresh()->status);
        $this->assertSame('opted_out', $s12->fresh()->status);

        // At 12m (2027-08-31), stage is suppressed and sends zero emails.
        $d12m = CarbonImmutable::parse('2027-08-31 09:20:00', UkWorkingCalendar::TIMEZONE);
        $this->travelTo($d12m);
        $r12 = DestinationSurveyService::processDueStages($d12m);
        $this->assertSame(0, $r12['initial_sent']);
    }

    public function test_qa11_destination_outcomes_report_separates_cohorts_denominators_silence_sustained_and_suppression(): void
    {
        $this->enableWave4Comms();
        Mail::fake();

        $c1 = $this->seedApprenticeFixture('R1'); // Responded 'same' + in_motor_industry at both 30d and 6m (sustained)
        $c2 = $this->seedApprenticeFixture('R2'); // Responded 'private' (Prefer not to say -> withheld)
        $c3 = $this->seedApprenticeFixture('R3'); // Sent, never responded -> Unknown (NOT unemployment!)
        $e1 = $this->seedApprenticeFixture('E1'); // Early leaver 'seeking' (unemployment + 1 Careers referral reused)

        $exitDay = '2026-10-01';
        foreach ([$c1, $c2, $c3] as $fx) {
            DestinationSurveyService::recordExitAndSchedule($fx['apprentice'], $fx['admin'], 'completer', $exitDay);
        }
        DestinationSurveyService::recordExitAndSchedule($e1['apprentice'], $e1['admin'], 'early_leaver', $exitDay);

        // Process 30d stages for all 4 learners.
        $at30 = CarbonImmutable::parse('2026-10-31 09:20:00', UkWorkingCalendar::TIMEZONE);
        $this->travelTo($at30);
        $res30 = DestinationSurveyService::processDueStages($at30);

        $c1_30 = DestinationSurveyStage::where('apprentice_id', $c1['apprentice']->id)->where('stage', '30_day')->firstOrFail();
        $c2_30 = DestinationSurveyStage::where('apprentice_id', $c2['apprentice']->id)->where('stage', '30_day')->firstOrFail();
        $e1_30 = DestinationSurveyStage::where('apprentice_id', $e1['apprentice']->id)->where('stage', '30_day')->firstOrFail();

        DestinationSurveyService::submit($c1_30, ['now' => 'same', 'industry' => 'yes'], $at30);
        DestinationSurveyService::submit($c2_30, ['now' => 'private'], $at30);
        DestinationSurveyService::submit($e1_30, ['now' => 'seeking', 'wants_careers_advice' => true], $at30);

        // Repeat Careers referral request at 6m on same open issue reuses the single open CareersPrompt!
        $at6m = CarbonImmutable::parse('2027-04-01 09:20:00', UkWorkingCalendar::TIMEZONE);
        $this->travelTo($at6m);
        DestinationSurveyService::processDueStages($at6m);

        $c1_6 = DestinationSurveyStage::where('apprentice_id', $c1['apprentice']->id)->where('stage', '6_month')->firstOrFail();
        $e1_6 = DestinationSurveyStage::where('apprentice_id', $e1['apprentice']->id)->where('stage', '6_month')->firstOrFail();
        DestinationSurveyService::submit($c1_6, ['now' => 'same', 'industry' => 'yes', 'promoted' => true], $at6m);
        DestinationSurveyService::submit($e1_6, ['now' => 'seeking', 'wants_further_training' => true], $at6m);

        $this->assertSame(1, CareersPrompt::where('apprentice_id', $e1['apprentice']->id)->where('prompt_kind', 'destination_support')->count());

        // Inspect Outcomes report filtered at 30_day stage:
        // Completers (30d): 3 eligible, 3 contacted, 2 responded (1 'same', 1 'private' withheld), 1 unknown (c3 non-response) -> 0 unemployed!
        // Early leavers (30d): 1 eligible, 1 contacted, 1 responded ('seeking' -> 1 unemployed).
        $report = DestinationOutcomesReportService::build($c1['admin'], ['stage' => '30_day']);
        $comp = $report['cohorts']['completer'];
        $early = $report['cohorts']['early_leaver'];

        $this->assertSame(3, $comp['eligible']);
        $this->assertSame(3, $comp['contacted']);
        $this->assertSame(2, $comp['responded']);
        $this->assertSame(1, $comp['withheld']);
        $this->assertSame(1, $comp['unknown']);
        $this->assertSame(0, $comp['unemployed_total']); // Non-response never counted as unemployment!
        $this->assertSame('2 of 3 contacted (66.7%)', $comp['response_rate_label']);
        $this->assertSame(1, $comp['sustained']['linked_learners']); // c1 has linked 30d + 6m dated responses
        $this->assertSame(1, $comp['sustained']['positive_count']);
        $this->assertSame(1, $comp['sustained']['motor_industry_count']);
        $this->assertTrue($comp['suppressed_breakdown']['suppressed_any']); // < 5 small-group protection applied

        $this->assertSame(1, $early['eligible']);
        $this->assertSame(1, $early['responded']);
        $this->assertSame(1, $early['unemployed_total']);

        // HTTP report access works for Admin/Careers Adviser and returns 403 for apprentice/employer/tutor.
        $this->actingAs($c1['admin'])->get(route('destination-outcomes.report'))
            ->assertOk()
            ->assertSee('Successful Completers')
            ->assertSee('Early Leavers')
            ->assertSee('suppressed');
        $this->actingAs($c1['adviser'])->get(route('destination-outcomes.report'))->assertOk();
        $this->actingAs($c1['tutor'])->get(route('destination-outcomes.report'))->assertForbidden();
        $this->actingAs($c1['empUser'])->get(route('destination-outcomes.report'))->assertForbidden();
    }
}
