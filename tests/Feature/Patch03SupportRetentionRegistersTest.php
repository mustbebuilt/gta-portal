<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\SupportConcern;
use App\Models\SupportMarkerSchedule71;
use App\Models\SupportPlan;
use App\Models\SupportReferral;
use App\Models\TeachingInstruction;
use App\Models\User;
use App\Support\SupportRegister71;
use App\Support\SupportRegisterArea;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class Patch03SupportRetentionRegistersTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
    }

    public function test_sr01_split_registers_sidebar_routing_and_closed_filter(): void
    {
        $admin = $this->admin();
        $supportOnly = Apprentice::factory()->create(['first_name' => 'Sam', 'last_name' => 'SupportOnly']);
        $retentionOnly = Apprentice::factory()->create(['first_name' => 'Rita', 'last_name' => 'RetentionOnly']);
        $both = Apprentice::factory()->create(['first_name' => 'Alex', 'last_name' => 'BothRegisters']);
        $closedRetention = Apprentice::factory()->create(['first_name' => 'Chris', 'last_name' => 'ClosedRet']);

        // IM38 (Barriers to learning) and IM1 -> Support Register
        SupportRegister71::addMarker($admin, $supportOnly, ['code' => 'IM38', 'interval_key' => 'monthly', 'owner_id' => $admin->id]);
        SupportRegister71::addMarker($admin, $both, ['code' => 'IM1', 'interval_key' => 'monthly', 'owner_id' => $admin->id]);

        // IM34, IM36, IM37, IM39 -> Retention Register
        SupportRegister71::addMarker($admin, $retentionOnly, ['code' => 'IM37', 'interval_key' => 'monthly', 'owner_id' => $admin->id]);
        SupportRegister71::addMarker($admin, $both, ['code' => 'IM36', 'interval_key' => 'monthly', 'owner_id' => $admin->id]);

        $closedSchedule = SupportRegister71::addMarker($admin, $closedRetention, ['code' => 'IM34', 'interval_key' => 'monthly', 'owner_id' => $admin->id]);
        SupportRegister71::recordReview($admin, $closedSchedule, [
            'version' => $closedSchedule->version,
            'kind' => 'close_marker',
            'note' => 'Apprentice secured a new employer.',
        ]);

        // Sidebar shows Support and Retention Registers with both sub-options
        $supportPage = $this->actingAs($admin)->get(route('support.worklist', ['register' => 'support', 'view' => 'all']))
            ->assertOk()
            ->assertSee('Support and Retention Registers')
            ->assertSee('Support Register')
            ->assertSee('Retention Register')
            ->assertSee('IM38')
            ->assertSee('IM1');

        // Confirm Support Register rows include SupportOnly and BothRegisters (with IM1 only), never RetentionOnly or ClosedRet
        $supportRows = collect($supportPage->viewData('rows')->items());
        $supportIds = $supportRows->pluck('person.id')->all();
        $this->assertContains($supportOnly->id, $supportIds);
        $this->assertContains($both->id, $supportIds);
        $this->assertNotContains($retentionOnly->id, $supportIds);
        $this->assertNotContains($closedRetention->id, $supportIds);
        $bothSupportRow = $supportRows->firstWhere('person.id', $both->id);
        $this->assertNotNull($bothSupportRow);
        $this->assertSame(['IM1'], $bothSupportRow['codes']->all());

        // Retention Register rows show RetentionOnly and BothRegisters (with IM36 only), not SupportOnly or ClosedRet
        $retentionPage = $this->actingAs($admin)->get(route('support.worklist', ['register' => 'retention', 'view' => 'all']))
            ->assertOk()
            ->assertSee('IM37')
            ->assertSee('IM36');

        $retentionRows = collect($retentionPage->viewData('rows')->items());
        $retentionIds = $retentionRows->pluck('person.id')->all();
        $this->assertContains($retentionOnly->id, $retentionIds);
        $this->assertContains($both->id, $retentionIds);
        $this->assertNotContains($supportOnly->id, $retentionIds);
        $this->assertNotContains($closedRetention->id, $retentionIds);
        $bothRetentionRow = $retentionRows->firstWhere('person.id', $both->id);
        $this->assertNotNull($bothRetentionRow);
        $this->assertSame(['IM36'], $bothRetentionRow['codes']->all());

        // Closed cases filter shows ClosedRet in Retention Register, not Support Register
        $closedRetPage = $this->actingAs($admin)->get(route('support.worklist', ['register' => 'retention', 'view' => 'closed']))->assertOk();
        $this->assertSame([$closedRetention->id], collect($closedRetPage->viewData('rows')->items())->pluck('person.id')->all());
        $closedSupPage = $this->actingAs($admin)->get(route('support.worklist', ['register' => 'support', 'view' => 'closed']))->assertOk();
        $this->assertSame([], collect($closedSupPage->viewData('rows')->items())->pluck('person.id')->all());

        // Add apprentice to register rejects wrong-area markers and never creates a second apprentice
        $apprenticeCountBefore = Apprentice::count();
        $this->actingAs($admin)->post(route('support-register71.add-marker'), [
            'apprentice_id' => $supportOnly->id,
            'code' => 'IM34',
            'interval_key' => 'monthly',
            'owner_id' => $admin->id,
            'expected_area' => 'support',
            'register_area' => 'support',
        ])->assertSessionHasErrors('code');

        $this->actingAs($admin)->post(route('support-register71.add-marker'), [
            'apprentice_id' => $supportOnly->id,
            'code' => 'IM35',
            'interval_key' => 'monthly',
            'owner_id' => $admin->id,
            'expected_area' => 'retention',
            'register_area' => 'retention',
        ])->assertRedirect(route('support.worklist', ['view' => 'needs-review', 'register' => 'retention']))
            ->assertSessionHasNoErrors();

        $this->assertSame($apprenticeCountBefore, Apprentice::count());
    }

    public function test_sr02_im40_requires_explicit_register_and_preserves_historical_unassigned_im40(): void
    {
        $admin = $this->admin();
        $apprentice = Apprentice::factory()->create(['first_name' => 'Morgan', 'last_name' => 'ImForty']);
        $historicalApprentice = Apprentice::factory()->create(['first_name' => 'Pat', 'last_name' => 'LegacyImForty']);

        // Adding IM40 without register_area fails validation
        $this->actingAs($admin)->post(route('support-register71.add-marker'), [
            'apprentice_id' => $apprentice->id,
            'code' => 'IM40',
            'interval_key' => 'monthly',
            'owner_id' => $admin->id,
            'note' => 'Custom support adjustment',
        ])->assertSessionHasErrors('register_area');

        // Adding IM40 with explicit register_area = support routes to Support Register only
        $this->actingAs($admin)->post(route('support-register71.add-marker'), [
            'apprentice_id' => $apprentice->id,
            'code' => 'IM40',
            'interval_key' => 'monthly',
            'owner_id' => $admin->id,
            'note' => 'Custom support adjustment',
            'register_area' => 'support',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $supIm40 = $this->actingAs($admin)->get(route('support.worklist', ['register' => 'support', 'view' => 'all']))->assertOk();
        $this->assertContains($apprentice->id, collect($supIm40->viewData('rows')->items())->pluck('person.id')->all());
        $retIm40 = $this->actingAs($admin)->get(route('support.worklist', ['register' => 'retention', 'view' => 'all']))->assertOk();
        $this->assertNotContains($apprentice->id, collect($retIm40->viewData('rows')->items())->pluck('person.id')->all());

        // Historical IM40 with register_area = NULL is never guessed or dropped; visible for authorised review
        $legacyConcern = new SupportConcern([
            'apprentice_id' => $historicalApprentice->id,
            'raised_by' => $admin->id,
            'initial_note' => 'Private historical note that must not be guessed from',
        ]);
        $legacyConcern->code = 'IM40';
        $legacyConcern->other_code = 'Historical unclassified IM40 case';
        $legacyConcern->register_area = null;
        $legacyConcern->owner_id = $admin->id;
        $legacyConcern->status = 'In progress';
        $legacyConcern->save();

        $this->actingAs($admin)->get(route('support.worklist', ['register' => 'support', 'view' => 'all']))
            ->assertOk()
            ->assertSee('Historical IM40 (Other) records needing register confirmation')
            ->assertSee('LegacyImForty');

        // Authorised lead/admin can explicitly assign the historical IM40 to Retention Register
        $this->actingAs($admin)->post(route('support.assign-register', $legacyConcern), [
            'register_area' => 'retention',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $legacyConcern->refresh();
        $this->assertSame(SupportRegisterArea::RETENTION, $legacyConcern->register_area);
        $this->actingAs($admin)->get(route('support.worklist', ['register' => 'retention', 'view' => 'all']))
            ->assertOk()
            ->assertSee('LegacyImForty')
            ->assertDontSee('Historical IM40 (Other) records needing register confirmation');
    }

    public function test_sr03_retention_to_support_referral_idempotency_marker_requirement_and_privacy(): void
    {
        $admin = $this->admin();
        $apprentice = Apprentice::factory()->create(['first_name' => 'Jordan', 'last_name' => 'ReferralCase']);
        $withExistingPlan = Apprentice::factory()->create(['first_name' => 'Taylor', 'last_name' => 'ExistingPlanCase']);

        SupportRegister71::addMarker($admin, $apprentice, ['code' => 'IM36', 'interval_key' => 'monthly', 'owner_id' => $admin->id]);
        SupportRegister71::addMarker($admin, $withExistingPlan, ['code' => 'IM34', 'interval_key' => 'monthly', 'owner_id' => $admin->id]);

        // Create confidential Support Plan + Teaching Instruction for ExistingPlanCase
        $supportMarker = SupportRegister71::addMarker($admin, $withExistingPlan, ['code' => 'IM10', 'interval_key' => 'monthly', 'owner_id' => $admin->id]);
        $existingPlan = new SupportPlan(['apprentice_id' => $withExistingPlan->id]);
        $existingPlan->concern_ids = [$supportMarker->support_concern_id];
        $existingPlan->status = 'Active';
        $existingPlan->draft = ['fields' => ['barriers' => 'CONFIDENTIAL_SUPPORT_BARRIERS_TEXT', 'support' => 'CONFIDENTIAL_SUPPORT_PLAN_DETAILS'], 'codes' => [$supportMarker->support_concern_id => 'IM10']];
        $existingPlan->active_plan = ['fields' => ['barriers' => 'CONFIDENTIAL_SUPPORT_BARRIERS_TEXT', 'support' => 'CONFIDENTIAL_SUPPORT_PLAN_DETAILS'], 'codes' => [$supportMarker->support_concern_id => 'IM10']];
        $existingPlan->save();

        TeachingInstruction::create([
            'apprentice_id' => $withExistingPlan->id,
            'draft_text' => 'CONFIDENTIAL_TEACHING_INSTRUCTION',
            'private_note' => 'CONFIDENTIAL_SAFEGUARDING_NOTE',
            'recipient_ids' => [$admin->id],
        ]);

        // Retention record shows Retention Action Plan and Request support, NEVER confidential Support details
        $this->actingAs($admin)->get(route('support.index', [$withExistingPlan, 'register' => 'retention']))
            ->assertOk()
            ->assertSee('Retention Action Plan')
            ->assertSee('Request support')
            ->assertDontSee('CONFIDENTIAL_SUPPORT_BARRIERS_TEXT')
            ->assertDontSee('CONFIDENTIAL_SUPPORT_PLAN_DETAILS')
            ->assertDontSee('CONFIDENTIAL_TEACHING_INSTRUCTION')
            ->assertDontSee('CONFIDENTIAL_SAFEGUARDING_NOTE');

        // Submit referral from Retention (idempotent on same token AND prevents duplicate pending referrals)
        $token = (string) Str::uuid();
        $this->actingAs($admin)->post(route('support.referrals.store', $apprentice), [
            'reason' => 'Repeated absences linked to anxiety around assessments.',
            'request_token' => $token,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($admin)->post(route('support.referrals.store', $apprentice), [
            'reason' => 'Repeated absences linked to anxiety around assessments.',
            'request_token' => $token,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($admin)->post(route('support.referrals.store', $apprentice), [
            'reason' => 'Second click with new token while pending.',
            'request_token' => (string) Str::uuid(),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(1, SupportReferral::where('apprentice_id', $apprentice->id)->count());
        $referral = SupportReferral::where('apprentice_id', $apprentice->id)->firstOrFail();

        // Support Register displays the pending referral in Referrals to review
        $this->actingAs($admin)->get(route('support.worklist', ['register' => 'support']))
            ->assertOk()
            ->assertSee('Referrals to review')
            ->assertSee('ReferralCase')
            ->assertSee('Repeated absences linked to anxiety around assessments.');

        // Opening a new Support Plan without an active Support marker is rejected
        $this->actingAs($admin)->post(route('support.referrals.review', $referral), [
            'version' => $referral->version,
            'decision' => 'open_plan',
            'outcome_note' => 'Accepted for Support Plan.',
        ])->assertSessionHasErrors('marker_code');

        // Selecting an active Support marker in the same workflow succeeds and redirects to new Support Plan
        $this->actingAs($admin)->post(route('support.referrals.review', $referral), [
            'version' => $referral->version,
            'decision' => 'open_plan',
            'marker_code' => 'IM38',
            'marker_interval' => 'monthly',
            'marker_note' => 'Assessment anxiety barriers to learning',
            'outcome_note' => 'Support team accepted referral and opened Support Plan workflow.',
        ])->assertRedirect(route('support.plan.new', [$apprentice, 'register' => 'support']))
            ->assertSessionHasNoErrors();

        $referral->refresh();
        $this->assertSame(SupportReferral::STATUS_PLAN_OPENED, $referral->status);
        $this->assertNotNull($referral->support_concern_id);
        $this->assertDatabaseHas('support_concerns', [
            'apprentice_id' => $apprentice->id,
            'code' => 'IM38',
            'register_area' => 'support',
        ]);

        // Retention record shows referral status and permitted outcome summary
        $this->actingAs($admin)->get(route('support.index', [$apprentice, 'register' => 'retention']))
            ->assertOk()
            ->assertSee('Support Plan opened')
            ->assertSee('Support team accepted referral and opened Support Plan workflow.');

        // Linking a referral when an existing Support Plan exists
        $this->actingAs($admin)->post(route('support.referrals.store', $withExistingPlan), [
            'reason' => 'Employer raised attendance concern.',
            'request_token' => (string) Str::uuid(),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $existingRef = SupportReferral::where('apprentice_id', $withExistingPlan->id)->firstOrFail();
        $this->actingAs($admin)->post(route('support.referrals.review', $existingRef), [
            'version' => $existingRef->version,
            'decision' => 'link_existing',
            'support_plan_id' => $existingPlan->id,
            'outcome_note' => 'Linked to active Support Plan for ongoing review.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $existingRef->refresh();
        $this->assertSame(SupportReferral::STATUS_LINKED_EXISTING, $existingRef->status);
        $this->assertSame($existingPlan->id, $existingRef->support_plan_id);
    }

    public function test_sr04_weekly_meeting_scopes_support_and_retention_views_and_preserves_other_markers(): void
    {
        $admin = $this->admin();
        $first = Apprentice::factory()->create(['first_name' => 'Aaron', 'last_name' => 'Alpha']);
        $second = Apprentice::factory()->create(['first_name' => 'Bella', 'last_name' => 'Beta']);

        $firstSupport = SupportRegister71::addMarker($admin, $first, ['code' => 'IM1', 'interval_key' => 'monthly', 'owner_id' => $admin->id]);
        $firstRetentionA = SupportRegister71::addMarker($admin, $first, ['code' => 'IM36', 'interval_key' => 'monthly', 'owner_id' => $admin->id]);
        $firstRetentionB = SupportRegister71::addMarker($admin, $first, ['code' => 'IM34', 'interval_key' => 'monthly', 'owner_id' => $admin->id]);
        SupportRegister71::addMarker($admin, $second, ['code' => 'IM39', 'interval_key' => 'monthly', 'owner_id' => $admin->id]);

        // Retention meeting view shows Retention markers only (IM36, IM34) and next apprentice Beta (IM39)
        $meetingRetention = $this->actingAs($admin)->get(route('support.worklist', [
            'register' => 'retention',
            'view' => 'needs-review',
            'meeting' => $first->id,
        ]))->assertOk()
            ->assertSee('Support and Retention meeting')
            ->assertSee('IM36')
            ->assertSee('IM34')
            ->assertDontSee('IM1 · Dyslexia')
            ->assertSee('Next apprentice')
            ->assertSee('Bella Beta');

        // Reviewing IM36 leaves IM34 and IM1 review dates and first_review_completed completely intact
        $im34DueBefore = $firstRetentionB->next_due_date->toDateString();
        $im1DueBefore = $firstSupport->next_due_date->toDateString();

        $this->actingAs($admin)->post(route('support-register71.review', $firstRetentionA), [
            'version' => $firstRetentionA->version,
            'kind' => 'formal_review',
            'review_date' => today()->toDateString(),
            'interval_key' => 'fortnightly',
            'review_outcome_code' => 'continue-support',
            'note' => 'Attendance improved this week.',
            'after_review' => 'next',
            'next_meeting' => $second->id,
            'meeting_filters' => ['register' => 'retention', 'view' => 'needs-review'],
        ])->assertRedirect(route('support.worklist', [
            'meeting' => $second->id,
            'register' => 'retention',
            'view' => 'needs-review',
        ]))->assertSessionHasNoErrors();

        $firstRetentionA->refresh();
        $firstRetentionB->refresh();
        $firstSupport->refresh();

        $this->assertTrue($firstRetentionA->first_review_completed);
        $this->assertFalse($firstRetentionB->first_review_completed);
        $this->assertSame($im34DueBefore, $firstRetentionB->next_due_date->toDateString());
        $this->assertFalse($firstSupport->first_review_completed);
        $this->assertSame($im1DueBefore, $firstSupport->next_due_date->toDateString());

        // Support meeting view shows only Alpha (IM1) and does NOT include Beta (Retention-only)
        $this->actingAs($admin)->get(route('support.worklist', [
            'register' => 'support',
            'view' => 'needs-review',
            'meeting' => $first->id,
        ]))->assertOk()
            ->assertSee('IM1')
            ->assertDontSee('IM36 · Attendance issues')
            ->assertDontSee('Bella Beta');
    }

    public function test_sr05_permissions_remain_enforced_across_registers_and_referrals(): void
    {
        $admin = $this->admin();
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $apprenticeUser = User::factory()->create(['role' => 'apprentice', 'active' => true, 'email_verified_at' => now()]);
        $apprentice = Apprentice::factory()->create(['tutor_id' => $tutor->id, 'user_id' => $apprenticeUser->id]);

        $concern = new SupportConcern([
            'apprentice_id' => $apprentice->id,
            'raised_by' => $admin->id,
            'initial_note' => 'Legacy IM40',
        ]);
        $concern->code = 'IM40';
        $concern->other_code = 'Legacy IM40';
        $concern->save();

        foreach ([$tutor, $apprenticeUser] as $unauthorised) {
            $this->actingAs($unauthorised)->get(route('support.worklist', ['register' => 'support']))->assertForbidden();
            $this->actingAs($unauthorised)->get(route('support.worklist', ['register' => 'retention']))->assertForbidden();
            $this->actingAs($unauthorised)->post(route('support.referrals.store', $apprentice), [
                'reason' => 'Unauthorised attempt',
                'request_token' => (string) Str::uuid(),
            ])->assertForbidden();
            $this->actingAs($unauthorised)->post(route('support.assign-register', $concern), [
                'register_area' => 'support',
            ])->assertForbidden();
        }
    }

    public function test_patch03_1_separate_retention_only_support_only_and_tutor_only_role_isolation(): void
    {
        $admin = $this->admin();
        $retentionStaff = User::factory()->create(['role' => 'staff', 'active' => true, 'email_verified_at' => now()]);
        $supportStaff = User::factory()->create(['role' => 'staff', 'active' => true, 'email_verified_at' => now()]);
        $tutorOnly = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);

        // Grant Retention-only and Support-only via /staff-support-permissions
        $this->actingAs($admin)->post(route('support.permissions.save', $retentionStaff), [
            'version' => 0,
            'duty' => 'retention',
            'scope' => 'all',
            'reason' => 'Fictional Retention-only test staff',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($admin)->post(route('support.permissions.save', $supportStaff), [
            'version' => 0,
            'duty' => 'support',
            'scope' => 'all',
            'reason' => 'Fictional Support-only test staff',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $apprentice = Apprentice::factory()->create(['first_name' => 'Jamie', 'last_name' => 'RoleCheck', 'tutor_id' => $tutorOnly->id]);

        // Retention-only adds IM40 in Retention Register and reopens it in Retention Register
        $this->actingAs($retentionStaff)->post(route('support-register71.add-marker'), [
            'apprentice_id' => $apprentice->id,
            'code' => 'IM40',
            'interval_key' => 'monthly',
            'owner_id' => $retentionStaff->id,
            'note' => 'Fictional retention IM40 reason',
            'register_area' => 'retention',
            'expected_area' => 'retention',
        ])->assertRedirect(route('support.worklist', ['view' => 'needs-review', 'register' => 'retention']))
            ->assertSessionHasNoErrors();

        $this->actingAs($retentionStaff)->get(route('support.worklist', ['register' => 'retention', 'view' => 'all']))
            ->assertOk()
            ->assertSee('RoleCheck')
            ->assertSee('IM40');

        // Support-only adds a Support marker and confidential Support Plan
        $supportSched = SupportRegister71::addMarker($supportStaff, $apprentice, [
            'code' => 'IM10',
            'interval_key' => 'monthly',
            'owner_id' => $supportStaff->id,
        ]);
        $plan = new SupportPlan(['apprentice_id' => $apprentice->id]);
        $plan->concern_ids = [$supportSched->support_concern_id];
        $plan->status = 'Active';
        $plan->draft = ['fields' => ['barriers' => 'PRIVATE_SUPPORT_BARRIERS', 'support' => 'PRIVATE_SUPPORT_NOTES'], 'codes' => [$supportSched->support_concern_id => 'IM10']];
        $plan->active_plan = ['fields' => ['barriers' => 'PRIVATE_SUPPORT_BARRIERS', 'support' => 'PRIVATE_SUPPORT_NOTES'], 'codes' => [$supportSched->support_concern_id => 'IM10']];
        $plan->save();

        // Retention-only submits Request support
        $this->actingAs($retentionStaff)->post(route('support.referrals.store', $apprentice), [
            'reason' => 'Attendance drop linked to wellbeing',
            'request_token' => (string) Str::uuid(),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $referral = SupportReferral::where('apprentice_id', $apprentice->id)->firstOrFail();

        // Retention-only CANNOT review the referral or access Support Register / Support Plan / direct Support record
        $this->actingAs($retentionStaff)->post(route('support.referrals.review', $referral), [
            'version' => $referral->version,
            'decision' => 'decline',
            'outcome_note' => 'Unauthorised review',
        ])->assertForbidden();
        $this->actingAs($retentionStaff)->get(route('support.worklist', ['register' => 'support']))->assertForbidden();
        $this->actingAs($retentionStaff)->get(route('support.index', [$apprentice, 'register' => 'support']))->assertForbidden();
        $this->actingAs($retentionStaff)->get(route('support.index', $apprentice))->assertForbidden();
        $this->actingAs($retentionStaff)->get(route('support.plan', [$apprentice, $plan]))->assertForbidden();

        // Support-only CAN review the referral and link to existing Support Plan, CANNOT access Retention Register
        $this->actingAs($supportStaff)->get(route('support.worklist', ['register' => 'retention']))->assertForbidden();
        $this->actingAs($supportStaff)->get(route('support.index', [$apprentice, 'register' => 'retention']))->assertForbidden();
        $this->actingAs($supportStaff)->post(route('support.referrals.review', $referral), [
            'version' => $referral->version,
            'decision' => 'link_existing',
            'support_plan_id' => $plan->id,
            'outcome_note' => 'Linked to active Support Plan for ongoing review.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        // Retention-only signs back in and sees permitted referral outcome, NEVER private Support Plan content
        $this->actingAs($retentionStaff)->get(route('support.index', [$apprentice, 'register' => 'retention']))
            ->assertOk()
            ->assertSee('Linked to existing Support Plan')
            ->assertSee('Linked to active Support Plan for ongoing review.')
            ->assertDontSee('PRIVATE_SUPPORT_BARRIERS')
            ->assertDontSee('PRIVATE_SUPPORT_NOTES');

        // Tutor-only is denied both registers and private Support Plan
        $this->actingAs($tutorOnly)->get(route('support.worklist', ['register' => 'support']))->assertForbidden();
        $this->actingAs($tutorOnly)->get(route('support.worklist', ['register' => 'retention']))->assertForbidden();
        $this->actingAs($tutorOnly)->get(route('support.index', [$apprentice, 'register' => 'retention']))->assertForbidden();
        $this->actingAs($tutorOnly)->get(route('support.index', [$apprentice, 'register' => 'support']))->assertForbidden();
        $this->actingAs($tutorOnly)->get(route('support.plan', [$apprentice, $plan]))->assertForbidden();
    }
}
