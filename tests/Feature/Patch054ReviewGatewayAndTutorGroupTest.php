<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\AttendanceMark;
use App\Models\ElectronicReviewSigner;
use App\Models\Employer;
use App\Models\IndividualDeliveryPlan;
use App\Models\Programme;
use App\Models\ProgrammeOutcome;
use App\Models\ProgressReviewDraft;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Models\User;
use App\Notifications\AccountOnboardingLink;
use App\Support\ElectronicReviews;
use App\Support\EmployerActions;
use App\Support\GatewayReadiness;
use App\Support\PortalPrivacy;
use App\Support\PrivateEvidence;
use App\Support\ReviewAutomation;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class Patch054ReviewGatewayAndTutorGroupTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function reviewFixture(): array
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $checker = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now(), 'name' => 'Fictional Tutor']);
        $mentor = User::factory()->create(['role' => 'mentor', 'active' => true, 'email_verified_at' => now(), 'name' => 'Fictional Mentor']);
        $learner = User::factory()->create(['role' => 'apprentice', 'active' => true, 'email_verified_at' => now(), 'name' => 'Fictional Learner']);
        $employerUser = User::factory()->create(['role' => 'employer', 'active' => true, 'email_verified_at' => now(), 'name' => 'Fictional Employer Rep']);

        $employer = Employer::factory()->create(['name' => 'Fictional Workshop Ltd']);
        $programme = Programme::where('standard_code', 'ST0499')->where('version', '1.3')->first()
            ?? Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3']);
        $group = TutorGroup::factory()->create(['name' => 'Fictional Group Alpha', 'programme_id' => $programme->id, 'tutor_id' => $tutor->id]);

        $apprentice = Apprentice::factory()->create([
            'reference' => 'P054-REV-'.bin2hex(random_bytes(3)),
            'first_name' => 'Fictional',
            'last_name' => 'Learner',
            'programme_id' => $programme->id,
            'employer_id' => $employer->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutor->id,
            'mentor_id' => $mentor->id,
            'user_id' => $learner->id,
            'start_date' => today()->subDays(30),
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
            'version' => 1, 'source_ref' => 'Fictional source plan', 'ksb_ref' => 'Fictional mapping',
            'qualifications_ref' => 'Fictional requirements', 'release_ref' => 'Fictional release',
            'target_hours' => 110, 'basis' => 'Full training retained',
        ])->assertSessionHasNoErrors();
        $this->actingAs($checker)->post($url.'/approve', [
            'version' => 2, 'source_checked' => 1, 'hours_checked' => 1, 'curriculum_checked' => 1, 'release_checked' => 1,
        ])->assertSessionHasNoErrors();
        IndividualDeliveryPlan::where('apprentice_id', $apprentice->id)->firstOrFail();

        // One recorded 45-minute session (matching Alex's one-session case)
        $session = TrainingSession::create([
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'name' => 'Fictional 45-minute session',
            'session_date' => today()->subDays(5)->toDateString(),
            'start_time' => '09:00',
            'end_time' => '09:45',
            'planned_learning' => 'Safety induction',
            'breaks' => [],
            'members' => [$apprentice->id],
            'state' => 'Ended',
        ]);
        AttendanceMark::create([
            'training_session_id' => $session->id,
            'apprentice_id' => $apprentice->id,
            'code' => 'O',
            'recorded_by' => $tutor->id,
        ]);

        $grant = EmployerActions::grant($admin, $admin->auth_version, $apprentice, [
            'user_id' => $employerUser->id,
            'version' => 0,
            'identity_reference' => 'Verified fictional employer rep',
        ]);
        $authority = ElectronicReviews::saveAuthority($admin, $admin->auth_version, $apprentice, $grant, [
            'version' => 0,
            'authority_reference' => 'Verified signing authority',
            'expires_on' => today()->addMonths(6)->toDateString(),
        ]);

        $fields = [
            'format83' => 'simple83',
            'reviewDate' => today()->subDay()->toDateString(),
            'trainingFrom' => today()->subDays(30)->toDateString(),
            'mentor' => $mentor->name,
            'tutor' => $tutor->name,
            'employerRep' => $employerUser->name,
            'method' => 'Face to face',
            'attendance' => 'Present',
            'judgement' => 'On track',
            'summary' => 'One-session review discussion.',
            'planChange' => 'No',
            'newNeeds' => 'No',
            'safetyAnswer' => 'no',
            'checked83' => 1,
        ];

        $this->actingAs($tutor)
            ->post(route('reviews.store', $apprentice), ['fields' => $fields])
            ->assertSessionHasNoErrors();
        $review = ProgressReviewDraft::where('apprentice_id', $apprentice->id)->firstOrFail();
        $this->actingAs($tutor)
            ->post(route('reviews.ready', [$apprentice, $review]), ['version' => $review->version, 'confirmed' => 1])
            ->assertSessionHasNoErrors();
        $review->refresh();

        $packet = ElectronicReviews::prepare($tutor, $tutor->auth_version, $review, [
            'version' => $review->version,
            'authority_id' => $authority->id,
            'expires_on' => today()->addDays(14)->toDateString(),
        ]);
        ElectronicReviews::release($tutor, $tutor->auth_version, $packet->fresh(), $packet->version);

        foreach ([$learner, $employerUser, $mentor] as $signerUser) {
            $slot = ElectronicReviewSigner::where('packet_id', $packet->id)->where('user_id', $signerUser->id)->firstOrFail();
            ElectronicReviews::respond($signerUser, $signerUser->auth_version, $packet->fresh(), [
                'version' => $slot->version,
                'document_hash' => $packet->snapshot_hash,
                'typed_name' => $signerUser->name,
                'current_password' => 'password',
                'confirmed' => true,
                'decision' => 'Signed',
            ]);
        }

        return compact('admin', 'checker', 'tutor', 'mentor', 'learner', 'employerUser', 'programme', 'employer', 'group', 'apprentice', 'review', 'packet');
    }

    public function test_rev01_one_session_review_confirms_retains_single_pdf_and_blocks_duplicate_retry(): void
    {
        $f = $this->reviewFixture();
        $packet = $f['packet']->fresh();
        $this->assertSame('All signed', $packet->state);

        $record = ElectronicReviews::confirm($f['checker'], $f['checker']->auth_version, $packet, $packet->version, 'Independent check passed');
        $packet->refresh();

        $this->assertSame('Checked', $packet->state);
        $this->assertTrue(ElectronicReviews::recordIntact($packet, $record));
        $this->assertTrue(PrivateEvidence::exists($record->file));
        $this->assertDatabaseCount('signed_review_records', 1);
        $this->assertDatabaseHas('signed_review_events', [
            'signed_review_record_id' => $record->id,
            'event' => 'electronic_signatures_confirmed',
        ]);

        try {
            ElectronicReviews::confirm($f['checker'], $f['checker']->auth_version, $packet, $packet->version - 1, 'Duplicate retry');
            $this->fail('Expected ValidationException on stale retry.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('signed_review_records', 1);
        }
    }

    public function test_rev01_storage_failure_preserves_signatures_and_gives_clear_message(): void
    {
        $f = $this->reviewFixture();
        $packet = $f['packet']->fresh();

        config(['evidence.disk' => 'unconfigured_disk']);

        try {
            ElectronicReviews::confirm($f['checker'], $f['checker']->auth_version, $packet, $packet->version, 'Check with broken storage');
            $this->fail('Expected ValidationException when PDF storage fails.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('All three signatures remain intact', $e->errors()['version'][0]);
        }

        $packet->refresh();
        $this->assertSame('All signed', $packet->state);
        $this->assertSame(3, ElectronicReviewSigner::where('packet_id', $packet->id)->where('state', 'Signed')->count());
        $this->assertDatabaseCount('signed_review_records', 0);
    }

    public function test_rev01_training_from_default_never_precedes_apprentice_start_date(): void
    {
        $apprentice = Apprentice::factory()->create([
            'reference' => 'P054-DATE-001',
            'start_date' => '2026-12-01',
        ]);

        $defaults = ReviewAutomation::defaults($apprentice);
        $this->assertSame('2026-12-01', $defaults['trainingFrom']);
    }

    public function test_end01_gateway_button_aligns_with_approval_eligibility_and_explains_blockers(): void
    {
        $admin1 = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $admin2 = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $programme = Programme::factory()->create(['name' => 'Fictional Paint', 'standard_code' => 'ST0403', 'version' => '1.3', 'active' => true]);
        $employer = Employer::factory()->create(['name' => 'Fictional Paintshop', 'active' => true]);
        $apprentice = Apprentice::factory()->create([
            'reference' => 'P054-GW-001',
            'programme_id' => $programme->id,
            'employer_id' => $employer->id,
            'start_date' => today()->subMonths(12),
            'planned_end_date' => today()->addMonths(6),
        ]);

        $criteria = [];
        foreach (array_keys(GatewayReadiness::CATEGORIES) as $cat) {
            $criteria[] = ['category' => $cat, 'label' => 'Fictional '.$cat.' criterion', 'kind' => 'manual'];
        }

        // Admin 1 prepares Draft v1 WITHOUT Active ProgrammeOutcome status/sourceRef
        $draft = GatewayReadiness::prepare($admin1, $admin1->auth_version, $apprentice, [
            'cohort' => '2026 Fictional Paint',
            'source_reference' => 'ST0403 v1.3',
            'criteria' => $criteria,
        ]);

        // Author Admin 1 sees Withdraw only + dual-control explanation
        $this->actingAs($admin1)
            ->get(route('gateway.show', $apprentice))
            ->assertOk()
            ->assertDontSee('Approve applicability and criteria')
            ->assertSee('You prepared this draft. A different Admin or CEO must check and approve it (dual control).');

        // Second Admin 2 does NOT see Approve option while Active status/sourceRef is missing, and sees exact reason
        $this->actingAs($admin2)
            ->get(route('gateway.show', $apprentice))
            ->assertOk()
            ->assertDontSee('Approve applicability and criteria')
            ->assertSee('Active programme status with a source reference must be recorded in Outcome and reporting context');

        // Direct POST by Admin 2 is rejected with the same specific reason and draft remains intact
        $this->actingAs($admin2)
            ->post(route('gateway.change', $draft), [
                'version' => $draft->version,
                'state' => 'Approved',
                'note' => 'Attempting before active status',
                'confirmed' => 1,
            ])
            ->assertSessionHasErrors('gateway');
        $this->assertSame('Draft', $draft->fresh()->state);

        // Now record Active ProgrammeOutcome + sourceRef and prepare a fresh draft
        ProgrammeOutcome::create([
            'apprentice_id' => $apprentice->id,
            'context' => ['status' => 'Active', 'sourceRef' => 'ILR Active Confirmed'],
            'version' => 1,
        ]);
        $freshDraft = GatewayReadiness::prepare($admin1, $admin1->auth_version, $apprentice, [
            'cohort' => '2026 Fictional Paint',
            'source_reference' => 'ST0403 v1.3',
            'criteria' => $criteria,
        ]);

        // Second Admin 2 now sees Approve option and approval succeeds cleanly
        $this->actingAs($admin2)
            ->get(route('gateway.show', $apprentice))
            ->assertOk()
            ->assertSee('Approve applicability and criteria');

        $this->actingAs($admin2)
            ->post(route('gateway.change', $freshDraft), [
                'version' => $freshDraft->version,
                'state' => 'Approved',
                'note' => 'Verified against ST0403 v1.3',
                'confirmed' => 1,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('Approved', $freshDraft->fresh()->state);
    }

    public function test_time_reg_edit_apprentice_renders_readable_tutor_group_selector_and_persists(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $group = TutorGroup::factory()->create(['name' => 'Fictional Autocare Group B', 'active' => true]);
        $apprentice = Apprentice::factory()->create([
            'reference' => 'P054-GRP-001',
            'start_date' => today()->subDays(10),
        ]);

        $this->actingAs($admin)
            ->get(route('apprentices.edit', $apprentice))
            ->assertOk()
            ->assertDontSee("@include('apprentices.linked-field'", false)
            ->assertSee('id="tutor_group_id"', false)
            ->assertSee('Fictional Autocare Group B');

        $this->actingAs($admin)
            ->put(route('apprentices.update', $apprentice), [
                'version' => $apprentice->version,
                'reference' => $apprentice->reference,
                'first_name' => $apprentice->first_name,
                'last_name' => $apprentice->last_name,
                'tutor_group_id' => $group->id,
                'alert_revision' => $apprentice->alert_revision ?? 0,
            ])
            ->assertRedirect(route('apprentices.show', $apprentice))
            ->assertSessionHasNoErrors();

        $this->assertSame($group->id, $apprentice->fresh()->tutor_group_id);
    }

    public function test_invitations_use_gta_portal_header_and_agreed_sign_off(): void
    {
        $user = User::factory()->create(['role' => 'apprentice', 'active' => true]);

        foreach (['learner_invite', 'invite', 'employer_invite'] as $purpose) {
            $mail = (new AccountOnboardingLink($purpose, 'https://gta-portal.example/invite/token'))->toMail($user);
            $html = (string) $mail->render();

            $this->assertStringContainsString('GTA Portal', $html);
            $this->assertStringContainsString('Kind regards,', $html);
            $this->assertStringContainsString('The GTA Portal Team', $html);
            $this->assertStringContainsString('https://gta-portal.example/invite/token', $html);
            $this->assertStringContainsString(PortalPrivacy::STATEMENT_URL, $html);
        }
    }
}
