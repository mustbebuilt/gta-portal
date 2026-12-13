<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\Employer;
use App\Models\EmployerPortalAction;
use App\Models\LearningTask;
use App\Models\Programme;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\EmployerActions;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class Patch08Wave5FindingsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function login(User $u): static
    {
        return $this->actingAs($u)->withSession(['auth_version' => $u->auth_version]);
    }

    public function test_f02_marking_queue_matches_full_name_partial_name_and_reference_and_shows_queue_total(): void
    {
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $employer = Employer::factory()->create(['reference' => 'EMP-F02']);
        $programme = Programme::factory()->create();
        $group = TutorGroup::factory()->create(['programme_id' => $programme->id, 'tutor_id' => $tutor->id]);

        $targetApprentice = Apprentice::factory()->create([
            'reference' => 'FICT-261',
            'first_name' => 'Alex',
            'last_name' => 'Carter',
            'employer_id' => $employer->id,
            'programme_id' => $programme->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutor->id,
        ]);

        $otherApprentice = Apprentice::factory()->create([
            'reference' => 'FICT-262',
            'first_name' => 'Jamie',
            'last_name' => 'Brooks',
            'employer_id' => $employer->id,
            'programme_id' => $programme->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutor->id,
        ]);

        $jobcard = LearningTask::factory()->create([
            'apprentice_id' => $targetApprentice->id,
            'block' => 1,
            'reference' => 'b1-t2',
            'title' => 'Task 2 Routine Vehicle Job Card',
            'status' => 'Awaiting marking',
            'submitted_at' => now()->subDays(2),
            'template' => ['kind' => 'jobcard', 'filename' => 'b01-t2.pdf', 'version' => '1.0', 'sha256' => hash('sha256', 'jobcard'), 'fields' => []],
            'submissions' => [['version' => 1, 'submitted_at' => now()->subDays(2)->toIso8601String(), 'answers' => [], 'template_hash' => hash('sha256', 'jobcard'), 'evidence' => [], 'decision' => null]],
        ]);

        LearningTask::factory()->create([
            'apprentice_id' => $otherApprentice->id,
            'block' => 1,
            'reference' => 'b1-t3',
            'title' => 'Task 3 Inspection Checklist',
            'status' => 'Awaiting marking',
            'submitted_at' => now()->subDays(1),
        ]);

        foreach (['Alex Carter', 'Cart', 'FICT-261'] as $term) {
            $response = $this->login($tutor)->get(route('marking.index', ['search' => $term]));
            $response->assertOk()
                ->assertSee('Task 2 Routine Vehicle Job Card')
                ->assertDontSee('Task 3 Inspection Checklist')
                ->assertSee('Showing 1 of 2 awaiting marking');

            $tasks = $response->viewData('tasks');
            $this->assertSame([$jobcard->id], $tasks->pluck('id')->all());
        }
    }

    public function test_f03_task2_workplace_verification_publishes_idempotently_rejects_unrelated_mentor_and_is_visible_to_tutor_and_apprentice(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $employer = Employer::factory()->create(['reference' => 'EMP-F03', 'active' => true]);
        $programme = Programme::factory()->create();
        $group = TutorGroup::factory()->create(['programme_id' => $programme->id, 'tutor_id' => $tutor->id]);

        $apprenticeUser = User::factory()->create(['role' => 'apprentice', 'active' => true, 'email_verified_at' => now()]);
        $apprentice = Apprentice::factory()->create([
            'reference' => 'FICT-F03-01',
            'user_id' => $apprenticeUser->id,
            'employer_id' => $employer->id,
            'programme_id' => $programme->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutor->id,
        ]);

        $linkedEmployer = User::factory()->create(['name' => 'Sam Workplace Mentor', 'role' => 'employer', 'active' => true, 'email_verified_at' => now()]);
        $unrelatedEmployer = User::factory()->create(['name' => 'Unrelated Mentor', 'role' => 'employer', 'active' => true, 'email_verified_at' => now()]);

        $grant = EmployerActions::grant($admin, $admin->auth_version, $apprentice, [
            'user_id' => $linkedEmployer->id,
            'version' => 0,
            'identity_reference' => 'Fictional linked mentor verification',
        ]);

        $task2 = LearningTask::factory()->create([
            'apprentice_id' => $apprentice->id,
            'block' => 1,
            'reference' => 'b1-t2',
            'title' => 'Task 2 Workplace Job Card',
            'status' => 'Awaiting marking',
            'submitted_at' => now()->subDay(),
            'template' => ['kind' => 'jobcard', 'filename' => 'b01-t2.pdf', 'version' => '1.0', 'sha256' => hash('sha256', 't2'), 'fields' => []],
            'submissions' => [['version' => 1, 'submitted_at' => now()->subDay()->toIso8601String(), 'answers' => [], 'template_hash' => hash('sha256', 't2'), 'evidence' => [], 'decision' => null]],
        ]);

        $this->login($tutor)->get(route('employer-actions.staff', ['apprentice' => $apprentice, 'source' => 'task_verification:'.$task2->id]))
            ->assertOk()
            ->assertSee('Task 2 Workplace Job Card')
            ->assertSee('Sam Workplace Mentor');

        // Publish eligible Task 2 verification twice -> 1 active pending request only
        for ($i = 0; $i < 2; $i++) {
            $this->login($tutor)->post(route('employer-actions.publish', $apprentice), [
                'request_token' => (string) Str::uuid(),
                'grant_id' => $grant->id,
                'source_choice' => 'task_verification:'.$task2->id,
                'title' => 'Verify Task 2 job card observations',
                'detail' => 'Please confirm the apprentice completed the oil and filter service in the workplace.',
                'confirmed' => '1',
            ])->assertRedirect()->assertSessionHasNoErrors();
        }

        $this->assertSame(1, EmployerPortalAction::where('apprentice_id', $apprentice->id)->where('kind', 'task_verification')->where('source_id', $task2->id)->count());
        $verification = EmployerPortalAction::where('kind', 'task_verification')->where('source_id', $task2->id)->firstOrFail();

        // Unrelated employer rejected with 403
        $this->login($unrelatedEmployer)->get(route('employer-actions.show', $verification))->assertForbidden();
        $this->login($unrelatedEmployer)->post(route('employer-actions.respond', $verification), [
            'version' => $verification->version,
            'response' => 'Confirmed',
            'note' => 'Unauthorised attempt',
            'confirmed' => '1',
        ])->assertForbidden();

        // Linked employer responds once -> visible to Tutor & Apprentice, marking still separate
        $this->login($linkedEmployer)->post(route('employer-actions.respond', $verification), [
            'version' => $verification->version,
            'response' => 'Confirmed',
            'note' => 'Observed full safety check and drain plug torque.',
            'confirmed' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->login($tutor)->get(route('tasks.show', $task2))
            ->assertOk()
            ->assertSee('Sam Workplace Mentor')
            ->assertSee('Observed full safety check and drain plug torque.');

        $this->login($apprenticeUser)->get(route('tasks.show', $task2))
            ->assertOk()
            ->assertSee('Sam Workplace Mentor')
            ->assertSee('Observed full safety check and drain plug torque.');

        $this->assertSame('Awaiting marking', $task2->fresh()->status);
    }
}
