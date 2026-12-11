<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\Employer;
use App\Models\Programme;
use App\Models\ProgressReviewDraft as Review;
use App\Models\User;
use App\Support\ElectronicReviews as E;
use App\Support\EmployerActions;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Review5SigningReadinessTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function fixture(bool $withAuthority, ?string $employerRepName = null): array
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin']);
        $checker = User::factory()->create(['role' => 'ceo']);
        $tutor = User::factory()->create(['role' => 'tutor']);
        $mentor = User::factory()->create(['role' => 'mentor', 'name' => 'Fictional Progress Mentor']);
        $learner = User::factory()->create(['role' => 'apprentice', 'name' => 'Fictional Apprentice']);
        $employer = User::factory()->create(['role' => 'employer', 'name' => 'Fictional Review Mentor']);
        $e = Employer::factory()->create(['name' => 'Fictional Signing Employer']);
        $programme = Programme::where('standard_code', 'ST0499')->where('version', '1.3')->first()
            ?? Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3']);
        $a = Apprentice::factory()->create(['first_name' => 'Fictional', 'last_name' => 'Apprentice', 'reference' => 'R5-'.bin2hex(random_bytes(4)), 'employer_id' => $e->id, 'programme_id' => $programme->id, 'user_id' => $learner->id, 'mentor_id' => $mentor->id, 'tutor_id' => $tutor->id, 'start_date' => today()->subDays(200)]);
        $blocks = collect(range(0, 11))->map(fn ($n) => ['start' => $a->start_date->copy()->addDays($n * 20)->toDateString(), 'end' => $a->start_date->copy()->addDays($n * 20 + 19)->toDateString(), 'hours' => $n === 11 ? 0 : 10])->all();
        $url = '/apprentices/'.$a->id.'/delivery-plan';
        $this->actingAs($admin)->post($url.'/calendar', ['version' => 0, 'blocks' => $blocks])->assertSessionHasNoErrors();
        $this->post($url.'/details', ['version' => 1, 'source_ref' => 'Fictional source plan', 'ksb_ref' => 'Fictional mapping', 'qualifications_ref' => 'Fictional requirements', 'release_ref' => 'Fictional release', 'target_hours' => 110, 'basis' => 'Full training retained'])->assertSessionHasNoErrors();
        $this->actingAs($checker)->post($url.'/approve', ['version' => 2])->assertSessionHasNoErrors();
        $grant = EmployerActions::grant($admin, $admin->auth_version, $a, ['user_id' => $employer->id, 'version' => 0, 'identity_reference' => 'Fictional named account checks']);
        $authority = $withAuthority
            ? E::saveAuthority($admin, $admin->auth_version, $a, $grant, ['version' => 0, 'authority_reference' => 'FICTIONAL-AUTHORITY', 'expires_on' => today()->addDays(90)->toDateString()])
            : null;
        $fields = ['reviewDate' => today()->subDays(10)->toDateString(), 'trainingFrom' => today()->subDays(80)->toDateString(), 'mentor' => $mentor->name, 'tutor' => $tutor->name, 'employerRep' => $employerRepName ?? $employer->name, 'method' => 'Face to face', 'attendance' => 'Present', 'judgement' => 'On track', 'learning' => 'Fictional recorded training', 'progressDiscussion' => 'Progress checked against sources', 'previousCheck' => 'Existing action plan checked', 'previousNotes' => 'Recorded previous targets checked', 'planChange' => 'No', 'planChangeNotes' => 'No change agreed', 'newNeeds' => 'No', 'sharedSupport' => 'PRIVATE-SUPPORT-NEVER-SHARE', 'summary' => 'Fictional three-way discussion', 'absence' => 'Not applicable', 'trainingChecked' => 1, 'targetsAgreed' => 1, 'providerPrepared' => 1, 'safetyAnswer' => 'no'];
        $this->actingAs($tutor)->post('/apprentices/'.$a->id.'/reviews', ['fields' => $fields])->assertSessionHasNoErrors();
        $review = Review::where('apprentice_id', $a->id)->firstOrFail();
        $this->post('/apprentices/'.$a->id.'/reviews/'.$review->id.'/ready', ['version' => 1, 'confirmed' => 1])->assertSessionHasNoErrors();

        return compact('a', 'admin', 'checker', 'tutor', 'mentor', 'learner', 'employer', 'grant', 'authority') + ['review' => $review->fresh()];
    }

    public function test_tutor_sees_that_verified_employer_access_is_not_signing_authority_and_who_records_it(): void
    {
        $f = $this->fixture(false);

        $this->actingAs($f['tutor'])->get(route('electronic-reviews.prepare-form', $f['review']))
            ->assertOk()
            ->assertSee('Before electronic signing')
            ->assertSee('The Tutor prepares the review but does not sign it.')
            ->assertSee('Verified employer access is not the same as signing authority.')
            ->assertSee('Fictional Review Mentor · Verified employer access · No signing authority recorded')
            ->assertSee('An Administrator or CEO records employer signing authority')
            ->assertDontSee('Record employer signing authority</a>', false)
            ->assertSee('Electronic signing requires a current verified employer representative.');

        $this->actingAs($f['admin'])->get(route('electronic-reviews.prepare-form', $f['review']))
            ->assertOk()
            ->assertSee(route('review-authority.index', $f['a']));
    }

    public function test_recording_signing_authority_unblocks_preparation_without_changing_the_frozen_review(): void
    {
        $f = $this->fixture(false);
        $before = $f['review']->only('version', 'state', 'fields', 'source_snapshot');

        $this->actingAs($f['admin'])->post(route('review-authority.save', $f['a']), [
            'grant_id' => $f['grant']->id, 'version' => 0, 'authority_reference' => 'Fictional signed authority letter',
            'expires_on' => today()->addDays(60)->toDateString(), 'authority_checked' => 1,
        ])->assertSessionHasNoErrors();

        $readiness = E::signingReadiness($f['review']->fresh(), $f['a']->fresh());
        $this->assertTrue($readiness['ready'], json_encode($readiness['checks']));
        $this->assertSame($before, $f['review']->fresh()->only('version', 'state', 'fields', 'source_snapshot'));

        $this->actingAs($f['tutor'])->get(route('electronic-reviews.prepare-form', $f['review']))
            ->assertOk()
            ->assertSee('Prepare private preview')
            ->assertDontSee('Electronic signing requires a current verified employer representative.');
    }

    public function test_reverified_employer_access_marks_old_authority_as_needing_reverification(): void
    {
        $f = $this->fixture(true);
        EmployerActions::grant($f['admin'], $f['admin']->auth_version, $f['a'], ['user_id' => $f['employer']->id, 'version' => $f['grant']->version, 'identity_reference' => 'Re-checked after employer change']);

        $status = E::authorityStatus($f['authority']->fresh(), $f['a']->fresh());
        $this->assertFalse($status['ok']);
        $this->assertStringContainsString('Needs re-verifying', $status['label']);

        $this->actingAs($f['admin'])->get(route('review-authority.index', $f['a']))
            ->assertOk()->assertSee('Needs re-verifying');
        $this->actingAs($f['tutor'])->get(route('electronic-reviews.prepare-form', $f['review']))
            ->assertOk()->assertSee('Needs re-verifying');
    }

    public function test_frozen_employer_name_mismatch_is_explained(): void
    {
        $f = $this->fixture(true, 'Different Fictional Person');

        $readiness = E::signingReadiness($f['review'], $f['a']);
        $this->assertFalse($readiness['checks']['employer']['ok']);
        $this->assertStringContainsString('"Different Fictional Person"', $readiness['checks']['employer']['detail']);
        $this->assertStringContainsString('Fictional Review Mentor', $readiness['checks']['employer']['detail']);
    }

    public function test_unlinked_employer_cannot_view_or_sign_a_released_packet(): void
    {
        $f = $this->fixture(true);
        $packet = E::prepare($f['tutor'], $f['tutor']->auth_version, $f['review'], ['version' => $f['review']->version, 'authority_id' => $f['authority']->id, 'expires_on' => today()->addDays(10)->toDateString()]);
        E::release($f['tutor'], $f['tutor']->auth_version, $packet, $packet->version);
        $outsider = User::factory()->create(['role' => 'employer', 'name' => 'Unlinked Fictional Employer']);

        $this->actingAs($outsider)->get(route('electronic-reviews.show', $packet))->assertForbidden();
        $this->assertSame(['apprentice', 'employer', 'mentor'], $packet->signers()->orderBy('role')->pluck('role')->all());
        $this->assertNotContains($f['tutor']->id, $packet->signers()->pluck('user_id')->all());
    }
}
