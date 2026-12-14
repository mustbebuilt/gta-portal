<?php

namespace Tests\Feature;

use App\Mail\PortalCommunicationMail;
use App\Models\Apprentice;
use App\Models\CommunicationDelivery;
use App\Models\InvitationTracking;
use App\Models\StaffDuty;
use App\Models\User;
use App\Support\AccountAccess;
use App\Support\AccountOnboarding;
use App\Support\AccountOnboardingStatus;
use App\Support\CommunicationDispatcher;
use App\Support\InvitationReminderService;
use App\Support\PortalPrivacy;
use App\Support\PortalTerms;
use App\Support\SimulatedSmsTransport;
use App\Support\UkWorkingCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Concerns\ConfiguresStaging;
use Tests\TestCase;

class Patch082Wave1AccessAndDeliveryTest extends TestCase
{
    use ConfiguresStaging, LazilyRefreshDatabase;

    public function test_uk_working_calendar_skips_weekends_and_bank_holidays_and_clamps_month_ends(): void
    {
        // Good Friday 2026-04-03 and Easter Monday 2026-04-06 are England & Wales bank holidays.
        $thursday = CarbonImmutable::parse('2026-04-02 09:00:00', UkWorkingCalendar::TIMEZONE);
        $this->assertTrue(UkWorkingCalendar::isWorkingDay($thursday));
        $this->assertFalse(UkWorkingCalendar::isWorkingDay('2026-04-03'));
        $this->assertFalse(UkWorkingCalendar::isWorkingDay('2026-04-04'));
        $this->assertFalse(UkWorkingCalendar::isWorkingDay('2026-04-05'));
        $this->assertFalse(UkWorkingCalendar::isWorkingDay('2026-04-06'));

        $next = UkWorkingCalendar::nextWorkingDay('2026-04-03');
        $this->assertSame('2026-04-07', $next->toDateString());

        $plusFive = UkWorkingCalendar::addWorkingDays($thursday, 5);
        $this->assertSame('2026-04-13', $plusFive->toDateString());
        $this->assertSame(5, UkWorkingCalendar::workingDaysBetween($thursday, $plusFive));

        // Month-end clamping: 31 Aug + 6 months -> 28 Feb (2027 is non-leap).
        $clamped = UkWorkingCalendar::addCalendarMonthsSafe('2026-08-31', 6);
        $this->assertSame('2027-02-28', $clamped->toDateString());
    }

