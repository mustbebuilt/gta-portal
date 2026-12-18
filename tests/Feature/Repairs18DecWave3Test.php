<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\Employer;
use App\Models\LearningBlockControl;
use App\Models\LearningTask;
use App\Models\Programme;
use App\Models\ProgrammeOutcome;
use App\Models\ProgressReviewDraft;
use App\Models\SignedReviewRecord;
use App\Models\User;
use App\Support\BlockReflection;
use App\Support\EmployerActions;
use App\Support\FunctionalSkillsStatus;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class Repairs18DecWave3Test extends TestCase
{
    use LazilyRefreshDatabase;

    private function signIn(User $user): self
    {
        return $this->actingAs($user)
            ->withSession(['auth_version' => (int) $user->auth_version]);
    }

    public function test_ca01_careers_worklist_for_apprentice_does_not_tell_them_to_record_a_discussion(): void
    {
        $learner = User::factory()->create(['role' => 'apprentice', 'active' => true]);
        Apprentice::factory()->create(['user_id' => $learner->id]);

        $this->signIn($learner)->get(route('careers.worklist'))
            ->assertOk()
            ->assertSee('Your Careers record')
            ->assertDontSee('To record a new discussion, search for the apprentice')
            ->assertDontSee('Apprentices in your scope');
    }

    public function test_view01_source_warnings_hidden_from_apprentices_but_visible_to_staff(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $learner = User::factory()->create(['role' => 'apprentice', 'active' => true]);
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'active' => true]);
        $apprentice = Apprentice::factory()->create(['programme_id' => $programme->id, 'user_id' => $learner->id]);

        LearningTask::factory()->create(['apprentice_id' => $apprentice->id, 'block' => 1, 'reference' => 'b1-t1', 'status' => 'Draft']);

        $this->signIn($learner)->get(route('learning.index', $apprentice))
            ->assertOk()
            ->assertDontSee('Existing Autocare KSB reconciliation');

        $this->signIn($admin)->get(route('learning.index', $apprentice))
            ->assertOk()
            ->assertSee('Existing Autocare KSB reconciliation');
    }

    public function test_view02_empty_action_plan_does_not_advise_clearing_filters_when_none_active(): void
    {
        $learner = User::factory()->create(['role' => 'apprentice', 'active' => true]);
        $apprentice = Apprentice::factory()->create(['user_id' => $learner->id]);

        $this->signIn($learner)->get(route('actions.index', $apprentice))
            ->assertOk()
            ->assertSee('No actions recorded yet')
            ->assertDontSee('Clear the filters to see other actions');
    }

    public function test_tut01_change_tutor_excludes_completed_signed_reviews_from_open_reviews_count(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $apprentice = Apprentice::factory()->create(['tutor_id' => $tutor->id]);

        $draft = ProgressReviewDraft::factory()->create([
            'apprentice_id' => $apprentice->id,
            'state' => 'Ready for signatures',
            'version' => 2,
        ]);
        SignedReviewRecord::create([
            'apprentice_id' => $apprentice->id,
            'progress_review_draft_id' => $draft->id,
            'review_version' => 2,
            'meeting_date' => '2026-12-09',
            'prepared_by' => $tutor->id,
            'checked_by' => $admin->id,
            'checked_at' => now(),
            'version' => 1,
            'file' => ['disk' => 'private', 'path' => 'signed/test.pdf', 'sha256' => str_repeat('a', 64), 'bytes' => 100, 'name' => 'test.pdf', 'mime' => 'application/pdf'],
            'snapshot' => ['test' => true],
            'snapshot_hash' => str_repeat('b', 64),
            'history' => [],
        ]);

        $res = $this->signIn($admin)->get(route('apprentices.change-tutor', $apprentice))->assertOk();
        $impact = $res->viewData('impact');
        $this->assertSame(0, $impact['open_reviews_count']);
    }

    public function test_emp01_completed_apprentice_is_excluded_from_new_employer_link_candidates(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $employer = Employer::factory()->create(['active' => true]);
        $completed = Apprentice::factory()->create(['reference' => 'FICT-EMP01-DONE']);
        ProgrammeOutcome::factory()->create([
            'apprentice_id' => $completed->id,
            'context' => ['status' => 'Completed', 'achievement' => 'Achieved', 'endDate' => '2026-11-20', 'sourceRef' => 'Fictional done'],
        ]);

        $this->signIn($admin)->get(route('employer68.show', ['link' => $employer->id, 'apprentice' => $completed->id]))
            ->assertNotFound();
    }

    public function test_fs01_unset_step6_with_no_qualification_records_does_not_fabricate_working_towards(): void
    {
        $apprentice = Apprentice::factory()->create();
        $status = FunctionalSkillsStatus::forApprentice($apprentice);

        $this->assertSame('needs_checking', $status['maths']['status_key']);
        $this->assertSame('needs_checking', $status['english']['status_key']);
    }

    public function test_task03_future_locked_block_5a_cannot_be_saved_and_5b_opens_on_due_date(): void
    {
        $learner = User::factory()->create(['role' => 'apprentice', 'active' => true]);
        $apprentice = Apprentice::factory()->create(['user_id' => $learner->id]);
        LearningBlockControl::create(['apprentice_id' => $apprentice->id, 'enabled' => true, 'exceptions' => [], 'history' => []]);

        LearningTask::factory()->create(['apprentice_id' => $apprentice->id, 'block' => 1, 'reference' => 'b1-t1', 'status' => 'Draft']);
        $b2t5 = LearningTask::factory()->create([
            'apprentice_id' => $apprentice->id,
            'block' => 2,
            'reference' => 'b2-t5',
            'status' => 'Draft',
            'version' => 1,
            'template' => [
                'kind' => 'impact',
                'sha256' => str_repeat('a', 64),
                'fields' => [
                    ['role' => 'apprentice', 'type' => 'score', 'key' => 'start_score_1', 'name' => 'start_score_1'],
                    ['role' => 'apprentice', 'type' => 'text', 'key' => 'end_new_capability', 'name' => 'end_new_capability'],
                ],
            ],
        ]);

        // Locked future block 5A POST is rejected
        $this->signIn($learner)->post(route('tasks.reflection-start', $b2t5), [
            'version' => 1,
            'answers' => ['start_score_1' => '3'],
        ])->assertSessionHasErrors('reflection');

        // 5B opens ON its block end date (today === $end)
        $this->assertTrue(BlockReflection::endIsOpen($b2t5, today()->toDateString()));
        $this->assertFalse(BlockReflection::endIsOpen($b2t5, today()->addDay()->toDateString()));
    }

    public function test_ment01_blank_jobcard_hides_verification_cta_and_directory_state_surfaces_active_other_grant(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $employer = Employer::factory()->create(['active' => true, 'contact_email' => 'unmatched-dir@example.test']);
        $employerUser = User::factory()->create(['role' => 'employer', 'active' => true, 'email' => 'named-grant@example.test']);
        $apprentice = Apprentice::factory()->create(['tutor_id' => $tutor->id, 'employer_id' => $employer->id, 'employer' => $employer->name]);

        EmployerActions::grant($admin, (int) $admin->auth_version, $apprentice, [
            'user_id' => $employerUser->id,
            'version' => 0,
            'identity_reference' => 'Copper Birch named grant check',
        ]);

        // Directory state surfaces the active grant instead of claiming no employer account exists
        $dirState = EmployerActions::directoryState($apprentice, $employer);
        $this->assertSame('assigned_other', $dirState['state']);
        $this->assertStringContainsString('Active verified employer portal grant exists', $dirState['label']);

        // Blank Draft jobcard does NOT offer premature "Request workplace mentor verification" CTA
        $blankJobcard = LearningTask::factory()->create([
            'apprentice_id' => $apprentice->id,
            'block' => 1,
            'reference' => 'b1-t4',
            'status' => 'Draft',
            'answers' => [],
            'submissions' => [],
            'template' => ['kind' => 'jobcard', 'filename' => 'jc.pdf', 'version' => '1', 'fields' => []],
        ]);
        $this->signIn($tutor)->get(route('tasks.show', $blankJobcard))
            ->assertOk()
            ->assertDontSee('Request workplace mentor verification')
            ->assertSee('Apprentice work must be saved or submitted before requesting workplace mentor verification.');
    }
}
