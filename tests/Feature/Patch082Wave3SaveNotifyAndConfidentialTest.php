<?php

namespace Tests\Feature;

use App\Mail\PortalCommunicationMail;
use App\Models\Apprentice;
use App\Models\AttendanceMark;
use App\Models\CommunicationDelivery;
use App\Models\ConfidentialSupportMessage;
use App\Models\Employer;
use App\Models\EmployerApprenticeGrant;
use App\Models\Programme;
use App\Models\RolReviewAction;
use App\Models\RolScore;
use App\Models\SeniorBroadcast;
use App\Models\SessionChangeReceipt;
use App\Models\SessionChangeRevision;
use App\Models\SupportCapability;
use App\Models\SupportConcern;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\AttendanceFollowup;
use App\Support\ConfidentialSupportMessaging;
use App\Support\EmployerActions;
use App\Support\MondayApprenticeSummaryService;
use App\Support\SaveAndNotifyService;
use App\Support\UkWorkingCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreatesOperationalPlan;
use Tests\TestCase;

class Patch082Wave3SaveNotifyAndConfidentialTest extends TestCase
{
    use CreatesOperationalPlan, LazilyRefreshDatabase;

    private function enableWave3Comms(bool $smsEnabled = false): void
    {
        config([
            'communications.enabled' => true,
            'communications.session_changes' => true,
            'communications.confidential_support' => true,
            'communications.monday_summary' => true,
            'communications.lifecycle_events' => true,
            'communications.sms_enabled' => $smsEnabled,
        ]);
    }

