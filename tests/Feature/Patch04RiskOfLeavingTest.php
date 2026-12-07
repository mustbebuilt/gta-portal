<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\ApprenticeEntryContext;
use App\Models\AttendanceMark;
use App\Models\Employer;
use App\Models\ProgrammeOutcome;
use App\Models\RolReviewAction;
use App\Models\RolRuleVersion;
use App\Models\RolScore;
use App\Models\SupportConcern;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\AssignmentHistory;
use App\Support\RiskOfLeaving;
use App\Support\SupportRegister71;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class Patch04RiskOfLeavingTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
    }

    /**
     * Create $total ended training sessions for $apprentice with $present attended ('/') and the rest absent ('N').
     */
    private function seedAttendance(Apprentice $apprentice, User $actor, int $present, int $total): void
    {
        $groupId = $apprentice->tutor_group_id ?? TutorGroup::factory()->create()->id;
        $base = CarbonImmutable::today()->subDays($total + 5);
        for ($i = 0; $i < $total; $i++) {
            $session = new TrainingSession([
                'tutor_group_id' => $groupId,
                'name' => 'RoL Session '.$i,
                'session_date' => $base->addDays($i)->toDateString(),
                'start_time' => '09:00',
                'end_time' => '12:00',
                'planned_learning' => 'Workshop session',
                'delivered_learning' => 'Workshop session',
                'breaks' => [],
                'members' => [$apprentice->id],
                'created_by' => $actor->id,
            ]);
            $session->state = 'Completed';
            $session->save();
            AttendanceMark::create([
                'training_session_id' => $session->id,
                'apprentice_id' => $apprentice->id,
                'code' => $i < $present ? 'O' : 'A',
                'recorded_by' => $actor->id,
            ]);
        }
    }

    public function test_rol01a_thresholds_29_30_0_not_assessed_99_and_priority_ordering(): void
    {
        $admin = $this->admin();
        $t1 = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $t2 = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $t3 = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $e1 = Employer::factory()->create();
        $e2 = Employer::factory()->create();
        $e3 = Employer::factory()->create();

        // 1. Not yet assessed (no attendance or usable signals)
        $incomplete = Apprentice::factory()->create(['first_name' => 'Incomp', 'last_name' => 'Unassessed', 'tutor_id' => null, 'employer_id' => null]);
        $incompleteScore = RiskOfLeaving::calculateAndPersist($incomplete);
        $this->assertFalse($incompleteScore->assessed);
        $this->assertNull($incompleteScore->score);
        $this->assertSame('Not yet assessed', $incompleteScore->displayLabel());
        $this->assertArrayHasKey('attendance', $incompleteScore->missing_inputs);
        $this->assertSame(0, RolReviewAction::where('apprentice_id', $incomplete->id)->count());

        // 2. 0% (attendance at 80% cutoff, no other factors)
        $zero = Apprentice::factory()->create(['first_name' => 'Zero', 'last_name' => 'Cutoff', 'tutor_id' => $t1->id, 'employer_id' => $e1->id]);
        $this->seedAttendance($zero, $admin, 8, 10); // 80%
        $zeroScore = RiskOfLeaving::calculateAndPersist($zero);
        $this->assertTrue($zeroScore->assessed);
        $this->assertSame(0, $zeroScore->score);
        $this->assertSame(RolScore::BAND_LOW, $zeroScore->band);
        $this->assertSame(0, RolReviewAction::where('apprentice_id', $zero->id)->count());

        // 3. 29% (attendance 79% [25] + 3 tutors [4] = 29% -> NO review action)
        $at29 = Apprentice::factory()->create(['first_name' => 'TwentyNine', 'last_name' => 'Boundary', 'tutor_id' => $t1->id, 'employer_id' => $e1->id]);
        $this->seedAttendance($at29, $admin, 79, 100);
        $before = $at29->only(AssignmentHistory::KEYS);
        $at29->tutor_id = $t2->id;
        $at29->save();
        AssignmentHistory::record($at29, $admin->id, $before);
        $before = $at29->only(AssignmentHistory::KEYS);
        $at29->tutor_id = $t3->id;
        $at29->save();
        AssignmentHistory::record($at29, $admin->id, $before);

        $score29 = RiskOfLeaving::calculateAndPersist($at29);
        $this->assertSame(29, $score29->score);
        $this->assertSame(RolScore::BAND_LOW, $score29->band);
        $this->assertSame(0, RolReviewAction::where('apprentice_id', $at29->id)->count());

        // 4. 30% with NO Retention marker (attendance 79% [25] + 3 employers [5] = 30% -> creates 1 open review action & surfaces in Retention Register!)
        $at30 = Apprentice::factory()->create(['first_name' => 'Thirty', 'last_name' => 'AutoQueue', 'tutor_id' => $t1->id, 'employer_id' => $e1->id]);
        $this->seedAttendance($at30, $admin, 79, 100);
        foreach ([$e2, $e3] as $emp) {
            $b = $at30->only(AssignmentHistory::KEYS);
            $at30->employer_id = $emp->id;
            $at30->save();
            AssignmentHistory::record($at30, $admin->id, $b);
        }
        $score30 = RiskOfLeaving::calculateAndPersist($at30);
        $this->assertSame(30, $score30->score);
        $this->assertSame(RolScore::BAND_REVIEW, $score30->band);
        $this->assertSame(1, RolReviewAction::where('apprentice_id', $at30->id)->where('status', 'open')->count());

        // 5. 99% maximum case (all 8 highest factors: 25+8+22+24+6+4+5+5 = 99)
        $at99 = Apprentice::factory()->create(['first_name' => 'NinetyNine', 'last_name' => 'PriorityTop', 'tutor_id' => $t1->id, 'employer_id' => $e1->id]);
        $this->seedAttendance($at99, $admin, 7, 10); // 70% (+25)
        ProgrammeOutcome::create(['apprentice_id' => $at99->id, 'context' => ['maths' => 'Yes', 'english' => 'Yes']]); // +8 once
        // 2 resolved Retention episodes in past 12 months (+22)
        foreach ([180, 120] as $daysAgo) {
            $c = new SupportConcern(['apprentice_id' => $at99->id, 'raised_by' => $admin->id, 'initial_note' => 'Prev episode']);
            $c->code = 'IM36';
            $c->register_area = 'retention';
            $c->status = 'Closed';
            $c->created_at = now()->subDays($daysAgo);
            $c->closed_at = now()->subDays($daysAgo - 10);
            $c->save();
        }
        // Current Retention episode open 9 weeks / 63 days (+24)
        $curr = new SupportConcern(['apprentice_id' => $at99->id, 'raised_by' => $admin->id, 'initial_note' => 'Current episode']);
        $curr->code = 'IM39';
        $curr->register_area = 'retention';
        $curr->status = 'In progress';
        $curr->created_at = now()->subDays(63);
        $curr->save();
        // Active Support marker (+6)
        SupportRegister71::addMarker($admin, $at99, ['code' => 'IM1', 'interval_key' => 'monthly', 'owner_id' => $admin->id]);
        // 3 tutors (+4) & 3 employers (+5)
        foreach ([$t2, $t3] as $tut) {
            $b = $at99->only(AssignmentHistory::KEYS);
            $at99->tutor_id = $tut->id;
            $at99->save();
            AssignmentHistory::record($at99, $admin->id, $b);
        }
        foreach ([$e2, $e3] as $emp) {
            $b = $at99->only(AssignmentHistory::KEYS);
            $at99->employer_id = $emp->id;
            $at99->save();
            AssignmentHistory::record($at99, $admin->id, $b);
        }
        // Confirmed family relationship (+5)
        ApprenticeEntryContext::create([
            'apprentice_id' => $at99->id,
            'stage' => 'Enrolment',
            'entry_employer_id' => $e1->id,
            'family_owner_manager' => 'Yes',
            'family_supervisor' => 'No',
            'relationship' => 'Parent',
            'updated_by' => $admin->id,
        ]);

        $score99 = RiskOfLeaving::calculateAndPersist($at99);
        $this->assertSame(99, $score99->score);
        $this->assertSame(RolScore::BAND_PRIORITY, $score99->band);

        // Retention Register surfaces both 30% (no Retention marker!) and 99%, ordering 99% Priority ahead of 30%
        $page = $this->actingAs($admin)->get(route('support.worklist', ['register' => 'retention', 'view' => 'needs-review']))
            ->assertOk()
            ->assertSee('RoL score: 99%')
            ->assertSee('RoL score: 30%');
        $meetingIds = $page->viewData('meetingRows')->pluck('person.id')->all();
        $this->assertContains($at30->id, $meetingIds);
        $this->assertContains($at99->id, $meetingIds);
        $this->assertNotContains($at29->id, $meetingIds);
        $this->assertLessThan(array_search($at30->id, $meetingIds, true), array_search($at99->id, $meetingIds, true));
    }

    public function test_rol01b_worked_cases_deduplication_and_sheffield_doncaster_parity(): void
    {
        $admin = $this->admin();
        $rule = RiskOfLeaving::ensureActiveRuleVersion($admin->id);
        $t1 = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $t2 = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $e1 = Employer::factory()->create();
        $e2 = Employer::factory()->create();

        // A -> B -> A tutor and employer history counts as 2 distinct (0 pts), NOT 3!
        $aba = Apprentice::factory()->create(['tutor_id' => $t1->id, 'employer_id' => $e1->id]);
        $this->seedAttendance($aba, $admin, 9, 10); // 90%
        foreach ([[$t2->id, $e2->id], [$t1->id, $e1->id]] as [$tid, $eid]) {
            $b = $aba->only(AssignmentHistory::KEYS);
            $aba->tutor_id = $tid;
            $aba->employer_id = $eid;
            $aba->save();
            AssignmentHistory::record($aba, $admin->id, $b);
        }
        $abaRes = RiskOfLeaving::evaluate($aba, $rule);
        $this->assertSame(0, $abaRes['score']);
        $this->assertSame(2, $abaRes['inputs_snapshot']['distinct_tutors']);
        $this->assertSame(2, $abaRes['inputs_snapshot']['distinct_employers']);

        // Support marker at 1 week vs 20 weeks scores identical (+6) and private notes never appear in reasons
        $supShort = Apprentice::factory()->create();
        $this->seedAttendance($supShort, $admin, 19, 20);
        $cShort = new SupportConcern(['apprentice_id' => $supShort->id, 'raised_by' => $admin->id, 'initial_note' => 'SECRET_PRIVATE_NOTE']);
        $cShort->code = 'IM38';
        $cShort->register_area = 'support';
        $cShort->created_at = now()->subDays(7);
        $cShort->save();

        $supLong = Apprentice::factory()->create();
        $this->seedAttendance($supLong, $admin, 19, 20);
        $cLong = new SupportConcern(['apprentice_id' => $supLong->id, 'raised_by' => $admin->id, 'initial_note' => 'SECRET_SAFEGUARDING_TEXT']);
        $cLong->code = 'IM10';
        $cLong->register_area = 'support';
        $cLong->created_at = now()->subDays(140);
        $cLong->save();

        $rShort = RiskOfLeaving::evaluate($supShort, $rule);
        $rLong = RiskOfLeaving::evaluate($supLong, $rule);
        $this->assertSame(6, $rShort['score']);
        $this->assertSame(6, $rLong['score']);
        $this->assertStringNotContainsString('SECRET_PRIVATE_NOTE', json_encode($rShort));
        $this->assertStringNotContainsString('SECRET_SAFEGUARDING_TEXT', json_encode($rLong));

        // Sheffield vs Doncaster identical worked case (2 previous episodes + 2-week current episode = 22 + 8 = 30%)
        $shefGroup = TutorGroup::factory()->create(['name' => 'Sheffield Cohort A']);
        $doncGroup = TutorGroup::factory()->create(['name' => 'Doncaster Cohort A']);
        $shef = Apprentice::factory()->create(['tutor_group_id' => $shefGroup->id]);
        $donc = Apprentice::factory()->create(['tutor_group_id' => $doncGroup->id]);
        foreach ([$shef, $donc] as $person) {
            $this->seedAttendance($person, $admin, 9, 10); // 90%
            foreach ([150, 90] as $ago) {
                $p = new SupportConcern(['apprentice_id' => $person->id, 'raised_by' => $admin->id, 'initial_note' => 'Closed ret']);
                $p->code = 'IM36';
                $p->register_area = 'retention';
                $p->status = 'Closed';
                $p->created_at = now()->subDays($ago);
                $p->closed_at = now()->subDays($ago - 7);
                $p->save();
            }
            // Two overlapping markers in current 2-week episode must merge into ONE current episode (+8, not +16)
            foreach (['IM36', 'IM39'] as $code) {
                $cur = new SupportConcern(['apprentice_id' => $person->id, 'raised_by' => $admin->id, 'initial_note' => 'Current ret']);
                $cur->code = $code;
                $cur->register_area = 'retention';
                $cur->status = 'In progress';
                $cur->created_at = now()->subDays(14);
                $cur->save();
            }
        }
        $shefRes = RiskOfLeaving::evaluate($shef, $rule);
        $doncRes = RiskOfLeaving::evaluate($donc, $rule);
        $this->assertSame(30, $shefRes['score']);
        $this->assertSame(30, $doncRes['score']);
    }

    public function test_rol01c_immediate_employer_loss_im34_creates_urgent_review_without_duplicates(): void
    {
        $admin = $this->admin();
        $apprentice = Apprentice::factory()->create(['reference' => 'FICT-ROL-02', 'first_name' => 'Fictional', 'last_name' => 'WeeklyCheck']);

        // Recording IM34 immediately opens an urgent Retention review even with no score
        SupportRegister71::addMarker($admin, $apprentice, [
            'code' => 'IM34',
            'interval_key' => 'weekly',
            'owner_id' => $admin->id,
        ]);

        $actions = RolReviewAction::where('apprentice_id', $apprentice->id)->where('status', 'open')->get();
        $this->assertCount(1, $actions);
        $this->assertSame(RolReviewAction::PRIORITY_URGENT, $actions->first()->priority);

        // Weekly run creates NO duplicate action and keeps urgent priority
        RiskOfLeaving::runWeekly($admin, '2026-W49', null, [$apprentice->id]);
        $actionsAfter = RolReviewAction::where('apprentice_id', $apprentice->id)->where('status', 'open')->get();
        $this->assertCount(1, $actionsAfter);
        $this->assertSame(RolReviewAction::PRIORITY_URGENT, $actionsAfter->first()->priority);
    }

    public function test_rol02_weekly_command_history_repeat_runs_falling_score_and_versioning_access(): void
    {
        $admin = $this->admin();
        $retentionOnly = User::factory()->create(['role' => 'staff', 'active' => true]);
        $supportOnly = User::factory()->create(['role' => 'staff', 'active' => true]);
        $tutorOnly = User::factory()->create(['role' => 'tutor', 'active' => true]);

        $this->actingAs($admin)->post(route('support.permissions.save', $retentionOnly), [
            'version' => 0, 'duty' => 'retention', 'scope' => 'all', 'reason' => 'Fictional Retention role',
        ])->assertRedirect();
        $this->actingAs($admin)->post(route('support.permissions.save', $supportOnly), [
            'version' => 0, 'duty' => 'support', 'scope' => 'all', 'reason' => 'Fictional Support role',
        ])->assertRedirect();

        $apprentice = Apprentice::factory()->create(['reference' => 'FICT-ROL-02', 'first_name' => 'Fictional', 'last_name' => 'WeeklyCheck']);
        $this->seedAttendance($apprentice, $admin, 7, 10); // 70% (+25)
        ProgrammeOutcome::create(['apprentice_id' => $apprentice->id, 'context' => ['maths' => 'Yes']]); // +8 => 33%

        // Run weekly Artisan command twice -> 2 immutable snapshots, ONLY 1 open review action
        $this->assertSame(0, Artisan::call('gta:rol-weekly', ['--run-key' => '2026-W49']));
        $this->assertSame(0, Artisan::call('gta:rol-weekly', ['--run-key' => '2026-W49-retry']));

        $this->assertSame(2, RolScore::where('apprentice_id', $apprentice->id)->count());
        $this->assertSame(1, RolReviewAction::where('apprentice_id', $apprentice->id)->where('status', 'open')->count());

        // Score falls below 30% (exempt from Functional Skills -> 25%): open review stays open for staff assessment
        ProgrammeOutcome::where('apprentice_id', $apprentice->id)->update(['context' => ['maths' => 'No', 'english' => 'No']]);
        $fellScore = RiskOfLeaving::calculateAndPersist($apprentice, null, 'manual_run', '2026-W50');
        $this->assertSame(25, $fellScore->score);
        $openAction = RolReviewAction::where('apprentice_id', $apprentice->id)->where('status', 'open')->firstOrFail();
        $this->assertSame(25, $openAction->latest_score);

        // Retention-only user can view RoL page & close the automatic review, but CANNOT activate/create rule versions
        $this->actingAs($retentionOnly)->get(route('rol.index'))->assertOk()->assertSee('v1.0-draft');
        $this->actingAs($retentionOnly)->post(route('rol.actions.close', $openAction), [
            'version' => $openAction->version,
            'closure_note' => 'Reviewed with learner; attendance improving.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(RolReviewAction::STATUS_CLOSED, $openAction->fresh()->status);

        $this->actingAs($retentionOnly)->post(route('rol.versions.store'), [])->assertForbidden();
        $this->actingAs($supportOnly)->get(route('rol.index'))->assertForbidden();
        $this->actingAs($tutorOnly)->get(route('rol.index'))->assertForbidden();

        // Admin cannot create a rule version whose maxima do not total 99
        $badWeights = RiskOfLeaving::DEFAULT_WEIGHTS;
        $badWeights['attendance_below_80'] = 30; // sum = 104 != 99
        $this->actingAs($admin)->post(route('rol.versions.store'), [
            'version_code' => 'v1.1-bad',
            'name' => 'Invalid sum',
            'review_threshold' => 30,
            'priority_threshold' => 60,
            'lookback_months' => 12,
            'min_attendance_sessions' => 1,
            'weights' => $badWeights,
        ])->assertSessionHasErrors('weights');

        // Admin creates valid 99-point draft v1.1-draft (does NOT affect live run until activated)
        $v11Weights = RiskOfLeaving::DEFAULT_WEIGHTS;
        $v11Weights['attendance_below_80'] = 24;
        $v11Weights['family_relationship_confirmed'] = 6; // still totals 99!
        $this->actingAs($admin)->post(route('rol.versions.store'), [
            'version_code' => 'v1.1-draft',
            'name' => 'Termly draft',
            'review_threshold' => 30,
            'priority_threshold' => 60,
            'lookback_months' => 12,
            'min_attendance_sessions' => 1,
            'weights' => $v11Weights,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $draftVersion = RolRuleVersion::where('version_code', 'v1.1-draft')->firstOrFail();
        $this->assertSame(RolRuleVersion::STATUS_DRAFT, $draftVersion->status);

        // Live run still uses v1.0-draft while v1.1-draft is unapproved
        $beforeActivate = RiskOfLeaving::calculateAndPersist($apprentice);
        $this->assertSame('v1.0-draft', $beforeActivate->rule_version_code);

        // Activate v1.1-draft prospectively -> new score uses v1.1-draft, historical scores retain v1.0-draft!
        $this->actingAs($admin)->post(route('rol.versions.activate', $draftVersion))
            ->assertRedirect()->assertSessionHasNoErrors();
        $afterActivate = RiskOfLeaving::calculateAndPersist($apprentice);
        $this->assertSame('v1.1-draft', $afterActivate->rule_version_code);
        $this->assertSame(24, $afterActivate->score);
        $this->assertSame('v1.0-draft', $beforeActivate->fresh()->rule_version_code);

        // ROL-04: Version comparison endpoint renders Sheffield vs Doncaster and cohort metrics
        $this->actingAs($admin)->get(route('rol.index', ['compare_version' => $draftVersion->id]))
            ->assertOk()
            ->assertSee('Sheffield')
            ->assertSee('Doncaster')
            ->assertSee('v1.1-draft');
    }

    public function test_patch04_1_rol_badge_placement_threshold_consistency_and_access(): void
    {
        $admin = $this->admin();
        $rule = RiskOfLeaving::ensureActiveRuleVersion($admin->id);
        $tutorOnly = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $supportOnly = User::factory()->create(['role' => 'staff', 'active' => true]);
        $this->actingAs($admin)->post(route('support.permissions.save', $supportOnly), [
            'version' => 0, 'duty' => 'support', 'scope' => 'all', 'reason' => 'Fictional Support-only role',
        ])->assertRedirect();

        $apprentice = Apprentice::factory()->create(['first_name' => 'Freya', 'last_name' => 'Croft', 'tutor_id' => $tutorOnly->id]);
        SupportRegister71::addMarker($admin, $apprentice, ['code' => 'IM36', 'interval_key' => 'monthly', 'owner_id' => $admin->id]);

        // 1. Not yet assessed -> no red badge, details show Not yet assessed
        $this->actingAs($admin)->get(route('support.worklist', ['register' => 'retention', 'view' => 'all']))
            ->assertOk()
            ->assertDontSee('data-rol-badge', false)
            ->assertSee('RoL score: Not yet assessed');
        $this->actingAs($admin)->get(route('apprentices.show', $apprentice))
            ->assertOk()
            ->assertDontSee('data-rol-badge', false)
            ->assertSee('RoL score: Not yet assessed');

        // 2. Score at 29% -> no red badge, details show 29%
        RolScore::create([
            'apprentice_id' => $apprentice->id,
            'rule_version_id' => $rule->id,
            'rule_version_code' => $rule->version_code,
            'calculated_at' => now()->subMinute(),
            'source_period_start' => today()->subMonth()->toDateString(),
            'source_period_end' => today()->toDateString(),
            'run_key' => 'badge-29',
            'trigger_source' => 'manual_run',
            'assessed' => true,
            'score' => 29,
            'band' => RolScore::BAND_LOW,
            'points_by_factor' => ['attendance' => 25, 'tutor_history' => 4],
            'reasons' => ['Attendance below 80% (+25)', '3 distinct tutors (+4)'],
            'missing_inputs' => [],
            'inputs_snapshot' => [],
        ]);
        $this->actingAs($admin)->get(route('support.worklist', ['register' => 'retention', 'view' => 'all']))
            ->assertOk()
            ->assertDontSee('data-rol-badge', false)
            ->assertSee('RoL score: 29%');
        $this->actingAs($admin)->get(route('apprentices.show', $apprentice))
            ->assertOk()
            ->assertDontSee('data-rol-badge', false)
            ->assertSee('RoL score: 29%');

        // 3. Score changes to 30% -> compact red badge "RoL 30%" appears on both Retention Register card and profile header
        RolScore::create([
            'apprentice_id' => $apprentice->id,
            'rule_version_id' => $rule->id,
            'rule_version_code' => $rule->version_code,
            'calculated_at' => now(),
            'source_period_start' => today()->subMonth()->toDateString(),
            'source_period_end' => today()->toDateString(),
            'run_key' => 'badge-30',
            'trigger_source' => 'manual_run',
            'assessed' => true,
            'score' => 30,
            'band' => RolScore::BAND_REVIEW,
            'points_by_factor' => ['attendance' => 25, 'employer_history' => 5],
            'reasons' => ['Attendance below 80% (+25)', '3 distinct employers (+5)'],
            'missing_inputs' => [],
            'inputs_snapshot' => [],
        ]);
        $concernsBefore = SupportConcern::where('apprentice_id', $apprentice->id)->count();
        $actionsBefore = RolReviewAction::where('apprentice_id', $apprentice->id)->count();

        $this->actingAs($admin)->get(route('support.worklist', ['register' => 'retention', 'view' => 'all']))
            ->assertOk()
            ->assertSee('data-rol-badge="30"', false)
            ->assertSee('RoL 30%');
        $this->actingAs($admin)->get(route('apprentices.show', $apprentice))
            ->assertOk()
            ->assertSee('data-rol-badge="30"', false)
            ->assertSee('RoL 30%');
        $this->actingAs($admin)->get(route('support.index', [$apprentice, 'register' => 'retention']))
            ->assertOk()
            ->assertSee('data-rol-badge="30"', false)
            ->assertSee('RoL 30%');

        // Rendering the badge never creates IM markers or extra review actions
        $this->assertSame($concernsBefore, SupportConcern::where('apprentice_id', $apprentice->id)->count());
        $this->assertSame($actionsBefore, RolReviewAction::where('apprentice_id', $apprentice->id)->count());

        // 4. Unauthorised roles (tutor-only, Support-only) see NEITHER the badge NOR RoL details on the apprentice profile
        $this->actingAs($tutorOnly)->get(route('apprentices.show', $apprentice))
            ->assertOk()
            ->assertDontSee('data-rol-badge', false)
            ->assertDontSee('RoL 30%')
            ->assertDontSee('data-rol-profile-details', false);

        // 5. Urgent employer-loss alert still displays for authorised Retention staff even when score is Not yet assessed
        $unassessedLoss = Apprentice::factory()->create(['first_name' => 'Sam', 'last_name' => 'LossAlert']);
        SupportRegister71::addMarker($admin, $unassessedLoss, ['code' => 'IM34', 'interval_key' => 'weekly', 'owner_id' => $admin->id]);
        $this->actingAs($admin)->get(route('apprentices.show', $unassessedLoss))
            ->assertOk()
            ->assertDontSee('data-rol-badge', false)
            ->assertSee('Urgent employer loss review')
            ->assertSee('RoL score: Not yet assessed');
    }

    public function test_patch05_2_fictional_only_weekly_guard_and_min_attendance_1_vs_3_comparison(): void
    {
        $admin = $this->admin();
        $rule = RiskOfLeaving::ensureActiveRuleVersion($admin->id);

        $realLearner = Apprentice::factory()->create(['reference' => 'REAL-900', 'first_name' => 'Real', 'last_name' => 'Learner']);
        $fictOneSession = Apprentice::factory()->create(['reference' => 'FICT-ATT-01', 'first_name' => 'Fictional', 'last_name' => 'OneSession']);
        $fictThreeSessions = Apprentice::factory()->create(['reference' => 'FICT-ATT-03', 'first_name' => 'Fictional', 'last_name' => 'ThreeSessions']);

        // 0 of 1 attended -> 0% attendance (< 80% => +25) + FS (+8) => 33% under min=1; under min=3 attendance is missing (+0) + FS (+8) => 8%
        $this->seedAttendance($fictOneSession, $admin, 0, 1);
        ProgrammeOutcome::create(['apprentice_id' => $fictOneSession->id, 'context' => ['maths' => 'Yes']]);

        // 0 of 3 attended -> 0% attendance (< 80% => +25) + FS (+8) => 33% under BOTH min=1 and min=3
        $this->seedAttendance($fictThreeSessions, $admin, 0, 3);
        ProgrammeOutcome::create(['apprentice_id' => $fictThreeSessions->id, 'context' => ['maths' => 'Yes']]);

        // Scheduled command respects fictional-only guard when production_enabled is false
        config()->set('rol.production_enabled', false);
        $this->assertSame(0, Artisan::call('gta:rol-weekly', ['--run-key' => '2026-W50-guard']));
        $this->assertSame(0, RolScore::where('apprentice_id', $realLearner->id)->count());
        $this->assertSame(1, RolScore::where('apprentice_id', $fictOneSession->id)->count());
        $this->assertSame(1, RolScore::where('apprentice_id', $fictThreeSessions->id)->count());

        // Compare 1 recorded session vs 3 recorded sessions on the same fictional cohort
        $cmp = RiskOfLeaving::compareMinAttendanceEvidence($rule, null, true);
        $this->assertSame(2, $cmp['cohort_size']);
        $this->assertSame(2, $cmp['one_session']['review_actions']);
        $this->assertSame(1, $cmp['three_sessions']['review_actions']);
        $this->assertSame(1, $cmp['differences_count']);
        $this->assertSame('FICT-ATT-01', $cmp['differences'][0]['reference']);

        $this->actingAs($admin)->get(route('rol.index', ['compare_version' => $rule->id]))
            ->assertOk()
            ->assertSee('Minimum attendance evidence comparison: 1 session vs 3 sessions')
            ->assertSee('FICT-ATT-01');
    }
}
