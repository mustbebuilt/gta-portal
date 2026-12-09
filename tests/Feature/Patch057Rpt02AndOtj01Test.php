<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\AttendanceMark;
use App\Models\Employer;
use App\Models\Programme;
use App\Models\RegisterTrainingRecord;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\OtjPosition;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class Patch057Rpt02AndOtj01Test extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_rpt02_five_report_routes_load_cleanly_without_employer_or_programme_n_plus_1(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'active' => true]);
        $group = TutorGroup::factory()->create(['programme_id' => $programme->id, 'tutor_id' => $tutor->id, 'active' => true]);

        // Create 8 apprentices with distinct employers to catch any employer/programme N+1
        foreach (range(1, 8) as $i) {
            $emp = Employer::factory()->create(['name' => 'Fictional Employer '.$i]);
            Apprentice::factory()->create([
                'reference' => 'RPT02-FICT-00'.$i,
                'programme_id' => $programme->id,
                'employer_id' => $emp->id,
                'tutor_group_id' => $group->id,
                'tutor_id' => $tutor->id,
                'start_date' => today()->subDays(30),
            ]);
        }

        foreach (['/needs-attention', '/progress-dashboard', '/reports/operational', '/reports/cohort-context', '/reports/management-packs'] as $uri) {
            $employerQueries = 0;
            $programmeQueries = 0;
            DB::listen(function ($query) use (&$employerQueries, &$programmeQueries): void {
                if (str_contains($query->sql, 'from "employers"') && str_contains($query->sql, 'limit 1')) {
                    $employerQueries++;
                }
                if (str_contains($query->sql, 'from "programmes"') && str_contains($query->sql, 'limit 1')) {
                    $programmeQueries++;
                }
            });

            $this->actingAs($admin)->get($uri)->assertOk();
            $this->assertLessThanOrEqual(1, $employerQueries, "Employer N+1 detected on {$uri}");
            $this->assertLessThanOrEqual(1, $programmeQueries, "Programme N+1 detected on {$uri}");
        }
    }

    public function test_otj01_register_status_shows_submitted_not_planned_and_ledger_flags_missing_subjects_while_preserving_credit(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true, 'email_verified_at' => now()]);
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'active' => true]);
        $group = TutorGroup::factory()->create(['programme_id' => $programme->id, 'tutor_id' => $tutor->id, 'active' => true]);
        $apprentice = Apprentice::factory()->create([
            'reference' => 'OTJ01-FICT-061',
            'programme_id' => $programme->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutor->id,
            'start_date' => today()->subDays(30),
        ]);

        // Session 1: ended, confirmed 360 mins (6h), NO delivered subjects recorded (mirrors GTAQA-250-A-061)
        $s1 = TrainingSession::create([
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'name' => 'Fictional Workshop Session 1',
            'session_date' => today()->subDays(14)->toDateString(),
            'start_time' => '09:00',
            'end_time' => '15:30',
            'planned_learning' => 'Workshop safety',
            'breaks' => [['start' => '12:00', 'end' => '12:30']],
            'members' => [$apprentice->id],
            'state' => 'Planned',
        ]);
        AttendanceMark::create([
            'training_session_id' => $s1->id,
            'apprentice_id' => $apprentice->id,
            'code' => 'O',
            'otj_confirmed' => true,
            'otj_minutes' => 360,
            'recorded_by' => $tutor->id,
        ]);

        // Session 2: ended, confirmed 360 mins (6h), WITH structured delivered subjects recorded
        $s2 = TrainingSession::create([
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'name' => 'Fictional Workshop Session 2',
            'session_date' => today()->subDays(7)->toDateString(),
            'start_time' => '09:00',
            'end_time' => '15:30',
            'planned_learning' => 'FS02 Tools and PPE',
            'breaks' => [['start' => '12:00', 'end' => '12:30']],
            'members' => [$apprentice->id],
            'state' => 'Planned',
        ]);
        AttendanceMark::create([
            'training_session_id' => $s2->id,
            'apprentice_id' => $apprentice->id,
            'code' => 'O',
            'otj_confirmed' => true,
            'otj_minutes' => 360,
            'recorded_by' => $tutor->id,
        ]);
        $rtr = new RegisterTrainingRecord();
        $rtr->training_session_id = $s2->id;
        $rtr->register_version = 1;
        $rtr->version = 1;
        $rtr->recorded_by = $tutor->id;
        $rtr->history = [];
        $rtr->details = [
            'scheme_of_work' => ['subject' => 'FS02: Tools, Equipment and Safe Lifting'],
            'items' => [],
        ];
        $rtr->save();

        // Register status badge must show Submitted (not Planned) for ended marked sessions
        $this->assertSame('Submitted', $s1->fresh()->registerStatusLabel());
        $this->actingAs($admin)
            ->get(route('attendance.show', $s1))
            ->assertOk()
            ->assertSee('<span class="status">Submitted</span>', false);

        // OTJ ledger preserves both 6h credits (12.00h total), shows FS02 on s2, and flags s1 for staff follow-up
        $ledger = OtjPosition::forApprentice($apprentice);
        $this->assertSame(720, $ledger['summary']['recorded_minutes']);
        $this->actingAs($admin)
            ->get(route('otj.show', $apprentice))
            ->assertOk()
            ->assertSee('12.00 hours')
            ->assertSee('FS02: Tools, Equipment and Safe Lifting')
            ->assertSee('Unverified — delivered subjects not recorded (staff follow-up needed)')
            ->assertDontSee('@else')
            ->assertDontSee('@endif')
            ->assertSee('Open register');

        // 12 -> 6 -> 12 hours correction & restoration without duplicate credit
        $mark2 = AttendanceMark::where('training_session_id', $s2->id)->where('apprentice_id', $apprentice->id)->firstOrFail();
        $mark2->update(['code' => 'A', 'otj_confirmed' => false, 'otj_minutes' => 0]);
        $this->assertSame(360, OtjPosition::forApprentice($apprentice)['summary']['recorded_minutes']);

        $mark2->update(['code' => 'O', 'otj_confirmed' => true, 'otj_minutes' => 360]);
        $restored = OtjPosition::forApprentice($apprentice);
        $this->assertSame(720, $restored['summary']['recorded_minutes']);
        $this->assertCount(2, $restored['rows']);
    }
}
