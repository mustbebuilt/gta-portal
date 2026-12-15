<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\AccountOnboardingLink;
use App\Support\PortalPrivacy;
use App\Support\PortalTerms;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class Patch056OnboardingTermsAndPrivacyTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_all_six_role_welcome_emails_render_agreed_copy_uk_expiry_and_conditional_terms_sentence(): void
    {
        $expiry = Carbon::parse('2026-12-11 15:30:00', 'Europe/London');

        $cases = [
            ['purpose' => 'learner_invite', 'role' => 'apprentice', 'subject' => 'Set up your GTA Apprentice Portal account', 'snippet' => 'see what training is planned, submit work and check your progress'],
            ['purpose' => 'invite', 'role' => 'tutor', 'subject' => 'Set up your GTA Tutor Portal account', 'snippet' => 'see your assigned apprentices and groups, complete registers, mark work and prepare progress reviews'],
            ['purpose' => 'employer_invite', 'role' => 'employer', 'subject' => 'Set up your GTA Employer Portal account', 'snippet' => 'invited you to use the portal as an employer representative'],
            ['purpose' => 'invite', 'role' => 'mentor', 'subject' => 'Set up your GTA Workplace Mentor Portal account', 'snippet' => 'invited you to use the portal as a workplace mentor'],
            ['purpose' => 'invite', 'role' => 'manager', 'subject' => 'Set up your GTA Manager Portal account', 'snippet' => 'see activity, outstanding actions and reports for your area of responsibility'],
            ['purpose' => 'invite', 'role' => 'admin', 'subject' => 'Set up your GTA Administrator Portal account', 'snippet' => 'manage apprentice setup, staff and employer links'],
        ];

        // 1. Before Terms are published & enabled: omit first-sign-in terms sentence
        foreach ($cases as $case) {
            $user = User::factory()->create(['name' => 'Alex Fictional', 'role' => $case['role'], 'active' => true]);
            $mail = (new AccountOnboardingLink($case['purpose'], 'https://gta-portal.example/setup/token', $expiry))->toMail($user);
            $html = (string) $mail->render();

            $this->assertSame($case['subject'], $mail->subject);
            $this->assertStringContainsString('Hi Alex,', $html);
            $this->assertStringContainsString($case['snippet'], $html);
            $this->assertStringContainsString('Set up your account', $html);
            $this->assertStringContainsString('15:30 on 11 December 2026 (UK time)', $html);
            $this->assertStringContainsString('01302 832831', $html);
            $this->assertStringContainsString(PortalPrivacy::statementUrl(), $html);
            $this->assertStringContainsString('GTA Portal Team', $html);
            $this->assertStringNotContainsString('Staging:', $mail->subject);
            $this->assertStringNotContainsString('You’ll see the GTA Portal Terms of Use when you first sign in.', $html);
        }

        // Fallback greeting when name is empty
        $nameless = User::factory()->create(['name' => '   ', 'role' => 'tutor', 'active' => true]);
        $fallbackHtml = (string) (new AccountOnboardingLink('invite', 'https://gta-portal.example/setup/token', $expiry))->toMail($nameless)->render();
        $this->assertStringContainsString('Hi there,', $fallbackHtml);

        // 2. Once Terms are published & enabled: include first-sign-in terms sentence
        $ceo = User::factory()->create(['role' => 'ceo', 'active' => true]);
        PortalTerms::publish($ceo, '1.0', '2026-12-11', PortalTerms::agreedBody(), enable: true);

        $learner = User::factory()->create(['name' => 'Sam Fictional', 'role' => 'apprentice', 'active' => true]);
        $enabledHtml = (string) (new AccountOnboardingLink('learner_invite', 'https://gta-portal.example/setup/token', $expiry))->toMail($learner)->render();
        $this->assertStringContainsString('You’ll see the GTA Portal Terms of Use when you first sign in.', $enabledHtml);
    }

    public function test_public_privacy_and_terms_pages_expose_contacts_and_zero_placeholders(): void
    {
        $this->get(route('privacy.public'))
            ->assertOk()
            ->assertSee('GTA Privacy Statement')
            ->assertSee('Jon Mace, GTA privacy contact')
            ->assertSee('jonmace@doncastergta.co.uk')
            ->assertSee('01302 832831')
            ->assertSee('https://ico.org.uk/make-a-complaint/', false)
            ->assertDontSee('{{');

        $this->get(route('terms.public'))
            ->assertOk()
            ->assertSee('GTA Portal Terms of Use')
            ->assertSee('01302 832831')
            ->assertDontSee('{{');
    }

    public function test_terms_publish_command_publishes_agreed_copy_and_enables_first_login_gate(): void
    {
        $ceo = User::factory()->create(['role' => 'ceo', 'active' => true, 'email' => 'ceo-test@example.test']);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true]);

        $exit = Artisan::call('gta:terms-publish', [
            'version' => '1.0',
            'effective_date' => '2026-12-11',
            '--enable' => true,
            '--actor' => 'ceo-test@example.test',
        ]);
        $this->assertSame(0, $exit);

        $this->get(route('terms.public'))
            ->assertOk()
            ->assertSee('Version 1.0')
            ->assertSee('Effective from 11 December 2026')
            ->assertSee('Doncaster, Rotherham and District Motor Trades GTA Ltd (GTA) runs this portal.')
            ->assertSee('01302 832831');

        $this->actingAs($tutor)->withSession(['auth_version' => $tutor->auth_version])
            ->get('/home')
            ->assertRedirect('/terms/review');

        $this->actingAs($tutor)->withSession(['auth_version' => $tutor->auth_version])
            ->get('/terms/review')
            ->assertOk()
            ->assertSee('I have read and agree to the GTA Portal Terms of Use.')
            ->assertSee('I acknowledge that I have been provided with the GTA Privacy Statement.')
            ->assertSee('Accept and continue')
            ->assertSee('Decline terms')
            ->assertSee('Read the GTA Privacy Statement');
    }
}
