<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\AttendanceMark;
use App\Models\ProgressReviewDraft;
use App\Models\SupportCapability;
use App\Models\SupportSharedAction71;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Models\User;
use App\Models\WeeklyRetentionCheck;
use App\Support\ParticipantReviewSections;
use App\Support\WeeklyRetention;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class AttendanceSupportHandoffTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_weekly_missed_pair_hands_off_one_owned_action_and_only_explicit_status_to_staff_review(): void
    {
        [$person, $tutor, $owner, $session] = $this->fixture();
        $lead = User::factory()->create(['role' => 'inclusion_lead']);
        $outsider = User::factory()->create(['role' => 'tutor']);
        $check = $this->capture($person);
        $meeting = route('support.worklist', ['view' => 'needs-review', 'meeting' => $person->id]);
        $save = route('weekly-retention.attendance-action', $check);
        $actionData = [
            'owner_id' => $owner->id, 'due_date' => '2026-11-12', 'share_status' => 1,
            'summary' => 'Private contact and attendance arrangement',
            'measure' => 'Private measure to check at follow-up',
        ];
        $this->actingAs($outsider)->get($meeting)->assertForbidden();
        $this->post($save, $actionData)->assertForbidden();
        $this->actingAs($lead)->get(route('support.worklist'))->assertOk()
            ->assertSee('Two consecutive missed training sessions')->assertSee($meeting);
        $this->get($meeting)->assertOk()->assertSee('27 Oct 2026')->assertSee('3 Nov 2026')->assertSee($save);
        $this->post($save, [...$actionData, 'owner_id' => $outsider->id])->assertSessionHasErrors('owner_id');
        $this->post($save, $actionData)->assertSessionHasNoErrors()->assertRedirect();
        $this->post($save, $actionData)->assertSessionHasNoErrors()->assertRedirect();
        $action = SupportSharedAction71::sole();
        $this->assertSame($check->id, $action->details['attendance_warning']['check_id']);
        $this->assertSame($owner->id, $action->owner_id);

        $this->get(route('support.worklist'))->assertOk()->assertDontSee('Two consecutive missed training sessions');
        $actionUrl = route('support.index', ['apprentice' => $person, 'area' => 'actions']);
        $this->actingAs($owner)->get(route('responsibilities.index'))->assertOk()
            ->assertSee($actionData['summary'])->assertSee($actionUrl.'#support-action-'.$action->id);
        $this->get($actionUrl)->assertOk()->assertSee('id="support-action-'.$action->id.'"', false);
        $this->actingAs($outsider)->post(route('support-register71.complete-action', $action))->assertForbidden();
        $this->get(route('responsibilities.index'))->assertOk()->assertDontSee($actionData['summary']);
        $this->travel(7)->days();
        $second = $this->capture($person);
        $this->actingAs($lead)->get(route('support.worklist'))->assertOk()->assertDontSee('Two consecutive missed training sessions');
        $this->post(route('weekly-retention.attendance-action', $second), $actionData)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('support_shared_actions71', 1);

        $this->actingAs($tutor)->get(route('reviews.create', $person))->assertOk()
            ->assertSee('Attendance follow-up (staff only)')->assertDontSee($actionData['summary'])->assertDontSee($actionData['measure']);
        $this->actingAs($owner)->post(route('support-register71.complete-action', $action), [
            'outcome' => 'Private attendance outcome',
        ])->assertSessionHasNoErrors();
        $this->get(route('responsibilities.index'))->assertOk()->assertDontSee($actionData['summary']);
        $this->get(route('support.index', ['apprentice' => $person, 'area' => 'actions']))->assertOk()
            ->assertSee('Private attendance outcome');
        $snapshot = $this->actingAs($tutor)->get(route('reviews.create', $person))
            ->assertOk()->assertDontSee('Private attendance outcome')->viewData('snapshot');
        $this->assertSame([['due' => '2026-11-12', 'status' => 'Completed']], $snapshot['staff_attendance_followup']);
        $this->assertArrayNotHasKey('staff_attendance_followup', ParticipantReviewSections::capture($person, new ProgressReviewDraft(['fields' => [], 'source_snapshot' => $snapshot]))['snapshot']);
    }

    public function test_an_unshared_attendance_action_remains_out_of_staff_reviews(): void
    {
        [$person, $tutor, $owner] = $this->fixture();
        $lead = User::factory()->create(['role' => 'inclusion_lead']);
        $check = $this->capture($person);
        $this->actingAs($lead)->post(route('weekly-retention.attendance-action', $check), [
            'owner_id' => $owner->id, 'summary' => 'Private contact', 'measure' => 'Confirm a return date',
            'due_date' => '2026-11-12',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('support_shared_actions71', 1);
        $snapshot = $this->actingAs($tutor)->get(route('reviews.create', $person))->assertOk()->viewData('snapshot');
        $this->assertArrayNotHasKey('staff_attendance_followup', $snapshot);
    }

    public function test_attendance_correction_removes_stale_warning_and_blocks_a_saved_form(): void
    {
        [$person, $tutor, $owner, $session] = $this->fixture();
        $lead = User::factory()->create(['role' => 'inclusion_lead']);
        $check = $this->capture($person);
        $meeting = route('support.worklist', ['view' => 'needs-review', 'meeting' => $person->id]);
        $this->actingAs($lead)->get($meeting)->assertOk()->assertSee('Save attendance action');

        $this->actingAs($tutor)->post(route('attendance.save', $session), [
            'version' => $session->version, 'correction_reason' => 'Confirmed attendance against original register',
            'marks' => [$person->id => ['code' => 'O', 'arrival' => '09:00', 'departure' => '16:00']],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($lead)->get($meeting)->assertOk()->assertDontSee('Save attendance action');
        $this->post(route('weekly-retention.attendance-action', $check), [
            'owner_id' => $owner->id, 'summary' => 'Old form', 'measure' => 'Verify attendance',
            'due_date' => '2026-11-12',
        ])->assertSessionHasErrors('attendance_warning');
        $this->assertDatabaseCount('support_shared_actions71', 0);
        $this->assertCount(2, $check->fresh()->evidence['attendance']);
    }

    private function capture(Apprentice $person): WeeklyRetentionCheck
    {
        $week = WeeklyRetention::monday();
        WeeklyRetention::capture($person, $week);
        WeeklyRetention::capture($person, $week);

        return WeeklyRetentionCheck::where('week_of', $week->toDateString())->sole();
    }

    private function fixture(): array
    {
        $this->travelTo(now()->setDate(2026, 11, 9)->setTime(12, 0));
        $tutor = User::factory()->create(['role' => 'tutor']);
        $group = TutorGroup::factory()->create(['tutor_id' => $tutor->id]);
        $person = Apprentice::factory()->create([
            'start_date' => '2026-10-01', 'tutor_id' => $tutor->id, 'tutor_group_id' => $group->id,
        ]);
        $owner = User::factory()->create(['role' => 'staff']);
        SupportCapability::create(['user_id' => $owner->id, 'duty' => 'member', 'scope' => 'assigned',
            'apprentice_ids' => [$person->id], 'group_ids' => []]);
        foreach (['2026-10-27', '2026-11-03'] as $date) {
            $session = TrainingSession::factory()->create(['tutor_group_id' => $group->id, 'members' => [$person->id],
                'session_date' => $date, 'start_time' => '09:00', 'end_time' => '16:00', 'breaks' => []]);
            AttendanceMark::create(['training_session_id' => $session->id, 'apprentice_id' => $person->id,
                'code' => 'A', 'otj_minutes' => 0, 'otj_confirmed' => false, 'parts' => [], 'recorded_by' => $tutor->id]);
        }

        return [$person, $tutor, $owner, $session];
    }
}
