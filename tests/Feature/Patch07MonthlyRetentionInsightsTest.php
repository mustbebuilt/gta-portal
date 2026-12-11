<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\Programme;
use App\Models\ProgrammeOutcome;
use App\Models\RetentionPreventionAction;
use App\Models\RolScore;
use App\Models\SupportConcern;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\MonthlyRetentionInsights;
use App\Support\RiskOfLeaving;
use App\Support\SupportRegisterArea;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class Patch07MonthlyRetentionInsightsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_unauthorised_roles_cannot_access_monthly_retention_insights_or_csv(): void
    {
        foreach (['tutor', 'apprentice', 'employer', 'mentor'] as $role) {
            $u = User::factory()->create(['role' => $role, 'active' => true, 'email_verified_at' => now()]);
            $this->actingAs($u)->get(route('retention.monthly-insights'))->assertForbidden();
            $this->actingAs($u)->get(route('retention.monthly-insights', ['export' => 'csv']))->assertForbidden();
        }
    }

    public function test_fictional_exclusion_default_and_fictional_scope_calculations_reasons_and_pre_exit_rol(): void
    {
        $this->travelTo(Carbon::parse('2026-12-11 12:00:00', 'Europe/London'));

        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'name' => 'Autocare L2', 'active' => true]);
        $group = TutorGroup::factory()->create(['name' => 'Fictional Autocare Group', 'programme_id' => $programme->id, 'tutor_id' => $tutor->id, 'active' => true]);
        $rule = RiskOfLeaving::ensureActiveRuleVersion($admin->id);

        // Create 3 November fictional early leavers:
        // 1) Opening-cohort exit with missed_day_release + pre-exit RoL >= 30%
        $a1 = Apprentice::factory()->create([
            'reference' => 'P07-NOV-001',
            'first_name' => 'Fictional',
            'last_name' => 'Leaver One',
            'programme_id' => $programme->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutor->id,
            'start_date' => '2026-09-01',
            'planned_end_date' => '2027-09-01',
        ]);
        ProgrammeOutcome::create([
            'apprentice_id' => $a1->id,
            'version' => 1,
            'context' => [
                'status' => 'Withdrawn',
                'endDate' => '2026-11-15',
                'sourceRef' => 'Fictional exit 1',
                'primary_reason' => 'workplace_release',
                'sub_reason' => 'missed_day_release',
                'contributing_factors' => ['missed_day_release', 'attendance_pattern'],
                'reason_confirmed_on' => '2026-11-18',
                'reason_source' => 'Apprentice confirmed',
            ],
        ]);
        RolScore::create([
            'apprentice_id' => $a1->id,
            'rule_version_id' => $rule->id,
            'rule_version_code' => $rule->version_code,
            'calculated_at' => Carbon::parse('2026-11-02 08:00:00', 'Europe/London'),
            'source_period_start' => '2025-11-02',
            'source_period_end' => '2026-11-02',
            'run_key' => 'p07-pre-1',
            'trigger_source' => 'weekly',
            'assessed' => true,
            'score' => 38,
            'band' => RolScore::BAND_REVIEW,
            'points_by_factor' => [],
            'reasons' => [],
            'missing_inputs' => [],
            'inputs_snapshot' => [],
        ]);

        // 2) Opening-cohort exit with missed_day_release + ONLY a post-exit RoL score (must be excluded -> no_score!)
        $a2 = Apprentice::factory()->create([
            'reference' => 'P07-NOV-002',
            'first_name' => 'Fictional',
            'last_name' => 'Leaver Two',
            'programme_id' => $programme->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutor->id,
            'start_date' => '2026-09-01',
            'planned_end_date' => '2027-09-01',
        ]);
        ProgrammeOutcome::create([
            'apprentice_id' => $a2->id,
            'version' => 1,
            'context' => [
                'status' => 'Withdrawn',
                'endDate' => '2026-11-20',
                'sourceRef' => 'Fictional exit 2',
                'primary_reason' => 'workplace_release',
                'sub_reason' => 'missed_day_release',
                'contributing_factors' => ['missed_day_release'],
            ],
        ]);
        RolScore::create([
            'apprentice_id' => $a2->id,
            'rule_version_id' => $rule->id,
            'rule_version_code' => $rule->version_code,
            'calculated_at' => Carbon::parse('2026-11-25 08:00:00', 'Europe/London'), // POST-EXIT!
            'source_period_start' => '2025-11-25',
            'source_period_end' => '2026-11-25',
            'run_key' => 'p07-post-2',
            'trigger_source' => 'weekly',
            'assessed' => true,
            'score' => 55,
            'band' => RolScore::BAND_REVIEW,
            'points_by_factor' => [],
            'reasons' => [],
            'missing_inputs' => [],
            'inputs_snapshot' => [],
        ]);

        // 3) Same-month starter/leaver + pre-exit RoL below threshold
        $a3 = Apprentice::factory()->create([
            'reference' => 'P07-NOV-003',
            'first_name' => 'Fictional',
            'last_name' => 'Leaver Three',
            'programme_id' => $programme->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutor->id,
            'start_date' => '2026-11-03',
            'planned_end_date' => '2027-11-03',
        ]);
        ProgrammeOutcome::create([
            'apprentice_id' => $a3->id,
            'version' => 1,
            'context' => [
                'status' => 'Withdrawn',
                'endDate' => '2026-11-28',
                'sourceRef' => 'Fictional exit 3',
                'primary_reason' => 'awaiting_confirmation',
            ],
        ]);
        RolScore::create([
            'apprentice_id' => $a3->id,
            'rule_version_id' => $rule->id,
            'rule_version_code' => $rule->version_code,
            'calculated_at' => Carbon::parse('2026-11-16 08:00:00', 'Europe/London'),
            'source_period_start' => '2025-11-16',
            'source_period_end' => '2026-11-16',
            'run_key' => 'p07-below-3',
            'trigger_source' => 'weekly',
            'assessed' => true,
            'score' => 18,
            'band' => RolScore::BAND_LOW,
            'points_by_factor' => [],
            'reasons' => [],
            'missing_inputs' => [],
            'inputs_snapshot' => [],
        ]);

        // Multiple Retention markers on one apprentice must count apprentice ONCE in open caseload
        foreach (['IM36', 'IM39'] as $code) {
            $c = new SupportConcern(['apprentice_id' => $a1->id, 'raised_by' => $admin->id, 'initial_note' => 'PRIVATE-RETENTION-NOTE']);
            $c->code = $code;
            $c->register_area = SupportRegisterArea::RETENTION;
            $c->status = 'Open';
            $c->created_at = Carbon::parse('2026-11-05 10:00:00', 'Europe/London');
            $c->save();
        }

        // Operational scope excludes fictional records by default
        $live = MonthlyRetentionInsights::build($admin, '2026-11', '2026-10', null, null, 'live');
        $this->assertSame(0, $live['selected']['early_leavers']);
        $this->assertSame(3, $live['excluded_fictional']);

        // Fictional scope calculates exact headline, same-month starter, reasons, factors, caseload & RoL coverage
        $fict = MonthlyRetentionInsights::build($admin, '2026-11', '2026-10', null, null, 'fictional');
        $this->assertSame(3, $fict['selected']['early_leavers']);
        $this->assertSame(2, $fict['selected']['opening_cohort_exits']);
        $this->assertSame(1, $fict['selected']['same_month_starter_exits']);
        $this->assertSame(2, $fict['selected']['reasons']['workplace_release']);
        $this->assertSame(1, $fict['selected']['reasons']['awaiting_confirmation']);
        $this->assertSame(2, $fict['selected']['sub_reasons']['missed_day_release']);
        $this->assertSame(2, $fict['selected']['factors']['missed_day_release']);
        $this->assertSame(1, $fict['selected']['open_caseload']); // 2 markers on $a1 counted once
        // Pre-exit RoL coverage: 1 flagged, 1 below threshold, 1 no_score (post-exit score excluded!)
        $this->assertSame(['flagged' => 1, 'below_threshold' => 1, 'no_score' => 1], $fict['selected']['rol_coverage']);

        // All 3 tabs & CSV render cleanly with zero private notes
        $this->actingAs($admin)->get(route('retention.monthly-insights', ['month' => '2026-11', 'compare' => '2026-10', 'scope' => 'fictional', 'tab' => 'overview']))
            ->assertOk()
            ->assertSee('Fictional test scope active')
            ->assertSee('Missed day release (0 → 2)')
            ->assertDontSee('PRIVATE-RETENTION-NOTE');

        $this->actingAs($admin)->get(route('retention.monthly-insights', ['month' => '2026-11', 'compare' => '2026-10', 'scope' => 'fictional', 'tab' => 'reasons']))
            ->assertOk()
            ->assertSee('Workplace or release difficulties')
            ->assertDontSee('PRIVATE-RETENTION-NOTE');

        $this->actingAs($admin)->get(route('retention.monthly-insights', ['month' => '2026-11', 'compare' => '2026-10', 'scope' => 'fictional', 'tab' => 'rol']))
            ->assertOk()
            ->assertSee('Post-exit scores are strictly excluded');

        $csv = $this->actingAs($admin)->get(route('retention.monthly-insights', ['month' => '2026-11', 'compare' => '2026-10', 'scope' => 'fictional', 'export' => 'csv']))
            ->assertOk();
        $csvText = $csv->streamedContent();
        $this->assertStringContainsString('Verified early leavers in month', $csvText);
        $this->assertStringNotContainsString('PRIVATE-RETENTION-NOTE', $csvText);
    }

    public function test_prevention_action_create_delivery_completion_and_separate_impact_review(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);

        $this->actingAs($admin)->post(route('retention.monthly-insights.actions.store'), [
            'title' => 'Confirm written day-release agreement before first session',
            'what_will_change' => 'Require signed employer release confirmation at onboarding.',
            'primary_reason' => 'workplace_release',
            'sub_reason' => 'missed_day_release',
            'baseline_month' => '2026-11',
            'baseline_compare_month' => '2026-10',
            'scope_label' => 'All provider records',
            'owner_id' => $admin->id,
            'due_date' => '2026-12-20',
            'review_date' => '2027-02-20',
            'success_criterion' => '100% of new starters have written release confirmation before week 1.',
        ])->assertSessionHasNoErrors();

        $action = RetentionPreventionAction::firstOrFail();
        $this->assertSame('Planned', $action->delivery_status);
        $this->assertNull($action->review_decision);

        // Complete delivery then record separate impact review
        $this->actingAs($admin)->post(route('retention.monthly-insights.actions.update', $action), [
            'version' => 1,
            'delivery_status' => 'Completed',
            'review_decision' => 'Continue',
            'review_result' => '12 of 12 starters had written release confirmed; release-related exits fell to 0.',
            'review_evidence' => 'Onboarding checklist audit Feb 2027.',
        ])->assertSessionHasNoErrors();

        $action->refresh();
        $this->assertSame('Completed', $action->delivery_status);
        $this->assertNotNull($action->completed_at);
        $this->assertSame('Continue', $action->review_decision);
        $this->assertNotNull($action->reviewed_at);
    }

    public function test_p07_15_to_19_extended_tabs_historical_import_idempotency_conflict_and_rol_trial(): void
    {
        $this->travelTo(Carbon::parse('2026-12-11 12:00:00', 'Europe/London'));

        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $emp = \App\Models\Employer::factory()->create(['reference' => 'EMP-FICT-1', 'name' => 'Fictional Garage Ltd']);
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'name' => 'Autocare L2', 'active' => true]);
        $group = TutorGroup::factory()->create(['name' => 'Fictional Group', 'programme_id' => $programme->id, 'tutor_id' => $tutor->id, 'active' => true]);

        $a = Apprentice::factory()->create([
            'reference' => 'P07-EXT-001',
            'first_name' => 'Fictional',
            'last_name' => 'Context Learner',
            'programme_id' => $programme->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutor->id,
            'employer_id' => $emp->id,
            'start_date' => '2026-09-01',
            'planned_end_date' => '2027-09-01',
        ]);
        ProgrammeOutcome::create([
            'apprentice_id' => $a->id,
            'version' => 1,
            'context' => [
                'status' => 'Withdrawn',
                'endDate' => '2026-11-15',
                'sourceRef' => 'Fictional exit',
                'exitEmployment' => 'Not employed',
                'age' => '16–18',
                'imd_decile' => 2,
                'primary_reason' => 'workplace_release',
            ],
        ]);

        // All extended tabs render cleanly for Admin
        foreach (['context', 'signals', 'progress', 'import'] as $tab) {
            $this->actingAs($admin)
                ->get(route('retention.monthly-insights', ['month' => '2026-11', 'compare' => '2026-10', 'scope' => 'fictional', 'tab' => $tab]))
                ->assertOk();
        }

        // Historical import is Admin-only (denied to tutor)
        $this->actingAs($tutor)->get(route('retention.monthly-insights', ['tab' => 'import']))->assertForbidden();
        $this->actingAs($tutor)->get(route('retention.monthly-insights.import.example'))->assertForbidden();

        // Example CSV downloads cleanly for Admin
        $this->actingAs($admin)->get(route('retention.monthly-insights.import.example'))->assertOk();

        // Batch 1: matched row (unemployed >= 14 days, IMD decile 2, pre_exit_score 20 -> trial 20+12+3=35 >= 30),
        // post-exit evidence row (must be excluded from trial), aggregate baseline, and blank last employer
        $rows = [
            [
                'episode_reference' => 'P07-EXT-001',
                'observation_type' => 'episode_outcome',
                'effective_date' => '2026-11-15',
                'evidence_available_date' => '2026-11-01',
                'outcome_status' => 'Withdrawn',
                'employment_status' => 'unemployed',
                'employment_loss_date' => '2026-10-25',
                'support_marker_flag' => 'yes',
                'age_band' => '16-18',
                'imd_decile' => '2',
                'last_employer_ref' => 'EMP-FICT-1',
                'pre_exit_score' => '20',
            ],
            [
                'episode_reference' => 'P07-POST-002',
                'observation_type' => 'episode_outcome',
                'effective_date' => '2026-11-15',
                'evidence_available_date' => '2026-11-20', // AFTER exit -> excluded from trial
                'outcome_status' => 'Withdrawn',
                'employment_status' => 'unemployed',
                'employment_loss_date' => '2026-10-01',
                'imd_decile' => '1',
                'last_employer_name' => '',
                'pre_exit_score' => '25',
            ],
            [
                'episode_reference' => 'AGG-2026-10',
                'observation_type' => 'aggregate_baseline',
                'effective_date' => '2026-10-31',
                'early_leavers' => '3',
                'denominator' => '80',
            ],
        ];

        $first = \App\Support\Patch07ExtendedInsights::applyHistoricalBatch($admin, 'Fictional Batch 1', 'batch1.csv', str_repeat('a', 64), $rows);
        $this->assertSame(1, $first['counts']['ready']);
        $this->assertSame(1, $first['counts']['unmatched']);
        $this->assertSame(1, $first['counts']['aggregate']);

        // Idempotent repeat creates zero duplicates (counted as unchanged)
        $repeat = \App\Support\Patch07ExtendedInsights::applyHistoricalBatch($admin, 'Fictional Batch 1 Repeat', 'batch1.csv', str_repeat('a', 64), $rows);
        $this->assertSame(2, $repeat['counts']['unchanged']);

        // Conflicting row on same episode/date is staged without overwriting existing active row
        $conflictRows = [$rows[0]];
        $conflictRows[0]['employment_status'] = 'employed';
        $conflict = \App\Support\Patch07ExtendedInsights::applyHistoricalBatch($admin, 'Fictional Conflict', 'conflict.csv', str_repeat('b', 64), $conflictRows);
        $this->assertSame(1, $conflict['counts']['conflicting']);

        // Historical RoL model trial: evaluates pre-exit row (20 -> 35 flagged!), excludes post-exit evidence row!
        $trial = \App\Support\Patch07ExtendedInsights::historicalModelTrial();
        $this->assertSame(1, $trial['evaluated']);
        $this->assertSame(1, $trial['excluded_post_exit']);
        $this->assertSame(0, $trial['baseline_flagged']);
        $this->assertSame(1, $trial['trial_flagged']);
        $this->assertSame(1, $trial['extra_reviews']);

        // Reverse batch cleanly
        $this->actingAs($admin)->post(route('retention.monthly-insights.import.reverse', $first['batch']))
            ->assertRedirect();
        $this->assertSame('reversed', $first['batch']->fresh()->status);
    }
}
