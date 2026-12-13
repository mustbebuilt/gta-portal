<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\Employer;
use App\Models\IndividualDeliveryPlan;
use App\Models\Programme;
use App\Models\ProgrammeOutcome;
use App\Models\ProgressReviewDraft;
use App\Models\SignedReviewRecord;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\DeliveryPlan;
use App\Support\EmployerActions;
use App\Support\ReviewAppointments;
use App\Support\ReviewMeetingFollowup;
use App\Support\ReviewedImports;
use App\Support\SignedReviews;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesOperationalPlan;
use Tests\TestCase;

class Patch08Wave3FindingsTest extends TestCase
{
    use CreatesOperationalPlan, LazilyRefreshDatabase;

    private function login(User $u): static
    {
        return $this->actingAs($u)->withSession(['auth_version' => $u->auth_version]);
    }

    public function test_f08_reconciles_provisional_first_review_reference_and_completed_due_date_across_views(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $learner = User::factory()->create(['role' => 'apprentice', 'active' => true, 'email_verified_at' => now()]);
        $empUser = User::factory()->create(['role' => 'employer', 'active' => true, 'email_verified_at' => now()]);
        $employer = Employer::factory()->create(['reference' => 'EMP-F08']);
        $programme = Programme::factory()->create();
        $group = TutorGroup::factory()->create(['programme_id' => $programme->id, 'tutor_id' => $tutor->id]);

        $apprentice = Apprentice::factory()->create([
            'reference' => 'FICT-F08-01',
            'user_id' => $learner->id,
            'email' => $learner->email,
            'employer_id' => $employer->id,
            'employer' => $employer->name,
            'programme_id' => $programme->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutor->id,
            'start_date' => '2026-12-08',
        ]);
        $grant = EmployerActions::grant($admin, $admin->auth_version, $apprentice, [
            'user_id' => $empUser->id,
            'version' => 0,
            'identity_reference' => 'Fictional workplace check F08',
        ]);

        $appointment = ReviewAppointments::save($admin, $admin->auth_version, $apprentice, null, 0, (string) Str::uuid(), [
            'grant_id' => $grant->id,
            'host_id' => $tutor->id,
            'date' => today()->addDays(5)->toDateString(),
            'start' => '10:00',
            'end' => '11:00',
            'mode' => 'Training centre',
            'place' => 'Room F08',
        ]);
        ReviewAppointments::publish($admin, $admin->auth_version, $appointment, $appointment->version);
        $appointment->refresh();

        // Provisional first-review reference (start 2026-12-08 + 70 days = 2027-02-16) must be explicitly labelled provisional
        $apptResponse = $this->login($tutor)->get(route('review-appointments.show', $appointment))->assertOk();
        $apptResponse->assertDontSee('Current formal review due reference: 2027-02-16.');
        $apptResponse->assertSee('Provisional first-review reference');
        $apptResponse->assertSee('2027-02-16');

        // Completed review meeting on 2026-12-09 must move formal due date to 2027-02-17 consistently
        $draft = ProgressReviewDraft::create([
            'apprentice_id' => $apprentice->id,
            'author_id' => $tutor->id,
            'state' => 'Signed',
            'version' => 1,
            'fields' => ['reviewDate' => '2026-12-09'],
            'source_snapshot' => [],
        ]);
        $fileHash = hash('sha256', 'f08');
        $snapshot = [
            'origin' => 'paper',
            'apprentice_id' => $apprentice->id,
            'review_id' => $draft->id,
            'review_version' => 1,
            'file_sha256' => $fileHash,
            'fields' => ['reviewDate' => '2026-12-09'],
        ];
        SignedReviewRecord::create([
            'apprentice_id' => $apprentice->id,
            'progress_review_draft_id' => $draft->id,
            'review_version' => 1,
            'meeting_date' => '2026-12-09',
            'snapshot' => $snapshot,
            'snapshot_hash' => ReviewedImports::hash($snapshot),
            'file' => ['disk' => 'local', 'path' => 'private/f08.pdf', 'name' => 'f08.pdf', 'mime' => 'application/pdf', 'size' => 10, 'sha256' => $fileHash],
            'prepared_by' => $tutor->id,
            'checked_by' => null,
            'checked_at' => now(),
            'history' => [],
        ]);

        $this->assertSame('2027-02-17', SignedReviews::cycle($apprentice->fresh())['next_due']);
        $this->login($tutor)->get(route('apprentices.show', $apprentice))->assertOk()->assertSee('2027-02-17');
        $this->login($tutor)->get(route('review-appointments.show', $appointment))->assertOk()->assertSee('2027-02-17');
    }

