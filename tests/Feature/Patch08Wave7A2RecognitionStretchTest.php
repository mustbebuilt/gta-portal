<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\ApprenticeBragRecognition;
use App\Models\ApprenticeExperienceEntry;
use App\Models\ApprenticeStretchAssignment;
use App\Models\AttendanceMark;
use App\Models\BragBlueNomination;
use App\Models\Employer;
use App\Models\LearningBlockControl;
use App\Models\LearningTask;
use App\Models\Programme;
use App\Models\ProgrammeOutcome;
use App\Models\ProgrammeStretchChallenge;
use App\Models\RolRuleVersion;
use App\Models\RolScore;
use App\Models\TrainingSession;
use App\Models\TrainingTopic;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\ApprenticeExperience;
use App\Support\BragAssessmentService;
use App\Support\CentreManagerAccess;
use App\Support\GatewayReadiness;
use App\Support\RiskOfLeaving;
use App\Support\StretchChallengeService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class Patch08Wave7A2RecognitionStretchTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_wave7_migration_is_idempotent_and_uses_mysql_safe_identifiers(): void
    {
        $migration = require database_path('migrations/2026_12_13_000012_create_wave7_brag_recognition_and_stretch_tables.php');
        // Running up() again must be a clean no-op when tables already exist.
        $migration->up();

        foreach (['apprentice_brag_recognitions', 'programme_stretch_challenges', 'apprentice_stretch_assignments', 'brag_blue_nominations'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Missing Wave 7 table {$table}");
        }

        $nomMigration = require database_path('migrations/2026_12_14_000016_create_brag_blue_nominations_table.php');
        $nomMigration->up();

        // Verify all index/FK names across both migrations fit inside MySQL's 64-character identifier limit.
        foreach ([
            database_path('migrations/2026_12_13_000012_create_wave7_brag_recognition_and_stretch_tables.php'),
            database_path('migrations/2026_12_14_000016_create_brag_blue_nominations_table.php'),
        ] as $path) {
            $source = file_get_contents($path);
            preg_match_all("/'([a-z0-9_]+(?:_idx|_uq|_fk))'/i", (string) $source, $matches);
            $this->assertNotEmpty($matches[1]);
            foreach ($matches[1] as $identifier) {
                $this->assertLessThanOrEqual(64, strlen($identifier), "Identifier {$identifier} exceeds 64 chars");
            }
        }
    }

    public function test_t10_blue_criteria_fairness_exclusions_tutor_confirmation_role_checks_and_rol_separation(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'Europe/London'));

        $admin = $this->newActor('admin');
        $tutor = $this->newActor('tutor');
        $otherTutor = $this->newActor('tutor');
        $employer = User::factory()->create(['role' => 'employer']);
        $learnerUser = $this->newActor('apprentice');

        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'name' => 'Autocare Technician L2', 'active' => true]);
        $group = TutorGroup::factory()->create(['name' => 'Wave 7 T10 Group', 'programme_id' => $programme->id, 'tutor_id' => $tutor->id, 'active' => true]);

        $apprentice = Apprentice::factory()->create([
            'reference' => 'P08-T10-001',
            'user_id' => $learnerUser->id,
            'programme_id' => $programme->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutor->id,
            'start_date' => '2026-09-01',
        ]);
        ProgrammeOutcome::create(['apprentice_id' => $apprentice->id, 'version' => 1, 'context' => ['status' => 'Active', 'sourceRef' => 'T10-ACT']]);

        // 1. 100% attendance alone (5/5 present) with zero assessed evidence -> Grey, NOT Blue!
        for ($d = 1; $d <= 5; $d++) {
            $s = TrainingSession::factory()->create([
                'created_by' => $tutor->id,
                'tutor_group_id' => $group->id,
                'session_date' => sprintf('2026-11-%02d', $d),
                'start_time' => '09:00',
                'end_time' => '10:00',
                'members' => [$apprentice->id],
            ]);
            AttendanceMark::create([
                'training_session_id' => $s->id,
                'apprentice_id' => $apprentice->id,
                'recorded_by' => $tutor->id,
                'code' => 'O',
            ]);
        }

        $evalGrey = BragAssessmentService::forApprentice($apprentice);
        $this->assertSame('Grey', $evalGrey['rating']);
        $this->assertFalse($evalGrey['blue_eligible']);

        $this->actingAs($tutor)
            ->post(route('recognition-stretch.blue.confirm', $apprentice), [
                'evidence_refs' => ['fake:1', 'fake:2'],
                'effective_date' => '2026-12-10',
                'date_confirmed' => 1,
                'reason' => 'High attendance only should be refused',
            ])
            ->assertSessionHasErrors('rating');

        // 2. Seed Block 1 (not yet all 5 approved, so Block 2 is unreleased under BlockRelease),
        //    plus 1 Awaiting marking task past due date (marking delay), plus 2 Approved tasks + 1 Approved workplace achievement!
        LearningBlockControl::create(['apprentice_id' => $apprentice->id, 'enabled' => true, 'exceptions' => [], 'history' => []]);

        LearningTask::factory()->create([
            'apprentice_id' => $apprentice->id,
            'block' => 1,
            'reference' => 'AT01',
            'title' => 'Block 1 Task 1',
            'status' => 'Approved',
            'due_date' => '2026-11-15',
            'template' => ['kind' => 'task', 'catalogueId' => 'autocare'],
            'submissions' => [['submitted_at' => '2026-11-10T10:00:00Z', 'decision' => ['status' => 'Pass', 'date' => '2026-11-12']]],
        ]);
        LearningTask::factory()->create([
            'apprentice_id' => $apprentice->id,
            'block' => 1,
            'reference' => 'AT02',
            'title' => 'Block 1 Task 2',
            'status' => 'Awaiting marking',
            'due_date' => '2026-12-01', // Due date passed, but submitted for marking -> excluded from overdue blocker!
            'submitted_at' => now()->subDays(2),
            'template' => ['kind' => 'task', 'catalogueId' => 'autocare'],
        ]);
        LearningTask::factory()->create([
            'apprentice_id' => $apprentice->id,
            'block' => 2,
            'reference' => 'AT06',
            'title' => 'Unreleased Block 2 Task',
            'status' => 'Draft',
            'due_date' => '2026-10-01', // Past due date on UNRELEASED block -> must be excluded!
            'template' => ['kind' => 'task', 'catalogueId' => 'autocare'],
        ]);
        $achievement = ApprenticeExperienceEntry::create([
            'apprentice_id' => $apprentice->id,
            'requester_id' => $learnerUser->id,
            'request_token' => (string) Str::uuid(),
            'kind' => 'achievement',
            'title' => 'Independent Hybrid Safety Diagnostics',
            'detail' => 'Completed complex fault trace under workshop supervisor observation.',
            'state' => 'Approved',
            'happened_on' => '2026-11-28',
            'version' => 1,
            'history' => [],
        ]);

        $evalEligible = BragAssessmentService::forApprentice($apprentice);
        $this->assertSame('Green', $evalEligible['rating']);
        $this->assertTrue($evalEligible['blue_eligible']);
        $this->assertTrue($evalEligible['blue_suggested']);
        $this->assertSame(1, $evalEligible['excluded_unreleased_count']);
        $this->assertSame(1, $evalEligible['excluded_marking_delay_count']);
        $this->assertGreaterThanOrEqual(2, count($evalEligible['candidates']));

        // Role enforcement: learner, unassigned tutor, employer AND Manager/Admin cannot confirm Blue directly (403).
        $candidateRefs = array_slice(array_column($evalEligible['candidates'], 'ref'), 0, 2);
        foreach ([$learnerUser, $otherTutor, $employer, $admin] as $forbiddenActor) {
            $this->actingAs($forbiddenActor)
                ->post(route('recognition-stretch.blue.confirm', $apprentice), [
                    'evidence_refs' => $candidateRefs,
                    'effective_date' => '2026-12-10',
                    'date_confirmed' => 1,
                    'reason' => 'Unauthorised attempt to confirm Blue directly',
                ])
                ->assertForbidden();
        }

        // Validation: fewer than 2 distinct assessed examples must be rejected.
        $this->actingAs($tutor)
            ->post(route('recognition-stretch.blue.confirm', $apprentice), [
                'evidence_refs' => [$candidateRefs[0], $candidateRefs[0]],
                'effective_date' => '2026-12-10',
                'date_confirmed' => 1,
                'reason' => 'Only one unique example provided here for testing',
            ])
            ->assertSessionHasErrors('evidence_refs');

        // Validation: missing date_confirmed or too-short generic reason must be rejected.
        $this->actingAs($tutor)
            ->post(route('recognition-stretch.blue.confirm', $apprentice), [
                'evidence_refs' => $candidateRefs,
                'effective_date' => '2026-12-10',
                'reason' => 'Too short',
            ])
            ->assertSessionHasErrors(['date_confirmed']);

        // Manager may nominate for Tutor review without changing the rating.
        $this->actingAs($admin)
            ->post(route('recognition-stretch.blue.nominate', $apprentice), [
                'evidence_refs' => $candidateRefs,
                'note' => 'Strong practical fault finding in workshop review.',
            ])
            ->assertRedirect(route('recognition-stretch.show', $apprentice))
            ->assertSessionHasNoErrors();
        $this->assertSame('Green', BragAssessmentService::forApprentice($apprentice)['rating']);
        $nomination = BragBlueNomination::where('apprentice_id', $apprentice->id)->firstOrFail();

        // Tutor confirms Blue with 2 distinct assessed examples (linked on screen), date confirmation, and default reconsideration.
        $this->actingAs($tutor)
            ->post(route('recognition-stretch.blue.confirm', $apprentice), [
                'evidence_refs' => $candidateRefs,
                'effective_date' => '2026-12-10',
                'date_confirmed' => 1,
                'nomination_id' => $nomination->id,
                'reason' => 'Consistently exceeds diagnostic depth across Block 1 and independent hybrid safety checks.',
            ])
            ->assertRedirect(route('recognition-stretch.show', $apprentice))
            ->assertSessionHasNoErrors();

        $afterBlue = BragAssessmentService::forApprentice($apprentice);
        $this->assertSame('Blue', $afterBlue['rating']);
        $this->assertTrue($afterBlue['revisit_flagged']);
        $this->assertCount(1, $afterBlue['preserved_milestones']);
        $this->assertSame('Accepted', $nomination->fresh()->status);

        // Both linked records appear as links on recognition-stretch.show
        $this->actingAs($tutor)->get(route('recognition-stretch.show', $apprentice))
            ->assertOk()
            ->assertSee('data-blue-evidence-links', false)
            ->assertSee($evalEligible['candidates'][0]['url'], false)
            ->assertSee($evalEligible['candidates'][1]['url'], false);

        // Seed RoL >= 30 score so we verify BRAG badge is displayed SEPARATELY from RoL badge on profile!
        $rule = RiskOfLeaving::ensureActiveRuleVersion($admin->id);
        RolScore::create([
            'apprentice_id' => $apprentice->id,
            'rule_version_id' => $rule->id,
            'rule_version_code' => $rule->version_code,
            'calculated_at' => now(),
            'source_period_start' => '2026-09-01',
            'source_period_end' => '2026-12-10',
            'run_key' => 't10-rol',
            'trigger_source' => 'manual',
            'assessed' => true,
            'score' => 42,
            'band' => RolScore::BAND_REVIEW,
            'points_by_factor' => [],
            'reasons' => ['Fictional workplace change check'],
            'missing_inputs' => [],
            'inputs_snapshot' => [],
        ]);

        // Profile (admin & learner), review creation form, and apprentice home render BRAG cleanly and distinct from RoL.
        $this->actingAs($admin)->get(route('apprentices.show', $apprentice))
            ->assertOk()
            ->assertSee('data-rol-badge="42"', false)
            ->assertSee('data-brag-badge="Blue"', false)
            ->assertSee('Recognition &amp; stretch', false);

        $this->actingAs($tutor)->get(route('reviews.create', $apprentice))
            ->assertOk()
            ->assertSee('data-brag-badge="Blue"', false)
            ->assertSee(route('recognition-stretch.show', $apprentice), false);

        $this->actingAs($learnerUser)->get(route('experience.home'))
            ->assertOk()
            ->assertSee('data-brag-badge="Blue"', false)
            ->assertSee('My recognition &amp; optional stretch', false)
            ->assertSee('does not predict an EPA grade', false);

        // Admin/tutor/learner can open recognition-stretch page; employer/unassigned tutor are 403.
        $this->actingAs($learnerUser)->get(route('recognition-stretch.show', $apprentice))
            ->assertOk()
            ->assertSee('★ Blue · Exceeding expectations')
            ->assertSee('does not predict an EPA grade', false);
        $this->actingAs($employer)->get(route('recognition-stretch.show', $apprentice))->assertForbidden();
        $this->actingAs($otherTutor)->get(route('recognition-stretch.show', $apprentice))->assertForbidden();

        $this->assertNotNull($achievement);
    }

    public function test_t11_optional_stretch_for_autocare_green_apprentice_and_zero_gateway_or_task_impact(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'Europe/London'));

        $tutor = $this->newActor('tutor');
        $learnerUser = $this->newActor('apprentice');
        $autocare = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'name' => 'Autocare L2', 'active' => true]);
        $heavyVehicle = Programme::factory()->create(['standard_code' => 'ST0068', 'version' => '1.5', 'name' => 'Heavy Vehicle L3', 'active' => true]);
        $group = TutorGroup::factory()->create(['name' => 'Wave 7 T11 Autocare', 'programme_id' => $autocare->id, 'tutor_id' => $tutor->id, 'active' => true]);

        $apprentice = Apprentice::factory()->create([
            'reference' => 'P08-T11-001',
            'user_id' => $learnerUser->id,
            'programme_id' => $autocare->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutor->id,
            'start_date' => '2026-09-01',
        ]);
        ProgrammeOutcome::create(['apprentice_id' => $apprentice->id, 'version' => 1, 'context' => ['status' => 'Active', 'sourceRef' => 'T11-ACT']]);

        // Seed 2 mandatory tasks (1 Approved, 1 Draft not yet due) -> Green base rating.
        LearningTask::factory()->create([
            'apprentice_id' => $apprentice->id,
            'block' => 1,
            'reference' => 'AT01',
            'status' => 'Approved',
            'due_date' => '2026-11-20',
            'template' => ['kind' => 'task', 'catalogueId' => 'autocare'],
            'submissions' => [['submitted_at' => '2026-11-18T10:00:00Z', 'decision' => ['status' => 'Pass', 'date' => '2026-11-19']]],
        ]);
        LearningTask::factory()->create([
            'apprentice_id' => $apprentice->id,
            'block' => 1,
            'reference' => 'AT02',
            'status' => 'Draft',
            'due_date' => '2026-12-28',
            'template' => ['kind' => 'task', 'catalogueId' => 'autocare'],
        ]);

        $baselineHome = ApprenticeExperience::home($apprentice);
        $baselineOutstanding = $baselineHome['outstanding_count'];
        $baselineGatewayBasis = GatewayReadiness::basis($apprentice);
        $baselineGatewayPosition = GatewayReadiness::position($apprentice);

        $library = StretchChallengeService::libraryForApprentice($apprentice);
        $this->assertGreaterThanOrEqual(2, $library->count());
        $this->assertTrue($library->every(fn ($c) => $c->programme_key === 'autocare' && $c->standard_code === 'ST0499' && $c->standard_version === '1.3'));

        // Offering a Heavy Vehicle challenge to an Autocare learner must fail validation.
        $wrongProgrammeChallenge = ProgrammeStretchChallenge::where('programme_key', 'heavy-vehicle')->firstOrFail();
        $this->actingAs($tutor)->post(route('recognition-stretch.offer', $apprentice), [
            'challenge_id' => $wrongProgrammeChallenge->id,
        ])->assertSessionHasErrors('challenge_id');

        // Offer two Autocare challenges: apprentice accepts/completes first, declines second without penalty.
        $challengeOne = $library[0];
        $challengeTwo = $library[1];

        $this->actingAs($tutor)->post(route('recognition-stretch.offer', $apprentice), [
            'challenge_id' => $challengeOne->id,
            'suggested_due_date' => '2026-12-24',
        ])->assertRedirect(route('recognition-stretch.show', $apprentice))->assertSessionHasNoErrors();

        $this->actingAs($tutor)->post(route('recognition-stretch.offer', $apprentice), [
            'challenge_id' => $challengeTwo->id,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $a1 = ApprenticeStretchAssignment::where('apprentice_id', $apprentice->id)->where('challenge_id', $challengeOne->id)->firstOrFail();
        $a2 = ApprenticeStretchAssignment::where('apprentice_id', $apprentice->id)->where('challenge_id', $challengeTwo->id)->firstOrFail();

        // Mandatory task counts, learner home outstanding_count, and Gateway readiness remain untouched!
        $afterOfferHome = ApprenticeExperience::home($apprentice);
        $this->assertSame($baselineOutstanding, $afterOfferHome['outstanding_count']);
        $this->assertSame($baselineGatewayBasis, GatewayReadiness::basis($apprentice));
        $this->assertSame($baselineGatewayPosition, GatewayReadiness::position($apprentice));

        // Apprentice accepts first challenge from Apprentice Home with agreed due date, and declines second without penalty.
        $this->actingAs($learnerUser)->post(route('recognition-stretch.respond', $a1), [
            'decision' => 'accept',
            'agreed_due_date' => '2026-12-23',
            'return_to' => 'home',
        ])->assertRedirect(route('experience.home'))->assertSessionHasNoErrors();

        $this->actingAs($learnerUser)->post(route('recognition-stretch.respond', $a2), [
            'decision' => 'decline',
            'decline_note' => 'Prioritising core workshop assessments this fortnight',
            'return_to' => 'home',
        ])->assertRedirect(route('experience.home'))->assertSessionHasNoErrors();

        $this->assertSame('Accepted', $a1->fresh()->status);
        $this->assertSame('Declined', $a2->fresh()->status);

        // Apprentice submits first challenge response from home -> Submitted.
        $this->actingAs($learnerUser)->post(route('recognition-stretch.submit', $a1), [
            'submission_text' => 'Compared parasitic draw values before and after relay isolation and documented voltage-drop thresholds.',
            'return_to' => 'home',
        ])->assertRedirect(route('experience.home'))->assertSessionHasNoErrors();
        $this->assertSame('Submitted', $a1->fresh()->status);

        // Tutor confirms completion with constructive feedback -> Completed.
        $this->actingAs($tutor)->post(route('recognition-stretch.complete', $a1), [
            'tutor_feedback' => 'Thorough method and accurate diagnostic tolerances recorded for practice.',
        ])->assertRedirect(route('recognition-stretch.show', $apprentice))->assertSessionHasNoErrors();
        $this->assertSame('Completed', $a1->fresh()->status);

        // Mandatory task numerator/denominator & Gateway remain unchanged after completion & decline.
        $this->actingAs($learnerUser)->get(route('learning.index', $apprentice))
            ->assertOk()
            ->assertSee('1 of 2 tasks approved');
        $this->assertSame($baselineOutstanding, ApprenticeExperience::home($apprentice)['outstanding_count']);
        $this->assertSame($baselineGatewayBasis, GatewayReadiness::basis($apprentice));
        $this->assertSame($baselineGatewayPosition, GatewayReadiness::position($apprentice));
    }

    public function test_t12_blue_milestone_preserved_on_journey_and_c1_report_reconciles_brag_movement_stretch_and_epa_outcomes(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'Europe/London'));

        $admin = $this->newActor('admin');
        $tutorA = User::factory()->create(['role' => 'tutor', 'name' => 'Tutor Alpha Wave7']);
        $tutorB = User::factory()->create(['role' => 'tutor', 'name' => 'Tutor Beta Wave7']);
        $employer = Employer::create(['reference' => 'W7EMP1', 'name' => 'Wave 7 Garage Ltd', 'active' => true]);
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'name' => 'Autocare L2', 'active' => true]);
        $groupA = TutorGroup::factory()->create(['name' => 'Wave 7 Centre Group A', 'programme_id' => $programme->id, 'tutor_id' => $tutorA->id, 'active' => true]);
        $groupB = TutorGroup::factory()->create(['name' => 'Wave 7 Centre Group B', 'programme_id' => $programme->id, 'tutor_id' => $tutorB->id, 'active' => true]);

        // Apprentice 1: Blue confirmed -> later changed to Amber -> Blue milestone MUST stay preserved on Journey!
        $u1 = $this->newActor('apprentice');
        $a1 = Apprentice::factory()->create([
            'reference' => 'P08-T12-BLUE-MOVED',
            'user_id' => $u1->id,
            'programme_id' => $programme->id,
            'tutor_group_id' => $groupA->id,
            'tutor_id' => $tutorA->id,
            'employer_id' => $employer->id,
            'employer' => $employer->name,
            'start_date' => '2026-09-01',
        ]);
        ProgrammeOutcome::create([
            'apprentice_id' => $a1->id,
            'version' => 1,
            'context' => [
                'status' => 'Completed',
                'achievement' => 'Achieved',
                'achievementDate' => '2026-12-08',
                'endDate' => '2026-12-08',
                'epa_grade' => 'Distinction',
                'epa_attempts' => [['number' => 1, 'result' => 'Distinction', 'assessment_date' => '2026-12-08']],
                'sourceRef' => 'T12-EPA-1',
            ],
        ]);
        LearningTask::factory()->create([
            'apprentice_id' => $a1->id,
            'block' => 1,
            'reference' => 'AT01',
            'status' => 'Approved',
            'due_date' => '2026-11-10',
            'template' => ['kind' => 'practical', 'catalogueId' => 'autocare'],
            'submissions' => [['submitted_at' => '2026-11-05T09:00:00Z', 'decision' => ['status' => 'Pass', 'date' => '2026-11-08']]],
        ]);
        LearningTask::factory()->create([
            'apprentice_id' => $a1->id,
            'block' => 1,
            'reference' => 'AT02',
            'status' => 'Approved',
            'due_date' => '2026-11-10',
            'template' => ['kind' => 'knowledge', 'catalogueId' => 'autocare'],
            'submissions' => [['submitted_at' => '2026-11-05T09:00:00Z', 'decision' => ['status' => 'Pass', 'date' => '2026-11-08']]],
        ]);

        $eval1 = BragAssessmentService::forApprentice($a1);
        $this->assertTrue($eval1['blue_eligible']);
        BragAssessmentService::confirmBlue(
            $tutorA,
            $a1,
            array_slice(array_column($eval1['candidates'], 'ref'), 0, 2),
            'PRIVATE-BLUE-NARRATIVE-712 Outstanding early practical progress beyond stage',
            '2026-11-25',
            true
        );
        BragAssessmentService::changeRating(
            $tutorA,
            $a1,
            'Amber',
            'PRIVATE-AMBER-NOTE-712 Missed block workshop deadline in December',
            '2026-12-05'
        );

        // Apprentice 1's earlier Blue recognition row must remain preserved, and current rating must be Amber!
        $eval1After = BragAssessmentService::forApprentice($a1);
        $this->assertSame('Amber', $eval1After['rating']);
        $this->assertSame('declined', $eval1After['movement_direction']);
        $this->assertCount(1, $eval1After['preserved_milestones']);

        // Verify Journey timeline (journey.show) shows preserved Blue milestone even though current rating is Amber.
        $this->actingAs($u1)->get(route('journey.show', $a1))
            ->assertOk()
            ->assertSee('Blue recognition milestone confirmed')
            ->assertSee('25 Nov 2026');

        // Verify ApprenticeRoadmap67 safe JSON export shows "Blue recognition confirmed" and ZERO private narrative text!
        $roadmapJson = $this->actingAs($u1)->get('/progress-dashboard/export/json?section=journey')
            ->assertOk()
            ->assertSee('Blue recognition confirmed')
            ->assertDontSee('PRIVATE-BLUE-NARRATIVE-712')
            ->assertDontSee('PRIVATE-AMBER-NOTE-712')
            ->json();
        $this->assertNotEmpty(collect($roadmapJson['roadmap']['events'] ?? [])->where('type', 'blue_recognition'));

        // Apprentice 2: Green with completed optional stretch + Merit EPA outcome.
        $a2 = Apprentice::factory()->create([
            'reference' => 'P08-T12-GREEN-STRETCH',
            'programme_id' => $programme->id,
            'tutor_group_id' => $groupA->id,
            'tutor_id' => $tutorA->id,
            'employer_id' => $employer->id,
            'employer' => $employer->name,
            'start_date' => '2026-09-01',
        ]);
        ProgrammeOutcome::create([
            'apprentice_id' => $a2->id,
            'version' => 1,
            'context' => [
                'status' => 'Completed',
                'achievement' => 'Achieved',
                'achievementDate' => '2026-12-09',
                'endDate' => '2026-12-09',
                'epa_grade' => 'Merit',
                'epa_attempts' => [['number' => 1, 'result' => 'Merit', 'assessment_date' => '2026-12-09']],
                'sourceRef' => 'T12-EPA-2',
            ],
        ]);
        LearningTask::factory()->create([
            'apprentice_id' => $a2->id,
            'block' => 1,
            'reference' => 'AT01',
            'status' => 'Approved',
            'due_date' => '2026-11-10',
            'template' => ['kind' => 'task', 'catalogueId' => 'autocare'],
        ]);
        $challenge = StretchChallengeService::libraryForApprentice($a2)->firstOrFail();
        $stAssignment = StretchChallengeService::offer($tutorA, $a2, $challenge, '2026-12-20');
        StretchChallengeService::respond($tutorA, $stAssignment, 'accept', '2026-12-18');
        StretchChallengeService::complete($tutorA, $stAssignment->fresh(), 'Great stretch reflection');

        // Apprentice 3: Green WITHOUT stretch offer -> flagged in green_without_offer!
        $a3 = Apprentice::factory()->create([
            'reference' => 'P08-T12-GREEN-NO-OFFER',
            'programme_id' => $programme->id,
            'tutor_group_id' => $groupB->id,
            'tutor_id' => $tutorB->id,
            'employer_id' => $employer->id,
            'employer' => $employer->name,
            'start_date' => '2026-09-01',
        ]);
        ProgrammeOutcome::create(['apprentice_id' => $a3->id, 'version' => 1, 'context' => ['status' => 'Active', 'sourceRef' => 'T12-ACT-3']]);
        LearningTask::factory()->create([
            'apprentice_id' => $a3->id,
            'block' => 1,
            'reference' => 'AT01',
            'status' => 'Approved',
            'due_date' => '2026-11-10',
            'template' => ['kind' => 'task', 'catalogueId' => 'autocare'],
        ]);

        // Apprentice 4: 100% attendance only (0 assessed evidence) -> Grey in C1 report!
        $a4 = Apprentice::factory()->create([
            'reference' => 'P08-T12-GREY',
            'programme_id' => $programme->id,
            'tutor_group_id' => $groupB->id,
            'tutor_id' => $tutorB->id,
            'employer_id' => $employer->id,
            'employer' => $employer->name,
            'start_date' => '2026-09-01',
        ]);
        ProgrammeOutcome::create(['apprentice_id' => $a4->id, 'version' => 1, 'context' => ['status' => 'Active', 'sourceRef' => 'T12-ACT-4']]);
        $session = TrainingSession::factory()->create([
            'created_by' => $tutorB->id,
            'tutor_group_id' => $groupB->id,
            'session_date' => '2026-11-25',
            'start_time' => '09:00',
            'end_time' => '10:00',
            'members' => [$a4->id],
        ]);
        AttendanceMark::create([
            'training_session_id' => $session->id,
            'apprentice_id' => $a4->id,
            'recorded_by' => $tutorB->id,
            'code' => 'O',
        ]);

        $res = $this->actingAs($admin)->get(route('management-performance.index', [
            'from' => '2026-11-01',
            'to' => '2026-12-10',
        ]))->assertOk()
            ->assertSee('BRAG movement, optional stretch participation &amp; subsequent EPA outcomes', false)
            ->assertSee('Green apprentices without stretch offer: 1', false)
            ->assertSee('Tutor Alpha Wave7')
            ->assertSee('Tutor Beta Wave7')
            ->assertSee('Wave 7 Garage Ltd');

        $report = $res->viewData('report');
        $bragCounts = $report['areas']['progress']['brag_counts'];
        $this->assertSame(1, $bragCounts['Amber']);
        $this->assertSame(2, $bragCounts['Green']);
        $this->assertSame(1, $bragCounts['Grey']);

        $w7 = $report['wave7_measures'];
        $this->assertSame(1, $w7['movement']['declined']);
        $this->assertSame(1, $w7['movement']['preserved_blue_milestones']);
        $this->assertSame(1, $w7['stretch']['offered']);
        $this->assertSame(1, $w7['stretch']['completed']);
        $this->assertSame(1, $w7['stretch']['green_without_offer']);
        $this->assertSame(2, $w7['epa_outcomes']['total_recorded']);

        $tutorAlphaRow = collect($w7['movement']['by_tutor'])->firstWhere('label', 'Tutor Alpha Wave7');
        $this->assertSame(2, $tutorAlphaRow['total']);
        $this->assertSame(1, $tutorAlphaRow['preserved_blue']);

        // Verify CSV, Excel, and PDF exports include Wave 7 measures cleanly.
        $csv = $this->actingAs($admin)->get(route('management-performance.export', ['format' => 'csv', 'from' => '2026-11-01', 'to' => '2026-12-10']))
            ->assertOk()
            ->streamedContent();
        $this->assertStringContainsString('BRAG movement & milestones', $csv);
        $this->assertStringContainsString('Green apprentices without stretch offer: 1 of 2', $csv);
        $this->assertStringContainsString('Subsequent EPA outcomes (separate)', $csv);

        $excel = $this->actingAs($admin)->get(route('management-performance.export', ['format' => 'excel', 'from' => '2026-11-01', 'to' => '2026-12-10']))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('BRAG movement &amp; milestones', $excel);
        $this->assertStringContainsString('Green apprentices without stretch offer: 1 of 2', $excel);

        $pdf = $this->actingAs($admin)->get(route('management-performance.export', ['format' => 'pdf', 'from' => '2026-11-01', 'to' => '2026-12-10']))
            ->assertOk()
            ->getContent();
        $this->assertStringStartsWith('%PDF', $pdf);
    }

    public function test_strengthened_blue_rules_topics_practical_recency_attendance_nomination_reconsideration_and_stretch_gates(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'Europe/London'));

        $adminA = $this->newActor('admin');
        $adminB = $this->newActor('admin');
        $tutor = $this->newActor('tutor');
        $centreManager = $this->newActor('manager');
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'name' => 'Autocare L2', 'active' => true]);
        $group = TutorGroup::factory()->create(['name' => 'A2 Group', 'programme_id' => $programme->id, 'tutor_id' => $tutor->id, 'active' => true]);

        // Grant Centre Manager 'training' remit for $group
        $preview = CentreManagerAccess::preview($adminA, $centreManager, [$group->id], ['training'], '2027-06-01', false);
        $cmReq = CentreManagerAccess::prepare($adminA, 1, $centreManager, [$group->id], ['training'], '2027-06-01', false, $preview['source_hash'], (string) Str::uuid(), 'A2 training remit');
        CentreManagerAccess::review($adminB, 1, $cmReq, 1, true, 'Independent remit check');
        CentreManagerAccess::apply($adminA, 1, $cmReq->fresh(), 2);

        $a = Apprentice::factory()->create([
            'reference' => 'P08-A2-RULES-01',
            'programme_id' => $programme->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutor->id,
            'start_date' => '2026-04-01',
        ]);
        $outcome = ProgrammeOutcome::create(['apprentice_id' => $a->id, 'version' => 1, 'context' => ['status' => 'Active', 'sourceRef' => 'A2-ACT']]);

        // 1. Two routine TrainingTopic completions yield Green core rating, NOT Blue!
        TrainingTopic::forceCreate(['apprentice_id' => $a->id, 'subject' => 'maths', 'level' => 2, 'topic' => 'Fractions', 'area' => 'Number', 'planned_hours' => 4, 'status' => 'Completed', 'completion_date' => '2026-12-01']);
        TrainingTopic::forceCreate(['apprentice_id' => $a->id, 'subject' => 'english', 'level' => 2, 'topic' => 'Reading', 'area' => 'Comprehension', 'planned_hours' => 4, 'status' => 'Completed', 'completion_date' => '2026-12-02']);

        $afterTopics = BragAssessmentService::forApprentice($a);
        $this->assertSame('Green', $afterTopics['rating']);
        $this->assertFalse($afterTopics['blue_eligible']);
        $this->assertSame([], $afterTopics['candidates']);

        // 2. Referred task cannot be a Blue candidate; two knowledge-only tasks cannot earn Blue without practical/workplace.
        LearningTask::factory()->create([
            'apprentice_id' => $a->id, 'block' => 1, 'reference' => 'REF-01', 'status' => 'Referred',
            'due_date' => '2026-12-20', 'template' => ['kind' => 'practical', 'catalogueId' => 'autocare'],
            'submissions' => [['submitted_at' => '2026-12-03T10:00:00Z', 'decision' => ['status' => 'Referred', 'date' => '2026-12-04']]],
        ]);
        $k1 = LearningTask::factory()->create([
            'apprentice_id' => $a->id, 'block' => 1, 'reference' => 'KN-01', 'status' => 'Approved',
            'due_date' => '2026-12-20', 'template' => ['kind' => 'knowledge', 'catalogueId' => 'autocare'],
            'submissions' => [['submitted_at' => '2026-12-03T10:00:00Z', 'decision' => ['status' => 'Pass', 'date' => '2026-12-05']]],
        ]);
        $k2 = LearningTask::factory()->create([
            'apprentice_id' => $a->id, 'block' => 1, 'reference' => 'KN-02', 'status' => 'Approved',
            'due_date' => '2026-12-20', 'template' => ['kind' => 'knowledge', 'catalogueId' => 'autocare'],
            'submissions' => [['submitted_at' => '2026-12-04T10:00:00Z', 'decision' => ['status' => 'Pass', 'date' => '2026-12-06']]],
        ]);
        $afterKnowledge = BragAssessmentService::forApprentice($a);
        $this->assertFalse($afterKnowledge['blue_eligible']);
        $this->assertCount(2, $afterKnowledge['candidates']); // REF-01 excluded
        $this->actingAs($tutor)->post(route('recognition-stretch.blue.confirm', $a), [
            'evidence_refs' => ['task:'.$k1->id, 'task:'.$k2->id],
            'effective_date' => '2026-12-10',
            'date_confirmed' => 1,
            'reason' => 'Knowledge only should not qualify for Blue without practical work.',
        ])->assertSessionHasErrors('rating');

        // 3. Stale practical task (> 120 days old) does NOT satisfy recent practical requirement.
        $stale = LearningTask::factory()->create([
            'apprentice_id' => $a->id, 'block' => 1, 'reference' => 'PR-OLD', 'status' => 'Approved',
            'due_date' => '2026-07-10', 'template' => ['kind' => 'practical', 'catalogueId' => 'autocare'],
            'submissions' => [['submitted_at' => '2026-07-01T10:00:00Z', 'decision' => ['status' => 'Pass', 'date' => '2026-07-05']]],
        ]);
        $this->assertFalse(BragAssessmentService::forApprentice($a)['blue_eligible']);

        // 4. Add recent practical task AND low attendance (50%) -> attendance stays separate and does NOT block Blue!
        $recentPractical = LearningTask::factory()->create([
            'apprentice_id' => $a->id, 'block' => 1, 'reference' => 'PR-REC', 'status' => 'Approved',
            'due_date' => '2026-12-20', 'template' => ['kind' => 'practical', 'catalogueId' => 'autocare'],
            'submissions' => [['submitted_at' => '2026-12-06T10:00:00Z', 'decision' => ['status' => 'Pass', 'date' => '2026-12-08']]],
        ]);
        foreach (['2026-11-10' => 'O', '2026-11-17' => 'A'] as $sDate => $code) {
            $sess = TrainingSession::factory()->create([
                'created_by' => $tutor->id, 'tutor_group_id' => $group->id,
                'session_date' => $sDate, 'start_time' => '09:00', 'end_time' => '10:00', 'members' => [$a->id],
            ]);
            AttendanceMark::create(['training_session_id' => $sess->id, 'apprentice_id' => $a->id, 'recorded_by' => $tutor->id, 'code' => $code]);
        }

        $withLowAtt = BragAssessmentService::forApprentice($a);
        $this->assertSame('Green', $withLowAtt['rating']);
        $this->assertTrue($withLowAtt['blue_eligible']);
        $this->assertNotNull($withLowAtt['attendance_warning']);

        $this->actingAs($tutor)->get(route('recognition-stretch.show', $a))
            ->assertOk()
            ->assertSee('data-attendance-warning', false);

        // Stale practical + recent knowledge still rejected even when overall eligible = true
        $this->actingAs($tutor)->post(route('recognition-stretch.blue.confirm', $a), [
            'evidence_refs' => ['task:'.$stale->id, 'task:'.$k1->id],
            'effective_date' => '2026-12-10',
            'date_confirmed' => 1,
            'reason' => 'Attempting to use an old task outside the recency window.',
        ])->assertSessionHasErrors('evidence_refs');

        // 5. Scoped Centre Manager can nominate (403 on confirm), rating unchanged until Tutor confirms or declines.
        $this->actingAs($centreManager)->post(route('recognition-stretch.blue.confirm', $a), [
            'evidence_refs' => ['task:'.$recentPractical->id, 'task:'.$k1->id],
            'effective_date' => '2026-12-10',
            'date_confirmed' => 1,
            'reason' => 'Centre manager cannot confirm directly.',
        ])->assertForbidden();

        $this->actingAs($centreManager)->withSession(['auth_version' => $centreManager->auth_version])
            ->post(route('recognition-stretch.blue.nominate', $a), [
                'evidence_refs' => ['task:'.$recentPractical->id, 'task:'.$k1->id],
                'note' => 'Recommend Tutor review of Block 1 diagnostic excellence.',
            ])->assertRedirect(route('recognition-stretch.show', $a))->assertSessionHasNoErrors();
        $this->assertSame('Green', BragAssessmentService::forApprentice($a)['rating']);

        // Tutor confirms Blue -> rating becomes Blue, revisit_flagged = true, prompt appears on review form, Tutor reconsiders.
        $nom = BragBlueNomination::where('apprentice_id', $a->id)->firstOrFail();
        $this->actingAs($tutor)->post(route('recognition-stretch.blue.confirm', $a), [
            'evidence_refs' => ['task:'.$recentPractical->id, 'task:'.$k1->id],
            'effective_date' => '2026-12-10',
            'date_confirmed' => 1,
            'nomination_id' => $nom->id,
            'reason' => 'Independently diagnosed hybrid fault systematically, exceeding expected Block 1 depth.',
        ])->assertRedirect(route('recognition-stretch.show', $a))->assertSessionHasNoErrors();

        $this->actingAs($tutor)->get(route('reviews.create', $a))
            ->assertOk()
            ->assertSee('data-blue-reconsider-due', false);

        // Stretch challenge is permitted on Blue; check disclaimer text & no "Distinction practice".
        $challenge = StretchChallengeService::libraryForApprentice($a)->firstOrFail();
        $this->actingAs($tutor)->post(route('recognition-stretch.offer', $a), [
            'challenge_id' => $challenge->id,
        ])->assertRedirect(route('recognition-stretch.show', $a))->assertSessionHasNoErrors();
        foreach (StretchChallengeService::SEED_CATALOGUE as $seed) {
            $this->assertStringNotContainsString('Distinction practice', $seed['higher_grade_criteria']);
        }

        // Tutor reconsiders and keeps Blue
        $this->actingAs($tutor)->post(route('recognition-stretch.blue.reconsider', $a), [
            'decision' => 'keep',
            'note' => 'Continues to exceed expectations at formal progress review.',
        ])->assertRedirect(route('recognition-stretch.show', $a))->assertSessionHasNoErrors();
        $this->assertSame('Blue', BragAssessmentService::forApprentice($a)['rating']);

        // Unexplained overdue task puts core rating Red & suspends active Blue (preserving milestone); Break in learning explains it.
        $overdueTask = LearningTask::factory()->create([
            'apprentice_id' => $a->id, 'block' => 1, 'reference' => 'OV-01', 'status' => 'Draft',
            'due_date' => '2026-12-01', 'template' => ['kind' => 'practical', 'catalogueId' => 'autocare'],
        ]);
        $whenOverdue = BragAssessmentService::forApprentice($a);
        $this->assertSame('Red', $whenOverdue['rating']);
        $this->assertTrue($whenOverdue['blue_suspended']);
        $this->assertCount(1, $whenOverdue['preserved_milestones']);

        // Stretch rejected while Red
        $this->actingAs($tutor)->post(route('recognition-stretch.offer', $a), [
            'challenge_id' => $challenge->id,
        ])->assertSessionHasErrors('challenge_id');

        // Explained overdue via Break in learning does not force Red
        $outcome->update(['context' => ['status' => 'Break in learning', 'sourceRef' => 'A2-BIL']]);
        $whenBreak = BragAssessmentService::forApprentice($a);
        $this->assertNotSame('Red', $whenBreak['rating']);
        $overdueTask->delete();
    }

    private function newActor(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'active' => true,
        ]);
    }
}
