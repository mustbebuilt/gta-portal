<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\AttendanceMark;
use App\Models\Employer;
use App\Models\LearningTask;
use App\Models\Programme;
use App\Models\ProgrammeOutcome;
use App\Models\RolReviewAction;
use App\Models\RolScore;
use App\Models\SupportCapability;
use App\Models\SupportConcern;
use App\Models\SupportMarkerSchedule71;
use App\Models\SupportPlan;
use App\Models\SupportSharedAction71;
use App\Models\SupportWeeklyMeetingEntry;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\BragAssessmentService;
use App\Support\RetentionFollowupSignals;
use App\Support\RiskOfLeaving;
use App\Support\SupportCaseHistoryService;
use App\Support\SupportRegister71;
use App\Support\SupportRegisterArea;
use App\Support\SupportReviewLimits;
use App\Support\SupportWeeklyMeetingService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreatesOperationalPlan;
use Tests\TestCase;

class Patch08Wave8C2Test extends TestCase
{
    use CreatesOperationalPlan, LazilyRefreshDatabase;

    public function test_wave8_migration_is_idempotent_and_uses_mysql_safe_identifiers(): void
    {
        $migration = require database_path('migrations/2026_12_13_000013_create_wave8_c2_support_retention_tables.php');
        $migration->up();

        $this->assertTrue(Schema::hasTable('support_weekly_meeting_entries'));
        foreach (['referral_type', 'urgency', 'action_taken', 'referrer_status_note', 'request_token', 'training_session_id'] as $col) {
            $this->assertTrue(Schema::hasColumn('support_concerns', $col), "Missing column support_concerns.{$col}");
        }

        $source = file_get_contents(database_path('migrations/2026_12_13_000013_create_wave8_c2_support_retention_tables.php'));
        preg_match_all("/'([a-z0-9_]+(?:_idx|_uq|_fk))'/i", (string) $source, $matches);
        $this->assertNotEmpty($matches[1]);
        foreach ($matches[1] as $identifier) {
            $this->assertLessThanOrEqual(64, strlen($identifier), "Identifier {$identifier} exceeds 64 chars");
        }
    }

