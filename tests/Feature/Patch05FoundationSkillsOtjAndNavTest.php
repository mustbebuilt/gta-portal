<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\AttendanceMark;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\AttendanceLedger;
use App\Support\PortalNavigation;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class Patch05FoundationSkillsOtjAndNavTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_patch05_1_all_four_templates_and_sow_reconcile_to_approved_hours(): void
    {
        $expected = [
            'ST0499_v1.3_autocare.json' => ['full' => 626.5, 'b1' => 60.0, 'specialist' => 566.5],
            'ST0068_v1.5_heavy-vehicle.json' => ['full' => 857.5, 'b1' => 60.0, 'specialist' => 797.5],
            'ST0403_v1.3_panel.json' => ['full' => 769.5, 'b1' => 60.0, 'specialist' => 709.5],
            'ST0448_v1.2_paint.json' => ['full' => 769.5, 'b1' => 60.0, 'specialist' => 709.5],
        ];

        foreach ($expected as $file => $targets) {
            $data = json_decode(file_get_contents(resource_path('data/setup68-templates/'.$file)), true, 512, JSON_THROW_ON_ERROR);
            $blocks = $data['blocks'] ?? [];
            $b1Hours = (float) ($blocks[0]['hours'] ?? 0);
            $totalHours = round(array_sum(array_map(fn ($b) => (float) ($b['hours'] ?? 0), $blocks)), 2);

            $this->assertSame($targets['b1'], $b1Hours, $file.' Block 1 must equal 60.00h');
            $this->assertSame($targets['full'], (float) $data['full_hours'], $file.' full_hours mismatch');
            $this->assertSame($targets['full'], $totalHours, $file.' sum of blocks mismatch');
            $this->assertSame($targets['specialist'], round($totalHours - $b1Hours, 2), $file.' specialist hours mismatch');
        }

        // Autocare SoW v4.4 matches 60h Foundation Skills (10 x 360m) + 566.5h specialist = 626.5h
        $sow = json_decode(file_get_contents(resource_path('data/autocare-sow-v4.4.json')), true, 512, JSON_THROW_ON_ERROR);
        $fsWeeks = array_values(array_filter($sow, fn ($r) => (int) $r['block'] === 1));
        $this->assertCount(10, $fsWeeks);
        foreach ($fsWeeks as $week) {
            $this->assertSame(360, (int) $week['planned_otj_minutes']);
        }
        $totalMinutes = array_sum(array_column($sow, 'planned_otj_minutes'));
        $this->assertSame(626.5, $totalMinutes / 60);

        // Lesson plan FS01 is approved v1.1 at 360 eligible minutes
        $plans = json_decode(file_get_contents(resource_path('data/lesson-plans.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('1.1', $plans['autocare:v44:b1-w1']['version']);
        $this->assertSame('Foundation_Skills_FS01_Week_1_Lesson_Plan_v1.1.docx', $plans['autocare:v44:b1-w1']['source_document']);
        for ($w = 1; $w <= 10; $w++) {
            $this->assertSame(360, (int) $plans['autocare:v44:b1-w'.$w]['eligible_minutes']);
        }
    }

    public function test_patch05_1_otj_ledger_12h_absent_6h_restore_12h_and_partial_delivery(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $group = TutorGroup::factory()->create(['name' => 'Autocare FS Test Group']);
        $apprentice = Apprentice::factory()->create(['tutor_group_id' => $group->id]);

        $d1 = CarbonImmutable::today()->subDays(14)->toDateString();
        $d2 = CarbonImmutable::today()->subDays(7)->toDateString();
        $d3 = CarbonImmutable::today()->subDays(3)->toDateString();

        $makeSession = function (string $name, string $date) use ($group, $apprentice, $admin): TrainingSession {
            $s = new TrainingSession([
                'tutor_group_id' => $group->id,
                'name' => $name,
                'session_date' => $date,
                'start_time' => '09:00',
                'end_time' => '15:30',
                'planned_learning' => $name,
                'delivered_learning' => $name,
                'breaks' => [['start' => '12:00', 'end' => '12:30']],
                'members' => [$apprentice->id],
                'created_by' => $admin->id,
            ]);
            $s->state = 'Completed';
            $s->save();

            return $s;
        };

        $s1 = $makeSession('FS01: Workshop Safety', $d1);
        $s2 = $makeSession('FS02: Hand Tools', $d2);

        $m1 = AttendanceMark::create([
            'training_session_id' => $s1->id,
            'apprentice_id' => $apprentice->id,
            'code' => 'O',
            'otj_confirmed' => true,
            'otj_minutes' => 360,
            'recorded_by' => $admin->id,
        ]);
        $m2 = AttendanceMark::create([
            'training_session_id' => $s2->id,
            'apprentice_id' => $apprentice->id,
            'code' => 'O',
            'otj_confirmed' => true,
            'otj_minutes' => 360,
            'recorded_by' => $admin->id,
        ]);

        // Two verified 6-hour FS sessions -> +12 hours (720 minutes)
        $ledger = AttendanceLedger::forIds([$apprentice->id], false);
        $this->assertSame(720, $ledger[$apprentice->id]['report']['minutes']);

        // Correct one mark to Absent -> falls to +6 hours (360 minutes)
        $m2->code = 'A';
        $m2->otj_confirmed = false;
        $m2->otj_minutes = 0;
        $m2->save();
        $ledgerAfterAbsent = AttendanceLedger::forIds([$apprentice->id], false);
        $this->assertSame(360, $ledgerAfterAbsent[$apprentice->id]['report']['minutes']);

        // Restore mark -> returns to +12 hours (720 minutes) without duplication
        $m2->code = 'O';
        $m2->otj_confirmed = true;
        $m2->otj_minutes = 360;
        $m2->save();
        $ledgerRestored = AttendanceLedger::forIds([$apprentice->id], false);
        $this->assertSame(720, $ledgerRestored[$apprentice->id]['report']['minutes']);

        // Partial/mixed delivery (3h = 180m eligible) credits only actual eligible time -> 15h (900m)
        $s3 = $makeSession('FS03: Partial Delivery', $d3);
        AttendanceMark::create([
            'training_session_id' => $s3->id,
            'apprentice_id' => $apprentice->id,
            'code' => 'O',
            'otj_confirmed' => true,
            'otj_minutes' => 180,
            'recorded_by' => $admin->id,
        ]);
        $ledgerPartial = AttendanceLedger::forIds([$apprentice->id], false);
        $this->assertSame(900, $ledgerPartial[$apprentice->id]['report']['minutes']);
    }

    public function test_patch05_time01_navigation_groups_timetable_and_registers_together(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $apprentice = Apprentice::factory()->create();

        $nav = PortalNavigation::build($admin, Request::create('/needs-attention'));
        $ttGroup = collect($nav['groups'])->firstWhere('id', 'timetable-registers');
        $this->assertNotNull($ttGroup);
        $labels = array_column($ttGroup['links'], 'label');
        // Patch 08.1 C3.1: the duplicate Tutor groups link left Timetable; it now appears once, under Administration.
        $this->assertNotContains('Tutor groups', $labels);
        $adminLabels = array_column(collect($nav['groups'])->firstWhere('id', 'administration')['links'] ?? [], 'label');
        $this->assertSame(1, count(array_keys($adminLabels, 'Tutor groups', true)));
        $this->assertContains('Timetable', $labels);
        // WS-06: the duplicate "Weekly registers" shortcut is removed; the main register entry remains.
        $this->assertNotContains('Weekly registers', $labels);
        $this->assertContains('Register changes', $labels);
        $this->assertContains(route('attendance.index'), array_column($nav['primary'], 'href'));

        $this->actingAs($admin)->get(route('apprentices.show', $apprentice))
            ->assertOk()
            ->assertSee('Change teaching group');
    }
}
