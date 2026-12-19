<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\RolReviewAction;
use App\Models\RolScore;
use App\Models\TimetableRoom;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\CentrePlanning;
use App\Support\ManagementPerformanceReportService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class Build240FeedbackRepairsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function signIn(User $user): self
    {
        return $this->actingAs($user)
            ->withSession(['auth_version' => (int) $user->auth_version]);
    }

    public function test_time01_fresh_booking_with_verified_room_appears_under_centre_filter_and_rejects_clash(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $g1 = TutorGroup::factory()->create(['tutor_id' => $tutor->id, 'active' => true]);
        $g2 = TutorGroup::factory()->create(['tutor_id' => $tutor->id, 'active' => true]);
        Apprentice::factory()->create(['tutor_id' => $tutor->id, 'tutor_group_id' => $g1->id]);
        Apprentice::factory()->create(['tutor_id' => $tutor->id, 'tutor_group_id' => $g2->id]);

        $room = TimetableRoom::firstOrCreate(
            ['site' => 'Doncaster', 'name' => 'Classroom 1'],
            ['capacity' => 14, 'uses' => ['Teaching'], 'active' => true, 'version' => 1, 'history' => []]
        );
        $room->forceFill(['active' => true])->save();

        // Fresh booking through AttendanceController::create with verified room_id
        $this->signIn($admin)->post(route('attendance.create'), [
            'tutor_group_id' => $g1->id,
            'room_id' => $room->id,
            'name' => 'Verified Doncaster Session',
            'planned_learning' => 'Block 1 workshop',
            'session_date' => '2026-12-21',
            'start_time' => '09:00',
            'end_time' => '16:00',
            'breaks_checked' => 1,
            'breaks' => [
                ['start' => '10:30', 'end' => '10:45'],
                ['start' => '12:15', 'end' => '12:45'],
                ['start' => '14:15', 'end' => '14:30'],
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $session = TrainingSession::where('name', 'Verified Doncaster Session')->firstOrFail();
        $this->assertSame('Doncaster', $session->centre_name);
        $this->assertSame('Classroom 1', $session->room_name);

        // CentrePlanning::busy reflects Doncaster site & exact room_id
        $busy = CentrePlanning::busy(['2026-12-21']);
        $row = collect($busy['rows'])->firstWhere('key', 's'.$session->id);
        $this->assertNotNull($row);
        $this->assertSame('Doncaster', $row['site']);
        $this->assertSame($room->id, $row['room_id']);

        // Second overlapping booking for same tutor in different group is rejected
        $this->signIn($admin)->post(route('attendance.create'), [
            'tutor_group_id' => $g2->id,
            'room_id' => $room->id,
            'name' => 'Clashing Tutor Session',
            'planned_learning' => 'Block 1 clash',
            'session_date' => '2026-12-21',
            'start_time' => '09:00',
            'end_time' => '16:00',
            'breaks_checked' => 1,
            'breaks' => [['start' => '12:00', 'end' => '13:00']],
        ])->assertSessionHasErrors();
    }

    public function test_cal01_invalid_date_range_hides_download_link_and_download_route_keeps_calendar_page(): void
    {
        $learner = User::factory()->create(['role' => 'apprentice', 'active' => true]);
        Apprentice::factory()->create(['user_id' => $learner->id]);

        $from = today()->toDateString();
        $tooFar = today()->addDays(120)->toDateString();
        $reversed = today()->subDays(5)->toDateString();

        // Index hides active Download button when range is invalid
        $this->signIn($learner)->get(route('calendar.index', ['from' => $from, 'to' => $tooFar]))
            ->assertStatus(422)
            ->assertSee('Adjust the date range to enable calendar download.')
            ->assertDontSee('Download calendar file');

        // Direct hit to calendar.download with >93d range keeps calendar page instead of standalone raw 422
        $this->signIn($learner)->get(route('calendar.download', ['from' => $from, 'to' => $tooFar]))
            ->assertStatus(422)
            ->assertSee('My calendar')
            ->assertSee('Choose up to 93 days within one year of today.');

        // Direct hit to calendar.download with reversed dates keeps calendar page
        $this->signIn($learner)->get(route('calendar.download', ['from' => $from, 'to' => $reversed]))
            ->assertStatus(422)
            ->assertSee('My calendar')
            ->assertSee('Adjust the date range to enable calendar download.');
    }

    public function test_sr02_support_register_distinguishes_open_risk_review_from_plan_actions(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $apprentice = Apprentice::factory()->create(['reference' => 'FICT-SR02-145']);

        $ruleVersion = \App\Support\RiskOfLeaving::ensureActiveRuleVersion($admin->id);
        $score = RolScore::create([
            'apprentice_id' => $apprentice->id,
            'rule_version_id' => $ruleVersion->id,
            'rule_version_code' => $ruleVersion->version_code,
            'calculated_at' => now(),
            'source_period_start' => '2026-09-01',
            'source_period_end' => '2026-12-18',
            'run_key' => 'sr02-test',
            'trigger_source' => 'manual',
            'assessed' => true,
            'score' => 33,
            'band' => RolScore::BAND_REVIEW,
            'points_by_factor' => [],
            'reasons' => ['Attendance 60% (+25)', 'Functional Skills (+8)'],
            'missing_inputs' => [],
            'inputs_snapshot' => [],
        ]);
        RolReviewAction::create([
            'apprentice_id' => $apprentice->id,
            'rol_score_id' => $score->id,
            'priority' => RolReviewAction::PRIORITY_STANDARD,
            'status' => RolReviewAction::STATUS_OPEN,
            'trigger_reason' => 'Automatic RoL review threshold reached (33%)',
            'opened_at' => now(),
            'last_triggered_at' => now(),
        ]);

        $this->signIn($admin)->get(route('support.worklist', ['area' => 'retention', 'search' => 'FICT-SR02-145']))
            ->assertOk()
            ->assertSee('Open Risk of Leaving review')
            ->assertSee('No open Support/Retention plan action (risk review tracked separately)');
    }

    public function test_appt01_and_ach01_and_performance_unknown_status_breakdown(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $learner = User::factory()->create(['role' => 'apprentice', 'active' => true]);
        $apprentice = Apprentice::factory()->create(['user_id' => $learner->id]);

        // APPT-01: Apprentice does not see "Book from an apprentice's review page link below"
        $this->signIn($learner)->get(route('review-appointments.index'))
            ->assertOk()
            ->assertSee('Contact GTA or your assigned Tutor/Mentor')
            ->assertDontSee('Book from an apprentice’s review page link below.');

        // ACH-01: ?filter=achievement opens #new-achievement and collapses #new-help
        $html = $this->signIn($learner)->get(route('experience.index', ['filter' => 'achievement']))
            ->assertOk()
            ->getContent();
        $this->assertMatchesRegularExpression('/id="new-achievement"[^>]*\bopen\b/', $html);
        $this->assertDoesNotMatchRegularExpression('/id="new-help"[^>]*\bopen\b/', $html);

        // Management Performance includes Unknown status count in summary so breakdown equals total
        $report = ManagementPerformanceReportService::build($admin, []);
        $this->assertStringContainsString('1 Unknown.', $report['areas']['apprentices']['summary']);
    }
}
