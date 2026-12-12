<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\ElectronicReviewSigner;
use App\Models\Employer;
use App\Models\IndividualDeliveryPlan;
use App\Models\Programme;
use App\Models\ProgressReviewDraft;
use App\Models\SupportCapability;
use App\Models\SupportConcern;
use App\Models\SupportSharedAction71;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\ElectronicReviews;
use App\Support\EmployerActions;
use App\Support\EntryContext;
use App\Support\JourneyEvents;
use App\Support\SupportAccess;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class Patch055ConsolidatedFaultLogTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_rev01_review_status_aligns_and_explains_what_changed_while_preserving_signatures(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $checker = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now(), 'name' => 'Fictional Tutor']);
        $mentor = User::factory()->create(['role' => 'mentor', 'active' => true, 'email_verified_at' => now(), 'name' => 'Fictional Mentor']);
        $learner = User::factory()->create(['role' => 'apprentice', 'active' => true, 'email_verified_at' => now(), 'name' => 'Fictional Learner']);
        $employerUser = User::factory()->create(['role' => 'employer', 'active' => true, 'email_verified_at' => now(), 'name' => 'Fictional Employer Rep']);
        $employer = Employer::factory()->create(['name' => 'Fictional Garage']);
        $programme = Programme::where('standard_code', 'ST0499')->where('version', '1.3')->first()
            ?? Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3']);
        $apprentice = Apprentice::factory()->create([
            'reference' => 'P055-REV-001',
            'first_name' => 'Fictional',
            'last_name' => 'Learner',
            'programme_id' => $programme->id,
            'employer_id' => $employer->id,
            'tutor_id' => $tutor->id,
            'mentor_id' => $mentor->id,
            'user_id' => $learner->id,
            'start_date' => today()->subDays(40),
            'planned_end_date' => today()->addMonths(18),
        ]);

        $blocks = collect(range(0, 11))->map(fn ($n) => [
            'start' => $apprentice->start_date->copy()->addDays($n * 20)->toDateString(),
            'end' => $apprentice->start_date->copy()->addDays($n * 20 + 19)->toDateString(),
            'hours' => $n === 11 ? 0 : 10,
        ])->all();
        $url = '/apprentices/'.$apprentice->id.'/delivery-plan';
        $this->actingAs($admin)->post($url.'/calendar', ['version' => 0, 'blocks' => $blocks])->assertSessionHasNoErrors();
        $this->post($url.'/details', [
            'version' => 1, 'source_ref' => 'Fictional plan', 'ksb_ref' => 'Mapping',
            'qualifications_ref' => 'Quals', 'release_ref' => 'Release',
            'target_hours' => 110, 'basis' => 'Full training retained',
        ])->assertSessionHasNoErrors();
        $this->actingAs($checker)->post($url.'/approve', [
            'version' => 2, 'source_checked' => 1, 'hours_checked' => 1, 'curriculum_checked' => 1, 'release_checked' => 1,
        ])->assertSessionHasNoErrors();

        $grant = EmployerActions::grant($admin, $admin->auth_version, $apprentice, [
            'user_id' => $employerUser->id, 'version' => 0, 'identity_reference' => 'Verified rep',
        ]);
        $authority = ElectronicReviews::saveAuthority($admin, $admin->auth_version, $apprentice, $grant, [
            'version' => 0, 'authority_reference' => 'Authority ref', 'expires_on' => today()->addMonths(6)->toDateString(),
        ]);

        $this->actingAs($tutor)->post(route('reviews.store', $apprentice), ['fields' => [
            'format83' => 'simple83', 'reviewDate' => today()->subDay()->toDateString(),
            'trainingFrom' => today()->subDays(40)->toDateString(),
            'mentor' => $mentor->name, 'tutor' => $tutor->name, 'employerRep' => $employerUser->name,
            'method' => 'Face to face', 'attendance' => 'Present', 'judgement' => 'On track',
            'summary' => 'Discussion summary.', 'planChange' => 'No', 'newNeeds' => 'No',
            'safetyAnswer' => 'no', 'checked83' => 1,
        ]])->assertSessionHasNoErrors();
        $review = ProgressReviewDraft::where('apprentice_id', $apprentice->id)->firstOrFail();
        $this->actingAs($tutor)->post(route('reviews.ready', [$apprentice, $review]), ['version' => $review->version, 'confirmed' => 1])->assertSessionHasNoErrors();
        $review->refresh();

        $packet = ElectronicReviews::prepare($tutor, $tutor->auth_version, $review, [
            'version' => $review->version, 'authority_id' => $authority->id, 'expires_on' => today()->addDays(14)->toDateString(),
        ]);
        ElectronicReviews::release($tutor, $tutor->auth_version, $packet->fresh(), $packet->version);
        // Simulate a review fully signed before automatic completion existed (legacy "All signed").
        \Tests\Support\AuditFault::install('p055_hold', 'electronic_review_events', 'Fictional legacy hold', 'completed_at_third_signature');
        foreach ([$learner, $employerUser, $mentor] as $signerUser) {
            $slot = ElectronicReviewSigner::where('packet_id', $packet->id)->where('user_id', $signerUser->id)->firstOrFail();
            ElectronicReviews::respond($signerUser, $signerUser->auth_version, $packet->fresh(), [
                'version' => $slot->version, 'document_hash' => $packet->snapshot_hash,
                'typed_name' => $signerUser->name, 'current_password' => 'password',
                'confirmed' => true, 'decision' => 'Signed',
            ]);
        }

        // Before drift: progress review page shows aligned "Waiting for independent check (3 of 3 signed)"
        $this->actingAs($checker)
            ->get(route('reviews.edit', [$apprentice, $review]))
            ->assertOk()
            ->assertSee('Completion needs checking (3 of 3 signed)');

        // Trigger profile drift (change first_name so delivery plan stays valid) and verify both screens explain what changed while keeping 3/3 signatures
        $apprentice->first_name = 'UpdatedFictional';
        $apprentice->save();

        $this->actingAs($checker)
            ->get(route('reviews.edit', [$apprentice, $review]))
            ->assertOk()
            ->assertSee('Needs checking (3 of 3 signed)')
            ->assertSee('profile (programme, employer, start date or assigned staff) changed');

        $this->actingAs($checker)
            ->get(route('electronic-reviews.show', $packet))
            ->assertOk()
            ->assertSee('3 of 3 signed')
            ->assertSee('profile (programme, employer, start date or assigned staff) changed')
            ->assertSee('Original signatures are preserved');
    }

    public function test_time_teaching_group_labels_appear_across_edit_profile_and_group_next_steps(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $group = TutorGroup::factory()->create(['name' => 'Fictional Teaching Group 25', 'active' => true]);
        $apprentice = Apprentice::factory()->create(['reference' => 'P055-GRP-001', 'tutor_group_id' => $group->id]);

        $this->actingAs($admin)
            ->get(route('apprentices.edit', $apprentice))
            ->assertOk()
            ->assertSee('Teaching group')
            ->assertSee('Fictional Teaching Group 25');

        $this->actingAs($admin)
            ->get(route('apprentices.show', $apprentice))
            ->assertOk()
            ->assertSee('Change teaching group')
            ->assertDontSee('Create tutor group for this apprentice');

        $this->actingAs($admin)
            ->get(route('directories.show', ['groups', $group->id]))
            ->assertOk()
            ->assertSee('Assign to teaching group')
            ->assertDontSee('Assign tutor group on an apprentice');
    }

    public function test_questionnaire_timing_copy_uses_final_week_of_foundation_skills(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $apprentice = Apprentice::factory()->create();

        $this->actingAs($admin)
            ->get(route('questionnaires.index'))
            ->assertOk()
            ->assertSee('final week of Foundation Skills')
            ->assertDontSee('six weeks after');

        $this->actingAs($admin)
            ->get(route('surveys.index', $apprentice))
            ->assertOk()
            ->assertSee('final week of Foundation Skills')
            ->assertDontSee('six weeks after');
    }

    public function test_sr_retention_target_save_redirects_back_to_retention_context_for_retention_role(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $retentionUser = User::factory()->create(['role' => 'staff', 'active' => true, 'email_verified_at' => now()]);
        SupportCapability::create([
            'user_id' => $retentionUser->id,
            'duty' => 'retention',
            'scope' => 'all',
            'apprentice_ids' => [],
            'group_ids' => [],
            'updated_by' => $admin->id,
        ]);
        $apprentice = Apprentice::factory()->create(['reference' => 'P055-RET-260']);
        $concern = new SupportConcern([
            'apprentice_id' => $apprentice->id,
            'raised_by' => $retentionUser->id,
            'initial_note' => 'Fictional retention concern',
        ]);
        $concern->owner_id = $retentionUser->id;
        $concern->code = 'IM36';
        $concern->register_area = 'retention';
        $concern->status = 'Open';
        $concern->save();

        $response = $this->actingAs($retentionUser)
            ->post(route('support-register71.add-action'), [
                '_support_form' => route('support-register71.add-action'),
                'register_area' => 'retention',
                'target_type' => 'smart',
                'apprentice_id' => $apprentice->id,
                'support_concern_id' => $concern->id,
                'request_uuid' => (string) Str::uuid(),
                'summary' => 'Weekly attendance check-in',
                'measure' => 'Attends next 2 planned sessions',
                'owner_id' => $retentionUser->id,
                'due_date' => today()->addWeek()->toDateString(),
            ]);

        $response->assertRedirect(route('support.index', [$apprentice, 'register' => 'retention']).'#support-actions');
        $this->assertDatabaseCount('support_shared_actions71', 1);
        $this->actingAs($retentionUser)
            ->get(route('support.index', [$apprentice, 'register' => 'retention']))
            ->assertOk()
            ->assertSee('Weekly attendance check-in');
    }

    public function test_journey_includes_dated_employer_change_milestone_without_private_notes(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $learner = User::factory()->create(['role' => 'apprentice', 'active' => true, 'email_verified_at' => now()]);
        $employer = Employer::factory()->create(['name' => 'Fictional New Motors Ltd']);
        $apprentice = Apprentice::factory()->create([
            'reference' => 'P055-JRN-001',
            'user_id' => $learner->id,
            'employer_id' => $employer->id,
            'start_date' => today()->subMonths(3),
        ]);

        EntryContext::employment($admin, $apprentice, [
            'entry_employer_id' => $employer->id,
            'effective_on' => today()->subDays(10)->toDateString(),
            'reason' => 'PRIVATE-INTERNAL-REASON-DO-NOT-SHOW',
        ]);

        $events = JourneyEvents::for($apprentice);
        $employerEvents = array_values(array_filter($events, fn ($e) => $e['type'] === 'Employer change'));
        $this->assertCount(1, $employerEvents);
        $this->assertSame('Employer changed: Fictional New Motors Ltd', $employerEvents[0]['title']);

        foreach ([$admin, $learner] as $viewer) {
            $this->actingAs($viewer)
                ->get(route('journey.show', $apprentice))
                ->assertOk()
                ->assertSee('Employer change')
                ->assertSee('Employer changed: Fictional New Motors Ltd')
                ->assertDontSee('PRIVATE-INTERNAL-REASON-DO-NOT-SHOW')
                ->assertDontSee('employer changes and full individual-plan achievement are separate');
        }
    }

    public function test_reg_fs01_lesson_plan_heading_renders_code_once_and_keeps_v11_360_minutes(): void
    {
        $session = new \App\Models\TrainingSession(['state' => 'Planned']);
        $session->id = 1;

        $html = view('attendance.structured-training', [
            'plannedLessonPlan' => [
                'code' => 'FS01',
                'title' => 'FS01: Workshop Safety, Hazards, Housekeeping and Occupational Expectations',
                'summary' => 'Core workshop safety.',
                'eligible_minutes' => 360,
                'version' => '1.1',
            ],
            'sowCatalogue' => ['weeks' => [], 'key' => 'autocare'],
            'structuredTraining' => [],
            'sowDefault' => null,
            'sowMissingWarning' => null,
            'plannedOtherSubject' => null,
            'deliveryDraft' => [],
            'trainingOptions' => [],
            'session' => $session,
            'errors' => new \Illuminate\Support\ViewErrorBag,
            'locked' => false,
        ])->render();

        $this->assertStringContainsString('Planned lesson plan: FS01: Workshop Safety, Hazards, Housekeeping and Occupational Expectations', $html);
        $this->assertStringNotContainsString('FS01 — FS01:', $html);
        $this->assertStringContainsString('360 minutes', $html);
        $this->assertStringContainsString('Version 1.1', $html);
    }
}
