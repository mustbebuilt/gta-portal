<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\LearningTask;
use App\Models\Programme;
use App\Models\SupportReferral;
use App\Models\User;
use App\Support\Rpl68;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class Patch08RegisterFindingsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_task05c_jobcard_approval_uses_plain_language_validation_labels(): void
    {
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'active' => true]);
        $apprentice = Apprentice::factory()->create(['tutor_id' => $tutor->id, 'programme_id' => $programme->id, 'start_date' => today()->subDays(30)]);
        $hash = str_repeat('a', 64);

        $task = LearningTask::create([
            'apprentice_id' => $apprentice->id,
            'reference' => 'b1-t2',
            'block' => 1,
            'title' => 'Block 1 Task 2',
            'theme' => 'Foundation',
            'template' => [
                'kind' => 'jobcard',
                'catalogue' => 'autocare',
                'filename' => 'b1-t2.pdf',
                'version' => '2.2',
                'sha256' => $hash,
                'instructions' => 'Job card',
                'fields' => [],
            ],
        ]);
        $task->status = 'Awaiting marking';
        $task->submitted_at = now()->subDay();
        $task->submissions = [[
            'version' => 1,
            'submitted_at' => now()->subDay()->toIso8601String(),
            'answers' => [],
            'template_hash' => $hash,
            'evidence' => [],
            'decision' => null,
        ]];
        $task->save();

        $response = $this->actingAs($tutor)->post(route('tasks.decide', $task), [
            'version' => $task->version,
            'decision' => 'Approved',
            'decision_date' => today()->toDateString(),
            'feedback' => 'Fictional tutor approval attempt',
            'confirmed' => '1',
        ]);

        $response->assertSessionHasErrors([
            'answers.mentor_confirmation',
            'answers.sign_mentor_name',
            'answers.sign_mentor_date',
        ]);

        $errors = session('errors')->all();
        $joined = implode(' ', $errors);
        $this->assertStringContainsString('workplace mentor name', $joined);
        $this->assertStringContainsString('workplace mentor sign-off date', $joined);
        $this->assertStringNotContainsString('answers.sign mentor name', $joined);
        $this->assertStringNotContainsString('answers.sign mentor date', $joined);
    }

    public function test_rpl02g_server_rejects_unsupported_percentage_increments(): void
    {
        $template = [
            'standard_code' => 'ST0499',
            'standard_version' => '1.3',
            'full_hours' => 626.5,
            'source_ref' => 'Controlled ST0499 v1.3',
            'ksb_ref' => 'Controlled KSB map',
            'qualifications_ref' => 'Controlled qualifications',
            'release_ref' => 'Controlled release',
            'blocks' => array_map(fn (int $n) => [
                'number' => $n,
                'hours' => $n === 1 ? 60.0 : ($n === 2 ? 126.5 : ($n >= 11 ? 0.0 : 55.0)),
                'start_day' => ($n - 1) * 30,
                'end_day' => ($n * 30) - 1,
            ], range(1, 12)),
            'ksbs' => [
                ['code' => 'K1', 'description' => 'Sample K1', 'blocks' => [1, 2]],
                ['code' => 'K2', 'description' => 'Sample K2', 'blocks' => [2, 3]],
            ],
        ];

        // Valid 10-point increment succeeds
        $valid = Rpl68::calculate($template, ['mode' => 'applies', 'adjustments' => ['K1' => 10, 'K2' => 0]]);
        $this->assertSame(1, $valid['adjusted_count']);

        // Unsupported increments rejected at server level
        foreach ([5, 15, -10, 105, 99] as $bad) {
            try {
                Rpl68::calculate($template, ['mode' => 'applies', 'adjustments' => ['K1' => $bad]]);
                $this->fail("Expected ValidationException for unsupported increment {$bad}");
            } catch (ValidationException $e) {
                $this->assertStringContainsString('10-percentage-point increments', implode(' ', $e->validator->errors()->all()));
            }
        }
    }

    public function test_sr02_bulk_inclusion_marker_explains_formal_support_concern_requirement_on_referral(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $apprentice = Apprentice::factory()->create(['reference' => 'P08-SR02-001']);

        // Bulk inclusion IM40 saved to apprentice_markers (Support) without a formal SupportConcern row
        DB::table('apprentice_markers')->insert([
            'apprentice_id' => $apprentice->id,
            'code' => 'IM40',
            'register_area' => 'support',
            'recorded_by' => $admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $referral = SupportReferral::create([
            'apprentice_id' => $apprentice->id,
            'referred_by' => $admin->id,
            'status' => SupportReferral::STATUS_PENDING,
            'reason' => 'Fictional referral',
            'request_token' => 'p08-sr02-token-1',
            'version' => 1,
            'history' => [],
        ]);

        $response = $this->actingAs($admin)->post(route('support.referrals.review', [$apprentice, $referral]), [
            'version' => 1,
            'decision' => 'open_plan',
            'outcome_note' => 'Accepting referral',
        ]);

        $response->assertSessionHasErrors('marker_code');
        $message = implode(' ', session('errors')->get('marker_code'));
        $this->assertStringContainsString('bulk inclusion', $message);
    }
}