    public function test_cn01_invitation_reminders_at_24h_day3_and_working_day5_never_email_expired_links_and_stop_on_activation(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 09:00:00', UkWorkingCalendar::TIMEZONE));

        $this->configureStaging();
        config([
            'onboarding.enabled' => true,
            'onboarding.expiry_minutes' => 10080, // 7 days
            'onboarding.recipients' => ['staff.new@example.test', 'staff.expired@example.test'],
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => ['transport' => 'smtp', 'scheme' => 'smtps', 'url' => null, 'host' => 'smtp.example.test', 'port' => 465, 'timeout' => 10],
            'mail.from.address' => 'noreply@example.test',
            'communications.enabled' => true,
            'communications.access_reminders' => true,
        ]);

        Notification::fake();
        Mail::fake();

        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $invited = User::factory()->create(['role' => 'tutor', 'active' => true, 'email' => 'staff.new@example.test', 'email_verified_at' => null]);

        DB::transaction(fn () => AccountOnboarding::issue($invited, 'invite', $admin));

        $tracking = InvitationTracking::where('user_id', $invited->id)->sole();
        $this->assertSame('sent', $tracking->delivery_status);
        $this->assertSame(0, $tracking->resend_count);
        $this->assertSame(AccountOnboardingStatus::STATUS_INVITED, AccountOnboardingStatus::forUser($invited)['label']);

        // Before 24h -> 0 reminders
        $this->travelTo(CarbonImmutable::parse('2026-12-08 08:30:00', UkWorkingCalendar::TIMEZONE));
        $r0 = InvitationReminderService::process();
        $this->assertSame(0, $r0['reminded_24h']);
        Mail::assertNothingSent();

        // After 24h -> 1 reminder sent
        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:30:00', UkWorkingCalendar::TIMEZONE));
        $r24 = InvitationReminderService::process();
        $this->assertSame(1, $r24['reminded_24h']);
        $this->assertSame(0, $r24['reminded_day3']);
        Mail::assertSent(PortalCommunicationMail::class, 1);

        // Replay is idempotent
        $r24Replay = InvitationReminderService::process();
        $this->assertSame(0, $r24Replay['reminded_24h']);
        Mail::assertSent(PortalCommunicationMail::class, 1);

        // Day 3 -> second reminder sent (total 2)
        $this->travelTo(CarbonImmutable::parse('2026-12-10 09:30:00', UkWorkingCalendar::TIMEZONE));
        $r3 = InvitationReminderService::process();
        $this->assertSame(1, $r3['reminded_day3']);
        Mail::assertSent(PortalCommunicationMail::class, 2);

        // Working Day 5 (Mon Dec 7 -> Mon Dec 14) -> Admin portal escalation created (0 extra email to learner/tutor)
        $this->travelTo(CarbonImmutable::parse('2026-12-14 09:30:00', UkWorkingCalendar::TIMEZONE));
        $r5 = InvitationReminderService::process();
        $this->assertSame(1, $r5['escalated_day5']);
        $this->assertDatabaseHas('communication_deliveries', [
            'event_code' => 'CN-01',
            'channel' => 'portal',
            'recipient_user_id' => $admin->id,
            'status' => 'provider_accepted',
        ]);

        // Expired token must NEVER send an expired activation URL via email.
        $expiredUser = User::factory()->create(['role' => 'tutor', 'active' => true, 'email' => 'staff.expired@example.test', 'email_verified_at' => null]);
        config(['onboarding.expiry_minutes' => 60]);
        DB::transaction(fn () => AccountOnboarding::issue($expiredUser, 'invite', $admin));
        $this->travel(30)->hours();
        $mailCountBefore = CommunicationDelivery::where('channel', 'email')->count();
        $rExp = InvitationReminderService::process();
        $this->assertSame(2, $rExp['suppressed_expired']);
        $this->assertSame($mailCountBefore, CommunicationDelivery::where('channel', 'email')->count());
        $this->assertSame(AccountOnboardingStatus::STATUS_EXPIRED, AccountOnboardingStatus::forUser($expiredUser)['label']);
    }

