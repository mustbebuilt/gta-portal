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
use App\Models\SmartAction;
use App\Models\SmartActionDismissal;
use App\Models\TrainingSession;
use App\Models\TrainingTopic;
use App\Models\TutorGroup;
use App\Models\User;
use App\Models\VocationalFsExample;
use App\Support\ActionNumbering;
use App\Support\BlockTitleResolver;
use App\Support\DeliveryPlan;
use App\Support\EnglishMathsFollowup;
use App\Support\FunctionalSkillsStatus;
use App\Support\ReviewSnapshot;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class Patch08Wave4A2A3Test extends TestCase
{
    use LazilyRefreshDatabase;

    private function login(User $u): static
    {
        return $this->actingAs($u)->withSession(['auth_version' => $u->auth_version]);
    }

    private function staffAndApprentice(string $ref = 'FICT-W4-01', array $planBlocks = []): array
    {
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $employer = Employer::factory()->create(['reference' => 'EMP-'.$ref]);
        $programme = Programme::factory()->create(['name' => 'Autocare Technician Level 2']);
        $group = TutorGroup::factory()->create(['programme_id' => $programme->id, 'tutor_id' => $tutor->id, 'active' => true]);

        $apprenticeUser = User::factory()->create(['role' => 'apprentice', 'active' => true, 'email_verified_at' => now()]);
        $apprentice = Apprentice::factory()->create([
            'reference' => $ref,
            'user_id' => $apprenticeUser->id,
            'employer_id' => $employer->id,
            'programme_id' => $programme->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutor->id,
            'start_date' => '2026-10-01',
        ]);

        if ($planBlocks !== []) {
            $plan = [
                'hash' => hash('sha256', $ref.'-plan'),
                'approved_at' => '2026-10-01T09:00:00+00:00',
                'details' => [
                    'source_ref' => 'DP-'.$ref,
                    'target_hours' => 600,
                    'practical_end_date' => '2028-04-01',
                    'apprenticeship_end_date' => '2028-07-01',
                ],
                'identity' => DeliveryPlan::identity($apprentice),
                'blocks' => $planBlocks,
            ];
            IndividualDeliveryPlan::forceCreate([
                'apprentice_id' => $apprentice->id,
                'active' => true,
                'draft' => $plan,
                'approved' => $plan,
                'history' => [],
            ]);
        }

        return compact('tutor', 'admin', 'employer', 'programme', 'group', 'apprenticeUser', 'apprentice');
    }

    public function test_t07_simplified_manual_target_block_titles_dismissal_and_due_date_override(): void
    {
        $f = $this->staffAndApprentice('T07', [
            ['number' => 2, 'title' => 'Chassis, Braking and Steering Systems', 'start' => '2026-11-01', 'end' => '2026-12-20', 'hours' => 40],
        ]);
        $a = $f['apprentice'];

        $this->assertSame('Block 2 – Chassis, Braking and Steering Systems', BlockTitleResolver::format($a, 2));
        $this->assertSame('Block 9 – Title needs checking', BlockTitleResolver::format($a, 9));
        $this->assertTrue(BlockTitleResolver::needsChecking($a, 9));

        $due = today()->addDays(14)->toDateString();
        $this->login($f['tutor'])->get(route('actions.create', $a))
            ->assertOk()
            ->assertSee('What needs to be achieved?')
            ->assertSee('Who is responsible?')
            ->assertSee('When is it due?');

        // Simplified manual target requires only title, owner, due_date (no extra confirmation question)
        $this->login($f['tutor'])->post(route('actions.store', $a), [
            'entry_mode' => 'simple',
            'title' => 'Complete brake pad tolerance inspection log',
            'owner' => 'Apprentice',
            'due_date' => $due,
            'learning_reference' => BlockTitleResolver::format($a, 2),
        ])->assertRedirect(route('actions.index', $a))->assertSessionHasNoErrors();

        $action = SmartAction::where('apprentice_id', $a->id)->firstOrFail();
        $this->assertSame(1, $action->action_number);
        $this->assertSame('outcomes', $action->method);
        $this->assertSame($due, $action->deadline()->toDateString());

        // Override target due date on edit
        $overrideDue = today()->addDays(21)->toDateString();
        $this->login($f['tutor'])->put(route('actions.update', [$a, $action]), [
            'version' => $action->version,
            'title' => $action->title,
            'owner' => 'Apprentice',
            'due_date' => $overrideDue,
            'method' => 'outcomes',
            'criteria' => 'Submit brake inspection log',
            'observable' => '1',
            'evidence_method' => 'portal',
            'relevance' => 'block',
            'learning_reference' => 'Block 2 – Chassis, Braking and Steering Systems',
            'support' => 'None',
            'achievable' => '1',
            'agreed' => '1',
        ])->assertRedirect(route('actions.index', $a))->assertSessionHasNoErrors();

        $this->assertSame($overrideDue, $action->fresh()->deadline()->toDateString());

        // Dismiss a grouped proposal suggestion and confirm it disappears from proposals
        $sharedDue = today()->addDays(10)->toDateString();
        $t1 = LearningTask::factory()->create(['apprentice_id' => $a->id, 'reference' => 'b2-r1', 'block' => 2, 'status' => 'Referred', 'due_date' => $sharedDue]);
        $t2 = LearningTask::factory()->create(['apprentice_id' => $a->id, 'reference' => 'b2-r2', 'block' => 2, 'status' => 'Referred', 'due_date' => $sharedDue]);
        $key = 'group:2:'.$sharedDue.':'.$t1->id.'-'.$t2->id;

        $this->login($f['tutor'])->get(route('actions.proposals', $a))
            ->assertOk()
            ->assertSee('Block 2 – Chassis, Braking and Steering Systems')
            ->assertSee('Create grouped SMART action');

        $this->login($f['tutor'])->from(route('actions.proposals', $a))
            ->post(route('actions.dismiss', $a), ['suggestion_key' => $key, 'reason' => 'Handled in workshop'])
            ->assertRedirect(route('actions.proposals', $a))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('smart_action_dismissals', ['apprentice_id' => $a->id, 'suggestion_key' => $key]);
        $this->login($f['tutor'])->get(route('actions.proposals', $a))
            ->assertOk()
            ->assertDontSee($key);
    }

    public function test_t08_grouped_referred_tasks_all_of_completion_and_manual_closure_without_achievement(): void
    {
        $f = $this->staffAndApprentice('T08', [
            ['number' => 3, 'title' => 'Engine Mechanical Systems', 'start' => '2026-11-01', 'end' => '2026-12-20', 'hours' => 30],
        ]);
        $a = $f['apprentice'];
        $sharedDue = today()->addDays(12)->toDateString();
        $otherDue = today()->addDays(19)->toDateString();

        $r1 = LearningTask::factory()->create(['apprentice_id' => $a->id, 'block' => 3, 'reference' => 'b3-t1', 'title' => 'Referred Task 1', 'status' => 'Referred', 'due_date' => $sharedDue, 'submissions' => [['submitted_at' => now()->toIso8601String(), 'text' => 'v1', 'decision' => ['status' => 'Referred', 'feedback' => 'Check torque values']]]]);
        $r2 = LearningTask::factory()->create(['apprentice_id' => $a->id, 'block' => 3, 'reference' => 'b3-t2', 'title' => 'Referred Task 2', 'status' => 'Referred', 'due_date' => $sharedDue, 'submissions' => [['submitted_at' => now()->toIso8601String(), 'text' => 'v1', 'decision' => ['status' => 'Referred', 'feedback' => 'Check torque values']]]]);
        $r3 = LearningTask::factory()->create(['apprentice_id' => $a->id, 'block' => 3, 'reference' => 'b3-t3', 'title' => 'Referred Task 3', 'status' => 'Referred', 'due_date' => $sharedDue, 'submissions' => [['submitted_at' => now()->toIso8601String(), 'text' => 'v1', 'decision' => ['status' => 'Referred', 'feedback' => 'Check torque values']]]]);
        $incompatible = LearningTask::factory()->create(['apprentice_id' => $a->id, 'block' => 3, 'reference' => 'b3-t4', 'title' => 'Different Due Task', 'status' => 'Referred', 'due_date' => $otherDue]);

        // Only r1, r2, r3 are grouped together; incompatible task stays separate
        $proposals = \App\Support\ActionProposals::forApprentice($a);
        $this->assertCount(1, $proposals['grouped']);
        $this->assertSame([$r1->id, $r2->id, $r3->id], $proposals['grouped'][0]['task_ids']);
        $this->assertNotContains($incompatible->id, $proposals['grouped'][0]['task_ids']);

        $this->login($f['tutor'])->post(route('actions.store', $a), [
            'entry_mode' => 'simple',
            'title' => 'Complete 3 referred Block 3 tasks',
            'owner' => 'Apprentice',
            'due_date' => $sharedDue,
            'learning_reference' => BlockTitleResolver::format($a, 3),
            'linked_task_ids' => [$r1->id, $r2->id, $r3->id],
        ])->assertRedirect(route('actions.index', $a))->assertSessionHasNoErrors();

        $groupedAction = SmartAction::where('apprentice_id', $a->id)->firstOrFail();
        $this->assertSame([$r1->id, $r2->id, $r3->id], $groupedAction->allLinkedTaskIds());
        $this->assertSame('0 of 3 approved', $groupedAction->groupedProgress()['label']);

        // Approve 2 of 3 -> still open ("To do", "2 of 3 approved")
        $r1->forceFill(['status' => 'Approved', 'submissions' => [['decision' => ['status' => 'Approved', 'date' => today()->subDays(2)->toDateString()]]]])->save();
        $r2->forceFill(['status' => 'Approved', 'submissions' => [['decision' => ['status' => 'Approved', 'date' => today()->subDay()->toDateString()]]]])->save();
        $groupedAction->refresh();
        $this->assertSame('To do', $groupedAction->currentStatus());
        $this->assertSame('2 of 3 approved', $groupedAction->groupedProgress()['label']);
        $this->assertSame([$r3->id], $groupedAction->groupedProgress()['remaining_ids']);

        // Apprentice uploads 3rd (Awaiting marking) -> With tutor, NOT Completed
        $r3->forceFill(['status' => 'Awaiting marking'])->save();
        $this->assertSame('With tutor', $groupedAction->fresh()->currentStatus());

        // Tutor approves 3rd -> Completed
        $r3->forceFill(['status' => 'Approved', 'submissions' => [['decision' => ['status' => 'Approved', 'date' => today()->toDateString()]]]])->save();
        $this->assertSame('Completed', $groupedAction->fresh()->currentStatus());
        $this->assertSame(today()->toDateString(), $groupedAction->fresh()->completedOn()->toDateString());

        // Separate open target closed manually without achievement: requires reason & logs audit
        $openManual = SmartAction::factory()->create([
            'apprentice_id' => $a->id,
            'action_number' => ActionNumbering::allocate($a),
            'title' => 'Extra workshop practice',
            'status' => 'To do',
        ]);
        $this->login($f['tutor'])->post(route('actions.progress', $openManual), [
            'version' => $openManual->version,
            'intent' => 'close_without_achievement',
            'closure_reason' => '',
        ])->assertSessionHasErrors('closure_reason');

        $this->login($f['tutor'])->post(route('actions.progress', $openManual), [
            'version' => $openManual->version,
            'intent' => 'close_without_achievement',
            'closure_reason' => 'Superseded by updated training plan',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $closed = $openManual->fresh();
        $this->assertSame('Closed', $closed->currentStatus());
        $this->assertSame('Superseded by updated training plan', $closed->closure_reason);
        $this->assertSame($f['tutor']->id, $closed->closed_by);
        $this->assertNotNull($closed->closed_without_achievement_at);
        $this->assertDatabaseHas('learning_events', [
            'apprentice_id' => $a->id,
            'kind' => 'action',
            'record_id' => $closed->id,
            'event' => 'close_without_achievement',
        ]);
    }

    public function test_t09_sequential_action_numbering_across_transfer_and_idempotent_creation(): void
    {
        $f = $this->staffAndApprentice('T09');
        $a = $f['apprentice'];

        // Pre-existing #1 and #2 carried forward
        $a1 = SmartAction::factory()->create(['apprentice_id' => $a->id, 'action_number' => 1, 'status' => 'Completed']);
        $a2 = SmartAction::factory()->create(['apprentice_id' => $a->id, 'action_number' => 2, 'status' => 'To do']);

        // Apprentice transfers to another tutor
        $newTutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $a->update(['tutor_id' => $newTutor->id]);
        $group = TutorGroup::findOrFail($a->tutor_group_id);
        $group->update(['tutor_id' => $newTutor->id]);

        // Retry with same creation_token creates only Action 3 once
        $token = 'token-t09-action-3';
        for ($i = 0; $i < 2; $i++) {
            $this->login($newTutor)->post(route('actions.store', $a), [
                'entry_mode' => 'simple',
                'creation_token' => $token,
                'title' => 'Prepare engine teardown evidence',
                'owner' => 'Apprentice',
                'due_date' => today()->addDays(10)->toDateString(),
            ])->assertRedirect(route('actions.index', $a))->assertSessionHasNoErrors();
        }

        // Next unique action allocates #4 sequentially
        $this->login($newTutor)->post(route('actions.store', $a), [
            'entry_mode' => 'simple',
            'creation_token' => 'token-t09-action-4',
            'title' => 'Submit diagnostic scan printout',
            'owner' => 'Apprentice',
            'due_date' => today()->addDays(12)->toDateString(),
        ])->assertRedirect(route('actions.index', $a))->assertSessionHasNoErrors();

        $numbers = SmartAction::where('apprentice_id', $a->id)->orderBy('id')->pluck('action_number')->all();
        $this->assertSame([1, 2, 3, 4], $numbers);
        $this->assertCount(4, $numbers);
        $this->assertSame(1, $a1->fresh()->action_number);
        $this->assertSame(2, $a2->fresh()->action_number);
    }

    public function test_t13_functional_skills_step6_authority_maintaining_skills_and_conflict_detection(): void
    {
        $f = $this->staffAndApprentice('T13');
        $a = $f['apprentice'];

        // Maths required (Working towards) with blank target date (must NOT infer exemption), English exempt (Maintaining skills)
        ProgrammeOutcome::create([
            'apprentice_id' => $a->id,
            'version' => 1,
            'context' => [
                'maths' => 'Yes',
                'english' => 'No',
                'functional_skills_setup82' => [
                    'maths' => ['qualification_status' => 'required', 'target_level' => 'Level 2', 'state' => 'recorded'],
                    'english' => ['qualification_status' => 'exempt', 'exemption_reason' => 'GCSE Grade 5 held', 'state' => 'recorded'],
                ],
            ],
        ]);
        // Maths qualification with blank target / start date -> still Working towards (not exempt!)
        Qualification::factory()->create([
            'apprentice_id' => $a->id,
            'subject' => 'maths',
            'type' => 'Functional Skills',
            'level' => 'Level 2',
            'title' => 'Functional Skills Maths Level 2',
            'status' => 'Working towards',
            'start_date' => null,
        ]);

        $status = FunctionalSkillsStatus::forApprentice($a);
        $this->assertSame('Working towards qualification', $status['maths']['status_label']);
        $this->assertFalse($status['maths']['omit_qualification_prompts']);
        $this->assertSame('Maintaining skills', $status['english']['status_label']);
        $this->assertTrue($status['english']['omit_qualification_prompts']);

        $followup = EnglishMathsFollowup::for($f['tutor'], collect([$a]))['rows']->first()['subjects'];
        $this->assertSame('Working towards qualification', $followup['maths']['status_label']);
        $this->assertSame(0, $followup['english']['unrecorded']);
        $this->assertSame(0, $followup['english']['overdue']);
        $this->assertNull($followup['english']['next_result']);

        $this->login($f['tutor'])->get(route('em.index', $a))
            ->assertOk()
            ->assertSee('Working towards qualification')
            ->assertSee('Maintaining skills')
            ->assertSee('Maintaining skills through vocational delivery; overdue qualification prompts are omitted.');

        // Now create conflict on English: Step 6 says exempt, but a Working towards Qualification record exists
        Qualification::factory()->create([
            'apprentice_id' => $a->id,
            'subject' => 'english',
            'type' => 'Functional Skills',
            'level' => 'Level 2',
            'title' => 'Functional Skills English Level 2',
            'status' => 'Working towards',
        ]);

        $conflictStatus = FunctionalSkillsStatus::forApprentice($a);
        $this->assertTrue($conflictStatus['english']['conflict']);
        $this->assertSame('Needs checking', $conflictStatus['english']['status_label']);

        $this->login($f['tutor'])->get(route('em.index', $a))
            ->assertOk()
            ->assertSee('Needs checking')
            ->assertSee('Check Step 6 setup')
            ->assertSee('Check qualification records');

        $snapshot = ReviewSnapshot::capture($a, ['reviewDate' => today()->toDateString(), 'trainingFrom' => today()->subDays(30)->toDateString()]);
        $this->assertSame('Needs checking', $snapshot['functional_skills_status']['english']['status_label']);
    }

    public function test_t14_vocational_fs_examples_apply_to_attendees_only_are_idempotent_and_update_on_correction(): void
    {
        $f = $this->staffAndApprentice('T14', [
            ['number' => 1, 'title' => 'Vehicle Inspection & Routine Servicing', 'start' => '2026-10-01', 'end' => '2026-12-20', 'hours' => 40],
        ]);
        $attending = $f['apprentice'];
        $absent = Apprentice::factory()->create([
            'reference' => 'FICT-W4-02',
            'employer_id' => $f['employer']->id,
            'programme_id' => $f['programme']->id,
            'tutor_group_id' => $f['group']->id,
            'tutor_id' => $f['tutor']->id,
        ]);

        // Existing Functional Skills topic at 8 hours Completed of 20 planned (e.g. 2 topics of 10 / 8h)
        $mathsTopic = TrainingTopic::factory()->create([
            'apprentice_id' => $attending->id,
            'subject' => 'maths',
            'level' => 'Level 2',
            'topic' => 'Ratios and Proportions',
            'planned_hours' => 20,
            'status' => 'Not started',
            'evidence_stage' => 'Not started',
        ]);

        $session = TrainingSession::factory()->create([
            'tutor_group_id' => $f['group']->id,
            'created_by' => $f['admin']->id,
            'session_date' => '2026-11-10',
            'start_time' => '09:00:00',
            'end_time' => '12:00:00',
            'breaks' => [],
            'members' => [$attending->id, $absent->id],
            'regular_week' => null,
            'planned_learning' => 'Vehicle inspection brake disc measurement',
        ]);

        $payload = [
            'version' => $session->version,
            'otj_basis' => 'mixed',
            'group_otj_minutes' => 180,
            'weekly_confirmed' => '1',
            'delivered_learning' => 'Vehicle inspection brake disc measurement',
            'marks' => [
                $attending->id => ['code' => 'O', 'arrival' => '09:00', 'departure' => '12:00', 'otj_confirmed' => '1'],
                $absent->id => ['code' => 'A'],
            ],
            'training' => [
                'vocational' => 'Vehicle inspection brake disc measurement',
                'embedded_maths_example' => 'Calculated brake pad wear ratio and micrometer tolerance in mm',
                'embedded_english_example' => 'Wrote customer vehicle inspection fault summary report',
            ],
        ];

        $this->login($f['tutor'])->post(route('attendance.save', $session), $payload)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        // Attending gets 1 maths + 1 english active example; absent gets 0
        $this->assertSame(1, VocationalFsExample::where('apprentice_id', $attending->id)->where('subject', 'maths')->where('status', 'active')->count());
        $this->assertSame(1, VocationalFsExample::where('apprentice_id', $attending->id)->where('subject', 'english')->where('status', 'active')->count());
        $this->assertSame(0, VocationalFsExample::where('apprentice_id', $absent->id)->count());

        // Repeat register save creates zero duplicates
        $session->refresh();
        $this->login($f['tutor'])->post(route('attendance.save', $session), [
            ...$payload,
            'version' => $session->version,
            'correction_reason' => 'Re-check register notes',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(2, VocationalFsExample::where('apprentice_id', $attending->id)->where('status', 'active')->count());

        // Planned hours / status / occupational OTJ unchanged, and non-FS occupational tutor cannot complete FS topic
        $this->assertEquals(20.0, (float) $mathsTopic->fresh()->planned_hours);
        $this->assertSame('Not started', $mathsTopic->fresh()->status);
        $this->assertSame(180, AttendanceMark::where('training_session_id', $session->id)->where('apprentice_id', $attending->id)->value('otj_minutes'));

        $this->login($f['tutor'])->post(route('topics.update', $mathsTopic), [
            'version' => $mathsTopic->version,
            'status' => 'Completed',
            'completion_date' => '2026-11-10',
            'feedback' => 'Attempted direct FS topic completion by vocational tutor',
        ])->assertForbidden();

        // Correcting attending apprentice to Absent marks their example rows removed_attendance_corrected
        $session->refresh();
        $this->login($f['tutor'])->post(route('attendance.save', $session), [
            'version' => $session->version,
            'otj_basis' => 'individual',
            'weekly_confirmed' => '1',
            'delivered_learning' => 'Vehicle inspection brake disc measurement',
            'correction_reason' => 'Corrected attendance after sign-in check',
            'marks' => [
                $attending->id => ['code' => 'A'],
                $absent->id => ['code' => 'A'],
            ],
            'training' => $payload['training'],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(0, VocationalFsExample::where('apprentice_id', $attending->id)->where('status', 'active')->count());
        $this->assertSame(2, VocationalFsExample::where('apprentice_id', $attending->id)->where('status', 'removed_attendance_corrected')->count());
        $this->assertEmpty(FunctionalSkillsStatus::forApprentice($attending)['maths']['vocational_examples']);
    }
}
