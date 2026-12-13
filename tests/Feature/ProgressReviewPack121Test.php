<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\AttendanceMark;
use App\Models\Employer;
use App\Models\LearningTask;
use App\Models\MonthlyScorecard;
use App\Models\Programme;
use App\Models\ProgressReviewDraft;
use App\Models\RegisterTrainingRecord;
use App\Models\SmartAction;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\ActionProposals;
use App\Support\ApprenticeReviewData;
use App\Support\ReviewPreparation;
use App\Support\ReviewProgress121;
use App\Support\ReviewSnapshot;
use App\Support\TaskCatalogue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProgressReviewPack121Test extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $tutor = User::factory()->create(['role' => 'tutor', 'name' => 'Sam Tutor']);
        $mentor = User::factory()->create(['role' => 'mentor', 'name' => 'Pat Progress Mentor']);
        $employer = Employer::create(['reference' => 'EMP-121', 'name' => 'Precision Fabrication Ltd']);
        $programme = Programme::create([
            'name' => 'Autocare Level 2',
            'standard_code' => 'ST0499',
            'level' => 'Level 2',
            'version' => '1.3',
            'active' => true,
        ]);
        $group = TutorGroup::factory()->create([
            'name' => 'AC-2026-A',
            'programme_id' => $programme->id,
            'tutor_id' => $tutor->id,
        ]);
        $apprentice = Apprentice::factory()->create([
            'first_name' => 'Alex',
            'last_name' => 'Learner',
            'tutor_id' => $tutor->id,
            'mentor_id' => $mentor->id,
            'employer_id' => $employer->id,
            'programme_id' => $programme->id,
            'tutor_group_id' => $group->id,
            'start_date' => today()->subDays(90),
        ]);

        return [$tutor, $mentor, $employer, $group, $apprentice];
    }

    public function test_review_captures_only_the_reflection_capability_from_submitted_work(): void
    {
        [$tutor, , , , $apprentice] = $this->fixture();
        $task = LearningTask::factory()->create([
            'apprentice_id' => $apprentice->id, 'block' => 1, 'reference' => 'b1-t5',
            'theme' => 'Workshop checks', 'status' => 'Awaiting marking',
            'template' => ['kind' => 'impact', 'fields' => [
                ['role' => 'apprentice', 'type' => 'score', 'key' => 'start_score_1', 'name' => 'start_score_1'],
                ['role' => 'apprentice', 'type' => 'text', 'key' => 'end_new_capability', 'name' => 'end_new_capability'],
            ]],
            'submitted_at' => now()->subDay(),
            'submissions' => [['submitted_at' => now()->subDay()->toIso8601String(), 'answers' => [
                'end_new_capability' => 'I can check and record brake disc wear.',
                'evidence_references' => 'Private evidence reference',
            ]]],
        ]);
        $period = ['trainingFrom' => today()->subDays(14)->toDateString(), 'reviewDate' => today()->toDateString()];
        $snapshot = ReviewSnapshot::capture($apprentice, $period);
        $this->assertSame([[
            'block' => 1, 'title' => 'Workshop checks',
            'capability' => 'I can check and record brake disc wear.', 'status' => 'Awaiting marking',
        ]], $snapshot['block_reflections']);
        $this->actingAs($tutor)->get(route('reviews.create', $apprentice))->assertOk()
            ->assertSee('What can they do now?')->assertSee('I can check and record brake disc wear.')
            ->assertDontSee('Private evidence reference');
        $task->update(['answers' => ['end_new_capability' => 'Unsubmitted edit']]);
        $this->assertSame($snapshot['block_reflections'], ReviewSnapshot::capture($apprentice, $period)['block_reflections']);
    }

    public function test_returned_task_carries_one_action_into_the_review_and_approval_completes_it(): void
    {
        [$tutor, , , , $apprentice] = $this->fixture();
        $learner = User::factory()->create(['role' => 'apprentice']);
        $apprentice->forceFill(['user_id' => $learner->id])->save();
        $task = LearningTask::factory()->create([
            'apprentice_id' => $apprentice->id, 'reference' => 'b1-t4', 'block' => 1,
            'title' => 'Fictional brake condition record', 'template' => TaskCatalogue::template('b1-t4'),
            'due_date' => today()->addWeek(),
        ]);
        $name = collect($task->template['fields'])->firstWhere('key', 'apprentice_name')['name'];
        $submit = ['intent' => 'submit', 'own_work' => 1, 'answers' => [$name => 'Alex Learner']];
        $save = route('tasks.save', $task);
        $decision = ['decision_date' => today()->toDateString(), 'confirmed' => 1];

        $this->actingAs($learner)->post($save, $submit + ['version' => 1])->assertSessionHasNoErrors();
        $this->actingAs($tutor)->post(route('tasks.decide', $task), $decision + [
            'version' => 2, 'decision' => 'Referred', 'feedback' => 'Record both measurements.',
        ])->assertSessionHasNoErrors();

        $fields = ['format83' => 'simple83', 'reviewDate' => today()->subDay()->toDateString(),
            'trainingFrom' => today()->subWeeks(10)->toDateString()];
        $this->post(route('reviews.store', $apprentice), ['fields' => $fields])->assertSessionHasNoErrors();
        $review = ProgressReviewDraft::sole();
        $reviewUrl = route('reviews.edit', [$apprentice, $review]);
        $create = route('actions.create', ['apprentice' => $apprentice, 'source_task_id' => $task->id, 'review' => $review->id]);

        $this->get($reviewUrl)->assertOk()->assertSee($create)->assertSee('Add target');
        $this->get($create)->assertOk()->assertSee('Record both measurements.');
        $target = [
            'source_task_id' => $task->id, 'source_binding' => ActionProposals::binding($task->fresh()),
            'title' => 'Correct the two brake measurements', 'owner' => 'Apprentice', 'method' => 'linked-task',
            'learning_task_id' => $task->id, 'evidence_method' => 'portal', 'relevance' => 'correction',
            'learning_reference' => $task->reference, 'support' => 'Tutor can demonstrate the measurement.',
            'achievable' => 1, 'agreed' => 1,
        ];
        $store = route('actions.store', ['apprentice' => $apprentice, 'review' => $review->id]);
        $this->post($store, $target)->assertRedirect($reviewUrl.'#review-3')->assertSessionHasNoErrors();
        $this->post($store, $target)->assertSessionHasErrors('learning_task_id');
        $this->get($reviewUrl)->assertOk()->assertSee($target['title'])->assertDontSee($create);
        $nextFields = $fields;
        $nextFields['reviewDate'] = today()->toDateString();
        $this->post(route('reviews.store', $apprentice), ['fields' => $nextFields])->assertSessionHasNoErrors();
        $nextReview = ProgressReviewDraft::whereKeyNot($review->id)->sole();
        $originalAction = SmartAction::sole();
        $this->assertSame([$originalAction->id], array_column($nextReview->source_snapshot['action_plan'], 'id'));
        $this->assertSame('To do', $nextReview->source_snapshot['action_plan'][0]['status']);
        $this->assertDatabaseCount('smart_actions', 1);

        $this->actingAs($learner)->post($save, $submit + ['version' => 3])->assertSessionHasNoErrors();
        $this->actingAs($tutor)->get($reviewUrl)->assertOk()->assertSee('With tutor');
        $this->post(route('tasks.decide', $task), $decision + [
            'version' => 4, 'decision' => 'Approved', 'feedback' => 'Both measurements are now recorded.',
        ])->assertSessionHasNoErrors();

        $fresh = $this->get($reviewUrl)->assertOk()->assertSee('Completed '.today()->toDateString())->assertDontSee($create);
        $this->assertSame(1, $fresh->viewData('snapshot')['approved_tasks']);
        $captured = $fresh->viewData('snapshot')['action_plan'];
        $this->assertCount(1, $captured);
        $this->assertSame(SmartAction::sole()->id, $captured[0]['id']);
        $this->assertSame('Completed', $captured[0]['status']);
        $this->assertSame(today()->toDateString(), $captured[0]['completion_date']);
        $this->assertSame('To do', $nextReview->fresh()->source_snapshot['action_plan'][0]['status']);

        $this->post(route('reviews.update', [$apprentice, $review]), ['version' => $review->version, 'fields' => $fields])
            ->assertSessionHasNoErrors();
        $this->assertSame($captured, $review->fresh()->source_snapshot['action_plan']);
        $this->get(route('reviews.pdf', [$apprentice, $review]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertDatabaseCount('smart_actions', 1);
    }

    public function test_review_page_renders_pack_121_header_meters_journey_sow_delivery_upcoming_and_targets(): void
    {
        [$tutor, $mentor, $employer, $group, $apprentice] = $this->fixture();

        // Tasks: 1 approved, 1 unfinished due within 10 weeks (suggested), 1 unfinished already linked (excluded)
        LearningTask::factory()->create([
            'apprentice_id' => $apprentice->id,
            'reference' => 'b1-t1',
            'block' => 1,
            'title' => 'Block 1 Workshop Safety',
            'status' => 'Approved',
            'due_date' => today()->subDays(20),
        ]);
        LearningTask::factory()->create([
            'apprentice_id' => $apprentice->id,
            'reference' => 'b2-t1',
            'block' => 2,
            'title' => 'Block 2 Engineering Drawings',
            'status' => 'In progress',
            'due_date' => today()->addDays(14),
        ]);
        $linkedTask = LearningTask::factory()->create([
            'apprentice_id' => $apprentice->id,
            'reference' => 'b2-t2',
            'block' => 2,
            'title' => 'Block 2 Already Linked Task',
            'status' => 'Referred',
            'due_date' => today()->addDays(10),
        ]);
        SmartAction::create([
            'apprentice_id' => $apprentice->id,
            'created_by' => $tutor->id,
            'title' => 'Complete linked task',
            'owner' => 'Apprentice',
            'method' => 'linked-task',
            'learning_task_id' => $linkedTask->id,
            'measure' => 'Approval of linked task',
            'evidence_method' => 'portal',
            'relevance' => 'correction',
            'learning_reference' => 'B2',
            'support' => 'Tutor review',
            'smart_data' => ['achievable' => true, 'agreed' => true],
        ]);

        // Past attended session with Pack 120 Scheme of Work + ED&P
        $attendedSession = TrainingSession::create([
            'name' => 'Week 1 Workshop',
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'session_date' => today()->subDays(14)->toDateString(),
            'start_time' => '09:00',
            'end_time' => '12:00',
            'planned_learning' => 'Safe working practices',
            'state' => 'Completed',
            'breaks' => [],
            'members' => [$apprentice->id],
        ]);
        AttendanceMark::create([
            'training_session_id' => $attendedSession->id,
            'apprentice_id' => $apprentice->id,
            'code' => 'O',
            'recorded_by' => $tutor->id,
        ]);
        (new RegisterTrainingRecord)->forceFill([
            'training_session_id' => $attendedSession->id,
            'recorded_by' => $tutor->id,
            'register_version' => 1,
            'version' => 1,
            'history' => [],
            'details' => [
                'items' => [
                    ['subjectId' => 'custom:m1', 'label' => 'Fractions and tolerances', 'area' => 'functional_skills', 'coverage' => 'delivered'],
                    ['subjectId' => 'custom:e1', 'label' => 'English technical writing', 'area' => 'functional_skills', 'coverage' => 'delivered'],
                ],
                'exceptions' => [],
                'scheme_of_work' => [
                    'week_id' => 'autocare_l2:b1-w1',
                    'block' => 1,
                    'week' => 1,
                    'subject' => 'Safe working practices',
                    'outcome' => 'full',
                    'edp_prompt' => 'Respectful workshop communication (Mutual respect)',
                ],
            ],
        ])->save();

        // Past missed session -> should flag Catch-up needed
        $missedSession = TrainingSession::create([
            'name' => 'Week 2 Brakes Theory',
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'session_date' => today()->subDays(7)->toDateString(),
            'start_time' => '09:00',
            'end_time' => '12:00',
            'planned_learning' => 'Hydraulic braking principles',
            'breaks' => [],
            'members' => [$apprentice->id],
        ]);
        $missedSession->delivered_learning = 'Hydraulic braking principles';
        $missedSession->save();
        AttendanceMark::create([
            'training_session_id' => $missedSession->id,
            'apprentice_id' => $apprentice->id,
            'code' => 'A',
            'recorded_by' => $tutor->id,
        ]);

        // Past unmarked session -> should show Unmarked (not Absent, not Catch-up)
        TrainingSession::create([
            'name' => 'Week 3 Unmarked Session',
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'session_date' => today()->subDays(2)->toDateString(),
            'start_time' => '09:00',
            'end_time' => '12:00',
            'planned_learning' => 'Vehicle inspection',
            'state' => 'Completed',
            'breaks' => [],
            'members' => [$apprentice->id],
            'delivered_learning' => 'Vehicle inspection',
        ]);

        // One future planned session -> first upcoming week gets confirmed date, remaining show Date TBC
        $futureDate = today()->addDays(7)->toDateString();
        TrainingSession::create([
            'name' => 'Next Week Workshop',
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'session_date' => $futureDate,
            'start_time' => '09:00',
            'end_time' => '12:00',
            'planned_learning' => 'Next week workshop',
            'state' => 'Planned',
            'breaks' => [],
            'members' => [$apprentice->id],
        ]);

        // Monthly tutor check-in with Needs support rating
        $scorecard = new MonthlyScorecard([
            'apprentice_id' => $apprentice->id,
            'tutor_id' => $tutor->id,
            'month' => today()->format('Y-m'),
            'scores' => [],
            'comment' => 'Needs extra prompting on independent workshop checks.',
        ]);
        $scorecard->setAttribute('development', json_encode([
            'schema' => 'gta-development-v2',
            'ratings' => [
                'engagement' => 'Consistently demonstrated',
                'application' => 'Developing',
                'professional' => 'Consistently demonstrated',
                'respect' => 'Consistently demonstrated',
                'independence' => 'Needs support',
                'safety' => 'Consistently demonstrated',
            ],
            'comment' => 'Needs extra prompting on independent workshop checks.',
        ], JSON_THROW_ON_ERROR));
        $scorecard->save();

        $response = $this->actingAs($tutor)->get(route('reviews.create', $apprentice));

        $response->assertOk()
            ->assertSeeInOrder([
                'Next review action',
                'Progress at a glance',
                'Apprenticeship journey',
                'Training since the last review and what’s next',
                'Monthly tutor check-ins',
                'id="review-2"',
                'id="review-3"',
            ], false)
            // Employer & mentor header distinction
            ->assertSee('Precision Fabrication Ltd')
            ->assertSee('Workplace mentor / employer rep')
            ->assertSee('Learning &amp; Progress Mentor', false)
            ->assertSee('Pat Progress Mentor')
            // Progress at a glance circular meters
            ->assertSee('Progress at a glance')
            ->assertSee('Review attendance')
            ->assertSee('OTJ to date')
            ->assertSee('Tasks approved')
            ->assertSee('Maths &amp; English topics', false)
            // Apprenticeship journey
            ->assertSee('Apprenticeship journey')
            ->assertSee('Safeguarding and private support records are excluded.')
            // Training since last review + Scheme of Work + Unmarked vs Absent + Catch-up + Period themes
            ->assertSee('Training since the last review')
            ->assertSee('Block 1 · Week 1 · Safe working practices')
            ->assertSee('Delivered in full')
            ->assertSee('Catch-up needed')
            ->assertSee('Unmarked')
            ->assertSee('Fractions and tolerances')
            ->assertSee('English technical writing')
            ->assertSee('Respectful workshop communication (Mutual respect)')
            // Upcoming teaching (next 10 weeks + confirmed date + Date TBC)
            ->assertSee('Upcoming teaching (next 10 Scheme of Work weeks)')
            ->assertSee($futureDate)
            ->assertSee('Date TBC')
            // Monthly tutor snapshot Needs support callout
            ->assertSee('Needs support: Independence and initiative')
            // Suggested standard block task targets (includes unlinked, excludes already linked)
            ->assertSee('Block 2 · Block 2 Engineering Drawings')
            ->assertDontSee('Block 2 · Block 2 Already Linked Task')
            // Updated safety question wording + Discuss privately option
            ->assertSee('Since your last review, have you had any accidents or near misses? (Includes any injuries at work or in training.)')
            ->assertSee('Discuss privately');
    }

    public function test_safety_question_accepts_discuss_privately_and_passes_preparation_check(): void
    {
        [$tutor, , , , $apprentice] = $this->fixture();

        // Direct validation check via ApprenticeReviewData & ReviewPreparation
        ApprenticeReviewData::safetyAnswer('private', null);
        $this->assertTrue(true);

        $response = $this->actingAs($tutor)->post(route('reviews.store', $apprentice), [
            'fields' => [
                'format83' => 'simple83',
                'reviewDate' => today()->toDateString(),
                'trainingFrom' => today()->subDays(30)->toDateString(),
                'mentor' => 'Pat Progress Mentor',
                'tutor' => 'Sam Tutor',
                'employerRep' => 'Jordan Workplace Mentor',
                'method' => 'Face to face',
                'attendance' => 'Present',
                'judgement' => 'On track',
                'summary' => 'Good progress across workshop tasks.',
                'planChange' => 'No',
                'newNeeds' => 'No',
                'safetyAnswer' => 'private',
                'checked83' => 1,
            ],
        ]);

        $response->assertSessionHasNoErrors();
        $draft = \App\Models\ProgressReviewDraft::where('apprentice_id', $apprentice->id)->latest('id')->firstOrFail();
        $this->assertSame('private', $draft->fields['safetyAnswer'] ?? null);

        $inspection = ReviewPreparation::inspect($draft->fields, $draft->source_snapshot, ['hash' => $draft->source_snapshot['delivery_plan']['hash'] ?? 'x']);
        $safetyItem = collect($inspection['items'])->firstWhere('key', 'safety');
        $this->assertTrue($safetyItem['checked'] ?? false);
    }

    public function test_otj_meter_tones_reflect_red_amber_green_and_neutral_thresholds(): void
    {
        $red = ReviewProgress121::meters(['progress' => []], ['recorded_minutes' => 60 * 80, 'planned_due_hours' => 100], null);
        $this->assertSame('red', collect($red)->firstWhere('key', 'otj')['tone']);

        $amber = ReviewProgress121::meters(['progress' => []], ['recorded_minutes' => 60 * 95, 'planned_due_hours' => 100], null);
        $this->assertSame('amber', collect($amber)->firstWhere('key', 'otj')['tone']);

        $green = ReviewProgress121::meters(['progress' => []], ['recorded_minutes' => 60 * 105, 'planned_due_hours' => 100], null);
        $this->assertSame('green', collect($green)->firstWhere('key', 'otj')['tone']);

        $neutral = ReviewProgress121::meters(['progress' => []], ['recorded_minutes' => 60 * 20, 'planned_due_hours' => null, 'target_hours' => null], null);
        $this->assertSame('neutral', collect($neutral)->firstWhere('key', 'otj')['tone']);
    }
}