    public function test_f09_appointment_view_renders_cleanly_without_literal_blade_directives_across_states(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $learner = User::factory()->create(['role' => 'apprentice', 'active' => true, 'email_verified_at' => now()]);
        $empUser = User::factory()->create(['role' => 'employer', 'active' => true, 'email_verified_at' => now()]);
        $employer = Employer::factory()->create(['reference' => 'EMP-F09']);
        $programme = Programme::factory()->create();
        $apprentice = Apprentice::factory()->create([
            'reference' => 'FICT-F09-01',
            'user_id' => $learner->id,
            'email' => $learner->email,
            'employer_id' => $employer->id,
            'programme_id' => $programme->id,
            'tutor_id' => $tutor->id,
        ]);
        $grant = EmployerActions::grant($admin, $admin->auth_version, $apprentice, [
            'user_id' => $empUser->id,
            'version' => 0,
            'identity_reference' => 'Fictional workplace check F09',
        ]);
        $details = [
            'grant_id' => $grant->id,
            'host_id' => $tutor->id,
            'date' => today()->addDays(4)->toDateString(),
            'start' => '10:00',
            'end' => '11:00',
            'mode' => 'Training centre',
            'place' => 'Room F09',
        ];

        // 1) Draft
        $p = ReviewAppointments::save($admin, $admin->auth_version, $apprentice, null, 0, (string) Str::uuid(), $details);
        $this->login($admin)->get(route('review-appointments.show', $p))->assertOk()->assertDontSee('@endif', false);

        // 2) Published
        ReviewAppointments::publish($admin, $admin->auth_version, $p, $p->version);
        $p->refresh();
        $this->login($admin)->get(route('review-appointments.show', $p))->assertOk()->assertDontSee('@endif', false);

        // 3) Amended
        $amended = array_replace($details, ['start' => '11:00', 'end' => '12:00']);
        $p = ReviewAppointments::save($admin, $admin->auth_version, $apprentice, $p, $p->version, (string) Str::uuid(), $amended);
        $this->login($admin)->get(route('review-appointments.show', $p))->assertOk()->assertDontSee('@endif', false);

        // 4) Cancelled
        ReviewAppointments::publish($admin, $admin->auth_version, $p, $p->version);
        $p->refresh();
        ReviewAppointments::cancel($admin, $admin->auth_version, $p, $p->version, 'Fictional cancellation test');
        $this->login($admin)->get(route('review-appointments.show', $p->fresh()))->assertOk()->assertDontSee('@endif', false);
    }

    public function test_f10_programme_alert_in_needs_attention_routes_to_programme_record_not_new_review(): void
    {
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $programme = Programme::factory()->create();
        $group = TutorGroup::factory()->create(['programme_id' => $programme->id, 'tutor_id' => $tutor->id]);

        $withProgramme = Apprentice::factory()->create([
            'reference' => 'FICT-F10-01',
            'programme_id' => $programme->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutor->id,
        ]);
        // Unknown / unsourced programme status triggers 'programme' alert in StaffAttention
        ProgrammeOutcome::create([
            'apprentice_id' => $withProgramme->id,
            'created_by' => $tutor->id,
            'outcome' => 'Active',
            'outcome_date' => today(),
            'context' => ['status' => 'Unknown', 'sourceRef' => null],
            'version' => 1,
        ]);

        $response = $this->login($tutor)->get(route('attention.index', ['reason' => 'programme']))->assertOk();
        $response->assertSee('Open programme record');
        $response->assertDontSee(route('reviews.create', $withProgramme), false);
        $response->assertSee(route('apprentices.close-down', $withProgramme), false);

        // Following destination must preserve filtered return link and create zero review drafts
        $this->login($tutor)->get(route('apprentices.close-down', [
            'apprentice' => $withProgramme,
            'return' => route('attention.index', ['reason' => 'programme']),
        ]))->assertOk()->assertSee('Needs attention');
        $this->assertDatabaseCount('progress_review_drafts', 0);
    }

    public function test_f15_incomplete_review_prepare_shows_plain_language_guidance_and_direct_links(): void
    {
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $programme = Programme::factory()->create();
        $group = TutorGroup::factory()->create(['programme_id' => $programme->id, 'tutor_id' => $tutor->id]);
        $apprentice = Apprentice::factory()->create([
            'reference' => 'FICT-F15-01',
            'programme_id' => $programme->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutor->id,
            'start_date' => '2026-10-01',
        ]);

        // Attempt prepare without a confirmed delivery plan and without checking declaration
        $fields = [
            'format83' => 'simple83',
            'reviewDate' => today()->toDateString(),
            'trainingFrom' => today()->subDays(30)->toDateString(),
            'employerRep' => 'Fictional Employer Rep',
            'mentor' => 'Fictional Mentor',
            'method' => 'Face to face',
            'attendance' => 'Present',
            'judgement' => 'On track',
            'planChange' => 'No',
            'summary' => 'Fictional F15 review summary.',
            'safetyAnswer' => 'no',
            'checked83' => 0,
        ];

        $this->login($tutor)->from(route('reviews.create', $apprentice))->post('/apprentices/'.$apprentice->id.'/reviews', [
            'fields' => $fields,
            'after_save' => 'prepare',
        ])->assertRedirect(route('reviews.create', $apprentice))
            ->assertSessionHasErrors(['prepare_plan_hash', 'prepare_confirmed']);

        $followed = $this->login($tutor)->followingRedirects()->from(route('reviews.create', $apprentice))->post('/apprentices/'.$apprentice->id.'/reviews', [
            'fields' => $fields,
            'after_save' => 'prepare',
        ])->assertOk();

        $followed->assertDontSee('prepare plan hash');
        $followed->assertDontSee('prepare confirmed');
        $followed->assertSee('approved delivery plan');
        $followed->assertSee('declaration');
        $followed->assertSee(route('delivery.show', $apprentice), false);
        $this->assertDatabaseCount('progress_review_drafts', 0);
    }
}
