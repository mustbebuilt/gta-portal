<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\Programme;
use App\Models\SupportConcern;
use App\Models\SupportMarkerSchedule71;
use App\Models\TimetablePlan;
use App\Models\TimetableRoom;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\CentrePlanning;
use App\Support\GroupRegisterSync;
use App\Support\RegisterMarkerBadges;
use App\Support\SowWeekResolver;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class RegisterTimetableFollowUpTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function signIn(User $user): self
    {
        return $this->actingAs($user)->withSession(['auth_version' => $user->auth_version]);
    }

    public function test_time01_create_group_carries_apprentice_and_assign_syncs_upcoming_registers_only(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 7)->setTime(9, 0));
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'name' => 'Autocare Technician']);
        $apprentice = Apprentice::factory()->create(['programme_id' => $programme->id, 'tutor_group_id' => null]);

        // 1. Create a group carrying the saved apprentice + start_date
        $this->signIn($admin)->post('/directories/groups', [
            'reference' => 'AC-DEC-26',
            'name' => 'Autocare Dec 26',
            'programme_id' => $programme->id,
            'tutor_id' => $tutor->id,
            'start_date' => '2026-12-07',
            'active' => 1,
            'apprentice_id' => $apprentice->id,
        ])->assertRedirect();

        $group = TutorGroup::where('reference', 'AC-DEC-26')->firstOrFail();
        $this->assertSame('2026-12-07', $group->start_date->toDateString());
        $this->assertSame($group->id, $apprentice->fresh()->tutor_group_id);
        $this->assertNotNull(GroupRegisterSync::expectedEndDate($programme, '2026-12-07'));

        // 2. Existing group has one past register and one upcoming Planned register
        $past = TrainingSession::factory()->create([
            'tutor_group_id' => $group->id,
            'session_date' => '2026-12-01',
            'start_time' => '09:00',
            'end_time' => '16:00',
            'members' => [$apprentice->id],
        ]);
        $upcoming = TrainingSession::factory()->create([
            'tutor_group_id' => $group->id,
            'session_date' => '2026-12-14',
            'start_time' => '09:00',
            'end_time' => '16:00',
            'members' => [$apprentice->id],
        ]);

        // 3. Assign a second saved apprentice to this existing group -> auto-synced to upcoming register without republishing
        $second = Apprentice::factory()->create(['programme_id' => $programme->id, 'tutor_group_id' => null]);
        $this->signIn($admin)->post('/apprentices/'.$second->id.'/assign-group', [
            'tutor_group_id' => $group->id,
        ])->assertRedirect();

        $this->assertSame($group->id, $second->fresh()->tutor_group_id);
        $this->assertContains($second->id, $upcoming->fresh()->members);
        $this->assertNotContains($second->id, $past->fresh()->members);
    }

    public function test_time02_and_reg01_publishing_timetable_auto_creates_weekly_registers_with_sow_and_lesson_plan(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 7)->setTime(8, 0));
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'name' => 'Autocare Technician']);
        $groupA = TutorGroup::factory()->create([
            'programme_id' => $programme->id,
            'tutor_id' => $tutor->id,
            'start_date' => '2026-12-07',
        ]);
        $learnerA = Apprentice::factory()->create([
            'programme_id' => $programme->id,
            'tutor_id' => $tutor->id,
            'tutor_group_id' => $groupA->id,
        ]);

        // Second group on same programme with a 1-week later start date -> resolves different SOW week on same calendar date
        $groupB = TutorGroup::factory()->create([
            'programme_id' => $programme->id,
            'tutor_id' => $tutor->id,
            'start_date' => '2026-12-14',
        ]);
        $learnerB = Apprentice::factory()->create([
            'programme_id' => $programme->id,
            'tutor_id' => $tutor->id,
            'tutor_group_id' => $groupB->id,
        ]);

        // Verify two groups on same calendar date (2026-12-14) resolve to Week 2 (FS02) vs Week 1 (FS01)
        $resA = SowWeekResolver::resolve($groupA, '2026-12-14', [$learnerA]);
        $resB = SowWeekResolver::resolve($groupB, '2026-12-14', [$learnerB]);
        $this->assertSame('autocare:v44:b1-w2', $resA['week']['id']);
        $this->assertSame('FS02', $resA['lesson_plan']['code']);
        $this->assertSame('autocare:v44:b1-w1', $resB['week']['id']);
        $this->assertSame('FS01', $resB['lesson_plan']['code']);

        // Create, check, and publish a 2-week timetable plan via CentrePlanningController::decide('publish')
        $room = TimetableRoom::create(['name' => 'Workshop 1', 'site' => 'Doncaster', 'capacity' => 20, 'uses' => ['Teaching'], 'active' => true]);
        CentrePlanning::room($admin, 1, $room, 1, ['capacity' => 20, 'uses' => ['Teaching'], 'active' => true]);
        $dates = ['2026-12-08', '2026-12-15'];
        $windowHash = \App\Support\ReviewedImports::hash(CentrePlanning::windowSource($tutor, $dates));
        CentrePlanning::windows($admin, 1, $tutor, $dates, $windowHash, true, '08:30', '17:00');
        $planData = [
            'kind' => 'Teaching',
            'title' => 'Autocare Foundation Skills',
            'site' => 'Doncaster',
            'staff_id' => $tutor->id,
            'room_id' => $room->id,
            'group_id' => $groupA->id,
            'headcount' => 1,
            'date' => '2026-12-08',
            'weeks' => 2,
            'start' => '09:00',
            'end' => '16:00',
        ];
        $plan = CentrePlanning::save($admin, 1, null, 0, (string) Str::uuid(), $planData);
        CentrePlanning::check($admin, 1, $plan, 1, true);

        $this->signIn($admin)->post('/centre-planning/plans/'.$plan->id.'/decision', [
            'version' => 2,
            'action' => 'publish',
            'confirmed' => 1,
        ])->assertRedirect();

        // Two weekly registers were automatically created with zero extra setup step
        $sessions = TrainingSession::where('tutor_group_id', $groupA->id)->orderBy('session_date')->get();
        $this->assertCount(2, $sessions);
        $this->assertSame('autocare:v44:b1-w1', $sessions[0]->planned_sow_week_id);
        $this->assertSame('FS01', $sessions[0]->planned_lesson_plan['code']);
        $this->assertSame('autocare:v44:b1-w2', $sessions[1]->planned_sow_week_id);
        $this->assertSame('FS02', $sessions[1]->planned_lesson_plan['code']);

        // Tutor signs in and opens /sessions directly -> sees both ready-to-mark registers without any setup step
        $this->signIn($tutor)->get('/sessions')
            ->assertOk()
            ->assertSee($groupA->name);

        // Travel past end of Week 1 session so tutor can view the pre-populated lesson plan before attendance
        $this->travelTo(now()->setDate(2026, 12, 8)->setTime(16, 30));
        $this->signIn($tutor)->get('/sessions/'.$sessions[0]->id)
            ->assertOk()
            ->assertSee('Planned lesson plan: FS01')
            ->assertSee('360 minutes');
    }

    public function test_reg03_non_safeguarding_marker_badges_exclude_safeguarding_completely(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 8)->setTime(16, 30));
        $tutor = User::factory()->create(['role' => 'tutor', 'active' => true]);
        $group = TutorGroup::factory()->create(['tutor_id' => $tutor->id]);

        // 5 required cases from REG-03:
        $aNone = Apprentice::factory()->create(['tutor_id' => $tutor->id, 'tutor_group_id' => $group->id, 'last_name' => 'AlphaZero']);
        $aOne = Apprentice::factory()->create(['tutor_id' => $tutor->id, 'tutor_group_id' => $group->id, 'last_name' => 'BetaOne']);
        $aTwo = Apprentice::factory()->create(['tutor_id' => $tutor->id, 'tutor_group_id' => $group->id, 'last_name' => 'GammaTwo']);
        $aSgOnly = Apprentice::factory()->create(['tutor_id' => $tutor->id, 'tutor_group_id' => $group->id, 'last_name' => 'DeltaSgOnly']);
        $aMixed = Apprentice::factory()->create(['tutor_id' => $tutor->id, 'tutor_group_id' => $group->id, 'last_name' => 'EpsilonMixed']);

        // Helper to insert profile marker schedule
        $addProfileMarker = function (Apprentice $a, string $code): void {
            $m = new SupportMarkerSchedule71;
            $m->apprentice_id = $a->id;
            $m->profile_marker_code = $code;
            $m->interval_key = 'monthly';
            $m->history = [];
            $m->save();
        };

        $addProfileMarker($aOne, 'IM1'); // 1 non-safeguarding
        $addProfileMarker($aTwo, 'IM1'); // 2 non-safeguarding
        $addProfileMarker($aTwo, 'IM36');
        $addProfileMarker($aSgOnly, 'IM22'); // Safeguarding only (Social care / CP plan)
        SupportConcern::factory()->create([
            'apprentice_id' => $aSgOnly->id,
            'initial_note' => 'SECRET-SAFEGUARDING-DETAIL',
        ]);
        SupportConcern::where('apprentice_id', $aSgOnly->id)->update(['code' => 'IM22', 'other_code' => 'Safeguarding review']);

        $addProfileMarker($aMixed, 'IM4'); // 1 non-safeguarding + 1 safeguarding -> should show 1 marker
        $addProfileMarker($aMixed, 'IM20'); // In Care (safeguarding)

        $counts = RegisterMarkerBadges::countsForApprentices([$aNone->id, $aOne->id, $aTwo->id, $aSgOnly->id, $aMixed->id]);
        $this->assertArrayNotHasKey($aNone->id, $counts);
        $this->assertSame(1, $counts[$aOne->id]);
        $this->assertSame(2, $counts[$aTwo->id]);
        $this->assertArrayNotHasKey($aSgOnly->id, $counts);
        $this->assertSame(1, $counts[$aMixed->id]);

        $session = TrainingSession::factory()->create([
            'tutor_group_id' => $group->id,
            'session_date' => '2026-12-08',
            'start_time' => '09:00',
            'end_time' => '16:00',
            'members' => [$aNone->id, $aOne->id, $aTwo->id, $aSgOnly->id, $aMixed->id],
        ]);

        $response = $this->signIn($tutor)->get('/sessions/'.$session->id)->assertOk();
        $response->assertSee('1 marker');
        $response->assertSee('2 markers');
        $response->assertDontSee('SECRET-SAFEGUARDING-DETAIL');
        $response->assertDontSee('IM20');
        $response->assertDontSee('IM22');
    }
}