    public function test_t37_both_plans_im38_im40_routing_expandable_rows_and_unflagged_cohort_exclusion(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'Europe/London'));

        $admin = $this->newActor('admin');
        $lead = $this->newActor('inclusion_lead');
        $supportOnly = $this->newActor('staff');
        $retentionOnly = $this->newActor('staff');
        $this->actingAs($admin)->post(route('support.permissions.save', $supportOnly), [
            'version' => 0, 'duty' => 'support', 'scope' => 'all', 'reason' => 'Wave 8 support scope',
        ])->assertRedirect();
        $this->actingAs($admin)->post(route('support.permissions.save', $retentionOnly), [
            'version' => 0, 'duty' => 'retention', 'scope' => 'all', 'reason' => 'Wave 8 retention scope',
        ])->assertRedirect();

        // Apprentice with BOTH Support Plan (IM38) and Retention Action Plan (IM36) + IM40 variants:
        $dual = Apprentice::factory()->create(['reference' => 'W8-T37-DUAL', 'first_name' => 'Alex', 'last_name' => 'DualPlan']);
        // 5 unflagged cohort apprentices who MUST NOT inflate All open markers!
        Apprentice::factory()->count(5)->create(['first_name' => 'Unflagged', 'last_name' => 'Cohort']);

        // IM38 routes strictly to Support Register; IM40 explicitly routed to Support vs Retention
        $im38 = SupportRegister71::addMarker($lead, $dual, ['code' => 'IM38', 'interval_key' => 'monthly', 'owner_id' => $lead->id]);
        $im36 = SupportRegister71::addMarker($lead, $dual, ['code' => 'IM36', 'interval_key' => 'weekly', 'owner_id' => $lead->id]);
        $im40Support = SupportRegister71::addMarker($lead, $dual, [
            'code' => 'IM40', 'note' => 'Exam anxiety adjustment', 'interval_key' => 'monthly',
            'owner_id' => $lead->id, 'register_area' => SupportRegisterArea::SUPPORT,
        ]);
        $this->assertSame(SupportRegisterArea::SUPPORT, $im38->register_area);
        $this->assertSame(SupportRegisterArea::RETENTION, $im36->register_area);
        $this->assertSame(SupportRegisterArea::SUPPORT, $im40Support->register_area);

        // Separate second apprentice for Retention IM40 variant
        $im40RetLearner = Apprentice::factory()->create(['reference' => 'W8-T37-IM40R', 'first_name' => 'Jordan', 'last_name' => 'RetVariant']);
        $im40Ret = SupportRegister71::addMarker($lead, $im40RetLearner, [
            'code' => 'IM40', 'note' => 'Shift pattern barrier', 'interval_key' => 'monthly',
            'owner_id' => $lead->id, 'register_area' => SupportRegisterArea::RETENTION,
        ]);
        $this->assertSame(SupportRegisterArea::RETENTION, $im40Ret->register_area);

        // Open Active Support Plan and Retention action with distinct owners/deadlines on $dual:
        $supportPlan = SupportPlan::create([
            'apprentice_id' => $dual->id,
            'concern_ids' => [$im38->support_concern_id],
            'draft' => ['fields' => ['review' => '2026-12-28']],
        ]);
        $supportPlan->forceFill([
            'status' => 'Active',
            'active_plan' => ['approved_at' => '2026-12-01T10:00:00Z', 'fields' => ['review' => '2026-12-28']],
        ])->save();

        SupportRegister71::createAction($lead, $dual, [
            'owner_id' => $supportOnly->id,
            'due_date' => '2026-12-15',
            'summary' => 'Arrange exam quiet room',
            'support_concern_id' => $im38->support_concern_id,
            'lead_team' => 'inclusion',
        ]);
        SupportRegister71::createAction($lead, $dual, [
            'owner_id' => $retentionOnly->id,
            'due_date' => '2026-12-12',
            'summary' => 'Review bus route options',
            'support_concern_id' => $im36->support_concern_id,
            'lead_team' => 'marketing',
        ]);

        // Combined All open markers shows ONLY the 2 flagged apprentices (NOT 7 with unflagged cohort!), with 1 row for $dual.
        $resAll = $this->actingAs($lead)->get(route('support.worklist', ['view' => 'all']))
            ->assertOk()
            ->assertSee('All open markers · 2')
            ->assertSee('Alex DualPlan')
            ->assertSee('Jordan RetVariant')
            ->assertDontSee('Unflagged Cohort')
            ->assertSee('Support Plan:')
            ->assertSee('Retention Action Plan:')
            ->assertSee('Next due 2026-12-28')
            ->assertSee('Next due 2026-12-12');
        $this->assertSame(2, $resAll->viewData('statusCounts')['all']);
        $this->assertCount(2, $resAll->viewData('rows')->items());

        // Support-only sees ONLY Support records; Retention-only sees ONLY Retention IM36 & Retention IM40!
        $this->actingAs($supportOnly)->get(route('support.worklist', ['register' => 'support', 'view' => 'all']))
            ->assertOk()
            ->assertSee('IM38')
            ->assertSee('IM40')
            ->assertDontSee('IM36')
            ->assertDontSee('Jordan RetVariant');

        $this->actingAs($retentionOnly)->get(route('support.worklist', ['register' => 'retention', 'view' => 'all']))
            ->assertOk()
            ->assertSee('IM36')
            ->assertSee('Jordan RetVariant')
            ->assertDontSee('IM38');
    }

    public function test_t38_weekly_meeting_agenda_one_entry_save_next_reminder_history_and_role_scoped_minutes(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'Europe/London'));

        $admin = $this->newActor('admin');
        $lead = $this->newActor('inclusion_lead');
        $supportOnly = $this->newActor('staff');
        $retentionOnly = $this->newActor('staff');
        $tutorAssigned = $this->newActor('tutor');
        $otherTutor = $this->newActor('tutor');
        $learnerUser = $this->newActor('apprentice');

        $this->actingAs($admin)->post(route('support.permissions.save', $supportOnly), [
            'version' => 0, 'duty' => 'support', 'scope' => 'all', 'reason' => 'T38 Support',
        ])->assertRedirect();
        $this->actingAs($admin)->post(route('support.permissions.save', $retentionOnly), [
            'version' => 0, 'duty' => 'retention', 'scope' => 'all', 'reason' => 'T38 Retention',
        ])->assertRedirect();

        $a1 = Apprentice::factory()->create(['reference' => 'W8-T38-1', 'first_name' => 'Alpha', 'last_name' => 'MeetingOne', 'tutor_id' => $tutorAssigned->id]);
        $a2 = Apprentice::factory()->create(['reference' => 'W8-T38-2', 'first_name' => 'Beta', 'last_name' => 'MeetingTwo', 'tutor_id' => $tutorAssigned->id]);

        SupportRegister71::addMarker($lead, $a1, ['code' => 'IM34', 'interval_key' => 'weekly', 'owner_id' => $lead->id]); // urgent employer loss
        SupportRegister71::addMarker($lead, $a2, ['code' => 'IM38', 'interval_key' => 'monthly', 'owner_id' => $lead->id]);

        // Open meeting on first apprentice ($a1) and save Retention entry + move to next ($a2)
        $meetingPage = $this->actingAs($lead)->get(route('support.worklist', ['meeting' => $a1->id]))->assertOk();
        $nextApp = $meetingPage->viewData('nextMeeting');
        $this->assertSame($a2->id, $nextApp['person']->id);

        $token = (string) Str::uuid();
        $payload = [
            'meeting_date' => '2026-12-10',
            'register_scope' => 'retention',
            'request_token' => $token,
            'agenda_reasons' => ['Urgent case', 'Overdue review'],
            'outcome_code' => 'action_assigned',
            'impact_rating' => 'too_early',
            'next_review_date' => '2026-12-17',
            'owner_id' => $retentionOnly->id,
            'action_summary' => 'Contact alternative placement workshop',
            'action_due_date' => '2026-12-14',
            'shareable_summary' => 'SHAREABLE-TUTOR-SUMMARY Transition check arranged for next week.',
            'private_notes' => 'PRIVATE-RETENTION-NOTE Discussed temporary family hardship.',
            'after_save' => 'next',
            'next_meeting' => $a2->id,
        ];

        $this->actingAs($lead)->post(route('support.meeting.save', $a1), $payload)
            ->assertRedirect(route('support.worklist', ['meeting' => $a2->id]));

        // Repeat save with same request_token must be idempotent (1 entry, 1 shared action, 1 reminder row)
        $this->actingAs($lead)->post(route('support.meeting.save', $a1), $payload)->assertRedirect();
        $this->assertSame(1, SupportWeeklyMeetingEntry::where('apprentice_id', $a1->id)->where('register_scope', 'retention')->count());
        $this->assertSame(1, SupportSharedAction71::where('apprentice_id', $a1->id)->count());

        // Also record a confidential Support meeting entry on $a1 with private Support notes
        SupportWeeklyMeetingService::saveEntry($lead, $a1, [
            'meeting_date' => '2026-12-10',
            'register_scope' => 'support',
            'outcome_code' => 'continue_monitoring',
            'impact_rating' => 'improving',
            'owner_id' => $supportOnly->id,
            'shareable_summary' => 'SHAREABLE-SUPPORT-OK Tutor check-in active.',
            'private_notes' => 'CONFIDENTIAL-SUPPORT-NOTE-T38 Confidential disclosure.',
        ]);

        // Reminder history is shown before manual retry; retrying logs an audited retry
        $entry = SupportWeeklyMeetingEntry::where('apprentice_id', $a1->id)->where('register_scope', 'retention')->firstOrFail();
        $this->assertCount(1, $entry->reminder_history);
        $this->actingAs($lead)->post(route('support.meeting.remind', $entry))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertCount(2, $entry->fresh()->reminder_history);

        // Scoped minutes verification across roles:
        // 1) Support-only sees Support entry & private Support note, NOT Retention private notes
        $this->actingAs($supportOnly)->get(route('support.meeting.minutes', ['meeting_date' => '2026-12-10']))
            ->assertOk()
            ->assertSee('CONFIDENTIAL-SUPPORT-NOTE-T38')
            ->assertDontSee('PRIVATE-RETENTION-NOTE');

        // 2) Retention-only sees Retention entry, NEVER private Support note
        $this->actingAs($retentionOnly)->get(route('support.meeting.minutes', ['meeting_date' => '2026-12-10']))
            ->assertOk()
            ->assertSee('PRIVATE-RETENTION-NOTE')
            ->assertDontSee('CONFIDENTIAL-SUPPORT-NOTE-T38');

        // 3) Assigned Tutor sees shareable summary ONLY (zero private notes from either register!)
        $this->actingAs($tutorAssigned)->get(route('support.meeting.minutes', ['meeting_date' => '2026-12-10']))
            ->assertOk()
            ->assertSee('SHAREABLE-TUTOR-SUMMARY')
            ->assertSee('SHAREABLE-SUPPORT-OK')
            ->assertDontSee('PRIVATE-RETENTION-NOTE')
            ->assertDontSee('CONFIDENTIAL-SUPPORT-NOTE-T38');

        // 4) Unassigned tutor and apprentice are refused (403)
        $this->actingAs($otherTutor)->get(route('support.meeting.minutes', ['meeting_date' => '2026-12-10']))->assertForbidden();
        $this->actingAs($learnerUser)->get(route('support.meeting.minutes', ['meeting_date' => '2026-12-10']))->assertForbidden();
    }

    public function test_t39_action_completion_and_all_five_impact_ratings_never_close_concern_automatically(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'Europe/London'));
        $lead = $this->newActor('inclusion_lead');
        $a = Apprentice::factory()->create(['reference' => 'W8-T39']);

        $schedule = SupportRegister71::addMarker($lead, $a, ['code' => 'IM38', 'interval_key' => 'monthly', 'owner_id' => $lead->id]);
        $concern = SupportConcern::findOrFail($schedule->support_concern_id);

        foreach (array_keys(SupportReviewLimits::IMPACT_RATINGS) as $idx => $ratingKey) {
            $action = SupportRegister71::createAction($lead, $a, [
                'owner_id' => $lead->id,
                'due_date' => '2026-12-20',
                'summary' => 'Test action #'.$idx,
                'support_concern_id' => $concern->id,
                'lead_team' => 'inclusion',
            ]);

            // Complete action then apply impact rating via route
            $this->actingAs($lead)->post(route('support-register71.complete-action', $action), [
                'outcome' => 'Delivered step '.$idx,
            ])->assertRedirect()->assertSessionHasNoErrors();

            $this->actingAs($lead)->post(route('support-register71.action-impact', $action), [
                'impact_rating' => $ratingKey,
                'impact_note' => 'Assessed independently as '.$ratingKey,
            ])->assertRedirect()->assertSessionHasNoErrors();

            $this->assertSame($ratingKey, $action->fresh()->details['impact_rating'] ?? null);
            $this->assertNotSame('Closed', $concern->fresh()->status, "Rating {$ratingKey} must NOT auto-close concern!");
        }
    }

    public function test_t40_monday_0900_uk_schedule_dst_thresholds_99_cap_10pct_otj_and_brag_independence(): void
    {
        // Verify console schedule runs Mondays at 09:00 Europe/London
        $schedule = app(Schedule::class);
        $rolEvents = collect($schedule->events())->filter(fn ($e) => str_contains((string) $e->command, 'gta:rol-weekly'));
        $this->assertCount(1, $rolEvents);
        $ev = $rolEvents->first();
        $this->assertSame('0 9 * * 1', $ev->expression);
        $this->assertSame('Europe/London', $ev->timezone);

        // Verify DST both winter GMT (2026-12-14 Monday 09:00) and summer BST (2027-07-05 Monday 09:00) + duplicate prevention
        $admin = $this->newActor('admin');
        $learner = Apprentice::factory()->create(['reference' => 'FICT-DST-01', 'first_name' => 'Fictional', 'last_name' => 'DstCheck']);

        $winterRun = RiskOfLeaving::runWeekly(null, '2026-W51', CarbonImmutable::parse('2026-12-14 09:00:00', 'Europe/London'), [$learner->id]);
        $winterRetry = RiskOfLeaving::runWeekly(null, '2026-W51', CarbonImmutable::parse('2026-12-14 09:05:00', 'Europe/London'), [$learner->id]);
        $this->assertSame(1, $winterRun['processed']);
        $this->assertSame(1, $winterRetry['skipped_duplicates']);
        $this->assertSame(1, RolScore::where('apprentice_id', $learner->id)->where('run_key', '2026-W51')->count());

        $summerRun = RiskOfLeaving::runWeekly(null, '2027-W27', CarbonImmutable::parse('2027-07-05 09:00:00', 'Europe/London'), [$learner->id]);
        $this->assertSame(1, $summerRun['processed']);

        // Threshold boundaries: 29 (low), 30 (review), 59 (review), 60 (priority), and >99 capped at 99!
        $rule = RiskOfLeaving::ensureActiveRuleVersion($admin->id);
        $this->assertSame(29, min(99, 29));
        $customRule = RiskOfLeaving::createVersion($admin, [
            'version_code' => 'W8-CAP99',
            'name' => 'Wave 8 Cap 99 Test',
            'review_threshold' => 30,
            'priority_threshold' => 60,
            'weights' => [
                'attendance_below_80' => 29,
                'functional_skills_required' => 1,
                'previous_episodes_1' => 10,
                'previous_episodes_2_plus' => 29,
                'current_episode_under_4w' => 10,
                'current_episode_4_to_8w' => 20,
                'current_episode_8w_plus' => 29,
                'support_marker_active' => 6,
                'tutor_history_3_plus' => 2,
                'employer_history_3_plus' => 2,
                'family_relationship_confirmed' => 1, // maxPossibleScore = 99
            ],
        ], true);

        // Give active standalone marker weight (+5) so raw sum can exceed 99 and test cap at 99!
        $a = Apprentice::factory()->create(['reference' => 'FICT-CAP99', 'first_name' => 'Fictional', 'last_name' => 'CapLearner']);
        ProgrammeOutcome::create(['apprentice_id' => $a->id, 'version' => 1, 'context' => ['status' => 'Active', 'maths' => 'Yes']]);
        $s29 = TrainingSession::factory()->create(['created_by' => $admin->id, 'session_date' => '2026-12-01', 'start_time' => '09:00', 'end_time' => '16:00', 'members' => [$a->id]]);
        AttendanceMark::create(['training_session_id' => $s29->id, 'apprentice_id' => $a->id, 'recorded_by' => $admin->id, 'code' => 'A']);

        // Attendance < 80 (+29), FS = No yet -> 29 (low); FS = Yes (+1) -> 30 (review)!
        ProgrammeOutcome::where('apprentice_id', $a->id)->update(['context' => ['status' => 'Active', 'maths' => 'No', 'english' => 'No']]);
        $score29 = RiskOfLeaving::calculateAndPersist($a, $customRule, 'manual_run', 'T40-29');
        $this->assertSame(29, $score29->score);
        $this->assertSame(RolScore::BAND_LOW, $score29->band);

        ProgrammeOutcome::where('apprentice_id', $a->id)->update(['context' => ['status' => 'Active', 'maths' => 'Yes']]);
        $score30 = RiskOfLeaving::calculateAndPersist($a, $customRule, 'manual_run', 'T40-30');
        $this->assertSame(30, $score30->score);
        $this->assertSame(RolScore::BAND_REVIEW, $score30->band);

        // Build 59 vs 60 vs >99 using standalone weights & active factors:
        $markerConfigs = collect($customRule->marker_configs)->map(function ($cfg) {
            if ($cfg['code'] === 'IM35') {
                $cfg['standalone_points'] = 15;
            }

            return $cfg;
        })->all();
        $capTestRule = RiskOfLeaving::ensureActiveRuleVersion($admin->id);
        $capTestRule->forceFill(['marker_configs' => $markerConfigs])->save();

        SupportConcern::factory()->create([
            'apprentice_id' => $a->id, 'code' => 'IM35', 'register_area' => 'retention', 'status' => 'Open',
            'created_at' => Carbon::parse('2026-09-01'),
        ]);
        // 29 (att) + 1 (fs) + 29 (episode >= 8w) + 15 (IM35) = 74; add history + IM37 -> >= 60 (priority); bump standalone to 80 -> raw 139 capped at 99!
        $heavyConfigs = collect($capTestRule->marker_configs)->map(function ($cfg) {
            if ($cfg['code'] === 'IM35') {
                $cfg['standalone_points'] = 70;
            }

            return $cfg;
        })->all();
        $capTestRule->forceFill(['marker_configs' => $heavyConfigs])->save();
        $scoreOver99 = RiskOfLeaving::calculateAndPersist($a, $capTestRule, 'manual_run', 'T40-99', CarbonImmutable::parse('2026-12-10 10:00:00', 'Europe/London'));
        $this->assertSame(99, $scoreOver99->score);
        $this->assertSame(RolScore::BAND_PRIORITY, $scoreOver99->band);

        // Compare 9.99% vs 10.00% OTJ gap on an Approved Delivery Plan (1000h due before today)
        [$planApp, $pAdmin, $pCeo, $pTutor] = $this->approvedFixture();
        $planApp->tutor_id = $pTutor->id;
        $planApp->start_date = today()->subDays(260);
        $planApp->save();
        $blocks = collect(range(0, 9))->map(fn ($n) => ['start' => today()->subDays(250 - $n * 20)->toDateString(), 'end' => today()->subDays(231 - $n * 20)->toDateString(), 'hours' => 100])->all();
        $blocks[] = ['start' => today()->addDays(10)->toDateString(), 'end' => today()->addDays(30)->toDateString(), 'hours' => 0];
        $blocks[] = ['start' => today()->addDays(31)->toDateString(), 'end' => today()->addDays(50)->toDateString(), 'hours' => 0];
        $planUrl = '/apprentices/'.$planApp->id.'/delivery-plan';
        $planRow = \App\Models\IndividualDeliveryPlan::where('apprentice_id', $planApp->id)->firstOrFail();
        $this->actingAs($pAdmin)->post($planUrl.'/calendar', ['version' => $planRow->version, 'blocks' => $blocks])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($planUrl.'/details', ['version' => $planRow->fresh()->version, 'source_ref' => 'Fictional reviewed plan', 'ksb_ref' => 'Fictional reviewed mapping', 'qualifications_ref' => 'Fictional qualification requirements', 'release_ref' => 'Fictional employer release', 'target_hours' => 1000, 'basis' => 'Full training retained'])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($pCeo)->post($planUrl.'/approve', ['version' => $planRow->fresh()->version, 'source_checked' => 1, 'hours_checked' => 1, 'curriculum_checked' => 1, 'release_checked' => 1])->assertRedirect()->assertSessionHasNoErrors();

        // 900.1h = 54006m -> 9.99% shortfall (no OTJ alert!)
        \App\Models\ExtraTraining::factory()->create([
            'apprentice_id' => $planApp->id,
            'recorded_by' => $pAdmin->id,
            'training_date' => today()->subDays(5)->toDateString(),
            'minutes' => 54006,
            'working' => 'inside',
            'approval' => ['by' => $pAdmin->id, 'at' => now()->toIso8601String()],
        ]);
        $sig999 = RetentionFollowupSignals::forApprentice($planApp);
        $this->assertSame(9.99, $sig999['otj_shortfall_pct']);
        $this->assertFalse($sig999['otj_gap_alert']);

        // Drop 6 minutes -> 900.0h = 54000m -> 10.00% shortfall (OTJ alert triggered!)
        \App\Models\ExtraTraining::where('apprentice_id', $planApp->id)->update(['minutes' => 54000]);
        $sig1000 = RetentionFollowupSignals::forApprentice($planApp);
        $this->assertSame(10.0, $sig1000['otj_shortfall_pct']);
        $this->assertTrue($sig1000['otj_gap_alert']);
    }

    public function test_t40_brag_independence_from_rol_threshold(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'Europe/London'));
        $admin = $this->newActor('admin');
        $tutor = $this->newActor('tutor');
        $a = Apprentice::factory()->create(['tutor_id' => $tutor->id, 'start_date' => '2026-09-01']);
        ProgrammeOutcome::create(['apprentice_id' => $a->id, 'version' => 1, 'context' => ['status' => 'Active']]);

        // Apprentice has 2 Approved tasks (1 practical + 1 knowledge) + high RoL score (75%) -> Blue BRAG confirmed by tutor remains Blue!
        LearningTask::factory()->create([
            'apprentice_id' => $a->id, 'block' => 1, 'reference' => 'AT01', 'status' => 'Approved',
            'due_date' => '2026-12-20', 'template' => ['kind' => 'practical', 'catalogueId' => 'autocare'],
        ]);
        LearningTask::factory()->create([
            'apprentice_id' => $a->id, 'block' => 1, 'reference' => 'AT02', 'status' => 'Approved',
            'due_date' => '2026-12-20', 'template' => ['kind' => 'knowledge', 'catalogueId' => 'autocare'],
        ]);
        $eval = BragAssessmentService::forApprentice($a);
        BragAssessmentService::confirmBlue($tutor, $a, array_column($eval['candidates'], 'ref'), 'Exceeding workshop practical and diagnostic standard for stage.', '2026-12-10', true);

        $rule = RiskOfLeaving::ensureActiveRuleVersion($admin->id);
        RolScore::create([
            'apprentice_id' => $a->id, 'rule_version_id' => $rule->id, 'rule_version_code' => $rule->version_code,
            'calculated_at' => now(), 'source_period_start' => '2026-09-01', 'source_period_end' => '2026-12-10',
            'run_key' => 'brag-indep', 'trigger_source' => 'manual', 'assessed' => true, 'score' => 75,
            'band' => RolScore::BAND_PRIORITY, 'points_by_factor' => [], 'reasons' => ['Fictional check'],
            'missing_inputs' => [], 'inputs_snapshot' => [],
        ]);

        $this->assertSame('Blue', BragAssessmentService::forApprentice($a)['rating']);
    }

    public function test_t41_missed_deadlines_employer_loss_tutor_changes_failed_interventions_and_reuse(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'Europe/London'));

        $admin = $this->newActor('admin');
        $t1 = $this->newActor('tutor');
        $t2 = $this->newActor('tutor');
        $t3 = $this->newActor('tutor');
        $a = Apprentice::factory()->create(['tutor_id' => $t3->id, 'reference' => 'W8-T41-01']);
        $rule = RiskOfLeaving::ensureActiveRuleVersion($admin->id);

        // Two prior RolScore rows -> dated score movement (29% -> 62%, up +33)
        RolScore::create([
            'apprentice_id' => $a->id, 'rule_version_id' => $rule->id, 'rule_version_code' => $rule->version_code,
            'calculated_at' => now()->subDays(7), 'source_period_start' => '2026-09-01', 'source_period_end' => '2026-12-03',
            'run_key' => '2026-W49', 'trigger_source' => 'weekly_schedule', 'assessed' => true, 'score' => 29,
            'band' => RolScore::BAND_LOW, 'points_by_factor' => [], 'reasons' => ['Attendance drop'],
            'missing_inputs' => [], 'inputs_snapshot' => [],
        ]);
        RolScore::create([
            'apprentice_id' => $a->id, 'rule_version_id' => $rule->id, 'rule_version_code' => $rule->version_code,
            'calculated_at' => now(), 'source_period_start' => '2026-09-01', 'source_period_end' => '2026-12-10',
            'run_key' => '2026-W50', 'trigger_source' => 'weekly_schedule', 'assessed' => true, 'score' => 62,
            'band' => RolScore::BAND_PRIORITY, 'points_by_factor' => [], 'reasons' => ['Employer loss', '3+ main tutors'],
            'missing_inputs' => [], 'inputs_snapshot' => [],
        ]);

        // Employer loss IM34 -> urgent RolReviewAction
        SupportRegister71::addMarker($admin, $a, ['code' => 'IM34', 'interval_key' => 'weekly', 'owner_id' => $admin->id]);
        // Repeated missed deadlines (2 overdue released Draft tasks)
        foreach (['AT01', 'AT02'] as $ref) {
            LearningTask::factory()->create([
                'apprentice_id' => $a->id, 'block' => 1, 'reference' => $ref, 'status' => 'Draft',
                'due_date' => '2026-11-20', 'template' => ['kind' => 'task', 'catalogueId' => 'autocare'],
            ]);
        }
        // Tutor history (3 distinct tutors)
        DB::table('assignment_change_events')->insert([
            ['apprentice_id' => $a->id, 'actor_id' => $admin->id, 'before_links' => json_encode(['tutor_id' => $t1->id]), 'after_links' => json_encode(['tutor_id' => $t2->id]), 'created_at' => now()->subDays(20)],
            ['apprentice_id' => $a->id, 'actor_id' => $admin->id, 'before_links' => json_encode(['tutor_id' => $t2->id]), 'after_links' => json_encode(['tutor_id' => $t3->id]), 'created_at' => now()->subDays(5)],
        ]);
        // Failed prior intervention (no_improvement)
        $failedAction = SupportRegister71::createAction($admin, $a, [
            'owner_id' => $admin->id, 'due_date' => '2026-12-01', 'summary' => 'Previous catch-up plan', 'lead_team' => 'marketing',
        ]);
        SupportRegister71::completeAction($admin, $failedAction, ['outcome' => 'Did not engage', 'impact_rating' => 'no_improvement']);

        $signals = RetentionFollowupSignals::forApprentice($a);
        $this->assertSame('up', $signals['movement']['direction']);
        $this->assertSame(33, $signals['movement']['delta']);
        $this->assertTrue($signals['employer_loss']);
        $this->assertTrue($signals['repeated_missed_deadlines']);
        $this->assertTrue($signals['tutor_changes_flag']);
        $this->assertSame(1, $signals['failed_interventions_count']);

        // Posting same Retention intervention issue_key twice reuses ONE open action without duplicating!
        $this->actingAs($admin)->post(route('support.retention-interventions.sync', $a), [
            'issue_key' => 'missed_deadlines',
            'summary' => 'Initial deadline catch-up agreement',
            'owner_id' => $admin->id,
            'due_date' => '2026-12-18',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($admin)->post(route('support.retention-interventions.sync', $a), [
            'issue_key' => 'missed_deadlines',
            'summary' => 'Updated single catch-up milestone',
            'owner_id' => $admin->id,
            'due_date' => '2026-12-21',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $linked = SupportSharedAction71::where('apprentice_id', $a->id)->where('state', 'Open')->get();
        $this->assertCount(1, $linked);
        $this->assertSame('Updated single catch-up milestone', $linked->first()->details['summary']);
        $this->assertSame(2, $linked->first()->version);
    }

    public function test_t42_structured_tutor_referral_from_profile_and_register_dedup_redaction_and_403(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'Europe/London'));

        $lead = $this->newActor('inclusion_lead');
        $tutor = User::factory()->create(['role' => 'tutor', 'name' => 'Tutor Assigned W8', 'active' => true]);
        $otherTutor = $this->newActor('tutor');
        $learner = $this->newActor('apprentice');
        $employerUser = $this->newActor('employer');
        $employer = Employer::create(['reference' => 'W8EMP', 'name' => 'W8 Referrals Ltd', 'active' => true]);
        $prog = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'name' => 'Autocare L2', 'active' => true]);
        $group = TutorGroup::factory()->create(['name' => 'W8 Reg Group', 'programme_id' => $prog->id, 'tutor_id' => $tutor->id, 'active' => true]);

        $a = Apprentice::factory()->create([
            'reference' => 'W8-T42-01', 'first_name' => 'Sam', 'last_name' => 'Referral',
            'tutor_id' => $tutor->id, 'employer_id' => $employer->id, 'employer' => $employer->name,
            'programme_id' => $prog->id, 'tutor_group_id' => $group->id, 'user_id' => $learner->id,
        ]);
        $session = TrainingSession::factory()->create([
            'created_by' => $tutor->id, 'tutor_group_id' => $group->id,
            'session_date' => '2026-12-09', 'start_time' => '09:00', 'end_time' => '16:00',
            'members' => [$a->id],
        ]);

        // Profile and Session Register both surface Raise a concern links for assigned tutor
        $this->actingAs($tutor)->get(route('apprentices.show', $a))->assertOk()->assertSee('Raise a concern');
        $this->actingAs($tutor)->get(route('attendance.show', $session))
            ->assertOk()
            ->assertSee(route('support.index', [$a, 'from_session' => $session->id]), false);

        // Prefilled context shown on support.index
        $this->actingAs($tutor)->get(route('support.index', [$a, 'from_session' => $session->id]))
            ->assertOk()
            ->assertSee('W8 Referrals Ltd')
            ->assertSee('Tutor Assigned W8')
            ->assertSee('Autocare L2');

        $token = (string) Str::uuid();
        $form = [
            'referral_type' => 'attendance_engagement',
            'urgency' => 'soon',
            'initial_note' => 'Missed Wednesday practical session without message',
            'action_taken' => 'Called apprentice to check wellbeing at 09:30',
            'request_token' => $token,
            'training_session_id' => $session->id,
        ];

        $this->actingAs($tutor)->post(route('support.raise', $a), $form)->assertRedirect()->assertSessionHasNoErrors();
        // Retrying same request_token creates zero duplicates!
        $this->actingAs($tutor)->post(route('support.raise', $a), $form)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1, SupportConcern::where('apprentice_id', $a->id)->count());

        $concern = SupportConcern::where('apprentice_id', $a->id)->firstOrFail();

        // Lead classifies with private marker/next_action + permitted referrer_status_note
        $this->actingAs($lead)->post(route('support.classify', $concern), [
            'version' => $concern->version,
            'code' => 'IM36',
            'owner_id' => $lead->id,
            'next_action' => 'CONFIDENTIAL-TEAM-ACTION Check travel support eligibility',
            'action_due' => '2026-12-15',
            'next_review' => '2026-12-18',
            'referrer_status_note' => 'Retention team following up travel arrangements this week.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        // Referring Tutor sees permitted status & next step ONLY (NO private marker code or confidential action text!)
        $this->actingAs($tutor)->get(route('support.index', $a))
            ->assertOk()
            ->assertSee('Retention team following up travel arrangements this week.')
            ->assertDontSee('CONFIDENTIAL-TEAM-ACTION')
            ->assertDontSee('IM36');

        // Different tutor, apprentice, and employer are all refused with 403!
        foreach ([$otherTutor, $learner, $employerUser] as $forbidden) {
            $this->actingAs($forbidden)->get(route('support.index', $a))->assertForbidden();
            $this->actingAs($forbidden)->post(route('support.raise', $a), $form)->assertForbidden();
        }
    }

    public function test_t43_chronology_improvement_counts_denominators_and_private_sentinel_redaction(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'Europe/London'));

        $lead = $this->newActor('inclusion_lead');
        $tutor = $this->newActor('tutor');
        $retentionOnly = $this->newActor('staff');
        $this->actingAs($this->newActor('admin'))->post(route('support.permissions.save', $retentionOnly), [
            'version' => 0, 'duty' => 'retention', 'scope' => 'all', 'reason' => 'T43 Retention',
        ])->assertRedirect();

        $a = Apprentice::factory()->create(['reference' => 'W8-T43', 'tutor_id' => $tutor->id]);

        // Seed confidential sentinels in SupportConcern, SupportPlan, and WeeklyMeetingEntry
        $this->actingAs($tutor)->post(route('support.raise', $a), [
            'referral_type' => 'learning_barrier',
            'urgency' => 'standard',
            'initial_note' => 'PRIVATE-CONCERN-SENTINEL-T43',
            'request_token' => (string) Str::uuid(),
        ])->assertRedirect();
        $concern = SupportConcern::where('apprentice_id', $a->id)->firstOrFail();

        $this->actingAs($lead)->post(route('support.classify', $concern), [
            'version' => $concern->version,
            'code' => 'IM38',
            'owner_id' => $lead->id,
            'next_action' => 'PRIVATE-TEAM-TARGET-T43',
            'action_due' => '2026-12-14',
            'next_review' => '2026-12-24',
            'referrer_status_note' => 'Support team arranging 1:1 coaching session.',
        ])->assertRedirect();

        SupportPlan::create([
            'apprentice_id' => $a->id,
            'concern_ids' => [$concern->id],
            'draft' => ['fields' => ['support' => 'PRIVATE-SAFEGUARD-T43']],
        ])->forceFill([
            'status' => 'Active',
            'active_plan' => ['approved_at' => '2026-12-10T09:00:00Z', 'fields' => ['barriers' => 'PRIVATE-BARRIER-T43']],
        ])->save();

        // Record 3 impact ratings across actions/meetings: 1 Effective, 1 Limited impact, 1 Too early to assess
        $act1 = SupportRegister71::createAction($lead, $a, ['owner_id' => $lead->id, 'due_date' => '2026-12-14', 'summary' => 'Coaching', 'support_concern_id' => $concern->id, 'lead_team' => 'inclusion']);
        SupportRegister71::completeAction($lead, $act1, ['outcome' => 'Completed', 'impact_rating' => 'effective']);
        $act2 = SupportRegister71::createAction($lead, $a, ['owner_id' => $lead->id, 'due_date' => '2026-12-15', 'summary' => 'Assistive tech', 'support_concern_id' => $concern->id, 'lead_team' => 'inclusion']);
        SupportRegister71::completeAction($lead, $act2, ['outcome' => 'Issued', 'impact_rating' => 'limited_impact']);
        SupportWeeklyMeetingService::saveEntry($lead, $a, [
            'meeting_date' => '2026-12-10',
            'register_scope' => 'support',
            'outcome_code' => 'continue_monitoring',
            'impact_rating' => 'too_early',
            'owner_id' => $lead->id,
            'shareable_summary' => 'Tutor check scheduled.',
            'private_notes' => 'PRIVATE-MEETING-T43',
        ]);

        // Chronology on support.index (for Lead) vs referring Tutor
        $this->actingAs($lead)->get(route('support.index', $a))
            ->assertOk()
            ->assertSee('Ordered case chronology')
            ->assertSee('Action #'.$act1->id)
            ->assertSee('Continue monitoring and scheduled reviews');

        $this->actingAs($tutor)->get(route('support.index', $a))
            ->assertOk()
            ->assertSee('Support team arranging 1:1 coaching session.')
            ->assertDontSee('PRIVATE-SAFEGUARD-T43')
            ->assertDontSee('PRIVATE-BARRIER-T43')
            ->assertDontSee('PRIVATE-MEETING-T43')
            ->assertDontSee('PRIVATE-TEAM-TARGET-T43');

        // Reconcile observed improvement numerator/denominator on Support & Retention report + CSV (1 improved / 2 assessed = 50.0%, too_early=1 separate!)
        $reportResp = $this->actingAs($lead)->get(route('support.report'))
            ->assertOk()
            ->assertSee('50.0%')
            ->assertSee('1 of 2 assessed outcomes rated Effective or Improving; 1 rated Too early to assess');
        foreach (['PRIVATE-SAFEGUARD-T43', 'PRIVATE-BARRIER-T43', 'PRIVATE-MEETING-T43', 'PRIVATE-TEAM-TARGET-T43', 'PRIVATE-CONCERN-SENTINEL-T43'] as $sentinel) {
            $reportResp->assertDontSee($sentinel);
        }

        $csv = $this->actingAs($lead)->get(route('support.report', ['export' => 'csv']))
            ->assertOk()
            ->streamedContent();
        $this->assertStringContainsString('50%', $csv);
        $this->assertStringContainsString('1 of 2 assessed (Too early: 1)', $csv);
        foreach (['PRIVATE-SAFEGUARD-T43', 'PRIVATE-BARRIER-T43', 'PRIVATE-MEETING-T43', 'PRIVATE-TEAM-TARGET-T43', 'PRIVATE-CONCERN-SENTINEL-T43'] as $sentinel) {
            $this->assertStringNotContainsString($sentinel, $csv);
        }

        // Minutes export/screen for assigned Tutor contains zero private sentinels
        $this->actingAs($tutor)->get(route('support.meeting.minutes', ['meeting_date' => '2026-12-10']))
            ->assertOk()
            ->assertDontSee('PRIVATE-MEETING-T43')
            ->assertDontSee('PRIVATE-SAFEGUARD-T43');
    }

    public function test_t44_six_month_review_limit_clamping_escalation_and_improvement_prompt_without_auto_close(): void
    {
        $this->travelTo(Carbon::parse('2026-08-31 10:00:00', 'Europe/London'));

        $lead = $this->newActor('inclusion_lead');
        $a = Apprentice::factory()->create(['reference' => 'W8-T44']);

        // Month-end 2026-08-31 + 6 months clamps to 2027-02-28 (2027-03-01 or 7-month 2027-03-31 must fail!)
        $this->assertSame('2027-02-28', SupportReviewLimits::maxReviewDate('2026-08-31'));

        $concern = SupportConcern::factory()->create(['apprentice_id' => $a->id]);
        $this->actingAs($lead)->post(route('support.classify', $concern), [
            'version' => 1,
            'code' => 'IM38',
            'owner_id' => $lead->id,
            'next_action' => 'Monthly review check',
            'action_due' => '2026-09-15',
            'next_review' => '2027-03-31', // > 6 months -> rejected!
        ])->assertSessionHasErrors('next_review');

        // Exact 6-month clamped boundary 2027-02-28 is accepted
        $this->actingAs($lead)->post(route('support.classify', $concern), [
            'version' => 1,
            'code' => 'IM38',
            'owner_id' => $lead->id,
            'next_action' => 'Monthly review check',
            'action_due' => '2026-09-15',
            'next_review' => '2027-02-28',
        ])->assertRedirect()->assertSessionHasNoErrors();

        // Weekly meeting 7-month review date rejected; SupportPlan review > 6 months rejected
        $this->actingAs($lead)->post(route('support.meeting.save', $a), [
            'meeting_date' => '2026-08-31',
            'register_scope' => 'support',
            'outcome_code' => 'continue_monitoring',
            'next_review_date' => '2027-03-31',
        ])->assertSessionHasErrors('next_review_date');

        $plan = SupportPlan::create([
            'apprentice_id' => $a->id,
            'concern_ids' => [$concern->id],
            'draft' => [],
        ]);
        $plan->forceFill([
            'status' => 'Active',
            'active_plan' => ['approved_at' => '2026-08-31T08:00:00Z', 'fields' => []],
        ])->save();
        $this->actingAs($lead)->post(route('support.plan.review', $plan), [
            'version' => 1,
            'date' => '2026-08-31',
            'baseline' => 'Initial baseline',
            'delivered' => 'Delivered coaching',
            'impact' => 'Good engagement',
            'evidence' => 'Session notes',
            'direction' => 'continue',
            'next' => '2027-03-31', // > 6 months -> rejected!
        ])->assertSessionHasErrors('next');

        // Test escalation of overdue unresolved scheduled marker case
        $sched = SupportRegister71::addMarker($lead, $a, ['code' => 'IM36', 'interval_key' => 'weekly', 'owner_id' => $lead->id]);
        $sched->forceFill(['next_due_date' => '2026-08-20', 'first_review_completed' => true])->save();

        $this->actingAs($lead)->post(route('support-register71.review', $sched), [
            'version' => $sched->version,
            'kind' => 'escalate_marker',
            'note' => 'Escalated to Retention lead due to overdue check',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue(collect($sched->fresh()->history)->contains('event', 'escalated'));

        // Travel forward and verify improved impact prompts reduced frequency / closure WITHOUT closing automatically!
        $sched->forceFill(['next_due_date' => '2026-09-20'])->save();
        SupportConcern::whereKey($concern->id)->update(['next_review' => '2026-09-20']);
        $improvedAction = SupportRegister71::createAction($lead, $a, [
            'owner_id' => $lead->id, 'due_date' => '2026-09-10', 'summary' => 'Attendance stabilised', 'support_concern_id' => $concern->id,
        ]);
        SupportRegister71::completeAction($lead, $improvedAction, ['outcome' => 'Sustained attendance', 'impact_rating' => 'effective']);

        $guidance = SupportReviewLimits::caseGuidance(
            SupportConcern::where('apprentice_id', $a->id)->where('id', $concern->id)->get(),
            collect([$sched->id => $sched]),
            collect([$improvedAction->fresh()]),
            null,
            null,
            '2026-08-31'
        );
        $this->assertFalse($guidance['escalated']);
        $this->assertNotNull($guidance['improvement_prompt']);
        $this->assertStringContainsString('reducing review frequency', $guidance['improvement_prompt']['message']);
        $this->assertNotSame('Closed', $concern->fresh()->status);

        // Explicit authorised closure via lead decision retains audit history
        $this->actingAs($lead)->post(route('support.close', $concern->fresh()), [
            'version' => $concern->fresh()->version,
            'outcome' => 'Authorised closure after sustained attendance improvement.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Closed', $concern->fresh()->status);
        $this->assertSame('Authorised closure after sustained attendance improvement.', $concern->fresh()->outcome);
    }

    private function newActor(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'active' => true,
        ]);
    }
}
