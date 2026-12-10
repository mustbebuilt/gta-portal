<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\AttendanceMark;
use App\Models\Employer;
use App\Models\IndividualDeliveryPlan;
use App\Models\LearningTask;
use App\Models\Programme;
use App\Models\ProgrammeOutcome;
use App\Models\Qualification;
use App\Models\ReviewAppointment;
use App\Models\RolScore;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\DeliveryPlan;
use App\Support\EmployerActions;
use App\Support\EntryContext;
use App\Support\JourneyEvents;
use App\Support\ReviewAppointments;
use App\Support\RiskOfLeaving;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class Patch06JourneyRolTasksAndOtjTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_jour01_full_learner_journey_milestones_upcoming_stages_and_withdrawal_separation(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $employerUser = User::factory()->create(['role' => 'employer', 'active' => true, 'email_verified_at' => now()]);
        $learner = User::factory()->create(['role' => 'apprentice', 'active' => true, 'email_verified_at' => now()]);
        $emp1 = Employer::factory()->create(['name' => 'Fictional First Garage']);
        $emp2 = Employer::factory()->create(['name' => 'Fictional Second Garage']);
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'active' => true]);
        $apprentice = Apprentice::factory()->create([
            'reference' => 'P06-JOUR-001',
            'user_id' => $learner->id,
            'email' => $learner->email,
            'tutor_id' => $tutor->id,
            'programme_id' => $programme->id,
            'employer_id' => $emp1->id,
            'start_date' => today()->subMonths(12),
        ]);

        // JOUR-01a: Approved plan appears; draft-only would not
        $approved = [
            'identity' => DeliveryPlan::identity($apprentice),
            'details' => ['target_hours' => 626.5, 'source_ref' => 'ST0499 v1.3'],
            'blocks' => [],
            'approved_at' => today()->subMonths(11)->toIso8601String(),
            'approved_by' => $admin->id,
        ];
        $approved['hash'] = hash('sha256', json_encode($approved, JSON_THROW_ON_ERROR));
        $plan = new IndividualDeliveryPlan(['apprentice_id' => $apprentice->id]);
        $plan->draft = $approved;
        $plan->approved = $approved;
        $plan->active = true;
        $plan->version = 1;
        $plan->history = [];
        $plan->save();

        // JOUR-01c: Achieved qualification appears; Already held (exemption) does NOT
        Qualification::create([
            'apprentice_id' => $apprentice->id,
            'subject' => 'english',
            'type' => 'Functional Skills',
            'title' => 'Functional Skills English Level 2',
            'level' => 'Level 2',
            'status' => 'Achieved',
            'result' => 'Pass',
            'achievement_date' => today()->subMonths(6)->toDateString(),
        ]);
        Qualification::create([
            'apprentice_id' => $apprentice->id,
            'subject' => 'maths',
            'type' => 'GCSE',
            'title' => 'GCSE Maths Exemption',
            'level' => 'Level 2',
            'status' => 'Already held',
            'result' => 'Grade 5',
            'achievement_date' => today()->subYears(2)->toDateString(),
        ]);

        // JOUR-01d: Two dated employer changes
        EntryContext::employment($admin, $apprentice, [
            'entry_employer_id' => $emp1->id,
            'effective_on' => today()->subMonths(8)->toDateString(),
            'reason' => 'PRIVATE-REASON-1',
        ]);
        $apprentice->employer_id = $emp2->id;
        $apprentice->save();
        EntryContext::employment($admin, $apprentice, [
            'entry_employer_id' => $emp2->id,
            'effective_on' => today()->subMonths(4)->toDateString(),
            'reason' => 'PRIVATE-REASON-2',
        ]);

        // JOUR-01e & 01f: Gateway confirmed, EPA retake + Pass, and close-down
        ProgrammeOutcome::create([
            'apprentice_id' => $apprentice->id,
            'version' => 1,
            'context' => [
                'status' => 'Completed',
                'achievement' => 'Achieved',
                'endDate' => today()->subDays(5)->toDateString(),
                'achievementDate' => today()->subDays(2)->toDateString(),
                'close_down' => [
                    'gateway' => ['confirmed_on' => today()->subMonths(2)->toDateString()],
                    'booking' => ['assessment_date' => today()->addDays(10)->toDateString(), 'centre' => 'Doncaster'],
                ],
                'epa_attempts' => [
                    ['number' => 1, 'assessment_date' => today()->subDays(30)->toDateString(), 'result' => 'Unsuccessful'],
                    ['number' => 2, 'assessment_date' => today()->subDays(10)->toDateString(), 'result' => 'Pass'],
                ],
                'epa_closure' => [
                    'grade' => 'Pass',
                    'archived_at' => today()->subDays(2)->toIso8601String(),
                ],
            ],
        ]);

        // Upcoming published review appointment (does not move vehicle)
        $grant = EmployerActions::grant($admin, $admin->auth_version, $apprentice, [
            'user_id' => $employerUser->id,
            'version' => 0,
            'identity_reference' => 'Fictional employer verified',
        ]);
        $appt = ReviewAppointments::save($admin, $admin->auth_version, $apprentice, null, 0, (string) Str::uuid(), [
            'grant_id' => $grant->id,
            'host_id' => $tutor->id,
            'date' => today()->addDays(14)->toDateString(),
            'start' => '10:00',
            'end' => '11:00',
            'mode' => 'Training centre',
            'place' => 'Doncaster',
        ]);
        ReviewAppointments::publish($admin, $admin->auth_version, $appt, $appt->version);

        $events = JourneyEvents::for($apprentice);
        $titles = array_column($events, 'title');

        $this->assertContains('First day in learning', $titles);
        $this->assertContains('Functional Skills English Level 2 achieved', $titles);
        $this->assertNotContains('GCSE Maths Exemption achieved', $titles);
        $this->assertContains('Employer changed: Fictional First Garage', $titles);
        $this->assertContains('Employer changed: Fictional Second Garage', $titles);
        $this->assertContains('Gateway confirmed', $titles);
        $this->assertContains('EPA result recorded: Unsuccessful', $titles);
        $this->assertContains('EPA result recorded: Pass', $titles);
        $this->assertContains('Apprenticeship closed', $titles);

        $upcoming = JourneyEvents::upcoming($apprentice);
        $this->assertContains('Booked progress review', array_column($upcoming, 'title'));

        // Verify learner view renders road cleanly with zero private notes
        $this->actingAs($learner)
            ->get(route('journey.show', $apprentice))
            ->assertOk()
            ->assertSee('Recorded milestones')
            ->assertSee('Upcoming stages')
            ->assertSee('Apprenticeship closed')
            ->assertSee('Booked progress review')
            ->assertDontSee('PRIVATE-REASON-1')
            ->assertDontSee('PRIVATE-REASON-2');

        // Separate early withdrawal case must NEVER appear as Apprenticeship closed
        $withdrawn = Apprentice::factory()->create(['reference' => 'P06-WDR-001', 'start_date' => today()->subMonths(3)]);
        ProgrammeOutcome::create([
            'apprentice_id' => $withdrawn->id,
            'version' => 1,
            'context' => ['status' => 'Withdrawn', 'endDate' => today()->subDays(3)->toDateString()],
        ]);
        $wTitles = array_column(JourneyEvents::for($withdrawn), 'title');
        $this->assertContains('Apprenticeship withdrawn', $wTitles);
        $this->assertNotContains('Apprenticeship closed', $wTitles);
    }

    public function test_sr03_rol_badge_threshold_accessible_label_and_permission_boundaries(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $a29 = Apprentice::factory()->create(['reference' => 'ROL-29', 'tutor_id' => $tutor->id]);
        $a30 = Apprentice::factory()->create(['reference' => 'ROL-30', 'tutor_id' => $tutor->id]);

        $ruleVersion = RiskOfLeaving::ensureActiveRuleVersion($admin->id);
        RolScore::create([
            'apprentice_id' => $a29->id,
            'rule_version_id' => $ruleVersion->id,
            'rule_version_code' => $ruleVersion->version_code,
            'calculated_at' => now(),
            'source_period_start' => today()->subMonths(12)->toDateString(),
            'source_period_end' => today()->toDateString(),
            'run_key' => 'patch06-test-29',
            'trigger_source' => 'manual',
            'assessed' => true,
            'score' => 29,
            'band' => RolScore::BAND_LOW,
            'points_by_factor' => [],
            'reasons' => [],
            'missing_inputs' => [],
            'inputs_snapshot' => [],
        ]);
        RolScore::create([
            'apprentice_id' => $a30->id,
            'rule_version_id' => $ruleVersion->id,
            'rule_version_code' => $ruleVersion->version_code,
            'calculated_at' => now(),
            'source_period_start' => today()->subMonths(12)->toDateString(),
            'source_period_end' => today()->toDateString(),
            'run_key' => 'patch06-test-30',
            'trigger_source' => 'manual',
            'assessed' => true,
            'score' => 30,
            'band' => RolScore::BAND_REVIEW,
            'points_by_factor' => [],
            'reasons' => [],
            'missing_inputs' => [],
            'inputs_snapshot' => [],
        ]);

        $this->actingAs($admin)->get(route('apprentices.show', $a29))->assertOk()->assertDontSee('data-rol-badge', false);
        $this->actingAs($admin)->get(route('apprentices.show', $a30))->assertOk()
            ->assertSee('data-rol-badge="30"', false)
            ->assertSee('aria-label="Risk of Leaving, 30%"', false)
            ->assertSee('RoL 30%');
        // Unauthorised tutor without Retention access must not see RoL badge
        $this->actingAs($tutor)->get(route('apprentices.show', $a30))->assertOk()->assertDontSee('data-rol-badge', false);
    }

    public function test_task_awaiting_marking_pill_is_green_and_b1_t3_defaults_to_inspection_checklist(): void
    {
        $learner = User::factory()->create(['role' => 'apprentice', 'active' => true, 'email_verified_at' => now()]);
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'active' => true]);
        $apprentice = Apprentice::factory()->create([
            'reference' => 'P06-TASK-001',
            'user_id' => $learner->id,
            'programme_id' => $programme->id,
            'start_date' => today()->subDays(20),
        ]);

        $awaiting = LearningTask::create([
            'apprentice_id' => $apprentice->id,
            'reference' => 'b1-t2',
            'block' => 1,
            'title' => 'Block 1 Task 2',
            'theme' => 'Foundation',
            'template' => ['kind' => 'jobcard', 'catalogue' => 'autocare', 'filename' => 'b1-t2.pdf', 'version' => '2.2', 'instructions' => 'Repeated print labels', 'fields' => []],
            'status' => 'Awaiting marking',
        ]);
        $awaiting->status = 'Awaiting marking';
        $awaiting->submitted_at = now()->subHours(2);
        $awaiting->save();

        $b1t3 = LearningTask::create([
            'apprentice_id' => $apprentice->id,
            'reference' => 'b1-t3',
            'block' => 1,
            'title' => 'Vehicle safety inspection',
            'theme' => 'Foundation',
            'template' => ['kind' => 'practical', 'catalogue' => 'autocare', 'filename' => 'b1-t3.pdf', 'version' => '2.2', 'instructions' => 'Vehicle safety inspection brief', 'fields' => []],
        ]);

        $this->actingAs($learner)->get(route('learning.index', $apprentice))->assertOk()
            ->assertSee('status green', false);

        $jobcardResponse = $this->actingAs($learner)->get(route('tasks.show', $awaiting))->assertOk()
            ->assertSee('status green', false);
        $html = $jobcardResponse->getContent();
        $this->assertLessThan(strpos($html, 'Task instructions and source'), strpos($html, 'id="task-work"'));

        $this->actingAs($learner)->get(route('tasks.show', $b1t3))->assertOk()
            ->assertSee('Required evidence:')
            ->assertSee('<option value="inspection-checklist" selected>Inspection checklist</option>', false);
    }

    public function test_otj01_marked_but_unsubmitted_register_does_not_claim_submitted(): void
    {
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $group = TutorGroup::factory()->create(['tutor_id' => $tutor->id, 'active' => true]);
        $apprentice = Apprentice::factory()->create(['tutor_group_id' => $group->id, 'tutor_id' => $tutor->id]);

        $unsubmitted = TrainingSession::create([
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'name' => 'Marked but unsubmitted session',
            'session_date' => today()->subDays(2)->toDateString(),
            'start_time' => '09:00',
            'end_time' => '15:30',
            'planned_learning' => 'Workshop',
            'breaks' => [],
            'members' => [$apprentice->id],
            'state' => 'Planned',
        ]);
        AttendanceMark::create([
            'training_session_id' => $unsubmitted->id,
            'apprentice_id' => $apprentice->id,
            'code' => 'O',
            'otj_confirmed' => false,
            'recorded_by' => $tutor->id,
        ]);

        $this->assertSame('Marked — awaiting submission', $unsubmitted->fresh()->registerStatusLabel());
    }
}
