<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\Programme;
use App\Models\ProgrammeOutcome;
use App\Models\User;
use App\Support\GatewayReadiness;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ProgrammeCloseDownWorkflowTest extends TestCase
{
    use LazilyRefreshDatabase;

    #[TestWith(['ST0499', '1.3', '2025-10-01', '2025 to 2026', ['portfolio', 'f_gas', 'safe_isolation'], 'Pass'])]
    #[TestWith(['ST0068', '1.5', '2026-08-01', '2026 to 2027', ['readiness_meeting'], 'Not achieved'])]
    public function test_completion_keeps_gateway_booking_result_closure_and_archive_separate(string $code, string $version, string $start, string $funding, array $required, string $grade): void
    {
        $this->travelTo(now()->setDate(2029, 11, 21));
        Storage::fake(config('evidence.disk'));
        $admin = User::factory()->create(['role' => 'admin']);
        $tutor = User::factory()->create(['role' => 'tutor']);
        $unrelated = User::factory()->create(['role' => 'tutor']);
        $programme = Programme::firstOrCreate(['standard_code' => $code, 'version' => $version], ['name' => 'Fictional programme', 'level' => $code === 'ST0499' ? 2 : 3]);
        $person = Apprentice::factory()->create(['programme_id' => $programme->id, 'tutor_id' => $tutor->id, 'start_date' => $start]);
        $outcome = ProgrammeOutcome::factory()->create(['apprentice_id' => $person->id, 'context' => ['status' => 'Active', 'sourceRef' => 'Fictional active record']]);
        $page = route('apprentices.close-down', $person);
        $waiting = route('apprentices.archive', ['view' => 'awaiting']);
        $archive = route('apprentices.archive');
        $this->actingAs($unrelated)->get($page)->assertForbidden();
        $this->actingAs($tutor)->get(route('apprentices.show', $person))->assertOk()->assertSee($page);
        $this->get($page)->assertOk()->assertSee('Final Gateway')->assertDontSee('Confirm Gateway');
        $submit = fn (string $step, array $input = []) => $this->from($page)->post($page, ['step' => $step, 'version' => $outcome->fresh()->version, ...$input]);
        $submit('gateway')->assertSessionHasErrors('gateway');
        $submit('archive')->assertForbidden();

        $criteria = collect(GatewayReadiness::CATEGORIES)->map(fn ($label, $key) => ['category' => $key, 'kind' => 'manual', 'label' => $label.' sample'])->values()->all();
        $plan = GatewayReadiness::prepare($tutor, $tutor->auth_version, $person, ['cohort' => 'Fictional cohort', 'source_reference' => 'Fictional standard and plan', 'criteria' => $criteria]);
        GatewayReadiness::change($admin, $admin->auth_version, $plan, ['version' => $plan->version, 'state' => 'Approved', 'note' => 'Fictional criteria independently checked']);
        $plan->refresh();
        foreach ($plan->criteria as $criterion) {
            GatewayReadiness::check($tutor, $tutor->auth_version, $plan, [
                'criterion_key' => $criterion['key'], 'plan_version' => $plan->version, 'version' => 0,
                'state' => 'Met', 'checked_on' => '2029-11-21', 'evidence_reference' => 'Fictional evidence',
                'note' => 'Fictional check', 'confirmed' => 1,
            ]);
        }
        $this->get(route('gateway.show', $person))->assertOk()->assertSee('Open Close-down');
        $this->get($page)->assertOk()->assertSee('Confirm Gateway');
        $submit('gateway', ['reference' => 'Gateway decision', 'confirmed' => 1])->assertSessionHasErrors('evidence.'.end($required));
        $submit('gateway', ['reference' => 'Gateway decision', 'confirmed' => 1, 'evidence' => array_fill_keys($required, 'Fictional reference')])->assertRedirect($page)->assertSessionHasNoErrors();
        $this->get($page)->assertOk()->assertSee('Book end-point assessment');
        $booking = ['centre' => 'Sheffield', 'assessment_date' => '2029-11-21', 'reference' => 'Booking 1', 'organisation' => 'Fictional EPAO', 'confirmed' => 1];
        $submit('book', $booking + ['version' => 1])->assertSessionHasErrors('version');
        $submit('book', $booking)->assertRedirect($page)->assertSessionHasNoErrors();
        $this->get($page)->assertOk()->assertSee('Awaiting result')->assertSee('GTA Sheffield');
        $result = ['assessment_date' => '2029-11-21', 'received_date' => '2029-11-21', 'reference' => 'Fictional EPAO result'];
        if ($grade === 'Not achieved') {
            $submit('result', $result + ['result' => 'Further assessment needed'])->assertSessionHasNoErrors();
            $this->get($page)->assertOk()->assertSee('Book EPA resit or retake');
            $submit('book', ['reference' => 'Retake 2', ...array_diff_key($booking, ['reference' => true])])->assertSessionHasNoErrors();
        }
        $submit('result', $result + ['result' => $grade])->assertSessionHasNoErrors();
        $this->get($page)->assertOk()->assertSee('Next action is with admin')->assertDontSee('Save Completion evidence');
        $submit('completion')->assertForbidden();
        $this->get(route('apprentices.close-down.completion-pack', $person))->assertForbidden();
        $this->actingAs($admin)->get($page)->assertOk()->assertSee($funding)->assertSee('Save Completion evidence')
            ->assertSee(route('plans.show', $person))->assertSee(route('otj.show', $person));
        $submit('completion', ['confirmed' => 1])->assertSessionHasErrors('completion_pack');
        $submit('completion', [
            'confirmed' => 1, 'rules_reference' => 'Fictional applicable rules reference',
            'evidence' => array_fill_keys(['certificate', 'employment', 'agreement', 'qualifications', 'audit_index'], 'Fictional PDF reference'),
            'completion_pack' => UploadedFile::fake()->createWithContent('completion.pdf', "%PDF-1.4\nFictional evidence"),
        ])->assertSessionHasNoErrors();
        $this->get(route('apprentices.close-down.completion-pack', $person))->assertDownload('completion.pdf');
        $this->assertSame('Active', $outcome->fresh()->context['status']);
        if ($grade === 'Pass') {
            $submit('close')->assertSessionHasErrors('step');
            $submit('achievement', ['achievement_date' => '2029-11-21'])->assertSessionHasNoErrors();
            $this->assertSame('Active', $outcome->fresh()->context['status']);
        }
        $submit('close', ['confirmed' => 1, 'end_date' => '2029-11-21', 'exit_employment' => 'Employed'])->assertSessionHasNoErrors();
        $context = $outcome->fresh()->context;
        $this->assertSame('Completed', $context['status']);
        $this->assertSame($grade === 'Pass' ? '2029-11-21' : null, $context['achievementDate']);
        $this->assertArrayNotHasKey('archived_at', $context['epa_closure']);
        if ($grade === 'Pass') {
            $this->get(route('retention.report'))->assertOk()->assertSee('View completion awaiting archive');
        }
        $this->get($waiting)->assertOk()->assertSee($person->reference);
        $this->get($archive)->assertOk()->assertDontSee($person->reference);
        $this->get(route('apprentices.index'))->assertOk()->assertDontSee($person->reference);
        $submit('archive', ['confirmed' => 1])->assertSessionHasNoErrors();
        $submit('archive', ['confirmed' => 1])->assertSessionHasErrors('step');
        $this->get($waiting)->assertOk()->assertDontSee($person->reference);
        $this->get($archive)->assertOk()->assertSee($person->reference);
        $this->get($page)->assertOk()->assertSee('Archived');
        $this->get(route('apprentices.close-down.completion-pack', $person))->assertDownload('completion.pdf');
    }
}
