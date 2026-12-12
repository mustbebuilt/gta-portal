<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\ApprenticeSetupDraft68 as Draft;
use App\Models\AttendanceMark;
use App\Models\Employer;
use App\Models\LearningTask;
use App\Models\Programme;
use App\Models\ProgrammeSetupTemplate68 as Template;
use App\Models\RegisterTrainingRecord;
use App\Models\TrainingSession;
use App\Models\User;
use App\Support\GuidedSetup68 as Setup;
use App\Support\OtjPosition;
use App\Support\PortalNavigation;
use App\Support\Rpl68;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class StageAWorkflowSimplificationTest extends TestCase
{
    use LazilyRefreshDatabase;

    // ---------- WS-06 · Register navigation ----------

    public function test_register_menu_has_one_entry_for_each_staff_role_and_keeps_register_changes(): void
    {
        foreach (['admin', 'ceo', 'tutor'] as $role) {
            $user = User::factory()->create(['role' => $role, 'active' => true]);
            $nav = PortalNavigation::build($user, Request::create('/sessions'));
            $hrefs = collect($nav['groups'])->pluck('links')->collapse()->pluck('href')
                ->merge(collect($nav['primary'])->pluck('href'));
            $this->assertSame(1, $hrefs->filter(fn ($href) => $href === route('attendance.index'))->count(), $role);
            $this->assertNotContains('Weekly registers', collect($nav['groups'])->pluck('links')->collapse()->pluck('label')->all(), $role);
            $this->assertContains(route('session-operations.index'), $hrefs->all(), $role);
        }
    }

    // ---------- WS-01 · Delivered subject shown once ----------

    private function ledgerFixture(array $details): array
    {
        $tutor = User::factory()->create(['role' => 'tutor']);
        $a = Apprentice::factory()->create(['tutor_id' => $tutor->id]);
        $session = TrainingSession::factory()->create(['session_date' => today()->subDays(3)->toDateString(), 'members' => [$a->id]]);
        AttendanceMark::create(['training_session_id' => $session->id, 'apprentice_id' => $a->id, 'recorded_by' => $tutor->id,
            'code' => 'O', 'otj_minutes' => 360, 'otj_confirmed' => true]);
        (new RegisterTrainingRecord)->forceFill(['training_session_id' => $session->id, 'recorded_by' => $tutor->id,
            'register_version' => 1, 'version' => 1, 'details' => $details, 'history' => []])->save();

        return collect(OtjPosition::forApprentice($a)['rows'])->firstWhere('id', $session->id);
    }

    public function test_planned_week_saved_as_a_delivered_item_appears_once_in_the_ledger(): void
    {
        $row = $this->ledgerFixture([
            'scheme_of_work' => ['week_id' => 'fs-b1-w1', 'subject' => 'FS01', 'block' => 1, 'week' => 1],
            'items' => [['subjectId' => 'fs-b1-w1', 'label' => 'Block 1 · Week 1 · FS01 — Workshop safety', 'area' => 'vocational']],
        ]);

        $this->assertSame('Block 1 · Week 1 · FS01 — Workshop safety', $row['delivered_subjects']);
        $this->assertSame('Confirmed', $row['state']);
    }

    public function test_genuinely_different_subjects_including_maths_english_and_edp_are_all_kept(): void
    {
        $row = $this->ledgerFixture([
            'scheme_of_work' => ['week_id' => 'fs-b1-w1', 'subject' => 'FS01', 'block' => 1, 'week' => 1],
            'items' => [
                ['subjectId' => 'fs-b1-w1', 'label' => 'Block 1 · Week 1 · FS01 — Workshop safety', 'area' => 'vocational'],
                ['subjectId' => 'v-2', 'label' => 'Tyre inspection', 'area' => 'vocational'],
                ['subjectId' => 'm-1', 'label' => 'Maths — Fractions', 'area' => 'functional_skills'],
                ['subjectId' => 'e-1', 'label' => 'English — Report writing', 'area' => 'functional_skills'],
                ['subjectId' => 't-1', 'label' => 'Equality and diversity', 'area' => 'themes'],
            ],
        ]);

        $this->assertSame('Block 1 · Week 1 · FS01 — Workshop safety; Tyre inspection; Maths — Fractions; English — Report writing; Equality and diversity', $row['delivered_subjects']);
    }

    public function test_scheme_of_work_subject_still_shows_when_it_was_not_saved_as_an_item(): void
    {
        $row = $this->ledgerFixture([
            'scheme_of_work' => ['week_id' => 'fs-b1-w2', 'subject' => 'FS02', 'block' => 1, 'week' => 2],
            'items' => [['subjectId' => 'v-9', 'label' => 'Brake inspection', 'area' => 'vocational']],
        ]);

        $this->assertSame('FS02; Brake inspection', $row['delivered_subjects']);
    }

    // ---------- WS-04 · One normal RPL save ----------

    private function draftAtStep4(): array
    {
        $admin = User::factory()->create(['role' => 'admin', 'active' => true, 'email_verified_at' => now()]);
        $programme = Programme::firstOrCreate(['standard_code' => 'ST0499', 'version' => '1.3'], ['name' => 'Autocare Technician Level 2', 'level' => 2, 'active' => true]);
        $data = json_decode(file_get_contents(resource_path('data/setup68-templates/ST0499_v1.3_autocare.json')), true, 512, JSON_THROW_ON_ERROR);
        $data['source_approval_ref'] = 'STAGE-A-TEST';
        $template = Template::create(['programme_id' => $programme->id, 'template' => $data, 'source_hash' => Rpl68::hash($data), 'version' => 1, 'active' => true]);
        $this->actingAs($admin)->withSession(['auth_version' => $admin->auth_version]);
        $this->post(route('setup68.create'))->assertRedirect();
        $draft = Draft::firstOrFail();
        $this->post(route('setup68.save', [$draft, 1]), ['version' => $draft->version, 'data' => ['reference' => 'WS04-01', 'first_name' => 'Alex', 'last_name' => 'Fiction']])->assertSessionHasNoErrors();
        $this->post(route('setup68.save', [$draft->fresh(), 2]), ['version' => $draft->fresh()->version, 'data' => ['state' => 'none']])->assertSessionHasNoErrors();
        $this->post(route('setup68.save', [$draft->fresh(), 3]), ['version' => $draft->fresh()->version, 'data' => ['template_id' => $template->id, 'start_date' => '2027-01-11']])->assertSessionHasNoErrors();

        return [$admin, $draft->fresh()];
    }

    private function stayOnStep4(Draft $draft, array $data, array $reductions = [])
    {
        return $this->post(route('setup68.save', [$draft, 4]), [
            'version' => $draft->version, 'action' => 'record_rpl', 'next' => 4,
            'data' => ['mode' => 'applies', ...$data], 'reductions' => $reductions,
        ]);
    }

    private function step4Issues(Draft $draft): array
    {
        return collect(Setup::review($draft->fresh())['issues'])->where('step', 4)->pluck('message')->all();
    }

    public function test_complete_reduction_saved_while_staying_on_step_4_is_confirmed_for_step_7(): void
    {
        [, $draft] = $this->draftAtStep4();
        $this->stayOnStep4($draft, ['assessment_ref' => 'WS04-RPL'], ['K1' => '50'])
            ->assertRedirect(route('setup68.show', [$draft, 4]))->assertSessionHasNoErrors();

        $draft->refresh();
        $this->assertTrue($draft->payload['rpl']['remaining_confirmed']);
        $this->assertSame([], $this->step4Issues($draft));
        $this->assertNotEmpty($draft->payload['plan_dates69']['practical_end']);
        $this->get(route('setup68.show', [$draft, 7]))->assertOk()
            ->assertDontSee('Save the prior learning decision in Step 4')
            ->assertSee($draft->payload['plan_dates69']['practical_end']);
    }

    public function test_assessed_zero_saved_while_staying_on_step_4_is_confirmed(): void
    {
        [, $draft] = $this->draftAtStep4();
        $this->stayOnStep4($draft, ['assessment_ref' => 'WS04-ZERO', 'zero_reduction_reason' => 'Assessment found no relevant reductions.'], ['K1' => '0'])
            ->assertSessionHasNoErrors();

        $draft->refresh();
        $this->assertTrue($draft->payload['rpl']['remaining_confirmed']);
        $this->assertSame([], $this->step4Issues($draft));
        $this->assertSame(626.5, Setup::review($draft)['calculation']['revised_hours']);
    }

    public function test_incomplete_decision_saves_as_draft_with_an_actionable_message(): void
    {
        [, $draft] = $this->draftAtStep4();
        $this->stayOnStep4($draft, [], ['K1' => '50'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', fn ($status) => str_contains($status, 'Still needed to finish this step: Enter the completed assessment reference once.'));

        $draft->refresh();
        $this->assertFalse($draft->payload['rpl']['remaining_confirmed']);
        $this->assertSame(['K1' => 50], $draft->payload['rpl']['adjustments']);
    }

    public function test_saving_the_same_decision_again_keeps_hours_dates_and_employer_verification(): void
    {
        [, $draft] = $this->draftAtStep4();
        $this->stayOnStep4($draft, ['assessment_ref' => 'WS04-RPL'], ['K1' => '50'])->assertSessionHasNoErrors();
        $employer = Employer::factory()->create(['active' => true]);
        $this->post(route('setup68.save', [$draft->fresh(), 5]), ['version' => $draft->fresh()->version, 'data' => ['id' => $employer->id, 'agreement_ref' => 'WS04 agreement']])->assertSessionHasNoErrors();
        $this->post(route('setup68.save', [$draft->fresh(), 5]), ['version' => $draft->fresh()->version, 'data' => ['id' => $employer->id, 'agreement_ref' => 'WS04 agreement', 'agreement_verified' => '1']])->assertSessionHasNoErrors();
        $before = $draft->fresh();
        $this->assertTrue((bool) $before->payload['employer']['agreement_verified']);

        // Same decision saved again with the other button.
        $this->post(route('setup68.save', [$before, 4]), [
            'version' => $before->version, 'action' => 'record_rpl', 'next' => 5,
            'data' => ['mode' => 'applies', 'assessment_ref' => 'WS04-RPL'], 'reductions' => ['K1' => '50'],
        ])->assertSessionHasNoErrors();

        $after = $draft->fresh();
        $this->assertTrue((bool) $after->payload['employer']['agreement_verified']);
        $this->assertSame(Setup::review($before)['calculation']['revised_hours'], Setup::review($after)['calculation']['revised_hours']);
        $this->assertSame($before->payload['plan_dates69']['practical_end'], $after->payload['plan_dates69']['practical_end']);
        $this->assertSame($before->payload['plan_dates69']['programme_end'], $after->payload['plan_dates69']['programme_end']);
    }

    // ---------- WS-07 · Report headline visuals ----------

    public function test_overdue_marking_shows_its_share_of_all_awaiting_marking_with_exact_counts(): void
    {
        $tutor = User::factory()->create(['role' => 'tutor']);
        $a = Apprentice::factory()->create(['tutor_id' => $tutor->id]);
        LearningTask::factory()->create(['apprentice_id' => $a->id, 'reference' => 'ws07-overdue', 'status' => 'Awaiting marking', 'submitted_at' => now()->subDays(20)]);
        foreach ([1, 2, 3] as $n) {
            LearningTask::factory()->create(['apprentice_id' => $a->id, 'reference' => 'ws07-recent-'.$n, 'status' => 'Awaiting marking', 'submitted_at' => now()->subDays(2)]);
        }

        $this->actingAs($tutor)->get(route('reports.index'))->assertOk()
            ->assertSee('1 of 4 awaiting marking is overdue (25%)')
            ->assertSee('class="report-bar-track report-card-bar"', false)
            ->assertViewHas('headlines', function ($headlines) {
                $items = collect($headlines)->keyBy('name');

                return $items['Overdue marking']['value'] === 1.0 && $items['Awaiting marking']['value'] === 4.0
                    && $items['Overdue marking']['visual']['percent'] === 25.0;
            });
    }

    public function test_nothing_awaiting_marking_shows_a_genuine_zero_without_a_percentage(): void
    {
        $tutor = User::factory()->create(['role' => 'tutor']);
        Apprentice::factory()->create(['tutor_id' => $tutor->id]);

        $this->actingAs($tutor)->get(route('reports.index'))->assertOk()
            ->assertSee('nothing is awaiting marking')
            ->assertDontSee('awaiting marking is overdue')
            ->assertViewHas('headlines', fn ($headlines) => collect($headlines)->keyBy('name')['Overdue marking']['value'] === 0.0
                && collect($headlines)->keyBy('name')['Overdue marking']['visual'] === null);
    }

    public function test_attendance_shows_a_bar_when_rated_and_explains_unknown_when_sessions_are_unmarked(): void
    {
        $tutor = User::factory()->create(['role' => 'tutor']);
        $a = Apprentice::factory()->create(['tutor_id' => $tutor->id]);
        $date = now('Europe/London')->startOfWeek()->subWeek()->toDateString();
        $sessions = TrainingSession::factory()->count(10)->create(['session_date' => $date, 'members' => [$a->id]]);
        foreach ($sessions as $i => $session) {
            AttendanceMark::create(['training_session_id' => $session->id, 'apprentice_id' => $a->id, 'recorded_by' => $tutor->id, 'code' => $i < 9 ? 'O' : 'A']);
        }
        $this->actingAs($tutor)->get(route('reports.index'))->assertOk()
            ->assertSee('9 of 10 expected sessions attended')
            ->assertViewHas('headlines', fn ($headlines) => collect($headlines)->keyBy('name')['Attendance']['visual']['percent'] === 90.0);

        TrainingSession::factory()->create(['session_date' => $date, 'members' => [$a->id]]);
        $this->get(route('reports.index'))->assertOk()
            ->assertSee('1 session not yet marked, so no percentage yet')
            ->assertViewHas('headlines', fn ($headlines) => collect($headlines)->keyBy('name')['Attendance']['value'] === null
                && collect($headlines)->keyBy('name')['Attendance']['visual'] === null);
    }
}
