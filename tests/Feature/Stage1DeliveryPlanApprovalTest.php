<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\ApprenticeSetupDraft68 as Draft;
use App\Models\Employer;
use App\Models\IndividualDeliveryPlan;
use App\Models\Programme;
use App\Models\ProgrammeSetupTemplate68 as Template;
use App\Models\ProgressReviewDraft;
use App\Models\User;
use App\Support\DeliveryPlan;
use App\Support\GuidedSetup68 as Setup;
use App\Support\Rpl68;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class Stage1DeliveryPlanApprovalTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function actor(string $role = 'admin', ?string $name = null): User
    {
        $u = User::factory()->create(array_filter(['name' => $name, 'role' => $role, 'active' => true, 'email_verified_at' => now()]));
        $u->role = $role;
        $u->save();

        return $u;
    }

    private function setupFixture(?string $agreementRef = 'Employer Agreement 2026-01'): array
    {
        $adminA = $this->actor('admin', 'Fictional Admin A');
        $adminB = $this->actor('admin', 'Fictional Admin B');
        $ceo = $this->actor('ceo', 'Fictional CEO');
        $tutor = $this->actor('tutor', 'Fictional Tutor');

        $programme = Programme::firstOrCreate(
            ['standard_code' => 'ST0499', 'version' => '1.3'],
            ['name' => 'Autocare Technician L2', 'level' => 2, 'active' => true]
        );
        $source = json_decode((string) file_get_contents(resource_path('data/setup68-templates/ST0499_v1.3_autocare.json')), true, 512, JSON_THROW_ON_ERROR);
        $template = Template::create([
            'programme_id' => $programme->id,
            'template' => $source,
            'source_hash' => Rpl68::templateHash($source),
            'active' => true,
        ]);
        $employer1 = Employer::create(['reference' => 'EMP-STG1-A', 'name' => 'Fictional First Garage']);
        $employer2 = Employer::create(['reference' => 'EMP-STG1-B', 'name' => 'Fictional Second Garage']);

        $this->actingAs($adminA);
        $this->post(route('setup68.create'))->assertRedirect();
        $draft = Draft::where('owner_id', $adminA->id)->firstOrFail();

        $save = function (int $step, array $data) use (&$draft): void {
            $this->post(route('setup68.save', [$draft, $step]), ['version' => $draft->version, 'data' => $data])
                ->assertRedirect()->assertSessionHasNoErrors();
            $draft = $draft->fresh();
        };

        $save(1, ['reference' => 'STG1-TEST-01', 'first_name' => 'Alex', 'last_name' => 'Fictional', 'email' => 'alex.stg1@example.invalid']);
        $save(2, ['state' => 'none']);
        $save(3, ['template_id' => $template->id, 'start_date' => '2026-11-18', 'tutor_id' => $tutor->id]);
        $save(4, ['mode' => 'none', 'remaining_confirmed' => true]);
        $empData = ['id' => $employer1->id];
        if ($agreementRef !== null) {
            $empData['agreement_ref'] = $agreementRef;
        }
        $save(5, $empData);

        $this->post(route('setup68.confirm', $draft), ['version' => $draft->version, 'confirmed' => 1])
            ->assertRedirect()->assertSessionHasNoErrors();

        $apprentice = Apprentice::findOrFail($draft->fresh()->apprentice_id);
        $plan = IndividualDeliveryPlan::where('apprentice_id', $apprentice->id)->firstOrFail();

        return [$apprentice, $plan, $adminA, $adminB, $ceo, $tutor, $employer1, $employer2, $draft->fresh()];
    }

    public function test_d1_setup_creates_complete_draft_and_single_button_confirmation_works_for_independent_approver(): void
    {
        [$apprentice, $plan, $adminA, $adminB, $ceo, $tutor] = $this->setupFixture();

        // D1=B: Setup does NOT auto-approve; creates a complete draft prepared by adminA
        $this->assertNull(DeliveryPlan::approved($apprentice));
        $this->assertFalse($plan->active);
        $this->assertSame([$adminA->id], $plan->draft['authors']);
        $this->assertSame(626.5, (float) $plan->draft['details']['target_hours']);
        $this->assertSame('Employer Agreement 2026-01', $plan->draft['details']['release_ref']);

        // Section 2 editable form and old 4 checkboxes are removed from delivery plan UI
        $this->actingAs($adminA)->get(route('delivery.show', $apprentice))
            ->assertOk()
            ->assertDontSee('name="source_checked"', false)
            ->assertDontSee('Save plan details')
            ->assertSee('Controlled plan references and sources')
            ->assertSee('Employer Agreement 2026-01')
            ->assertSee('Fictional Admin A')
            ->assertSee('You prepared or edited this draft version on')
            ->assertDontSee('<button class="primary">Confirm delivery plan</button>', false);

        // Preparer (adminA) is refused with exact clear reason, leaving plan & history unchanged
        $historyBefore = count($plan->history);
        $this->actingAs($adminA)->post(route('delivery.approve', $apprentice), [
            'version' => $plan->version,
            'draft_hash' => DeliveryPlan::draftHash($plan->draft),
        ])->assertSessionHasErrors('version');
        $this->assertNull(DeliveryPlan::approved($apprentice));
        $this->assertCount($historyBefore, $plan->fresh()->history);

        // Tutor (non-manager) is forbidden
        $this->actingAs($tutor)->post(route('delivery.approve', $apprentice), [
            'version' => $plan->version,
        ])->assertForbidden();

        // Different eligible approver (adminB) sees the single Confirm delivery plan button
        $this->actingAs($adminB)->get(route('delivery.show', $apprentice))
            ->assertOk()
            ->assertSee('Confirm delivery plan')
            ->assertSee('Fictional Admin A');

        // Stale draft_hash is rejected so a changed draft must be re-reviewed first
        $this->actingAs($adminB)->post(route('delivery.approve', $apprentice), [
            'version' => $plan->version,
            'draft_hash' => str_repeat('a', 64),
        ])->assertSessionHasErrors('version');
        $this->assertNull(DeliveryPlan::approved($apprentice));

        // Single-action confirmation succeeds with version + draft_hash (no 4 checkboxes needed)
        $this->actingAs($adminB)->post(route('delivery.approve', $apprentice), [
            'version' => $plan->version,
            'draft_hash' => DeliveryPlan::draftHash($plan->draft),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $approved = DeliveryPlan::approved($apprentice->fresh());
        $this->assertNotNull($approved);
        $this->assertSame($adminB->id, $approved['approved_by']);
        $this->assertSame(626.5, (float) $approved['details']['target_hours']);

        // Approved plan is now immediately recognised by Progress Reviews
        $this->actingAs($tutor)->get(route('reviews.create', $apprentice))
            ->assertOk()
            ->assertDontSee('A current approved training plan is needed');
    }

    public function test_employer_change_shows_refresh_first_even_for_preparer_then_independent_approver_confirms(): void
    {
        [$apprentice, $plan, $adminA, $adminB, $ceo, $tutor, $employer1, $employer2] = $this->setupFixture();

        // Initial confirmation by adminB
        $this->actingAs($adminB)->post(route('delivery.approve', $apprentice), [
            'version' => $plan->version,
            'draft_hash' => DeliveryPlan::draftHash($plan->draft),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $oldApproved = $plan->fresh()->approved;

        // Employer changes (mirrors fictional apprentice 261 scenario)
        $apprentice->employer_id = $employer2->id;
        $apprentice->save();

        // Stale details check runs FIRST — even adminA (original preparer) sees "employer has changed" + Refresh button
        $this->actingAs($adminA)->get(route('delivery.show', $apprentice))
            ->assertOk()
            ->assertSee('Refresh needed before confirmation')
            ->assertSee('The employer has changed since this draft was saved')
            ->assertSee('Refresh draft from current apprentice details');

        // Direct confirmation attempt by adminA returns the employer-changed message (NOT independent-approver)
        $this->actingAs($adminA)->post(route('delivery.approve', $apprentice), [
            'version' => $plan->fresh()->version,
        ])->assertSessionHasErrors(['version' => 'The employer has changed since this draft was saved. Refresh the plan from the current apprentice details before it can be confirmed.']);

        // adminB refreshes the draft against the new employer — keeps 626.50h and all 12 agreed block dates
        $beforeBlocks = $plan->fresh()->draft['blocks'];
        $this->actingAs($adminB)->post(route('delivery.refresh', $apprentice), [
            'version' => $plan->fresh()->version,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $refreshed = $plan->fresh();
        $this->assertSame([$adminB->id], $refreshed->draft['authors']);
        $this->assertSame($beforeBlocks, $refreshed->draft['blocks']);
        $this->assertSame(626.5, (float) $refreshed->draft['details']['target_hours']);
        $this->assertSame($employer2->id, $refreshed->draft['identity']['employer_id']);
        // Historic approved snapshot untouched until new version is confirmed
        $this->assertSame($oldApproved, $refreshed->approved);

        // adminB (who refreshed it) cannot confirm their own refreshed draft
        $this->actingAs($adminB)->post(route('delivery.approve', $apprentice), [
            'version' => $refreshed->version,
            'draft_hash' => DeliveryPlan::draftHash($refreshed->draft),
        ])->assertSessionHasErrors('version');

        // adminA (different eligible approver) CAN now confirm the refreshed draft
        $this->actingAs($adminA)->post(route('delivery.approve', $apprentice), [
            'version' => $refreshed->version,
            'draft_hash' => DeliveryPlan::draftHash($refreshed->draft),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $newApproved = DeliveryPlan::approved($apprentice->fresh());
        $this->assertNotNull($newApproved);
        $this->assertSame($adminA->id, $newApproved['approved_by']);
        $this->assertSame($employer2->id, $newApproved['identity']['employer_id']);
        $this->assertSame(626.5, (float) $newApproved['details']['target_hours']);
    }

    public function test_d4_missing_employer_release_is_flagged_with_source_link_and_blocks_confirmation(): void
    {
        [$apprentice, $plan, $adminA, $adminB] = $this->setupFixture(agreementRef: null);

        // D4: when employer agreement reference is missing in setup, delivery plan flags the gap & links to source
        $this->actingAs($adminB)->get(route('delivery.show', $apprentice))
            ->assertOk()
            ->assertSee('Employer release arrangements are not recorded on the linked employer agreement.')
            ->assertSee('Employer release arrangements are missing from the linked employer agreement in Apprentice Setup')
            ->assertDontSee('<button class="primary">Confirm delivery plan</button>', false);

        // Confirmation is blocked until completed at the source
        $this->actingAs($adminB)->post(route('delivery.approve', $apprentice), [
            'version' => $plan->version,
            'draft_hash' => DeliveryPlan::draftHash($plan->draft),
        ])->assertSessionHasErrors('version');
        $this->assertNull(DeliveryPlan::approved($apprentice));
    }

    public function test_recovers_apprentice_261_scenario_where_calendar_save_wiped_details_and_both_admins_became_authors(): void
    {
        [$apprentice, $plan, $adminA, $adminB, $ceo, $tutor, $employer1, $employer2] = $this->setupFixture();

        // Initially confirmed under employer 1 (mirrors 261 setup on 8 Dec)
        $this->actingAs($adminB)->post(route('delivery.approve', $apprentice), [
            'version' => $plan->version,
            'draft_hash' => DeliveryPlan::draftHash($plan->draft),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $approvedBlocks = $plan->fresh()->approved['blocks'];

        // Employer changes (9 Dec), then Admin A saves calendar (wiping draft.details), then Admin B saves calendar + curriculum
        $apprentice->employer_id = $employer2->id;
        $apprentice->save();

        $calendarInput = array_map(fn ($b) => ['start' => $b['start'], 'end' => $b['end'], 'hours' => $b['hours']], $approvedBlocks);
        $this->actingAs($adminA)->post(route('delivery.calendar', $apprentice), [
            'version' => $plan->fresh()->version,
            'blocks' => $calendarInput,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($adminB)->post(route('delivery.calendar', $apprentice), [
            'version' => $plan->fresh()->version,
            'blocks' => $calendarInput,
        ])->assertRedirect()->assertSessionHasNoErrors();

        // Draft now has BOTH adminA and adminB as authors AND draft.details is wiped!
        $corrupted = $plan->fresh();
        $corruptedBlocks = $corrupted->draft['blocks'];
        $this->assertSame([$adminA->id, $adminB->id], $corrupted->draft['authors']);
        $this->assertArrayNotHasKey('details', $corrupted->draft);

        // Stage 1 immediately detects missing details and offers one-click Refresh
        $this->actingAs($ceo)->get(route('delivery.show', $apprentice))
            ->assertOk()
            ->assertSee('Refresh needed before confirmation')
            ->assertSee('Refresh draft from current apprentice details');

        // CEO clicks Refresh -> restores 626.50h, controlled references, rpl_binding & release_ref while resetting authors to [ceo]
        $this->actingAs($ceo)->post(route('delivery.refresh', $apprentice), [
            'version' => $corrupted->version,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $refreshed = $plan->fresh();
        $this->assertSame([$ceo->id], $refreshed->draft['authors']);
        $this->assertSame(626.5, (float) $refreshed->draft['details']['target_hours']);
        $this->assertSame($corruptedBlocks, $refreshed->draft['blocks']);
        foreach ($approvedBlocks as $idx => $block) {
            $this->assertSame($block['start'], $refreshed->draft['blocks'][$idx]['start']);
            $this->assertSame($block['end'], $refreshed->draft['blocks'][$idx]['end']);
            $this->assertEquals((float) $block['hours'], (float) $refreshed->draft['blocks'][$idx]['hours']);
        }
        $this->assertNotEmpty($refreshed->draft['rpl_binding']);

        // Either Admin A or Admin B (who did NOT refresh it) can now confirm in one click!
        $this->actingAs($adminA)->post(route('delivery.approve', $apprentice), [
            'version' => $refreshed->version,
            'draft_hash' => DeliveryPlan::draftHash($refreshed->draft),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $final = DeliveryPlan::approved($apprentice->fresh());
        $this->assertNotNull($final);
        $this->assertSame($adminA->id, $final['approved_by']);
        $this->assertSame(626.5, (float) $final['details']['target_hours']);
        $this->assertSame($employer2->id, $final['identity']['employer_id']);

        // Review 5 immediately recognises the confirmed plan
        $this->actingAs($tutor)->get(route('reviews.create', $apprentice))
            ->assertOk()
            ->assertDontSee('A current approved training plan is needed');
    }
}
