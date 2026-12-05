<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\PortalTermsDecision;
use App\Models\User;
use App\Notifications\AccountOnboardingLink;
use App\Notifications\PortalWorkPrompt;
use App\Support\PortalPrivacy;
use App\Support\PortalTerms;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class Pack134GoLiveAndTermsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function signIn(User $user): self
    {
        return $this->actingAs($user)->withSession(['auth_version' => $user->auth_version]);
    }

    public function test_public_login_privacy_and_terms_expose_exact_gta_privacy_statement_without_login(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee(PortalPrivacy::STATEMENT_LABEL)
            ->assertSee(PortalPrivacy::STATEMENT_URL, false)
            ->assertSee('/terms');

        $this->get('/privacy-information')
            ->assertOk()
            ->assertSee(PortalPrivacy::STATEMENT_LABEL)
            ->assertSee(PortalPrivacy::STATEMENT_URL, false);

        $this->get('/terms')
            ->assertOk()
            ->assertSee('GTA Portal Terms of Use')
            ->assertSee(PortalPrivacy::STATEMENT_URL, false);
    }

    public function test_terms_gate_is_disabled_by_default_until_published_and_enabled(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        PortalTerms::publish($admin, '1.0-draft', '2026-12-05', 'Draft terms body for legal review.', enable: false);

        $this->signIn($admin)->get('/home')->assertOk();
    }

    #[TestWith(['admin'])]
    #[TestWith(['tutor'])]
    #[TestWith(['apprentice'])]
    #[TestWith(['employer'])]
    #[TestWith(['mentor'])]
    public function test_first_login_terms_accept_and_repeat_login_across_roles(string $role): void
    {
        $publisher = User::factory()->create(['role' => 'ceo', 'active' => true]);
        $terms = PortalTerms::publish($publisher, '1.0', '2026-12-05', 'Approved GTA Portal Terms of Use text.', enable: true);

        $user = User::factory()->create(['role' => $role, 'active' => true]);
        if ($role === 'apprentice') {
            Apprentice::factory()->create(['user_id' => $user->id]);
        }

        // First access is gated before protected content
        $this->signIn($user)->get('/home')->assertRedirect('/terms/review');

        // Gate shows version, effective date, GTA Privacy Statement, and both choices
        $this->signIn($user)->get('/terms/review')
            ->assertOk()
            ->assertSee('Version 1.0')
            ->assertSee('5 December 2026')
            ->assertSee(PortalPrivacy::STATEMENT_URL, false)
            ->assertSee('Accept terms and continue')
            ->assertSee('Decline terms');

        // Viewing public privacy/terms does not record acceptance
        $this->signIn($user)->get('/privacy-information')->assertOk();
        $this->assertDatabaseCount('portal_terms_decisions', 0);
        $this->assertDatabaseCount('portal_privacy_acknowledgements', 0);

        // Accept terms and continue
        $this->signIn($user)->post('/terms/accept', [
            'terms_version_id' => $terms->id,
            'body_hash' => $terms->body_hash,
        ])->assertRedirect('/home');

        $this->assertDatabaseHas('portal_terms_decisions', [
            'user_id' => $user->id,
            'terms_version_id' => $terms->id,
            'version' => '1.0',
            'decision' => 'accepted',
        ]);
        // Separate from privacy acknowledgement
        $this->assertDatabaseCount('portal_privacy_acknowledgements', 0);

        // Repeat access under same version does not ask again
        $this->signIn($user)->get('/home')->assertOk();

        // Duplicate/retry submission is idempotent
        $this->signIn($user)->post('/terms/accept', [
            'terms_version_id' => $terms->id,
            'body_hash' => $terms->body_hash,
        ])->assertRedirect('/home');
        $this->assertSame(1, PortalTermsDecision::where('user_id', $user->id)->where('decision', 'accepted')->count());
    }

    public function test_decline_cancel_confirm_lock_preserve_records_and_staff_recovery(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $terms = PortalTerms::publish($admin, '1.0', '2026-12-05', 'Approved GTA Portal Terms of Use text.', enable: true);
        PortalTerms::accept(request(), $admin, $terms->id, $terms->body_hash);

        $learnerUser = User::factory()->create(['role' => 'apprentice', 'active' => true]);
        $apprentice = Apprentice::factory()->create(['user_id' => $learnerUser->id]);
        $originalAuthVersion = $learnerUser->auth_version;

        // Decline confirmation screen offers Go back to terms without locking
        $this->signIn($learnerUser)->get('/terms/decline')
            ->assertOk()
            ->assertSee('Go back to terms')
            ->assertSee('Confirm decline and lock access');
        $this->assertNull($learnerUser->fresh()->terms_locked_at);

        // Confirm decline and lock access
        $this->signIn($learnerUser)->post('/terms/decline', [
            'terms_version_id' => $terms->id,
            'body_hash' => $terms->body_hash,
        ])->assertRedirect('/terms/locked');

        $learnerUser->refresh();
        $this->assertNotNull($learnerUser->terms_locked_at);
        $this->assertGreaterThan($originalAuthVersion, $learnerUser->auth_version);
        $this->assertDatabaseHas('portal_terms_decisions', [
            'user_id' => $learnerUser->id,
            'terms_version_id' => $terms->id,
            'decision' => 'declined',
        ]);

        // Public help/locked/terms/privacy remain readable
        $this->get('/terms/locked')
            ->assertOk()
            ->assertSee('You declined the GTA Portal Terms of Use and your portal access is locked.')
            ->assertSee(PortalPrivacy::STATEMENT_URL, false);

        // Protected routes & APIs remain blocked even with a fresh session
        $this->signIn($learnerUser)->get('/home')->assertRedirect('/terms/locked');
        $this->signIn($learnerUser)->getJson('/home')->assertForbidden();

        // Training records remain intact for authorised GTA staff
        $this->assertDatabaseHas('apprentices', ['id' => $apprentice->id]);

        // Non-admin cannot reopen
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true]);
        PortalTerms::accept(request(), $tutor, $terms->id, $terms->body_hash);
        $this->signIn($tutor)->post('/terms/reopen/'.$learnerUser->id, ['reason' => 'Unauthorised attempt'])->assertForbidden();

        // Admin reopens decision — access remains gated until learner personally accepts
        $this->signIn($admin)->post('/terms/reopen/'.$learnerUser->id, ['reason' => 'Learner asked to review terms again.'])
            ->assertRedirect();

        $learnerUser->refresh();
        $this->assertNull($learnerUser->terms_locked_at);
        $this->assertDatabaseHas('portal_terms_decisions', [
            'user_id' => $learnerUser->id,
            'decision' => 'reopened',
            'actor_id' => $admin->id,
        ]);

        // Learner still must personally accept before opening /home
        $this->signIn($learnerUser)->get('/home')->assertRedirect('/terms/review');

        // Stale version cannot be accepted once a new version is published
        $termsV2 = PortalTerms::publish($admin, '2.0', '2026-12-06', 'Updated GTA Portal Terms of Use v2.', enable: true);
        $this->signIn($learnerUser)->post('/terms/accept', [
            'terms_version_id' => $terms->id,
            'body_hash' => $terms->body_hash,
        ])->assertSessionHasErrors('terms');

        // Accepting current v2 succeeds
        $this->signIn($learnerUser)->post('/terms/accept', [
            'terms_version_id' => $termsV2->id,
            'body_hash' => $termsV2->body_hash,
        ])->assertRedirect('/home');
    }

    public function test_production_notifications_omit_staging_test_wording(): void
    {
        $user = User::factory()->create(['role' => 'tutor', 'active' => true]);

        foreach (['invite', 'verify', 'learner_invite', 'employer_invite'] as $purpose) {
            $mail = (new AccountOnboardingLink($purpose, 'https://gta-portal.example/link'))->toMail($user);
            $text = strtolower($mail->subject.' '.implode(' ', $mail->introLines).' '.implode(' ', $mail->outroLines));
            $this->assertStringNotContainsString('staging', $text);
            $this->assertStringNotContainsString('controlled', $text);
            $this->assertStringContainsString(PortalPrivacy::STATEMENT_URL, implode(' ', $mail->outroLines));
        }

        $prompt = (new PortalWorkPrompt('https://gta-portal.example'))->toMail($user);
        $promptText = strtolower($prompt->subject.' '.implode(' ', $prompt->introLines));
        $this->assertStringNotContainsString('staging', $promptText);
        $this->assertStringNotContainsString('controlled', $promptText);
    }

    public function test_admin_role_can_be_created_in_staff_directory_by_admin_only(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true]);

        $this->signIn($tutor)->post('/directories/staff', [
            'name' => 'Unauthorised Admin',
            'email' => 'unauth-admin@example.test',
            'role' => 'admin',
            'active' => 1,
        ])->assertForbidden();

        $this->signIn($admin)->post('/directories/staff', [
            'name' => 'Second GTA Admin',
            'email' => 'second-admin@example.test',
            'role' => 'admin',
            'active' => 1,
        ])->assertRedirect();

        $this->assertDatabaseHas('users', [
            'email' => 'second-admin@example.test',
            'role' => 'admin',
            'active' => 1,
        ]);
    }

    public function test_sensitive_access_middleware_logs_pdf_and_csv_report_exports(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        Apprentice::factory()->create();

        $this->signIn($admin)->get('/visual-reports.pdf')->assertOk();
        $this->signIn($admin)->get('/reports/retention?export=csv')->assertOk();

        $routes = DB::table('portal_security_events')
            ->where('event', 'sensitive_access')
            ->pluck('context')
            ->map(fn ($json) => json_decode($json, true)['route'] ?? null)
            ->all();

        $this->assertContains('visual-reports.pdf', $routes);
        $this->assertContains('retention.report', $routes);
    }
}