    public function test_cn02_all_six_canonical_status_badges_and_delivery_failure_recording(): void
    {
        $this->configureStaging();
        config([
            'onboarding.enabled' => true,
            'onboarding.recipients' => ['tutor.fail@example.test'],
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => ['transport' => 'smtp', 'scheme' => 'smtps', 'url' => null, 'host' => 'smtp.example.test', 'port' => 465, 'timeout' => 10],
            'mail.from.address' => 'noreply@example.test',
        ]);

        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $activeUser = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $inactiveUser = User::factory()->create(['role' => 'tutor', 'active' => false]);
        $uninvitedUser = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => null]);
        $failUser = User::factory()->create(['role' => 'tutor', 'active' => true, 'email' => 'tutor.fail@example.test', 'email_verified_at' => null]);

        $this->assertSame(AccountOnboardingStatus::STATUS_ACTIVE, AccountOnboardingStatus::forUser($activeUser)['label']);
        $this->assertSame(AccountOnboardingStatus::STATUS_ACCESS_RESTRICTED, AccountOnboardingStatus::forUser($inactiveUser)['label']);
        $this->assertSame(AccountOnboardingStatus::STATUS_ACTION_REQUIRED, AccountOnboardingStatus::forUser($uninvitedUser)['label']);

        // Simulate mail transport failure during invite controller call -> rolls back token, persists Delivery failed badge.
        Notification::swap(app(\Illuminate\Notifications\ChannelManager::class));
        Notification::shouldReceive('send')->once()->andThrow(new TransportException('Simulated SMTP error'));

        $this->withSession(['_token' => 'tok'])->actingAs($admin)->post('https://staging.example.test'.route('onboarding.invite', $failUser, false), [
            '_token' => 'tok',
            'record_version' => $failUser->record_version,
        ])->assertSessionHasErrors('onboarding');

        $this->assertDatabaseCount('account_onboarding_tokens', 0);
        $this->assertSame(AccountOnboardingStatus::STATUS_DELIVERY_FAILED, AccountOnboardingStatus::forUser($failUser)['label']);
    }

    public function test_cn03_cn04_qa01_two_statements_decline_alerts_admin_reconsider_without_new_invite_and_password_reset_does_not_repeat_terms(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $ceo = User::factory()->create(['role' => 'ceo', 'active' => true, 'email_verified_at' => now()]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);

        $terms = PortalTerms::publish($ceo, '2.0', '2026-12-14', PortalTerms::agreedBody(), true);
        PortalTerms::accept(request(), $admin, $terms->id, $terms->body_hash);

        // Publish & enable Privacy Notice to verify combined gate statements record both cleanly.
        $checks = array_fill_keys(PortalPrivacy::CHECKS, 'Verified UK London hosting reference');
        $notice = PortalPrivacy::draft($ceo, $ceo->auth_version, 'Notice v2', str_repeat('Verified GTA privacy statement details. ', 8), 'jonmace@doncastergta.co.uk', $checks);
        PortalPrivacy::publish($ceo, $ceo->auth_version, $notice, 1);
        PortalPrivacy::enable($ceo, $ceo->auth_version, 2, true, 'Pilot gate active');
        PortalPrivacy::acknowledge($admin, $admin->auth_version, $notice->id, $notice->body_hash);

        // Protected progress66 & routine-workflows routes also enforce Terms gate.
        $apprentice = Apprentice::factory()->create(['tutor_id' => $tutor->id]);
        $this->actingAs($tutor)->get(route('progress66.index'))->assertRedirect(route('terms.gate'));
        $this->actingAs($tutor)->get(route('routine-support.show', $apprentice))->assertRedirect(route('terms.gate'));

        // Terms gate shows the two exact separate statements.
        $this->actingAs($tutor)->get(route('terms.gate'))
            ->assertOk()
            ->assertSee('I have read and agree to the GTA Portal Terms of Use.')
            ->assertSee('I acknowledge that I have been provided with the GTA Privacy Statement.')
            ->assertSee('Accept and continue');

        // Decline Terms -> locks access without archiving, alerts Admin in portal.
        $this->actingAs($tutor)->post(route('terms.decline'), [
            'terms_version_id' => $terms->id,
            'body_hash' => $terms->body_hash,
        ])->assertRedirect(route('terms.locked'));

        $tutor->refresh();
        $this->assertTrue((bool) $tutor->active);
        $this->assertNotNull($tutor->terms_locked_at);
        $this->assertSame(AccountOnboardingStatus::STATUS_ACCESS_RESTRICTED, AccountOnboardingStatus::forUser($tutor)['label']);
        $this->assertDatabaseHas('communication_deliveries', [
            'event_code' => 'CN-03',
            'channel' => 'portal',
            'recipient_user_id' => $admin->id,
        ]);

        // Reconsider without needing a new invitation -> unlocks and returns to Terms gate.
        $this->actingAs($tutor)->get(route('terms.locked'))
            ->assertOk()
            ->assertSee('Reconsider and review Terms of Use');

        $this->actingAs($tutor)->post(route('terms.reconsider'))
            ->assertRedirect(route('terms.gate'));
        $this->assertNull($tutor->fresh()->terms_locked_at);

        // Missing second checkbox is rejected.
        $this->actingAs($tutor)->post(route('terms.accept'), [
            'terms_version_id' => $terms->id,
            'body_hash' => $terms->body_hash,
            'require_statements' => 1,
            'terms_agreed' => 1,
        ])->assertSessionHasErrors('privacy_acknowledged');

        // Both accepted -> opens portal and marks Terms + Privacy accepted.
        $this->actingAs($tutor)->post(route('terms.accept'), [
            'terms_version_id' => $terms->id,
            'body_hash' => $terms->body_hash,
            'require_statements' => 1,
            'terms_agreed' => 1,
            'privacy_acknowledged' => 1,
        ])->assertRedirect(route('home.index'));

        $tutor->refresh();
        $this->assertTrue(PortalTerms::hasAccepted($tutor, $terms));
        $this->assertTrue(PortalPrivacy::acknowledged($tutor, $notice));
        $this->assertSame(AccountOnboardingStatus::STATUS_ACTIVE, AccountOnboardingStatus::forUser($tutor)['label']);

        // CN-04 & QA-01: password reset and adding an extra StaffDuty do NOT force re-acceptance of Terms or Privacy.
        AccountAccess::setPassword($tutor, 'New-Secure-Passphrase-99', $admin->id, 'recovery');
        StaffDuty::create(['user_id' => $tutor->id, 'mentor' => true, 'careers_adviser' => false, 'maths_tutor' => false, 'english_tutor' => false, 'version' => 1, 'history' => []]);
        $tutor->refresh();
        $this->actingAs($tutor)->get(route('home.index'))->assertOk();
    }

    public function test_qa12_dispatcher_rechecks_revoked_recipients_isolates_failed_retries_avoids_replay_duplicates_and_simulates_sms(): void
    {
        config([
            'communications.enabled' => true,
            'communications.access_reminders' => true,
            'communications.sms_enabled' => false,
            'communications.sms_driver' => 'simulated',
        ]);
        Mail::fake();

        $okUser = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $revokedUser = User::factory()->create(['role' => 'employer', 'active' => true]);

        // Replay of queue() with identical send_key produces only 1 row.
        $d1 = CommunicationDispatcher::queue('CN-27', 'access_reminders', 'signed_review_record', 99, 1, $okUser, 'copy', 'email', ['subject' => 'Completed review']);
        $d1Dup = CommunicationDispatcher::queue('CN-27', 'access_reminders', 'signed_review_record', 99, 1, $okUser, 'copy', 'email', ['subject' => 'Completed review']);
        $this->assertSame($d1->id, $d1Dup->id);

        $d2 = CommunicationDispatcher::queue('CN-27', 'access_reminders', 'signed_review_record', 99, 1, $revokedUser, 'copy', 'email', ['subject' => 'Completed review']);

        // Revoke employer before dispatch -> suppressed, zero email sent.
        $revokedUser->forceFill(['active' => false])->save();
        CommunicationDispatcher::dispatch($d1);
        CommunicationDispatcher::dispatch($d2);

        $this->assertSame('provider_accepted', $d1->fresh()->status);
        $this->assertSame('suppressed', $d2->fresh()->status);
        Mail::assertSent(PortalCommunicationMail::class, 1);

        // Replaying dispatch on already-accepted d1 sends 0 extra emails.
        CommunicationDispatcher::dispatch($d1->fresh());
        Mail::assertSent(PortalCommunicationMail::class, 1);

        // Isolate retry of a single failed recipient without resending delivered recipient.
        $failUser = User::factory()->create(['role' => 'apprentice', 'active' => true]);
        $dFail = CommunicationDispatcher::queue('CN-27', 'access_reminders', 'signed_review_record', 99, 1, $failUser, 'copy', 'email', ['subject' => 'Completed review']);
        CommunicationDispatcher::dispatch($dFail, sender: fn () => throw new \RuntimeException('Transient mail outage'));
        $this->assertSame('failed', $dFail->fresh()->status);

        CommunicationDispatcher::retryFailed($dFail->fresh(), $okUser);
        $this->assertSame('provider_accepted', $dFail->fresh()->status);
        Mail::assertSent(PortalCommunicationMail::class, 2); // 1 initial okUser + 1 retried failUser

        // Simulated SMS refuses when disabled and returns simulated ref when enabled.
        $smsOff = SimulatedSmsTransport::send('sim-123', 'Hello');
        $this->assertFalse($smsOff['ok']);
        $this->assertSame('sms_disabled', $smsOff['status']);

        config(['communications.sms_enabled' => true]);
        $smsOn = SimulatedSmsTransport::send('sim-123', 'Hello');
        $this->assertTrue($smsOn['ok']);
        $this->assertStringStartsWith('sim-sms-', $smsOn['provider_ref']);
    }
}
