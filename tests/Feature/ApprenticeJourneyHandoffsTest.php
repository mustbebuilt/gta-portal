<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\ApprenticeSetupDraft68;
use App\Models\Employer;
use App\Models\LearningTask;
use App\Models\Programme;
use App\Models\ProgrammeSetupTemplate68;
use App\Models\TimetablePlanEntry;
use App\Models\TimetableRoom;
use App\Models\TrainingSession;
use App\Models\TrainingTopic;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\CentrePlanning;
use App\Support\FunctionalSkillsSetup82;
use App\Support\ReviewedImports;
use App\Support\Rpl68;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class ApprenticeJourneyHandoffsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_two_enrolments_flow_through_timetable_attendance_marking_and_review(): void
    {
        Mail::fake();
        Notification::fake();
        Http::preventStrayRequests();
        $this->travelTo(now()->setDate(2026, 11, 16)->setTime(8, 0));
        $admin = User::factory()->create(['role' => 'admin']);
        $tutor = User::factory()->create(['role' => 'tutor']);
        $other = User::factory()->create(['role' => 'tutor']);
        $mathsTutor = User::factory()->create(['role' => 'functional_skills_tutor', 'subject_scope' => 'maths']);
        $programme = Programme::firstOrCreate(['standard_code' => 'ST0499', 'version' => '1.3'], [
            'name' => 'Fictional Autocare', 'level' => 'Level 2', 'active' => true,
        ]);
        $source = json_decode(file_get_contents(resource_path('data/setup68-templates/ST0499_v1.3_autocare.json')), true, 512, JSON_THROW_ON_ERROR);
        $template = ProgrammeSetupTemplate68::create([
            'programme_id' => $programme->id, 'template' => $source,
            'source_hash' => Rpl68::templateHash($source), 'active' => true,
        ]);
        $group = TutorGroup::factory()->create([
            'programme_id' => $programme->id, 'tutor_id' => $tutor->id, 'name' => 'Fictional Autocare Year 1',
        ]);
        $first = $this->enrol($admin, $group, $template, false);
        $second = $this->enrol($admin, $group, $template, true, $mathsTutor);
        $date = today()->addDay()->toDateString();
        $future = today()->addDays(8)->toDateString();
        $room = TimetableRoom::where('site', 'Doncaster')->firstOrFail();
        CentrePlanning::room($admin, $admin->auth_version, $room, $room->version, [
            'capacity' => 8, 'uses' => ['Teaching', 'Admin', 'Review'], 'active' => true,
        ]);
        CentrePlanning::windows($admin, $admin->auth_version, $tutor, [$date, $future],
            ReviewedImports::hash(CentrePlanning::windowSource($tutor, [$date, $future])), true, '08:00', '18:00');
        $plan = CentrePlanning::save($admin, $admin->auth_version, null, 0, (string) Str::uuid(), [
            'staff_id' => $tutor->id, 'date' => $date, 'weeks' => 2, 'start' => '09:00', 'end' => '16:00',
            'kind' => 'Teaching', 'site' => 'Doncaster', 'room_id' => $room->id,
            'group_id' => $group->id, 'headcount' => 2, 'title' => 'Fictional weekly Autocare workshop',
        ]);
        CentrePlanning::check($admin, $admin->auth_version, $plan, 1, true);
        CentrePlanning::publish($admin, $admin->auth_version, $plan->refresh(), 2);
        $plan->refresh();
        [$entry, $nextEntry] = TimetablePlanEntry::where('plan_id', $plan->id)->orderBy('work_date')->get()->all();
        $this->actingAs($admin)->get(route('centre-planning.show', $plan))->assertOk()
            ->assertSee('Scheme of work block and week')->assertSee('autocare:v44:b1-w1');
        $data = ['version' => $plan->version, 'confirmed' => 1, 'breaks_checked' => 1,
            'breaks' => [['start' => '12:00', 'end' => '13:00']]];
        $open = route('occurrence-register.create', $entry);
        $this->post($open, $data + ['planned_subject_id' => 'different-programme'])->assertSessionHasErrors('planned_subject_id');
        $this->assertDatabaseCount('training_sessions', 0);
        $this->post($open, $data + ['planned_subject_id' => 'autocare:v44:b1-w1'])->assertSessionHasNoErrors();
        $session = TrainingSession::findOrFail($entry->fresh()->training_session_id);
        $this->assertSame([$first->id, $second->id], $session->members);
        $this->assertSame('autocare:v44:b1-w1', $session->planned_subjects[0]['subjectId']);
        $this->post($open, $data + ['planned_subject_id' => 'autocare:v44:b1-w1'])
            ->assertRedirect(route('attendance.show', $session));
        $this->post($open, $data + ['planned_subject_id' => 'autocare:v44:b1-w2'])->assertSessionHasErrors();
        $this->post(route('occurrence-register.create', $nextEntry), $data + ['planned_subject_id' => 'autocare:v44:b1-w2'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseCount('training_sessions', 2);
        $this->assertDatabaseCount('attendance_marks', 0);

        $this->travelTo(today()->addDay()->setTime(17, 0));
        $url = route('attendance.show', $session);
        $this->actingAs($tutor)->get(route('attendance.index'))->assertOk()->assertSee($url);
        $this->get(route('centre-planning.index', ['week' => $date]))->assertOk()->assertSee($url);
        $this->get($url)->assertOk()->assertSee('autocare:v44:b1-w1');
        $this->actingAs($other)->get($url)->assertForbidden();
        $marks = [
            'version' => $session->fresh()->version, 'otj_basis' => 'planned', 'weekly_confirmed' => 1,
            'marks' => [$first->id => ['code' => 'O'], $second->id => ['code' => 'A']],
            'training' => ['sow_week' => 'autocare:v44:b1-w1', 'sow_outcome' => 'full'],
        ];
        $this->actingAs($tutor)->post(route('attendance.save', $session), $marks)->assertSessionHasNoErrors();

        $this->actingAs($admin)->post(route('learning.allocate', $second), ['confirmed' => 1])->assertSessionHasNoErrors();
        $delivery = route('delivery.show', $second);
        $this->get(route('learning.index', $second))->assertOk()->assertSee($delivery.'#task-deadlines');
        $deadlines = $this->get($delivery)->assertOk()->assertSee('id="task-deadlines"', false);
        $this->post(route('delivery.apply', $second), [
            'version' => $deadlines->viewData('row')->version, 'approval_hash' => $deadlines->viewData('approved')['hash'],
            'task_binding' => $deadlines->viewData('taskBinding'), 'confirmed' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $task = LearningTask::where('apprentice_id', $second->id)->where('reference', 'b1-t4')->firstOrFail();
        $this->assertNotNull($task->due_date);
        $learner = User::factory()->create(['role' => 'apprentice', 'email' => $second->email]);
        $this->post(route('apprentice-onboarding.link', $second), [
            'version' => $second->version, 'mode' => 'existing', 'existing_user_id' => $learner->id,
            'record_version' => $learner->auth_version, 'identity_reference' => 'Fictional identity checked', 'confirmed' => 1,
        ])->assertSessionHasNoErrors();
        $field = collect($task->template['fields'])->firstWhere('key', 'apprentice_name')
            ?? collect($task->template['fields'])->firstWhere('key', 'sign_apprentice_name');
        $this->actingAs($learner->fresh())->post(route('tasks.save', $task), [
            'version' => $task->version, 'intent' => 'submit', 'own_work' => 1,
            'answers' => [$field['name'] => $learner->name],
        ])->assertSessionHasNoErrors();
        $this->actingAs($tutor)->post('/tasks/'.$task->id.'/decision', [
            'version' => $task->fresh()->version, 'decision' => 'Referred', 'decision_date' => $date,
            'feedback' => 'Explain the inspection reading.', 'confirmed' => 1,
        ])->assertSessionHasNoErrors();
        $this->actingAs($learner->fresh())->get(route('learning.index', $second))->assertOk()->assertSee('Returned for changes')->assertSee(route('tasks.show', $task));

        $topic = TrainingTopic::where('apprentice_id', $second->id)->sole();
        $this->actingAs($tutor)->post(route('topics.update', $topic), [])->assertForbidden();
        $this->actingAs($mathsTutor)->post(route('topics.update', $topic), [
            'version' => $topic->version, 'status' => 'Completed', 'completion_date' => $date,
            'feedback' => 'Calculated the total and showed all steps.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('qualifications.store', $second), [
            'subject' => 'maths', 'type' => 'Functional Skills', 'level' => 'Level 1',
            'title' => 'Fictional Level 1 Maths', 'status' => 'Achieved', 'achievement_date' => $date,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $firstReview = $this->actingAs($tutor)->get(route('reviews.create', $first))->assertOk()->viewData('snapshot');
        $reviewPage = $this->get(route('reviews.create', $second))->assertOk()
            ->assertSee('Catch-up needed')->assertSee('Fictional Level 1 Maths');
        $secondReview = $reviewPage->viewData('snapshot');
        $this->assertContains($task->id, array_column($reviewPage->viewData('suggestedTaskTargets'), 'id'));
        $this->assertEquals(626.5, $firstReview['otj_position']['target_hours']);
        $this->assertEqualsWithDelta(603.98, $secondReview['otj_position']['target_hours'], 0.02);
        $this->assertSame(360, $firstReview['review_summary']['period_otj_minutes']);
        $this->assertSame(0, $secondReview['review_summary']['period_otj_minutes']);
        $this->assertSame(1, $secondReview['sow_delivered']['catch_up_count']);
        $this->assertSame($future, $firstReview['sow_upcoming']['weeks'][0]['confirmed_date']);
        $this->assertSame('Completed', $secondReview['topics'][0]['status']);
        $this->assertSame('Achieved', $secondReview['qualifications'][0]['result']);
        $this->assertSame('Referred', $task->fresh()->status);

        $marks['version'] = $session->fresh()->version;
        $marks['correction_reason'] = 'Checked the signed attendance record.';
        $marks['marks'][$second->id] = ['code' => 'O'];
        $this->post(route('attendance.save', $session), $marks)->assertSessionHasNoErrors();
        $this->get(route('otj.show', $second))->assertOk()->assertSee('6.00');
        $corrected = $this->get(route('reviews.create', $second))->assertOk()->viewData('snapshot');
        $this->assertSame(360, $corrected['review_summary']['period_otj_minutes']);
        $this->assertSame(0, $corrected['sow_delivered']['catch_up_count']);
    }

    private function enrol(User $admin, TutorGroup $group, ProgrammeSetupTemplate68 $template, bool $rpl, ?User $mathsTutor = null): Apprentice
    {
        $suffix = $rpl ? 'B' : 'A';
        $employer = Employer::factory()->create();
        $this->actingAs($admin)->get(route('apprentices.index'))->assertOk()->assertSee(route('setup68.index'));
        $this->post(route('setup68.create'))->assertRedirect();
        $draft = ApprenticeSetupDraft68::where('state', 'Draft')->sole();
        $skills = FunctionalSkillsSetup82::defaults($admin);
        if ($rpl) {
            $topic = collect(FunctionalSkillsSetup82::catalogue())->search(fn ($entry) => $entry['subject'] === 'Maths: Level 1');
            $skills['maths'] = [...$skills['maths'], 'state' => 'recorded', 'initial_assessment' => 'Fictional assessment',
                'diagnostic' => 'Fictional diagnostic', 'topics' => [$topic => 2]];
        }
        $steps = [
            1 => ['reference' => 'FLOW-'.$suffix, 'first_name' => 'Fictional', 'last_name' => 'Learner '.$suffix, 'email' => 'flow-'.$suffix.'@example.test'],
            2 => ['state' => 'none'],
            3 => ['template_id' => $template->id, 'tutor_id' => $group->tutor_id, 'tutor_group_id' => $group->id,
                'start_date' => today()->subWeeks(2)->toDateString(), 'maths_tutor_id' => $mathsTutor?->id],
            4 => $rpl ? ['mode' => 'applies', 'assessment_ref' => 'Fictional checked RPL',
                'adjustments' => ['K1' => 70, 'K12' => 80, 'K15' => 80], 'remaining_confirmed' => true] : ['mode' => 'none'],
            5 => ['id' => $employer->id],
            6 => $skills,
        ];
        foreach ($steps as $step => $data) {
            $this->post(route('setup68.save', [$draft, $step]), ['version' => $draft->version, 'data' => $data])
                ->assertRedirect()->assertSessionHasNoErrors();
            $draft->refresh();
        }
        if ($rpl) {
            $this->post(route('setup68.save', [$draft, 5]), ['version' => $draft->version,
                'data' => [...$draft->payload['employer'], 'agreement_ref' => 'Fictional employer agreement', 'agreement_verified' => true],
            ])->assertSessionHasNoErrors();
            $draft->refresh();
        } else {
            $this->post(route('setup68.save', [$draft, 5]), ['version' => $draft->version,
                'data' => [...$draft->payload['employer'], 'agreement_ref' => 'Fictional employer release agreement'],
            ])->assertSessionHasNoErrors();
            $draft->refresh();
        }
        $this->post(route('setup68.confirm', $draft), ['version' => $draft->version, 'confirmed' => 1])
            ->assertRedirect()->assertSessionHasNoErrors();
        $apprentice = Apprentice::findOrFail($draft->fresh()->apprentice_id);
        $this->assertSame($employer->id, $apprentice->employer_id);
        $this->assertSame($group->id, $apprentice->tutor_group_id);
        $this->assertSame($template->programme_id, $apprentice->programme_id);
        // D1=B: independent approver confirms the complete draft created by setup
        $approver = User::factory()->create(['role' => 'ceo', 'active' => true]);
        $planRow = \App\Models\IndividualDeliveryPlan::where('apprentice_id', $apprentice->id)->firstOrFail();
        $this->actingAs($approver)->post(route('delivery.approve', $apprentice), ['version' => $planRow->version])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($admin);

        return $apprentice;
    }
}
