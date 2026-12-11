<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\ApprenticeSetupDraft68 as Draft;
use App\Models\Employer;
use App\Models\IndividualDeliveryPlan;
use App\Models\Programme;
use App\Models\ProgrammeSetupTemplate68 as Template;
use App\Models\User;
use App\Support\DeliveryPlan;
use App\Support\GuidedSetup68 as Setup;
use App\Support\Rpl68;
use App\Support\RplPlanDates69;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class Stage2RplDateCalculationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create([
            'role' => 'admin',
            'active' => true,
            'email_verified_at' => now(),
        ]);
    }

    private function ceo(): User
    {
        return User::factory()->create([
            'role' => 'ceo',
            'active' => true,
            'email_verified_at' => now(),
        ]);
    }

    private function templateFromJson(string $code, string $version, string $name, int $level, string $file): array
    {
        $programme = Programme::firstOrCreate(
            ['standard_code' => $code, 'version' => $version],
            ['name' => $name, 'level' => $level, 'active' => true]
        );
        $data = json_decode(
            file_get_contents(resource_path('data/setup68-templates/'.$file)),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $data['source_approval_ref'] = 'STAGE2-TEST-'.$code;

        $template = Template::create([
            'programme_id' => $programme->id,
            'template' => $data,
            'source_hash' => Rpl68::hash($data),
            'version' => 1,
            'active' => true,
        ]);

        return [$programme, $template, $data];
    }

    private function startDraftWithSteps1To3(User $admin, Template $template, string $reference, string $startDate = '2027-01-11'): Draft
    {
        $this->actingAs($admin)->withSession(['auth_version' => $admin->auth_version]);
        $this->post(route('setup68.create'))->assertRedirect();
        $draft = Draft::orderByDesc('created_at')->firstOrFail();

        $this->post(route('setup68.save', [$draft, 1]), [
            'version' => $draft->version,
            'data' => [
                'reference' => $reference,
                'first_name' => 'Alex',
                'last_name' => 'StageTwo',
                'email' => strtolower($reference).'@example.invalid',
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->post(route('setup68.save', [$draft->fresh(), 2]), [
            'version' => $draft->fresh()->version,
            'data' => ['state' => 'none'],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->post(route('setup68.save', [$draft->fresh(), 3]), [
            'version' => $draft->fresh()->version,
            'data' => ['template_id' => $template->id, 'start_date' => $startDate],
        ])->assertRedirect()->assertSessionHasNoErrors();

        return $draft->fresh();
    }

    public static function fourProgrammes(): array
    {
        return [
            'Autocare ST0499 v1.3' => ['ST0499', '1.3', 'Autocare Technician Level 2', 2, 'ST0499_v1.3_autocare.json'],
            'Heavy Vehicle ST0068 v1.5' => ['ST0068', '1.5', 'Heavy Vehicle Service and Maintenance Technician Level 3', 3, 'ST0068_v1.5_heavy-vehicle.json'],
            'Panel ST0403 v1.3' => ['ST0403', '1.3', 'Vehicle Damage Panel Technician Level 3', 3, 'ST0403_v1.3_panel.json'],
            'Paint ST0448 v1.2' => ['ST0448', '1.2', 'Vehicle Damage Paint Technician Level 3', 3, 'ST0448_v1.2_paint.json'],
        ];
    }

    #[DataProvider('fourProgrammes')]
    public function test_all_four_programmes_enable_hours_based_date_calculation_by_default_for_full_and_reduced_hours(
        string $code,
        string $version,
        string $name,
        int $level,
        string $file
    ): void {
        $admin = $this->admin();
        $approver = $this->ceo();
        [, $template, $data] = $this->templateFromJson($code, $version, $name, $level, $file);
        $employer = Employer::factory()->create(['active' => true]);

        // D2/D3: Default config enables all four programme versions with 6h/week x 46.4 weeks/year and 1-month EPA.
        $policy = RplPlanDates69::policy($data);
        $this->assertSame([
            'hours_per_training_week' => 6,
            'training_weeks_per_year' => 46.4,
            'epa_months' => 1,
        ], $policy);

        // 1. Full-hours case ("No relevant prior learning")
        $fullDraft = $this->startDraftWithSteps1To3($admin, $template, 'S2FULL-'.$code);
        $this->post(route('setup68.save', [$fullDraft, 4]), [
            'version' => $fullDraft->version,
            'action' => 'none',
            'next' => 4,
        ])->assertRedirect(route('setup68.show', [$fullDraft, 4]))->assertSessionHasNoErrors();

        $fullDraft->refresh();
        $expectedFullDates = RplPlanDates69::calculate($policy, '2027-01-11', (float) $data['full_hours']);
        $this->assertSame($expectedFullDates['practical_end'], $fullDraft->payload['plan_dates69']['practical_end']);
        $this->assertSame($expectedFullDates['programme_end'], $fullDraft->payload['plan_dates69']['programme_end']);
        $this->assertFalse($fullDraft->payload['plan_dates69']['is_override']);

        $this->get(route('setup68.show', [$fullDraft, 4]))
            ->assertOk()
            ->assertSee('Calculated planned end dates')
            ->assertSee($expectedFullDates['practical_end'])
            ->assertSee($expectedFullDates['programme_end']);

        // 2. Reduced-hours case (RPL reductions move both dates earlier, counted once)
        $reducedDraft = $this->startDraftWithSteps1To3($admin, $template, 'S2RPL-'.$code);
        $reductions = ['K1' => 100, 'K2' => 100, 'K3' => 100];
        $this->post(route('setup68.save', [$reducedDraft, 4]), [
            'version' => $reducedDraft->version,
            'action' => 'record_rpl',
            'next' => 4,
            'data' => ['mode' => 'applies', 'assessment_ref' => 'S2-RPL-'.$code],
            'reductions' => $reductions,
        ])->assertRedirect(route('setup68.show', [$reducedDraft, 4]))->assertSessionHasNoErrors();

        $reducedDraft->refresh();
        $reviewAfterFirstSave = Setup::review($reducedDraft);
        $expectedReducedDates = RplPlanDates69::calculate(
            $policy,
            '2027-01-11',
            $reviewAfterFirstSave['calculation']['revised_hours_unrounded']
        );
        $this->assertLessThan($expectedFullDates['practical_end'], $expectedReducedDates['practical_end']);
        $this->assertLessThan($expectedFullDates['programme_end'], $expectedReducedDates['programme_end']);
        $this->assertSame($expectedReducedDates['practical_end'], $reducedDraft->payload['plan_dates69']['practical_end']);
        $this->assertSame($expectedReducedDates['programme_end'], $reducedDraft->payload['plan_dates69']['programme_end']);

        // Idempotency: re-saving the same Step 4 reductions keeps hours and dates identical
        $this->post(route('setup68.save', [$reducedDraft, 4]), [
            'version' => $reducedDraft->version,
            'action' => 'record_rpl',
            'next' => 5,
            'data' => ['mode' => 'applies', 'assessment_ref' => 'S2-RPL-'.$code],
            'reductions' => $reductions,
        ])->assertRedirect(route('setup68.show', [$reducedDraft, 5]))->assertSessionHasNoErrors();

        $reducedDraft->refresh();
        $reviewAfterSecondSave = Setup::review($reducedDraft);
        $this->assertSame($reviewAfterFirstSave['calculation']['revised_hours'], $reviewAfterSecondSave['calculation']['revised_hours']);
        $this->assertSame($expectedReducedDates['practical_end'], $reducedDraft->payload['plan_dates69']['practical_end']);
        $this->assertSame($expectedReducedDates['programme_end'], $reducedDraft->payload['plan_dates69']['programme_end']);

        $this->post(route('setup68.save', [$reducedDraft, 5]), [
            'version' => $reducedDraft->version,
            'data' => ['id' => $employer->id, 'agreement_ref' => 'Stage 2 Release Agreement '.$code],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $reducedDraft->refresh();
        $this->post(route('setup68.save', [$reducedDraft, 5]), [
            'version' => $reducedDraft->version,
            'data' => [
                'id' => $employer->id,
                'agreement_ref' => 'Stage 2 Release Agreement '.$code,
                'agreement_verified' => '1',
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame([], Setup::review($reducedDraft->fresh())['issues']);

        $this->get(route('setup68.show', [$reducedDraft->fresh(), 7]))
            ->assertOk()
            ->assertSee($expectedReducedDates['practical_end'])
            ->assertSee($expectedReducedDates['programme_end'])
            ->assertSee('6h/week × 46.4 training weeks/year, 1 month EPA allowance');

        $this->post(route('setup68.confirm', $reducedDraft->fresh()), [
            'version' => $reducedDraft->fresh()->version,
            'confirmed' => '1',
            'practical_end' => $expectedReducedDates['practical_end'],
            'programme_end' => $expectedReducedDates['programme_end'],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $apprentice = Apprentice::where('reference', 'S2RPL-'.$code)->firstOrFail();
        $this->assertSame($expectedReducedDates['programme_end'], $apprentice->planned_end_date->toDateString());

        $plan = IndividualDeliveryPlan::where('apprentice_id', $apprentice->id)->firstOrFail();
        $this->assertNull($plan->approved);
        $this->assertSame($expectedReducedDates['practical_end'], $plan->draft['details']['practical_end_date']);
        $this->assertSame($expectedReducedDates['programme_end'], $plan->draft['details']['apprenticeship_end_date']);
        $this->assertSame($expectedReducedDates['practical_end'], $plan->draft['details']['calculated_practical_end_date']);
        $this->assertSame($expectedReducedDates['programme_end'], $plan->draft['details']['calculated_apprenticeship_end_date']);
        $this->assertArrayNotHasKey('date_override', $plan->draft['details']);
        $this->assertSame($expectedReducedDates['practical_end'], $plan->draft['blocks'][9]['end']);
        $this->assertSame($expectedReducedDates['programme_end'], $plan->draft['blocks'][11]['end']);

        $this->actingAs($approver)->post(route('delivery.approve', $apprentice), [
            'version' => $plan->version,
            'draft_hash' => DeliveryPlan::draftHash($plan->draft),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($approver)->get(route('delivery.pdf', $apprentice))->assertOk();
    }

    public function test_no_prior_learning_and_assessed_zero_reduction_produce_identical_dates(): void
    {
        $admin = $this->admin();
        [, $template] = $this->templateFromJson('ST0499', '1.3', 'Autocare Technician Level 2', 2, 'ST0499_v1.3_autocare.json');
        $draft = $this->startDraftWithSteps1To3($admin, $template, 'S2ZERO-01', '2027-01-11');

        // 1. Save as "No relevant prior learning"
        $this->post(route('setup68.save', [$draft, 4]), [
            'version' => $draft->version,
            'action' => 'none',
            'next' => 4,
        ])->assertRedirect(route('setup68.show', [$draft, 4]))->assertSessionHasNoErrors();

        $draft->refresh();
        $noneDates = $draft->payload['plan_dates69'];
        $noneReview = Setup::review($draft);
        $this->assertSame(626.5, $noneReview['calculation']['revised_hours']);

        // 2. Switch to "Assessed — 0% reduction" via Step 4 HTTP form with required reason
        $this->post(route('setup68.save', [$draft, 4]), [
            'version' => $draft->version,
            'action' => 'record_rpl',
            'next' => 4,
            'data' => [
                'mode' => 'applies',
                'assessment_ref' => 'RPL-ZERO-2027',
                'zero_reduction_reason' => 'Initial skills scan confirmed no relevant reductions apply.',
            ],
            'reductions' => ['K1' => '0'],
        ])->assertRedirect(route('setup68.show', [$draft, 4]))->assertSessionHasNoErrors();

        $draft->refresh();
        $zeroReview = Setup::review($draft);
        $this->assertSame(626.5, $zeroReview['calculation']['revised_hours']);
        $this->assertSame($noneDates['practical_end'], $zeroReview['dates69']['proposed']['practical_end']);
        $this->assertSame($noneDates['programme_end'], $zeroReview['dates69']['proposed']['programme_end']);

        $this->get(route('setup68.show', [$draft, 4]))
            ->assertOk()
            ->assertSee('Assessed — 0% reduction')
            ->assertSee($noneDates['practical_end'])
            ->assertSee($noneDates['programme_end']);
    }

    public function test_date_override_requires_reason_records_audit_trail_and_shows_on_delivery_plan(): void
    {
        $admin = $this->admin();
        $approver = $this->ceo();
        [, $template] = $this->templateFromJson('ST0068', '1.5', 'Heavy Vehicle Service and Maintenance Technician Level 3', 3, 'ST0068_v1.5_heavy-vehicle.json');
        $employer = Employer::factory()->create(['active' => true]);

        $draft = $this->startDraftWithSteps1To3($admin, $template, 'S2OVR-01', '2027-01-11');
        $this->post(route('setup68.save', [$draft, 4]), [
            'version' => $draft->version,
            'action' => 'none',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('setup68.save', [$draft->fresh(), 5]), [
            'version' => $draft->fresh()->version,
            'data' => ['id' => $employer->id, 'agreement_ref' => 'HV Day Release Agreement'],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $draft->refresh();
        $calculated = Setup::review($draft)['dates69']['proposed'];

        // Amending dates without a reason is rejected both on save_dates and on confirm
        $this->from(route('setup68.show', [$draft, 7]))
            ->post(route('setup68.confirm', $draft), [
                'version' => $draft->version,
                'intent' => 'save_dates',
                'confirmed' => '1',
                'practical_end' => '2029-12-07',
                'programme_end' => '2030-01-07',
            ])->assertSessionHasErrors('override_reason');

        $this->from(route('setup68.show', [$draft->fresh(), 7]))
            ->post(route('setup68.confirm', $draft->fresh()), [
                'version' => $draft->fresh()->version,
                'intent' => 'confirm',
                'confirmed' => '1',
                'practical_end' => '2029-12-07',
                'programme_end' => '2030-01-07',
            ])->assertSessionHasErrors('override_reason');
        $this->assertSame(0, Apprentice::count());

        // Saving dates with a short reason succeeds (even when earlier than fallback capacity check)
        $reason = 'Employer cohort block release completes in December 2029 per signed schedule.';
        $this->post(route('setup68.confirm', $draft->fresh()), [
            'version' => $draft->fresh()->version,
            'intent' => 'save_dates',
            'confirmed' => '1',
            'practical_end' => '2029-12-07',
            'programme_end' => '2030-01-07',
            'override_reason' => $reason,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $draft->refresh();
        $this->assertTrue($draft->payload['plan_dates69']['is_override']);
        $this->assertSame($reason, $draft->payload['plan_dates69']['override_reason']);
        $this->assertSame($calculated['practical_end'], $draft->payload['plan_dates69']['calculated_practical_end']);

        // Confirming without re-typing the reason inherits the saved override and reason
        $this->post(route('setup68.confirm', $draft), [
            'version' => $draft->version,
            'intent' => 'confirm',
            'confirmed' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $draft->refresh();
        $this->assertSame('Complete', $draft->state);
        $events = collect($draft->history);
        $this->assertTrue($events->contains(fn ($e) => ($e['event'] ?? null) === 'training_plan_dates_saved' && ($e['reason'] ?? null) === $reason));
        $this->assertTrue($events->contains(fn ($e) => ($e['event'] ?? null) === 'date_override_confirmed' && ($e['reason'] ?? null) === $reason));

        $apprentice = Apprentice::where('reference', 'S2OVR-01')->firstOrFail();
        $plan = IndividualDeliveryPlan::where('apprentice_id', $apprentice->id)->firstOrFail();
        $this->assertTrue($plan->draft['details']['date_override']);
        $this->assertSame($reason, $plan->draft['details']['date_override_reason']);
        $this->assertTrue($plan->draft['details']['date_override_below_capacity']);
        $this->assertSame($calculated['practical_end'], $plan->draft['details']['calculated_practical_end_date']);

        $this->actingAs($approver)->get(route('delivery.show', $apprentice))
            ->assertOk()
            ->assertSee('Overridden from calculated dates')
            ->assertSee($reason)
            ->assertSee($calculated['practical_end']);

        $this->actingAs($approver)->post(route('delivery.approve', $apprentice), [
            'version' => $plan->version,
            'draft_hash' => DeliveryPlan::draftHash($plan->draft),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $plan->refresh();
        $this->assertSame($reason, $plan->approved['details']['date_override_reason']);
        $this->actingAs($approver)->get(route('delivery.pdf', $apprentice))->assertOk();
    }

    public function test_stale_override_shows_effect_requires_decision_and_preserves_existing_approved_plan(): void
    {
        $admin = $this->admin();
        $approver = $this->ceo();
        [, $template] = $this->templateFromJson('ST0499', '1.3', 'Autocare Technician Level 2', 2, 'ST0499_v1.3_autocare.json');
        $employer = Employer::factory()->create(['active' => true]);

        $draft = $this->startDraftWithSteps1To3($admin, $template, 'S2STALE-01', '2027-01-11');
        $this->post(route('setup68.save', [$draft, 4]), [
            'version' => $draft->version,
            'action' => 'none',
        ])->assertRedirect();
        $this->post(route('setup68.save', [$draft->fresh(), 5]), [
            'version' => $draft->fresh()->version,
            'data' => ['id' => $employer->id, 'agreement_ref' => 'Standard day release'],
        ])->assertRedirect();

        // Confirm initially with an explicit override
        $this->post(route('setup68.confirm', $draft->fresh()), [
            'version' => $draft->fresh()->version,
            'confirmed' => '1',
            'practical_end' => '2029-05-15',
            'programme_end' => '2029-06-15',
            'override_reason' => 'Agreed workshop closure adjustment',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $apprentice = Apprentice::where('reference', 'S2STALE-01')->firstOrFail();
        $plan = IndividualDeliveryPlan::where('apprentice_id', $apprentice->id)->firstOrFail();
        $this->actingAs($approver)->post(route('delivery.approve', $apprentice), [
            'version' => $plan->version,
            'draft_hash' => DeliveryPlan::draftHash($plan->draft),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $originalApproved = DeliveryPlan::approved($apprentice);
        $this->assertSame('2029-05-15', $originalApproved['details']['practical_end_date']);

        // Reopen setup as admin and apply RPL so the override becomes stale
        $this->actingAs($admin)->withSession(['auth_version' => $admin->auth_version]);
        $this->post(route('setup68.reopen', $draft->fresh()), [
            'version' => $draft->fresh()->version,
            'reason' => 'Late RPL evidence received',
        ])->assertRedirect();

        $this->post(route('setup68.save', [$draft->fresh(), 4]), [
            'version' => $draft->fresh()->version,
            'action' => 'record_rpl',
            'next' => 5,
            'data' => ['mode' => 'applies', 'assessment_ref' => 'LATE-RPL-01'],
            'reductions' => ['K1' => '100', 'K2' => '100', 'K3' => '100'],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->post(route('setup68.save', [$draft->fresh(), 5]), [
            'version' => $draft->fresh()->version,
            'data' => ['id' => $employer->id, 'agreement_ref' => 'Standard day release', 'agreement_verified' => '1'],
        ])->assertRedirect()->assertSessionHasNoErrors();

        // Existing approved plan stays untouched until a revised draft is confirmed independently
        $this->assertSame($originalApproved['hash'], DeliveryPlan::approved($apprentice)['hash']);

        $draft->refresh();
        $review = Setup::review($draft);
        $this->assertTrue($review['dates69']['stale_override']);
        $newCalculated = $review['dates69']['proposed'];

        $this->get(route('setup68.show', [$draft, 7]))
            ->assertOk()
            ->assertSee('Previous overridden dates:')
            ->assertSee('2029-05-15')
            ->assertSee('Agreed workshop closure adjustment')
            ->assertSee('Newly recalculated dates:')
            ->assertSee($newCalculated['practical_end'])
            ->assertSee($newCalculated['programme_end']);

        // Confirming without choosing override_decision is blocked
        $this->post(route('setup68.confirm', $draft), [
            'version' => $draft->version,
            'confirmed' => '1',
        ])->assertSessionHasErrors('override_decision');

        // Choosing use_calculated clears the override and adopts recalculated dates
        $this->post(route('setup68.confirm', $draft->fresh()), [
            'version' => $draft->fresh()->version,
            'confirmed' => '1',
            'override_decision' => 'use_calculated',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $draft->refresh();
        $this->assertFalse($draft->payload['plan_dates69']['is_override']);
        $this->assertNull($draft->payload['plan_dates69']['override_reason']);
        $this->assertTrue(collect($draft->history)->contains(fn ($e) => ($e['event'] ?? null) === 'date_override_cleared'));

        $plan->refresh();
        $this->assertSame($newCalculated['practical_end'], $plan->draft['details']['practical_end_date']);
        $this->assertArrayNotHasKey('date_override', $plan->draft['details']);
        // Previous approved snapshot is retained unchanged until a revised draft is independently confirmed
        $this->assertSame($originalApproved['hash'], $plan->approved['hash']);
        $this->assertSame('2029-05-15', $plan->approved['details']['practical_end_date']);
    }

    public function test_stale_override_can_be_explicitly_kept_with_updated_reason_after_start_date_change(): void
    {
        $admin = $this->admin();
        [, $template] = $this->templateFromJson('ST0499', '1.3', 'Autocare Technician Level 2', 2, 'ST0499_v1.3_autocare.json');
        $employer = Employer::factory()->create(['active' => true]);

        $draft = $this->startDraftWithSteps1To3($admin, $template, 'S2KEEP-01', '2027-01-11');
        $this->post(route('setup68.save', [$draft, 4]), [
            'version' => $draft->version,
            'action' => 'none',
        ])->assertRedirect();
        $this->post(route('setup68.save', [$draft->fresh(), 5]), [
            'version' => $draft->fresh()->version,
            'data' => ['id' => $employer->id, 'agreement_ref' => 'Standard day release'],
        ])->assertRedirect();

        $this->post(route('setup68.confirm', $draft->fresh()), [
            'version' => $draft->fresh()->version,
            'intent' => 'save_dates',
            'confirmed' => '1',
            'practical_end' => '2029-05-20',
            'programme_end' => '2029-06-20',
            'override_reason' => 'Initial agreed end window',
        ])->assertRedirect()->assertSessionHasNoErrors();

        // Change start date in Step 3 so the saved override becomes stale
        $this->post(route('setup68.save', [$draft->fresh(), 3]), [
            'version' => $draft->fresh()->version,
            'data' => ['template_id' => $template->id, 'start_date' => '2027-02-01'],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $draft->refresh();
        $this->assertTrue(Setup::review($draft)['dates69']['stale_override']);

        $this->post(route('setup68.confirm', $draft), [
            'version' => $draft->version,
            'intent' => 'confirm',
            'confirmed' => '1',
            'override_decision' => 'keep_override',
            'practical_end' => '2029-05-20',
            'programme_end' => '2029-06-20',
            'override_reason' => 'Employer still requires May 2029 completion after February start',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $apprentice = Apprentice::where('reference', 'S2KEEP-01')->firstOrFail();
        $plan = IndividualDeliveryPlan::where('apprentice_id', $apprentice->id)->firstOrFail();
        $this->assertSame('2029-05-20', $plan->draft['details']['practical_end_date']);
        $this->assertSame('2029-06-20', $plan->draft['details']['apprenticeship_end_date']);
        $this->assertTrue($plan->draft['details']['date_override']);
        $this->assertSame('Employer still requires May 2029 completion after February start', $plan->draft['details']['date_override_reason']);
    }
}
