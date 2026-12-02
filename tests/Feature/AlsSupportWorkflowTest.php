<?php

namespace Tests\Feature;

use App\Models\AlsSupportRecord;
use App\Models\Apprentice;
use App\Models\SupportPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AlsSupportWorkflowTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function fixture(): array
    {
        $this->travelTo(now()->setDate(2026, 11, 30)->setTime(12, 0));
        $learner = User::factory()->create(['role' => 'apprentice', 'name' => 'Alex Taylor']);
        $apprentice = Apprentice::factory()->create(['user_id' => $learner->id, 'first_name' => 'Alex', 'last_name' => 'Taylor', 'start_date' => '2026-09-07']);
        $plan = SupportPlan::create(['apprentice_id' => $apprentice->id, 'concern_ids' => [], 'draft' => []]);

        return [
            $plan,
            User::factory()->create(['role' => 'inclusion_member']),
            User::factory()->create(['role' => 'inclusion_lead']),
            $learner,
        ];
    }

    private function assessment(): array
    {
        return [
            'assessed_on' => '2026-10-27', 'assessor' => 'Fictional assessor',
            'assessment_results_held' => 1, 'need' => 'Alex needs support following written steps.',
            'impact' => 'Alex would struggle to complete practical inspections independently.',
            'adjustments' => 'Step-by-step checklist and individual check-ins.',
            'intended_outcome' => 'Complete two inspections with fewer prompts.',
            'delivery_arrangement' => 'Inclusion specialist reviews progress weekly.',
            'starts_on' => '2026-11-02',
        ];
    }

    private function evidence(): array
    {
        return [
            'month' => '2026-11', 'delivered_on' => '2026-11-23', 'delivered_by' => 'Fictional specialist',
            'delivery_reference' => 'Delivery log DL-011', 'cost' => '96.00',
            'cost_reference' => 'Cost record C-011', 'delivery_note' => 'Four check-ins. One prompt in the final session.',
        ];
    }

    private function save(SupportPlan $plan, string $operation, int $version, array $fields)
    {
        return $this->from(route('support.plan.als', $plan))
            ->post(route('support.plan.als.save', [$plan, $operation]), ['version' => $version, ...$fields]);
    }

    private function signPlan(SupportPlan $plan, User $learner, int $version): void
    {
        $this->actingAs($learner)->post(route('experience.als-agreement.sign', $plan), [
            'assessment_version' => $version, 'signature' => 'Alex Taylor', 'confirmed' => 1,
            'sharing_limit' => 'adjustments',
        ])->assertSessionHasNoErrors()->assertRedirect(route('experience.als-agreement', $plan));
    }

    public function test_staff_are_guided_from_fictional_assessment_to_internal_decision_and_review(): void
    {
        [$plan, $member, $lead, $learner] = $this->fixture();
        $this->actingAs($member)->get(route('support.plan', [$plan->apprentice, $plan]))
            ->assertOk()->assertSee('Open ALS record')->assertSee(route('support.plan.als', $plan), false);
        $this->get(route('support.plan.als', $plan))->assertOk()->assertSee('Alex Taylor')->assertSee('7 Sep 2026')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->save($plan, 'assessment', 0, $this->assessment())->assertSessionHasNoErrors();
        $evidencePage = route('support.plan.als', ['plan' => $plan, 'step' => 'evidence', 'month' => '2026-11']);
        $this->get($evidencePage)->assertOk()->assertSee('Record dated apprentice agreement')->assertSee('Record this month')
            ->assertDontSee('Record internal decision');
        $signaturePage = route('experience.als-agreement', $plan);
        $this->actingAs($learner)->get($signaturePage)->assertNotFound();
        $this->actingAs($member)->get($signaturePage)->assertForbidden();
        $this->save($plan, 'send', 1, [])->assertSessionHasNoErrors();
        $this->actingAs($learner)->get(route('experience.home'))->assertSee('Read and sign your support plan');
        $this->get($signaturePage)->assertOk()->assertSee('Sign and return to GTA')
            ->assertSee('Share only my workplace adjustments')->assertDontSee('Monthly decision');
        $other = User::factory()->create(['role' => 'apprentice']);
        $this->actingAs($other)->get($signaturePage)->assertForbidden();
        $this->actingAs($learner)->post(route('experience.als-agreement.sign', $plan), [
            'assessment_version' => 1, 'signature' => 'Someone else', 'confirmed' => 1, 'sharing_limit' => 'none',
        ])->assertSessionHasErrors('signature');
        $this->signPlan($plan, $learner, 1);
        $this->get(route('experience.home'))->assertDontSee('Read and sign your support plan');
        $this->actingAs($member)->get(route('support.plan.als', ['plan' => $plan, 'step' => 'agreement']))
            ->assertSee('Signed')->assertSee('Share only my workplace adjustments');
        $this->save($plan, 'evidence', 3, $this->evidence())->assertSessionHasNoErrors();

        $decision = ['month' => '2026-11', 'outcome' => 'ready', 'reason' => 'Verified monthly delivery and cost.', 'rules_checked' => 1];
        $this->save($plan, 'decision', 4, $decision)->assertForbidden();
        $this->actingAs($lead)->get($evidencePage)->assertOk()->assertSee('The plan, agreement and monthly evidence are on record');
        $this->save($plan, 'decision', 4, $decision)->assertSessionHasNoErrors();
        $this->get($evidencePage)->assertOk()->assertSee('Ready for authorised claim')->assertDontSee('Previous decisions')->assertSee('Delivery log DL-011');
        $this->save($plan, 'review', 5, [
            'reviewed_on' => '2026-11-30', 'outcome' => 'continue',
            'impact' => 'Alex completed both inspections with fewer prompts.', 'review_reference' => 'Review R-1',
        ])->assertSessionHasNoErrors();
        $this->get(route('support.plan.als', ['plan' => $plan, 'step' => 'review']))->assertOk()
            ->assertSee('Alex completed both inspections')->assertSee('2027-02-28');

        $stored = AlsSupportRecord::findOrFail($plan->id);
        $savedDecision = $stored->details['months']['2026-11']['decision'];
        $this->assertSame($lead->id, $savedDecision['by']);
        $this->assertSame('Alex Taylor', $savedDecision['agreement']['signature']);
        $this->assertSame($learner->id, $savedDecision['agreement']['by']);
        $this->assertSame('96.00', $savedDecision['evidence']['cost']);
        $this->assertStringNotContainsString('Alex needs support following written steps', DB::table('als_support_records')->value('details'));
        $this->assertDatabaseHas('learning_events', ['event' => 'als_decision_recorded', 'user_id' => $lead->id, 'record_id' => $plan->id]);
        $this->assertSame([], $plan->fresh()->draft);
    }

    public function test_missing_evidence_stale_edits_and_changed_agreement_cannot_pass_the_monthly_check(): void
    {
        [$plan, $member, $lead, $learner] = $this->fixture();
        $this->actingAs($lead);
        $ready = ['month' => '2026-11', 'outcome' => 'ready', 'reason' => 'Checked', 'rules_checked' => 1];
        $this->save($plan, 'decision', 0, $ready)->assertSessionHasErrors('outcome');
        $this->assertDatabaseCount('als_support_records', 0);
        $this->save($plan, 'assessment', 0, $this->assessment())->assertSessionHasNoErrors();
        $this->save($plan, 'evidence', 0, $this->evidence())->assertSessionHasErrors('version');
        $this->save($plan, 'assessment', 1, $this->assessment())->assertSessionHasErrors('version');
        $this->save($plan, 'evidence', 1, [...$this->evidence(), 'cost_reference' => null])->assertSessionHasErrors('cost_reference');
        $this->save($plan, 'evidence', 1, [...$this->evidence(), 'delivered_on' => '2026-10-30'])->assertSessionHasErrors('delivered_on');
        $this->save($plan, 'send', 1, [])->assertSessionHasNoErrors();
        $this->signPlan($plan, $learner, 1);
        $this->actingAs($lead);
        $this->save($plan, 'evidence', 3, [...$this->evidence(), 'cost' => '0', 'cost_reference' => null])->assertSessionHasNoErrors();
        $this->save($plan, 'decision', 4, $ready)->assertSessionHasErrors('outcome');
        $this->save($plan, 'evidence', 4, $this->evidence())->assertSessionHasNoErrors();
        $this->save($plan, 'decision', 5, $ready)->assertSessionHasNoErrors();
        $this->save($plan, 'evidence', 6, $this->evidence())->assertSessionHasErrors('month');
        $this->save($plan, 'assessment', 6, [...$this->assessment(), 'adjustments' => 'Revised support'])->assertSessionHasNoErrors();
        $this->save($plan, 'decision', 7, $ready)->assertSessionHasErrors('outcome');
        $stored = AlsSupportRecord::findOrFail($plan->id)->details;
        $this->assertSame('ready', $stored['months']['2026-11']['decision']['outcome']);
        $this->assertSame('Alex Taylor', $stored['previous_plans'][0]['agreement']['signature']);

        $this->save($plan, 'decision', 7, [...$ready, 'outcome' => 'hold'])->assertSessionHasNoErrors();
        $this->save($plan, 'send', 8, [])->assertSessionHasNoErrors();
        $this->actingAs($learner)->post(route('experience.als-agreement.sign', $plan), [
            'assessment_version' => 1, 'signature' => 'Alex Taylor', 'confirmed' => 1, 'sharing_limit' => 'none',
        ])->assertSessionHasErrors('signature');
        $this->signPlan($plan, $learner, 2);
        $this->actingAs($lead);
        $this->save($plan, 'evidence', 10, $this->evidence())->assertSessionHasNoErrors();
        $this->save($plan, 'review', 11, [
            'reviewed_on' => '2026-11-20', 'outcome' => 'stop', 'impact' => 'Support stopped.', 'review_reference' => 'Review R-2',
        ])->assertSessionHasNoErrors();
        $this->save($plan, 'decision', 12, $ready)->assertSessionHasErrors('outcome');
        $this->save($plan, 'review', 12, [
            'reviewed_on' => '2026-11-24', 'outcome' => 'continue', 'impact' => 'Restart.', 'review_reference' => 'Review R-3',
        ])->assertSessionHasErrors('outcome');
    }

    public function test_als_screen_and_writes_are_restricted_and_closed_plans_are_read_only(): void
    {
        [$plan, $member] = $this->fixture();
        $url = route('support.plan.als', $plan);
        foreach (['employer', 'apprentice', 'tutor'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->get($url)->assertForbidden();
            $this->save($plan, 'assessment', 0, $this->assessment())->assertForbidden();
        }
        $plan->forceFill(['status' => 'Closed'])->save();
        $this->actingAs($member)->get($url)->assertOk()->assertSee('read only')->assertDontSee('Save assessment and plan');
        $this->save($plan, 'assessment', 0, $this->assessment())->assertSessionHasErrors('version');
        $this->assertDatabaseCount('als_support_records', 0);
    }
}
