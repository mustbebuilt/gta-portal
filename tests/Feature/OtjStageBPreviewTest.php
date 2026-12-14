<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\AttendanceMark;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class OtjStageBPreviewTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_otj_stage_b_preview_selects_only_explicit_none_and_leaves_register_1309_and_notes_unchanged(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 14)->setTime(16, 0));

        $tutor = User::factory()->create(['role' => 'tutor']);
        $group = TutorGroup::factory()->create(['tutor_id' => $tutor->id]);
        $a1 = Apprentice::factory()->create([
            'tutor_id' => $tutor->id,
            'tutor_group_id' => $group->id,
            'first_name' => 'PRIVATE-LEARNER-ONE',
            'last_name' => 'SENTINEL-ALPHA',
        ]);
        $a2 = Apprentice::factory()->create([
            'tutor_id' => $tutor->id,
            'tutor_group_id' => $group->id,
            'first_name' => 'PRIVATE-LEARNER-TWO',
            'last_name' => 'SENTINEL-BETA',
        ]);

        // 1. Eligible session: explicit otj_basis === 'none'
        $explicitNoneSession = TrainingSession::factory()->create([
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'session_date' => '2026-12-10',
            'start_time' => '09:00',
            'end_time' => '12:00',
            'members' => [$a1->id],
            'version' => 2,
            'history' => [[
                'event' => 'register_saved',
                'by' => $tutor->id,
                'at' => '2026-12-10T12:30:00+00:00',
                'otj_basis' => 'none',
                'group_otj_minutes' => null,
            ]],
        ]);
        AttendanceMark::create([
            'training_session_id' => $explicitNoneSession->id,
            'apprentice_id' => $a1->id,
            'recorded_by' => $tutor->id,
            'code' => 'O',
            'otj_confirmed' => false,
            'otj_decision' => null,
            'otj_minutes' => 0,
        ]);

        // 2. Simulated Register 1309: otj_basis === 'individual' with note & 0 minutes -> NOT eligible!
        $reg1309 = TrainingSession::factory()->create([
            'id' => 1309,
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'name' => 'Simulated Register 1309',
            'session_date' => '2026-12-11',
            'start_time' => '09:00',
            'end_time' => '16:00',
            'breaks' => [],
            'members' => [$a2->id],
            'delivered_learning' => 'no OTJ credit is claimed',
            'version' => 2,
            'history' => [[
                'event' => 'register_saved',
                'by' => $tutor->id,
                'at' => '2026-12-11T16:15:00+00:00',
                'otj_basis' => 'individual',
                'group_otj_minutes' => null,
            ]],
        ]);

        AttendanceMark::create([
            'training_session_id' => 1309,
            'apprentice_id' => $a2->id,
            'recorded_by' => $tutor->id,
            'code' => 'O',
            'otj_confirmed' => false,
            'otj_decision' => null,
            'otj_minutes' => 0,
            'comment' => 'PRIVATE-NOTE-NO-ELIGIBLE-OTJ',
        ]);

        // 3. Session with zero minutes & null otj_basis in history -> NOT eligible!
        $nullBasisSession = TrainingSession::factory()->create([
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'session_date' => '2026-12-12',
            'start_time' => '09:00',
            'end_time' => '12:00',
            'members' => [$a1->id],
            'version' => 2,
            'history' => [[
                'event' => 'register_saved',
                'by' => $tutor->id,
                'at' => '2026-12-12T12:15:00+00:00',
            ]],
        ]);
        AttendanceMark::create([
            'training_session_id' => $nullBasisSession->id,
            'apprentice_id' => $a1->id,
            'recorded_by' => $tutor->id,
            'code' => 'T',
            'otj_confirmed' => false,
            'otj_decision' => null,
            'otj_minutes' => 0,
        ]);

        $exitCode = Artisan::call('gta:otj-stage-b-preview');
        $raw = Artisan::output();

        $this->assertSame(0, $exitCode);
        $json = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('preview_read_only', $json['mode']);
        $this->assertFalse($json['writes_performed']);
        $this->assertSame(1, $json['summary']['eligible_sessions_count']);
        $this->assertSame(1, $json['summary']['eligible_marks_count']);
        $this->assertSame(2, $json['summary']['awaiting_confirmation_sessions_count']);
        $this->assertSame(2, $json['summary']['awaiting_confirmation_marks_count']);
        $this->assertSame(2, $json['summary']['excluded_with_zero_hours_or_notes_count']);

        $this->assertTrue($json['register_1309']['exists']);
        $this->assertSame(1309, $json['register_1309']['session_id']);
        $this->assertSame('individual', $json['register_1309']['latest_otj_basis']);
        $this->assertSame('unchanged_awaiting_confirmation', $json['register_1309']['status']);

        $this->assertSame([$explicitNoneSession->id], array_column($json['eligible_sessions'], 'session_id'));
        $awaitingIds = array_column($json['awaiting_confirmation_sessions'], 'session_id');
        $this->assertContains($nullBasisSession->id, $awaitingIds);
        $this->assertContains(1309, $awaitingIds);

        // Zero PII or note text leaked in command output.
        $this->assertStringNotContainsString('SENTINEL-ALPHA', $raw);
        $this->assertStringNotContainsString('SENTINEL-BETA', $raw);
        $this->assertStringNotContainsString('PRIVATE-NOTE-NO-ELIGIBLE-OTJ', $raw);
        $this->assertStringNotContainsString('no OTJ credit is claimed', $raw);

        // Strictly zero DB mutations across any register or mark.
        $this->assertSame(0, AttendanceMark::whereNotNull('otj_decision')->count());
        $this->assertSame(0, AttendanceMark::where('otj_confirmed', true)->count());
        $this->assertSame(2, TrainingSession::find(1309)->version);
    }
}
