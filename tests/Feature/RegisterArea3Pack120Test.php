<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\LearningTask;
use App\Models\Programme;
use App\Models\RegisterTrainingRecord;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\AttendanceLedger;
use App\Support\ReviewProgress121;
use App\Support\SchemeOfWork120;
use App\Support\RegisterTopicChoices;
use App\Support\RegisterTraining;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RegisterArea3Pack120Test extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_register_displays_scheme_of_work_selector_progress_indicator_and_ed_prompts(): void
    {
        $tutor = User::factory()->create(['role' => 'tutor']);
        $programme = Programme::create(['name' => 'Autocare Level 2', 'standard_code' => 'ST0499', 'level' => 'Level 2', 'version' => '1.3', 'active' => true]);
        $group = TutorGroup::factory()->create(['tutor_id' => $tutor->id, 'programme_id' => $programme->id, 'name' => 'Autocare Year 1']);
        $a = Apprentice::factory()->create(['tutor_id' => $tutor->id, 'tutor_group_id' => $group->id, 'programme_id' => $programme->id]);
        LearningTask::factory()->create(['apprentice_id' => $a->id, 'reference' => 'b1-t1', 'status' => 'Approved', 'due_date' => today()->subDays(5)]);

        $session = TrainingSession::create([
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'name' => 'Autocare Year 1 Monday',
            'session_date' => today()->subDay(),
            'start_time' => '09:00',
            'end_time' => '16:00',
            'planned_learning' => 'Block 1 workshop',
            'breaks' => [['start' => '12:00', 'end' => '13:00']],
            'members' => [$a->id],
        ]);

        $this->actingAs($tutor)
            ->get(route('attendance.show', $session))
            ->assertOk()
            ->assertSee('Scheme of work block and week')
            ->assertSee('Planned progress: On track')
            ->assertSee('Mark unmarked as Attended')
            ->assertSee('Suggest two discussion prompts')
            ->assertSee('Suggest two news stories')
            ->assertSee('Measurement and units')
            ->assertSee('Reading technical information')
            ->assertSee('Inclusive language')
            ->assertSeeInOrder(['1. Delivery', '2. Attendance', '3. Review and submit']);

        $pubDate = now()->subDay()->toRfc2822String();
        $feed = '<rss><channel>'
            .'<item><title>Vehicle apprentices join training project</title><link>https://www.bbc.co.uk/news/articles/test-1</link><pubDate>'.$pubDate.'</pubDate></item>'
            .'<item><title>Local library opens to more readers</title><link>https://www.bbc.co.uk/news/articles/test-2</link><pubDate>'.$pubDate.'</pubDate></item>'
            .'<item><title>Invalid external link</title><link>https://unrelated.example/news/story</link><pubDate>'.$pubDate.'</pubDate></item>'
            .'</channel></rss>';
        Http::fake([
            'https://feeds.bbci.co.uk/news/england/south_yorkshire/rss.xml' => Http::response($feed),
            '*' => Http::response('', 503),
        ]);
        $this->getJson(route('attendance.news-suggestions', $session))
            ->assertOk()
            ->assertJsonCount(1, 'apprenticeship')
            ->assertJsonCount(1, 'wider')
            ->assertJsonPath('apprenticeship.0.region', 'Doncaster and Sheffield')
            ->assertJsonPath('wider.0.title', 'Local library opens to more readers');
        $this->actingAs(User::factory()->create(['role' => 'tutor']))
            ->getJson(route('attendance.news-suggestions', $session))->assertForbidden();

    }

    public function test_scheme_of_work_delivery_saves_versioned_reference_and_advances_suggestion(): void
    {
        $tutor = User::factory()->create(['role' => 'tutor']);
        $programme = Programme::create(['name' => 'Autocare Level 2', 'standard_code' => 'ST0499', 'level' => 'Level 2', 'version' => '1.3', 'active' => true]);
        $group = TutorGroup::factory()->create(['tutor_id' => $tutor->id, 'programme_id' => $programme->id]);
        $a = Apprentice::factory()->create(['tutor_id' => $tutor->id, 'tutor_group_id' => $group->id, 'programme_id' => $programme->id]);

        $session1 = TrainingSession::create([
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'name' => 'Week 1',
            'session_date' => today()->subDays(8),
            'start_time' => '09:00',
            'end_time' => '16:00',
            'planned_learning' => 'Block 1',
            'breaks' => [],
            'members' => [$a->id],
        ]);

        $catalogue = SchemeOfWork120::catalogue($group, collect([$a]));
        $week1 = $catalogue['weeks'][0];
        $week2 = $catalogue['weeks'][1];

        // Partial delivery without reason is rejected.
        $this->actingAs($tutor)
            ->post(route('attendance.save', $session1), [
                'version' => $session1->version,
                'weekly_confirmed' => '1',
                'marks' => [$a->id => ['code' => 'O', 'arrival' => '09:00', 'departure' => '16:00', 'otj_confirmed' => '1']],
                'training' => ['sow_week' => $week1['id'], 'sow_outcome' => 'partial', 'sow_reason' => ''],
            ])
            ->assertSessionHasErrors('training.sow_reason');

        $choices = RegisterTopicChoices::options($catalogue['weeks']);
        $topic = collect($choices)->first(fn ($option) => $option['picker'] === 'maths'
            && in_array($week1['id'], $option['weeks'], true));
        $standardTheme = collect($choices)->firstWhere('displayLabel', 'Inclusive language');
        $this->assertNotNull($topic);
        $this->assertNotNull($standardTheme);
        $this->post(route('attendance.save', $session1), [
            'version' => $session1->version,
            'weekly_confirmed' => '1',
            'marks' => [$a->id => ['code' => 'A']],
            'training' => ['subjects' => ['register-maths:unrecognised']],
        ])->assertSessionHasErrors('training.subjects');

        // Full delivery saves cleanly and advances suggested next week to week 2.
        $this->actingAs($tutor)
            ->post(route('attendance.save', $session1), [
                'version' => $session1->version,
                'weekly_confirmed' => '1',
                'delivered_learning' => 'Block 1 workshop delivery',
                'marks' => [$a->id => ['code' => 'O', 'arrival' => '09:00', 'departure' => '16:00', 'otj_confirmed' => '1', 'minutes' => 360, 'adjustment' => 'Excluded functional skills']],
                'training' => [
                    'sow_week' => $week1['id'], 'sow_outcome' => 'full',
                    'subjects' => [$topic['subjectId'], $standardTheme['subjectId']],
                    'english' => 'Read and summarise service instructions',
                ],
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $saved = RegisterTrainingRecord::findOrFail($session1->id);
        $this->assertSame($week1['id'], $saved->details['scheme_of_work']['week_id']);
        $this->assertSame('full', $saved->details['scheme_of_work']['outcome']);

        $this->assertSame(['functional_skills', 'themes', 'functional_skills'], array_column($saved->details['items'], 'area'));
        $this->assertSame([$topic['label'], 'Inclusive language', 'English — Read and summarise service instructions'], array_column($saved->details['items'], 'label'));
        $this->get(route('attendance.show', $session1->fresh()))->assertOk()->assertSee('Read and summarise service instructions');

        $next = SchemeOfWork120::suggestedNext($catalogue, $group->id);
        $this->assertSame($week2['id'], $next['id']);
    }
    public function test_autocare_register_confirms_group_otj_once_and_keeps_exceptions_in_the_ledger(): void
    {
        [$tutor, $group, $members, $session] = $this->autocareRegister();
        [$full, $late, $absent, $course] = $members->modelKeys();
        $weeks = SchemeOfWork120::catalogue($group, $members)['weeks'];
        $this->assertCount(113, $weeks);
        $this->assertCount(113, array_unique(array_column($weeks, 'id')));
        $this->assertSame(range(1, 112), array_values(array_unique(array_column($weeks, 'week'))));
        $this->assertSame(array_fill(0, 10, 360), array_column(array_slice($weeks, 0, 10), 'planned_otj_minutes'));
        $this->assertSame(37590, array_sum(array_column($weeks, 'planned_otj_minutes')));
        $this->assertSame(['A', 'B'], array_column(array_slice($weeks, -2), 'session'));

        $data = [
            'version' => 1, 'otj_basis' => 'planned',
            'marks' => [
                $full => ['code' => 'O'],
                $late => ['code' => 'O', 'arrival' => '13:00', 'departure' => '16:00'],
                $absent => ['code' => 'A'],
                $course => ['code' => 'T', 'arrival' => '09:00', 'departure' => '16:00', 'minutes' => 0, 'adjustment' => 'No eligible new training'],
            ],
            'training' => ['sow_week' => $weeks[0]['id'], 'sow_outcome' => 'full'],
        ];
        $route = route('attendance.save', $session);
        $this->actingAs($tutor)->post($route, $data)->assertSessionHasErrors('weekly_confirmed');
        $data['weekly_confirmed'] = '1';
        $this->post($route, $data)->assertSessionHasErrors('marks.'.$late.'.minutes');
        $data['marks'][$late] += ['minutes' => 181, 'adjustment' => 'Missed the morning'];
        $this->post($route, $data)->assertSessionHasErrors('marks');
        $data['marks'][$late]['minutes'] = 150;
        $data['training']['english'] = 'Standalone reading practice';
        $this->post($route, $data)->assertSessionHasErrors('otj_basis');
        $data['otj_basis'] = 'mixed';
        $data['group_otj_minutes'] = 361;
        $this->post($route, $data)->assertSessionHasErrors('group_otj_minutes');
        $data['group_otj_minutes'] = 240;
        $this->post($route, $data)->assertSessionHasNoErrors();
        $this->assertSame($weeks[0]['subject'], $session->fresh()->delivered_learning);
        $totals = AttendanceLedger::forIds($members->modelKeys(), false);
        $this->assertSame([240, 150, 0, 0], array_map(fn ($id) => $totals[$id]['report']['minutes'], $members->modelKeys()));
        $this->assertSame(240, data_get($session->fresh()->history, '0.group_otj_minutes'));
    }

    public function test_legacy_week_stays_in_the_register_and_only_matching_plans_confirm_a_review_date(): void
    {
        [$tutor, $group, $members, $session] = $this->autocareRegister();
        $apprentice = $members->first();
        $legacy = ['week_id' => 'autocare:b1-w1', 'catalogue' => 'autocare', 'block' => 1, 'week' => 1,
            'subject' => 'Historic workshop entry', 'description' => 'Saved description', 'outcome' => 'full', 'reason' => null];
        RegisterTraining::save(null, $session, ['items' => [], 'exceptions' => [], 'scheme_of_work' => $legacy], $tutor->id, null);
        $this->actingAs($tutor)->get(route('attendance.show', $session))->assertOk()->assertSee('Previously recorded')->assertSee($legacy['subject']);
        $this->post(route('attendance.save', $session), [
            'version' => 1, 'weekly_confirmed' => '1', 'training' => ['sow_week' => $legacy['week_id'], 'sow_outcome' => 'full'],
            'marks' => [$apprentice->id => ['code' => 'A']],
        ])->assertSessionHasNoErrors();
        $this->assertSame($legacy, RegisterTrainingRecord::findOrFail($session->id)->details['scheme_of_work']);

        $weeks = SchemeOfWork120::catalogue($group, $members)['weeks'];
        $unlinked = $session->replicate()->forceFill(['session_date' => today()->addWeek(), 'history' => []]);
        $unlinked->save();
        $planned = $session->replicate()->forceFill(['session_date' => today()->addWeeks(2), 'history' => [[
            'event' => 'session_planned_subjects', 'subjects' => [['subjectId' => $weeks[1]['id'], 'label' => $weeks[1]['label']]],
        ]]]);
        $planned->save();
        $upcoming = ReviewProgress121::upcomingTeaching($apprentice, today()->toDateString());
        $this->assertNull($upcoming['weeks'][0]['confirmed_date']);
        $this->assertSame($planned->session_date->toDateString(), $upcoming['weeks'][1]['confirmed_date']);
        $this->assertSame(1, $upcoming['scheduled_count']);
    }

    private function autocareRegister(): array
    {
        $tutor = User::factory()->create(['role' => 'tutor']);
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'active' => true]);
        $group = TutorGroup::factory()->create(['tutor_id' => $tutor->id, 'programme_id' => $programme->id]);
        $members = Apprentice::factory()->count(4)->create(['programme_id' => $programme->id, 'tutor_id' => $tutor->id, 'tutor_group_id' => $group->id]);
        $session = TrainingSession::create([
            'tutor_group_id' => $group->id, 'created_by' => $tutor->id, 'name' => 'Autocare',
            'session_date' => today()->subDay(), 'start_time' => '09:00', 'end_time' => '16:00', 'planned_learning' => 'Workshop',
            'breaks' => [['start' => '12:00', 'end' => '13:00']], 'members' => $members->modelKeys(),
        ]);

        return [$tutor, $group, $members, $session];
    }

}