    /** @return array{admin: User, tutor: User, learnerUser: User, empUser: User, employer: Employer, grant: EmployerApprenticeGrant, group: TutorGroup, apprentice: Apprentice, session: TrainingSession} */
    private function seedSessionFixture(string $date = '2027-01-20', string $start = '09:00', string $end = '16:00'): array
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'name' => 'Portal Admin']);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'name' => 'Pat Tutor']);
        $learnerUser = User::factory()->create(['role' => 'apprentice', 'active' => true, 'name' => 'Riley Learner']);
        $empUser = User::factory()->create(['role' => 'employer', 'active' => true, 'name' => 'Morgan Employer']);

        $employer = Employer::factory()->create();
        $prog = Programme::factory()->create(['active' => true]);
        $group = TutorGroup::factory()->create(['tutor_id' => $tutor->id, 'programme_id' => $prog->id, 'name' => 'Doncaster Motor']);
        $apprentice = Apprentice::factory()->create([
            'user_id' => $learnerUser->id,
            'tutor_id' => $tutor->id,
            'tutor_group_id' => $group->id,
            'programme_id' => $prog->id,
            'employer_id' => $employer->id,
            'first_name' => 'Riley',
            'last_name' => 'Learner',
        ]);
        $grant = EmployerApprenticeGrant::create([
            'employer_id' => $employer->id,
            'apprentice_id' => $apprentice->id,
            'user_id' => $empUser->id,
            'identity_hash' => EmployerActions::identity($empUser),
            'employer_version' => $employer->record_version,
            'identity_reference' => 'EMP-W3-01',
            'verified_by' => $tutor->id,
            'active' => true,
            'version' => 1,
            'history' => [],
        ]);
        $session = TrainingSession::factory()->create([
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'name' => 'Brake Systems Workshop',
            'session_date' => $date,
            'start_time' => $start,
            'end_time' => $end,
            'centre_name' => 'Doncaster Centre',
            'room_name' => 'Bay 2',
            'delivery_mode' => 'in_person',
            'members' => [$apprentice->id],
        ]);

        return compact('admin', 'tutor', 'learnerUser', 'empUser', 'employer', 'grant', 'group', 'apprentice', 'session');
    }

    public function test_qa03_cn10_save_and_notify_preview_merge_note_draft_unchanged_and_double_click(): void
    {
        $this->enableWave3Comms();
        Mail::fake();

        $now = CarbonImmutable::parse('2027-01-10 09:00:00', UkWorkingCalendar::TIMEZONE);
        $this->travelTo($now);
        $f = $this->seedSessionFixture('2027-01-20', '09:00', '16:00');

        // 1. Preview two simultaneous fields (start_time + centre_name) -> distinct 4 recipients (learner, employer, tutor, admin).
        $preview = SaveAndNotifyService::preview($f['session'], [
            'start_time' => '10:00',
            'centre_name' => 'Rotherham Centre',
        ], $now);
        $this->assertTrue($preview['notifies']);
        $this->assertSame(4, $preview['recipient_count']);
        $this->assertSame('Save changes and notify 4 people', $preview['button_label']);
        $this->assertSame('standard_gt_48h', $preview['urgency_tier']);
        $this->assertSame(['portal', 'email'], $preview['channels']);

        // HTTP preview page displays changed fields, expandable recipient list, and button text directly above submit.
        $this->actingAs($f['tutor'])
            ->post(route('session-notify.preview', $f['session']), [
                'action' => 'edit',
                'start_time' => '10:00',
                'centre_name' => 'Rotherham Centre',
            ])
            ->assertOk()
            ->assertSee('Save changes and notify 4 people')
            ->assertSee('View 4 authorised recipient(s) and channels')
            ->assertSee('Rotherham Centre');

        // 2. Unchanged save -> sends nothing.
        $unchanged = SaveAndNotifyService::commit($f['session'], $f['tutor'], [
            'start_time' => '09:00',
            'centre_name' => 'Doncaster Centre',
        ], [], $now);
        $this->assertFalse($unchanged['saved']);
        $this->assertTrue($unchanged['unchanged']);
        $this->assertSame(0, CommunicationDelivery::count());

        // 3. Draft save -> sends nothing.
        $draft = SaveAndNotifyService::commit($f['session'], $f['tutor'], [
            'start_time' => '10:00',
        ], ['save_mode' => 'draft'], $now);
        $this->assertTrue($draft['draft']);
        $this->assertSame(0, CommunicationDelivery::count());

        // 4. Internal note only -> "Save note", 0 external deliveries.
        $notePreview = SaveAndNotifyService::preview($f['session'], ['internal_note' => 'Prep bay keys'], $now);
        $this->assertSame('Save note', $notePreview['button_label']);
        $this->assertFalse($notePreview['notifies']);
        $noteCommit = SaveAndNotifyService::commit($f['session'], $f['tutor'], ['internal_note' => 'Prep bay keys'], [], $now);
        $this->assertTrue($noteCommit['saved']);
        $this->assertFalse($noteCommit['notified']);
        $this->assertSame(0, CommunicationDelivery::count());

        // 5. Commit 2 simultaneous field changes with request_token + simulate double-click retry -> ONE notice per recipient/channel.
        $first = SaveAndNotifyService::commit($f['session']->fresh(), $f['tutor'], [
            'start_time' => '10:00',
            'centre_name' => 'Rotherham Centre',
        ], [
            'preview_recipient_count' => 4,
            'request_token' => 'dbl-click-token-01',
        ], $now);
        $retry = SaveAndNotifyService::commit($f['session']->fresh(), $f['tutor'], [
            'start_time' => '10:00',
            'centre_name' => 'Rotherham Centre',
        ], [
            'preview_recipient_count' => 4,
            'request_token' => 'dbl-click-token-01',
        ], $now);
        $this->assertTrue($first['notified']);
        $this->assertTrue($retry['duplicate_retry']);
        $this->assertSame(8, CommunicationDelivery::where('event_code', 'CN-10')->count()); // 4 recipients x 2 channels
        $this->assertSame(1, CommunicationDelivery::where('recipient_user_id', $f['learnerUser']->id)->where('channel', 'email')->count());

        // 6. Room-only change -> portal only (0 emails).
        $roomCommit = SaveAndNotifyService::commit($f['session']->fresh(), $f['tutor'], ['room_name' => 'Bay 5'], [], $now);
        $this->assertSame('portal_only', $roomCommit['revision']->urgency_tier);
        $this->assertSame(0, CommunicationDelivery::where('source_id', $roomCommit['revision']->id)->where('channel', 'email')->count());
        $this->assertSame(4, CommunicationDelivery::where('source_id', $roomCommit['revision']->id)->where('channel', 'portal')->count());

        // 7. Audience expansion guard rejects commit if preview count grew.
        $extraAdmin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $this->expectException(ValidationException::class);
        SaveAndNotifyService::commit($f['session']->fresh(), $f['tutor'], [
            'end_time' => '15:30',
        ], [
            'preview_recipient_count' => 4,
        ], $now);
    }

    public function test_qa04_undo_within_29_seconds_and_expiry_or_intervening_edit_blocks_overwrite(): void
    {
        $this->enableWave3Comms();
        Mail::fake();

        $t0 = CarbonImmutable::parse('2027-01-10 09:00:00', UkWorkingCalendar::TIMEZONE);
        $this->travelTo($t0);
        $f = $this->seedSessionFixture('2027-01-20', '09:00', '16:00');

        // Edit & queue (30s undo window)
        $res = SaveAndNotifyService::commit($f['session'], $f['tutor'], [
            'start_time' => '10:30',
            'centre_name' => 'Sheffield Annexe',
        ], [], $t0);
        /** @var SessionChangeRevision $rev */
        $rev = $res['revision'];
        $this->assertSame('10:30', substr((string) $f['session']->fresh()->start_time, 0, 5));

        // 29 seconds later -> undo reverts fields and cancels all pending deliveries (0 sent).
        $undoAt29 = SaveAndNotifyService::undo($rev, $f['tutor'], $t0->addSeconds(29));
        $this->assertTrue($undoAt29['undone']);
        $this->assertSame(8, $undoAt29['cancelled_deliveries']);
        $this->assertSame('09:00', substr((string) $f['session']->fresh()->start_time, 0, 5));
        $this->assertSame('Doncaster Centre', $f['session']->fresh()->centre_name);
        $this->assertSame(0, CommunicationDelivery::where('status', 'provider_accepted')->count());
        Mail::assertNothingSent();

        // Second edit -> wait past 30s -> dispatchDueRevisions sends; undo after dispatch fails safely.
        $t1 = $t0->addMinutes(2);
        $res2 = SaveAndNotifyService::commit($f['session']->fresh(), $f['tutor'], [
            'start_time' => '11:00',
        ], [], $t1);
        $rev2 = $res2['revision'];

        $dispatched = SaveAndNotifyService::dispatchDueRevisions($t1->addSeconds(31));
        $this->assertSame(8, $dispatched['dispatched']);
        Mail::assertSent(PortalCommunicationMail::class, 4);

        $lateUndo = SaveAndNotifyService::undo($rev2->fresh(), $f['tutor'], $t1->addSeconds(32));
        $this->assertFalse($lateUndo['undone']);
        $this->assertTrue($lateUndo['correction_required']);
        $this->assertSame('11:00', substr((string) $f['session']->fresh()->start_time, 0, 5));

        // Intervening edit within window -> blocks undo from overwriting later work.
        $t2 = $t1->addMinutes(5);
        $res3 = SaveAndNotifyService::commit($f['session']->fresh(), $f['tutor'], ['centre_name' => 'York Hub'], [], $t2);
        $rev3 = $res3['revision'];
        SaveAndNotifyService::commit($f['session']->fresh(), $f['admin'], ['end_time' => '15:00'], [], $t2->addSeconds(5));
        $blocked = SaveAndNotifyService::undo($rev3->fresh(), $f['tutor'], $t2->addSeconds(15));
        $this->assertFalse($blocked['undone']);
        $this->assertTrue($blocked['correction_required']);
        $this->assertSame('15:00', substr((string) $f['session']->fresh()->end_time, 0, 5));
    }

    public function test_qa05_urgency_tiers_49h_48h_24h_23h_same_day_emergency_call_list_and_pre_dispatch_revocation(): void
    {
        $this->enableWave3Comms(smsEnabled: false);
        Mail::fake();

        $now = CarbonImmutable::parse('2027-02-01 09:00:00', UkWorkingCalendar::TIMEZONE);
        $this->travelTo($now);

        $s49 = $this->seedSessionFixture('2027-02-03', '10:00', '16:00')['session']; // 49h ahead
        $s48 = $this->seedSessionFixture('2027-02-03', '09:00', '16:00')['session']; // 48h ahead
        $s24 = $this->seedSessionFixture('2027-02-02', '09:00', '16:00')['session']; // 24h ahead
        $f23 = $this->seedSessionFixture('2027-02-02', '08:00', '16:00');            // 23h ahead
        $fSame = $this->seedSessionFixture('2027-02-01', '13:00', '16:00');          // Same-day

        $this->assertSame('standard_gt_48h', SaveAndNotifyService::preview($s49, ['centre_name' => 'X'], $now)['urgency_tier']);
        $this->assertSame('alert_le_48h', SaveAndNotifyService::preview($s48, ['centre_name' => 'X'], $now)['urgency_tier']);
        $this->assertSame('receipt_le_24h', SaveAndNotifyService::preview($s24, ['centre_name' => 'X'], $now)['urgency_tier']);

        // 23h change requires explicit receipt, zero SMS when sms_enabled=false.
        $p23 = SaveAndNotifyService::preview($f23['session'], ['delivery_mode' => 'online'], $now);
        $this->assertSame('receipt_le_24h', $p23['urgency_tier']);
        $this->assertTrue($p23['requires_receipt']);
        $this->assertNotContains('sms', $p23['channels']);

        $c23 = SaveAndNotifyService::commit($f23['session'], $f23['tutor'], ['delivery_mode' => 'online'], [], $now);
        $rev23 = $c23['revision'];

        // Revoke employer grant BEFORE 30s undo window finishes -> pre-dispatch guard suppresses employer mail!
        $f23['grant']->update(['active' => false]);
        $dispatched23 = SaveAndNotifyService::dispatchDueRevisions($now->addSeconds(31));
        $this->assertGreaterThanOrEqual(2, $dispatched23['suppressed']);
        $this->assertSame('suppressed', CommunicationDelivery::where('source_id', $rev23->id)->where('recipient_user_id', $f23['empUser']->id)->where('channel', 'email')->value('status'));

        // Viewing the change (GET) NEVER counts as acknowledgement; explicit POST does.
        $this->actingAs($f23['learnerUser'])->get(route('session-notify.show', $rev23->id))->assertOk();
        $this->assertNull(SessionChangeReceipt::where('revision_id', $rev23->id)->where('recipient_user_id', $f23['learnerUser']->id)->value('acknowledged_at'));
        $this->actingAs($f23['learnerUser'])->post(route('session-notify.acknowledge', $rev23->id))->assertRedirect();
        $this->assertNotNull(SessionChangeReceipt::where('revision_id', $rev23->id)->where('recipient_user_id', $f23['learnerUser']->id)->value('acknowledged_at'));

        // Same-day cancellation bypasses 30s delay, dispatches immediately, creates call list, and supports Centre Manager escalation.
        $sameRes = SaveAndNotifyService::commit($fSame['session'], $fSame['tutor'], ['reason' => 'Workshop flood'], ['action' => 'cancel'], $now);
        $sameRev = $sameRes['revision'];
        $this->assertSame('same_day_emergency', $sameRev->urgency_tier);
        $this->assertNotNull($sameRev->dispatched_at);
        $this->assertSame(0, CommunicationDelivery::where('channel', 'sms')->count()); // No SMS spend when disabled

        $empReceipt = SessionChangeReceipt::where('revision_id', $sameRev->id)->where('recipient_user_id', $fSame['empUser']->id)->firstOrFail();
        $this->assertSame('call_needed', $empReceipt->status);

        $this->actingAs($fSame['admin'])
            ->post(route('session-notify.call-followup', [$sameRev->id, $empReceipt->id]), [
                'call_outcome' => 'Voicemail left; no answer',
                'escalate' => 1,
            ])
            ->assertRedirect();

        $this->assertSame('escalated', $empReceipt->fresh()->status);
        $counts = SaveAndNotifyService::receiptCounts($sameRev);
        $this->assertSame(1, $counts['escalated']);
    }

    public function test_qa06_cancel_and_link_replacement_without_false_absence_rol_or_auto_otj(): void
    {
        $this->enableWave3Comms();
        Mail::fake();

        $now = CarbonImmutable::parse('2027-01-10 08:00:00', UkWorkingCalendar::TIMEZONE);
        $this->travelTo($now);
        $f = $this->seedSessionFixture('2027-01-10', '09:00', '16:00');
        $replacement = TrainingSession::factory()->create([
            'tutor_group_id' => $f['group']->id,
            'created_by' => $f['tutor']->id,
            'name' => 'Replacement Brake Systems',
            'session_date' => '2027-01-17',
            'start_time' => '09:00',
            'end_time' => '16:00',
            'members' => [$f['apprentice']->id],
        ]);

        // Cancel with Jon's exact wording & link replacement session.
        $cancelRes = SaveAndNotifyService::commit($f['session'], $f['tutor'], ['reason' => 'Snow closure'], ['action' => 'cancel'], $now);
        $rev = SaveAndNotifyService::linkReplacementSession($f['session']->fresh(), $replacement, $f['tutor']);

        $this->assertSame('Cancelled', $f['session']->fresh()->state);
        $this->assertSame($f['session']->id, $replacement->fresh()->replaces_session_id);
        $this->assertSame($replacement->id, $rev->replacement_session_id);

        $learnerMail = CommunicationDelivery::where('source_id', $cancelRes['revision']->id)
            ->where('recipient_user_id', $f['learnerUser']->id)
            ->where('channel', 'email')
            ->firstOrFail();
        $this->assertStringContainsString('is cancelled. Please do not travel. Contact your employer about work arrangements. Confirm receipt or call 01302 832831.', implode(' ', $learnerMail->payload['lines'] ?? []));

        // Zero false absence, RoL actions, or automatic OTJ marks created.
        $this->assertSame(0, AttendanceMark::count());
        $this->assertSame(0, RolReviewAction::count());
        $this->assertSame(0, RolScore::count());
    }

    public function test_senior_broadcasts_require_confirmation_and_block_unauthorised_roles(): void
    {
        $this->enableWave3Comms();
        Mail::fake();
        $f = $this->seedSessionFixture('2027-02-10', '09:00', '16:00');

        // Tutor cannot open or send senior broadcasts.
        $this->actingAs($f['tutor'])->get(route('broadcasts.index'))->assertForbidden();
        $this->actingAs($f['empUser'])->get(route('broadcasts.index'))->assertForbidden();

        // Admin previews then sends with explicit confirmation checkbox.
        $this->actingAs($f['admin'])
            ->post(route('broadcasts.preview'), ['target_scope' => 'all_apprentices'])
            ->assertOk()
            ->assertSee('1 distinct authorised recipient(s) selected');

        $this->actingAs($f['admin'])
            ->post(route('broadcasts.send'), [
                'target_scope' => 'all_apprentices',
                'subject' => 'Severe weather update',
                'message' => 'Centre opens at 10:00 tomorrow.',
                'urgency' => 'emergency',
                'confirmed' => '1',
            ])
            ->assertRedirect(route('broadcasts.index'));

        $this->assertSame(1, SeniorBroadcast::count());
        $this->assertSame(1, SeniorBroadcast::first()->recipient_count);
        Mail::assertSent(PortalCommunicationMail::class, 1);
    }

    public function test_cn12_cn13_cn14_attendance_hooks_cancel_reuse_escalate_and_employer_release_contact(): void
    {
        $this->enableWave3Comms();
        Mail::fake();

        $f = $this->seedSessionFixture('2026-12-01', '09:00', '16:00');
        $lead = User::factory()->create(['role' => 'inclusion_lead', 'active' => true, 'name' => 'Inclusion Lead']);
        SupportCapability::create(['user_id' => $lead->id, 'duty' => 'lead', 'scope' => 'all', 'apprentice_ids' => [], 'group_ids' => [], 'version' => 1]);

        $s1 = $f['session'];
        $s2 = TrainingSession::factory()->create([
            'tutor_group_id' => $f['group']->id,
            'created_by' => $f['tutor']->id,
            'session_date' => '2026-12-08',
            'start_time' => '09:00',
            'end_time' => '16:00',
            'members' => [$f['apprentice']->id],
        ]);
        $s3 = TrainingSession::factory()->create([
            'tutor_group_id' => $f['group']->id,
            'created_by' => $f['tutor']->id,
            'session_date' => '2026-12-10',
            'start_time' => '09:00',
            'end_time' => '16:00',
            'members' => [$f['apprentice']->id],
        ]);

        // CN-12: Unexplained absence triggers alert; correcting mark to O cancels queued alert.
        AttendanceMark::create(['training_session_id' => $s1->id, 'apprentice_id' => $f['apprentice']->id, 'code' => 'A', 'otj_confirmed' => false, 'otj_minutes' => 0, 'parts' => [], 'recorded_by' => $f['tutor']->id]);
        AttendanceFollowup::syncAfterRegisterSave($s1, $f['tutor']);
        $this->assertSame(1, CommunicationDelivery::where('event_code', 'CN-12')->where('channel', 'email')->whereIn('status', ['queued', 'held'])->count());

        AttendanceMark::where('training_session_id', $s1->id)->update(['code' => 'O', 'arrival' => '09:00', 'departure' => '16:00', 'parts' => [[540, 960]]]);
        AttendanceFollowup::syncAfterRegisterSave($s1, $f['tutor']);
        $this->assertSame('cancelled', CommunicationDelivery::where('event_code', 'CN-12')->where('channel', 'email')->value('status'));

        // CN-13 + CN-14: Two consecutive missed days (both W) opens/reuses ONE action, escalates unallocated to lead, and contacts employer once.
        AttendanceMark::create(['training_session_id' => $s2->id, 'apprentice_id' => $f['apprentice']->id, 'code' => 'W', 'otj_confirmed' => false, 'otj_minutes' => 0, 'parts' => [], 'recorded_by' => $f['tutor']->id]);
        AttendanceMark::create(['training_session_id' => $s3->id, 'apprentice_id' => $f['apprentice']->id, 'code' => 'W', 'otj_confirmed' => false, 'otj_minutes' => 0, 'parts' => [], 'recorded_by' => $f['tutor']->id]);
        AttendanceFollowup::syncAfterRegisterSave($s3, $f['tutor']);

        $this->assertSame(1, RolReviewAction::where('apprentice_id', $f['apprentice']->id)->count());
        $this->assertGreaterThanOrEqual(1, CommunicationDelivery::where('event_code', 'CN-13')->where('recipient_user_id', $lead->id)->count());
        $this->assertSame(1, CommunicationDelivery::where('event_code', 'CN-14')->where('recipient_user_id', $f['empUser']->id)->where('stage', 'employer_release_contact')->where('channel', 'email')->count());

        // Subsequent W session escalates continued disruption to Retention without duplicating initial employer contact.
        $s4 = TrainingSession::factory()->create([
            'tutor_group_id' => $f['group']->id,
            'created_by' => $f['tutor']->id,
            'session_date' => '2026-12-12',
            'start_time' => '09:00',
            'end_time' => '16:00',
            'members' => [$f['apprentice']->id],
        ]);
        AttendanceMark::create(['training_session_id' => $s4->id, 'apprentice_id' => $f['apprentice']->id, 'code' => 'W', 'otj_confirmed' => false, 'otj_minutes' => 0, 'parts' => [], 'recorded_by' => $f['tutor']->id]);
        AttendanceFollowup::syncAfterRegisterSave($s4, $f['tutor']);

        $this->assertSame(1, CommunicationDelivery::where('event_code', 'CN-14')->where('recipient_user_id', $f['empUser']->id)->where('stage', 'employer_release_contact')->where('channel', 'email')->count());
        $this->assertGreaterThanOrEqual(1, CommunicationDelivery::where('event_code', 'CN-14')->where('stage', 'continued_disruption_retention')->where('recipient_user_id', $lead->id)->count());
    }

    public function test_qa07_cn29_confidential_support_messaging_encryption_roles_no_leak_and_urgent_safeguarding(): void
    {
        $this->enableWave3Comms();
        Mail::fake();

        $f = $this->seedSessionFixture('2027-01-20', '09:00', '16:00');
        $supportOfficer = User::factory()->create(['role' => 'inclusion_member', 'active' => true, 'name' => 'Case Officer']);
        $coverOfficer = User::factory()->create(['role' => 'staff', 'active' => true, 'name' => 'Support Cover']);
        SupportCapability::create(['user_id' => $coverOfficer->id, 'duty' => 'support', 'scope' => 'all', 'apprentice_ids' => [], 'group_ids' => [], 'version' => 1]);
        $retentionOnly = User::factory()->create(['role' => 'staff', 'active' => true, 'name' => 'Retention Only']);
        SupportCapability::create(['user_id' => $retentionOnly->id, 'duty' => 'retention', 'scope' => 'all', 'apprentice_ids' => [], 'group_ids' => [], 'version' => 1]);
        $dslLead = User::factory()->create(['role' => 'inclusion_lead', 'active' => true, 'name' => 'Designated Safeguarding Lead']);
        SupportCapability::create(['user_id' => $dslLead->id, 'duty' => 'lead', 'scope' => 'all', 'apprentice_ids' => [], 'group_ids' => [], 'version' => 1]);

        $concern = SupportConcern::factory()->create(['apprentice_id' => $f['apprentice']->id, 'owner_id' => $supportOfficer->id]);
        $secretText = 'ULTRA-PRIVATE-PASTORAL-MESSAGE-991';

        // Support officer sends confidential message.
        $this->actingAs($supportOfficer)
            ->post(route('support.private-messages.store', $f['apprentice']), [
                'support_concern_id' => $concern->id,
                'body' => $secretText,
            ])
            ->assertRedirect();

        // Body is encrypted at rest in DB; email uses ONLY generic notice with zero sensitive content.
        $rawDbBody = DB::table('confidential_support_messages')->value('body');
        $this->assertNotSame($secretText, $rawDbBody);
        $this->assertStringNotContainsString($secretText, (string) $rawDbBody);

        $mailDelivery = CommunicationDelivery::where('event_code', 'CN-29')->where('channel', 'email')->firstOrFail();
        $this->assertStringContainsString(ConfidentialSupportMessaging::GENERIC_NOTICE, implode(' ', $mailDelivery->payload['lines'] ?? []));
        $this->assertStringNotContainsString($secretText, json_encode($mailDelivery->toArray()));

        // Employer, unrelated Tutor, and Retention-only staff get 403!
        $this->actingAs($f['empUser'])->get(route('support.private-messages.index', $f['apprentice']))->assertForbidden();
        $this->actingAs($f['tutor'])->get(route('support.private-messages.index', $f['apprentice']))->assertForbidden();
        $this->actingAs($retentionOnly)->get(route('support.private-messages.index', $f['apprentice']))->assertForbidden();

        // Authorised cover officer & Apprentice read & reply in the single restricted history.
        $this->actingAs($coverOfficer)->get(route('support.private-messages.index', $f['apprentice']))->assertOk()->assertSee($secretText);
        $this->actingAs($f['learnerUser'])->get(route('my-private-messages.index'))->assertOk()->assertSee($secretText);
        $this->actingAs($f['learnerUser'])->post(route('my-private-messages.reply'), ['body' => 'Thank you, I can meet Thursday'])->assertRedirect();
        $this->assertSame(2, ConfidentialSupportMessage::count());

        // Monday weekly summary NEVER includes confidential support messages.
        $monday = CarbonImmutable::parse('2027-01-18 09:30:00', UkWorkingCalendar::TIMEZONE);
        $summary = MondayApprenticeSummaryService::buildPayloadForApprentice($f['apprentice'], $monday);
        $this->assertStringNotContainsString($secretText, json_encode($summary));

        // Urgent safeguarding bypasses routine queue straight to DSL.
        $this->actingAs($supportOfficer)
            ->post(route('support.private-messages.store', $f['apprentice']), [
                'body' => 'Immediate welfare disclosure',
                'is_urgent_safeguarding' => '1',
            ])
            ->assertRedirect();

        $this->assertGreaterThanOrEqual(1, CommunicationDelivery::where('event_code', 'CN-29')
            ->where('stage', 'urgent_safeguarding_dsl')
            ->where('recipient_user_id', $dslLead->id)
            ->count());
    }
}
