<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\Employer;
use App\Models\IndividualDeliveryPlan;
use App\Models\Programme;
use App\Models\ProgrammeSetupTemplate68;
use App\Models\TrainingPlanWorkspace;
use App\Models\User;
use App\Support\DeliveryPlan;
use App\Support\PortalNavigation;
use App\Support\Rpl68;
use App\Support\StagingAcceptance;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class Patch056Stg01LivePlanAndStagingGateTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_all_four_setup68_templates_have_no_staging_or_importer_placeholders_and_keep_approved_hours(): void
    {
        $expectedHours = [
            'ST0499_v1.3_autocare.json' => 626.5,
            'ST0068_v1.5_heavy-vehicle.json' => 857.5,
            'ST0403_v1.3_panel.json' => 769.5,
            'ST0448_v1.2_paint.json' => 769.5,
        ];

        foreach ($expectedHours as $file => $hours) {
            $data = json_decode((string) file_get_contents(resource_path('data/setup68-templates/'.$file)), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame($hours, (float) $data['full_hours'], $file);
            $this->assertFalse(DeliveryPlan::hasStagingPlaceholderDetails($data), $file.' must not contain staging/importer placeholders');
            $this->assertNotEmpty($data['source_ref'], $file);
            $this->assertNotEmpty($data['qualifications_ref'], $file);
            $this->assertNotEmpty($data['release_ref'], $file);
        }
    }

    public function test_delivery_plan_rejects_staging_and_importer_placeholders_on_save_and_approve(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $checker = User::factory()->create(['role' => 'ceo', 'active' => true, 'email_verified_at' => now()]);
        $employer = Employer::factory()->create(['name' => 'Fictional Garage']);
        $programme = Programme::where('standard_code', 'ST0499')->where('version', '1.3')->first()
            ?? Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3']);
        $apprentice = Apprentice::factory()->create([
            'reference' => 'STG01-GUARD-001',
            'programme_id' => $programme->id,
            'employer_id' => $employer->id,
            'start_date' => today()->subDays(30),
        ]);

        $blocks = collect(range(0, 11))->map(fn ($n) => [
            'start' => $apprentice->start_date->copy()->addDays($n * 20)->toDateString(),
            'end' => $apprentice->start_date->copy()->addDays($n * 20 + 19)->toDateString(),
            'hours' => $n === 11 ? 0 : 10,
        ])->all();
        $url = '/apprentices/'.$apprentice->id.'/delivery-plan';

        $this->actingAs($admin)->post($url.'/calendar', ['version' => 0, 'blocks' => $blocks])->assertSessionHasNoErrors();

        // Attempting to save staging placeholder wording must be rejected
        $this->actingAs($admin)->post($url.'/details', [
            'version' => 1,
            'source_ref' => 'Autocare SOW | GTA SOW baseline for staging review',
            'ksb_ref' => 'AF1.34 KSB Assessment',
            'qualifications_ref' => 'Staging only: confirm with curriculum lead',
            'release_ref' => 'Staging only. Indicative offsets retained for importer testing.',
            'target_hours' => 110,
            'basis' => 'Full training retained',
        ])->assertSessionHasErrors('source_ref');

        // Clean approved live references succeed and approve cleanly
        $this->actingAs($admin)->post($url.'/details', [
            'version' => 1,
            'source_ref' => 'Autocare_Technician_L2_SOW_v4.4(4).docx | GTA controlled programme baseline (ST0499 v1.3)',
            'ksb_ref' => 'AF1.34 Autocare RPLE 2026/27 v1.1',
            'qualifications_ref' => 'Maths and English Functional Skills as assessed at enrolment; ST0499 v1.3 EPA plan',
            'release_ref' => 'Agreed day-release training schedule and workplace mentor arrangements.',
            'target_hours' => 110,
            'basis' => 'Full training retained',
        ])->assertSessionHasNoErrors();

        $this->actingAs($checker)->post($url.'/approve', [
            'version' => 2,
            'source_checked' => 1,
            'hours_checked' => 1,
            'curriculum_checked' => 1,
            'release_checked' => 1,
        ])->assertSessionHasNoErrors();

        $approved = DeliveryPlan::approved($apprentice);
        $this->assertNotNull($approved);
        $this->assertFalse(DeliveryPlan::hasStagingPlaceholderDetails($approved['details']));
    }

    public function test_stg01_migration_reconciles_existing_plans_with_placeholders_and_preserves_hours_and_history(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $employer = Employer::factory()->create(['name' => 'Fictional Garage']);
        $programme = Programme::where('standard_code', 'ST0499')->where('version', '1.3')->first()
            ?? Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'active' => true]);
        $apprentice = Apprentice::factory()->create([
            'reference' => 'STG01-LEGACY-260',
            'programme_id' => $programme->id,
            'employer_id' => $employer->id,
            'start_date' => today()->subDays(10),
        ]);

        $identity = DeliveryPlan::identity($apprentice);
        $draft = [
            'identity' => $identity,
            'details' => [
                'target_hours' => 626.5,
                'basis' => 'Full training retained',
                'source_ref' => 'Autocare_Technician_L2_SOW_v4.4(4).docx | GTA SOW baseline for staging review',
                'ksb_ref' => 'AF1.34 Autocare RPLE 2026/27 v1.1',
                'qualifications_ref' => 'Staging only: confirm GTA programme/version qualification and EPA reference with curriculum lead',
                'release_ref' => 'Staging only. Indicative offsets retained for importer testing. Use the agreed cohort and apprentice calendar for practical, gateway and EPA dates.',
            ],
            'blocks' => [['number' => 1, 'title' => 'Foundation', 'start' => today()->subDays(10)->toDateString(), 'end' => today()->addDays(68)->toDateString(), 'hours' => 60]],
        ];
        $approved = [...$draft, 'approved_by' => $admin->id, 'approved_at' => now()->toIso8601String()];
        $approved['hash'] = hash('sha256', json_encode($approved, JSON_THROW_ON_ERROR));

        $plan = new IndividualDeliveryPlan(['apprentice_id' => $apprentice->id]);
        $plan->draft = $draft;
        $plan->approved = $approved;
        $plan->active = true;
        $plan->version = 1;
        $plan->history = [['event' => 'initial_setup', 'by' => $admin->id, 'at' => now()->toIso8601String()]];
        $plan->save();

        // Run the STG-01 migration
        $migration = require database_path('migrations/2026_12_09_000001_stg01_remove_staging_plan_placeholders.php');
        $migration->up();

        $plan->refresh();
        $this->assertFalse(DeliveryPlan::hasStagingPlaceholderDetails($plan->draft['details']));
        $this->assertFalse(DeliveryPlan::hasStagingPlaceholderDetails($plan->approved['details']));
        $this->assertSame(626.5, (float) $plan->approved['details']['target_hours']);
        $this->assertSame(2, $plan->version);
        $this->assertCount(2, $plan->history);
        $this->assertSame('stg01_references_reconciled', $plan->history[1]['event']);
        $this->assertDatabaseHas('learning_events', [
            'apprentice_id' => $apprentice->id,
            'kind' => 'delivery_plan',
            'event' => 'stg01_references_reconciled',
        ]);
    }

    public function test_stg01_rpl_binding_migration_keeps_setup68_plan_approved_and_pdf_downloadable(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $employer = Employer::factory()->create(['name' => 'Fictional Garage']);
        $programme = Programme::where('standard_code', 'ST0499')->where('version', '1.3')->first()
            ?? Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'active' => true]);
        $apprentice = Apprentice::factory()->create([
            'reference' => 'STG01-RPL-261',
            'programme_id' => $programme->id,
            'employer_id' => $employer->id,
            'start_date' => today()->subDays(10),
        ]);

        // Seed the cleaned template via migration 1
        $m1 = require database_path('migrations/2026_12_09_000001_stg01_remove_staging_plan_placeholders.php');
        $m1->up();
        $template = ProgrammeSetupTemplate68::where('programme_id', $programme->id)->firstOrFail();

        // Simulate a workspace & plan created under the previous staging template hash (same 626.5h & KSB count)
        $calc = Rpl68::calculate($template->template, ['mode' => 'none', 'adjustments' => []]);
        $oldSetupRpl = [
            'template_id' => $template->id,
            'template_hash' => str_repeat('b', 64),
            'template_version' => max(1, $template->version - 1),
            'mode' => 'none',
            'adjustments' => [],
            'remaining_confirmed' => true,
            'calculation' => $calc,
        ];
        $oldBinding = Rpl68::hash($oldSetupRpl);

        $workspace = new TrainingPlanWorkspace(['apprentice_id' => $apprentice->id]);
        $workspace->source_hash = str_repeat('b', 64);
        $workspace->history = [];
        $workspace->setup_rpl = $oldSetupRpl;
        $workspace->save();

        $draft = [
            'identity' => DeliveryPlan::identity($apprentice),
            'rpl_binding' => $oldBinding,
            'details' => [
                'target_hours' => 626.5,
                'basis' => 'Full training retained',
                'source_ref' => $template->template['source_ref'],
                'ksb_ref' => $template->template['ksb_ref'],
                'qualifications_ref' => $template->template['qualifications_ref'],
                'release_ref' => $template->template['release_ref'],
            ],
            'blocks' => [['number' => 1, 'title' => 'Foundation', 'start' => today()->subDays(10)->toDateString(), 'end' => today()->addDays(68)->toDateString(), 'hours' => 60]],
        ];
        $approved = [...$draft, 'approved_by' => $admin->id, 'approved_at' => now()->toIso8601String()];
        $approved['hash'] = hash('sha256', json_encode($approved, JSON_THROW_ON_ERROR));

        $plan = new IndividualDeliveryPlan(['apprentice_id' => $apprentice->id]);
        $plan->draft = $draft;
        $plan->approved = $approved;
        $plan->active = true;
        $plan->version = 1;
        $plan->history = [];
        $plan->save();

        // Before migration 2, DeliveryPlan::approved() is null due to old template_hash
        $this->assertNull(DeliveryPlan::approved($apprentice));

        // Run migration 2
        $m2 = require database_path('migrations/2026_12_09_000002_stg01_reconcile_setup_rpl_template_hashes.php');
        $m2->up();

        // After migration 2, approved plan is active with 626.5h and PDF downloads 200
        $reconciled = DeliveryPlan::approved($apprentice->fresh());
        $this->assertNotNull($reconciled);
        $this->assertSame(626.5, (float) $reconciled['details']['target_hours']);
        $this->actingAs($admin)
            ->get(route('delivery.pdf', $apprentice))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_staging_acceptance_menu_and_routes_are_hidden_and_404_in_production(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);

        // Available in testing environment
        $this->assertTrue(StagingAcceptance::available());
        $this->actingAs($admin)->get('/staging-acceptance')->assertOk();

        // Hidden from navigation and 404 on direct route in production environment
        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            $this->assertFalse(StagingAcceptance::available());
            $this->actingAs($admin);
            $menuHtml = view('navigation.menu')->render();
            $this->assertStringNotContainsString('Staging acceptance', $menuHtml);
            $this->assertStringNotContainsString('/staging-acceptance', $menuHtml);
            $this->assertStringContainsString('Evidence recovery rehearsals', $menuHtml);

            $this->withoutMiddleware(\App\Http\Middleware\LocalTestOnly::class)
                ->get('/staging-acceptance')->assertNotFound();
            $this->withoutMiddleware(\App\Http\Middleware\LocalTestOnly::class)
                ->withSession(['_token' => 'stg01-token'])
                ->post('/staging-acceptance', ['_token' => 'stg01-token'])->assertNotFound();
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }
}
