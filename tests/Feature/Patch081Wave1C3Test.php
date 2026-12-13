<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\ElectronicReviewPacket;
use App\Models\ElectronicReviewSigner;
use App\Models\Employer;
use App\Models\EmployerApprenticeGrant;
use App\Models\FormalKsbAssessment;
use App\Models\LearningTask;
use App\Models\OperationalFollowup;
use App\Models\Programme;
use App\Models\ProgrammeOutcome;
use App\Models\ProgressReviewDraft;
use App\Models\ReviewSigningAuthority;
use App\Models\RolScore;
use App\Models\SmartAction;
use App\Models\SupportConcern;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\ApprenticeProfileHeader;
use App\Support\BragAssessmentService;
use App\Support\ElectronicReviews;
use App\Support\EmployerActions;
use App\Support\EmployerTransferService;
use App\Support\RiskOfLeaving;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesOperationalPlan;
use Tests\TestCase;

class Patch081Wave1C3Test extends TestCase
{
    use CreatesOperationalPlan, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        ApprenticeProfileHeader::flush();
    }

    private function approvedEmployerReviewFixture(): array
    {
        Storage::fake('local');
        Mail::fake();
        $admin = User::factory()->create(['role' => 'admin']);
        $ceo = User::factory()->create(['role' => 'ceo']);
        $tutor = User::factory()->create(['role' => 'tutor', 'name' => 'Review Tutor']);
        $mentor = User::factory()->create(['role' => 'mentor', 'name' => 'Mo Mentor', 'email_verified_at' => now()]);
        $learner = User::factory()->create(['role' => 'apprentice', 'name' => 'Alex Learner', 'email_verified_at' => now()]);
        $employer = Employer::factory()->create(['name' => 'Silver Quay Garage', 'active' => true]);
        $employerUser = User::factory()->create(['role' => 'employer', 'name' => 'Clare Rep', 'email_verified_at' => now()]);
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'active' => true]);

        $apprentice = Apprentice::factory()->create([
            'first_name' => 'Alex',
            'last_name' => 'Learner',
            'employer_id' => $employer->id,
            'employer' => $employer->name,
            'programme_id' => $programme->id,
            'user_id' => $learner->id,
            'mentor_id' => $mentor->id,
            'tutor_id' => $tutor->id,
            'start_date' => today()->subDays(200),
        ]);

        $blocks = collect(range(0, 11))->map(fn ($n) => [
            'start' => $apprentice->start_date->copy()->addDays($n * 20)->toDateString(),
            'end' => $apprentice->start_date->copy()->addDays($n * 20 + 19)->toDateString(),
            'hours' => $n === 11 ? 0 : 10,
        ])->all();
        $url = '/apprentices/'.$apprentice->id.'/delivery-plan';
        $this->actingAs($admin)->post($url.'/calendar', ['version' => 0, 'blocks' => $blocks])->assertSessionHasNoErrors();
        $this->post($url.'/details', ['version' => 1, 'source_ref' => 'Fictional source plan', 'ksb_ref' => 'Fictional mapping', 'qualifications_ref' => 'Fictional requirements', 'release_ref' => 'Fictional release', 'target_hours' => 110, 'basis' => 'Full training retained'])->assertSessionHasNoErrors();
        $this->actingAs($ceo)->post($url.'/approve', ['version' => 2, 'source_checked' => 1, 'hours_checked' => 1, 'curriculum_checked' => 1, 'release_checked' => 1])->assertSessionHasNoErrors();

        $grant = EmployerActions::grant($admin, $admin->auth_version, $apprentice, [
            'user_id' => $employerUser->id,
            'version' => 0,
            'identity_reference' => 'Fictional Silver Quay identity check',
        ]);
        $authority = ElectronicReviews::saveAuthority($admin, $admin->auth_version, $apprentice, $grant, [
            'version' => 0,
            'authority_reference' => 'Fictional Silver Quay signing authority',
            'expires_on' => today()->addDays(60)->toDateString(),
        ]);

        return [$apprentice, $admin, $ceo, $tutor, $mentor, $learner, $employer, $employerUser, $authority];
    }

    public function test_c3_t01_sidebar_collapse_role_switch_layout_persistence_deduplication_and_reauthorisation(): void
    {
        $this->travelTo(Carbon::parse('2026-12-13 10:00:00', 'Europe/London'));

        $tutor1 = User::factory()->create(['role' => 'tutor', 'name' => 'Tutor One']);
        $tutor2 = User::factory()->create(['role' => 'tutor', 'name' => 'Tutor Two']);
        $apprentice1 = Apprentice::factory()->create([
            'tutor_id' => $tutor1->id,
            'reference' => 'C3-T01-A1',
            'first_name' => 'Jamie',
            'last_name' => 'Brakes',
        ]);
        $apprentice2 = Apprentice::factory()->create([
            'tutor_id' => $tutor2->id,
            'reference' => 'C3-T01-A2',
            'first_name' => 'Morgan',
            'last_name' => 'Clutch',
        ]);

        // Tutor 1 opens A1 (recording recent apprentice), collapses sidebar, and visits Action Plans
        $this->actingAs($tutor1)->get(route('apprentices.show', $apprentice1))->assertOk();
        $this->actingAs($tutor1)->postJson(route('navigation.preferences'), ['collapsed' => true])
            ->assertOk()
            ->assertJson(['ok' => true, 'collapsed' => true]);

        $actionPlansPage = $this->actingAs($tutor1)->get(route('action-plans.index'))
            ->assertOk()
            ->assertSee('data-sidebar-collapsed="true"', false)
            ->assertSee('data-current-area="Action Plans"', false)
            ->assertSee('C3-T01-A1');

        // Verify zero duplicate hrefs inside #portal-navigation
        $dom = new \DOMDocument;
        $dom->loadHTML($actionPlansPage->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($dom);
        $hrefs = [];
        foreach ($xpath->query('//nav[@id="portal-navigation"]//a[@href]') as $node) {
            $hrefs[] = $node->getAttribute('href');
        }
        $this->assertNotEmpty($hrefs);
        $this->assertSame(count(array_unique($hrefs)), count($hrefs), 'Duplicate navigation links detected in sidebar');

        // Quick search returns A1 for Tutor 1 and excludes Tutor 2's A2
        $this->actingAs($tutor1)->getJson(route('navigation.quick-search', ['q' => 'C3-T01']))
            ->assertOk()
            ->assertJsonFragment(['reference' => 'C3-T01-A1'])
            ->assertJsonMissing(['reference' => 'C3-T01-A2']);

        // Switch role/user in session to Tutor 2: collapsed layout remembered, A1 pruned from recent records & search!
        $tutor2Page = $this->actingAs($tutor2)->get(route('apprentices.index'))
            ->assertOk()
            ->assertSee('data-sidebar-collapsed="true"', false)
            ->assertDontSee('C3-T01-A1');

        $this->actingAs($tutor2)->getJson(route('navigation.quick-search', ['q' => 'C3-T01']))
            ->assertOk()
            ->assertJsonFragment(['reference' => 'C3-T01-A2'])
            ->assertJsonMissing(['reference' => 'C3-T01-A1']);

        $this->actingAs($tutor2)->get(route('apprentices.show', $apprentice1))->assertForbidden();

        // Switch to unassigned staff where Action Plans is unauthorised -> nav_last_area reauthorised/cleared & 403 on direct URL
        $plainStaff = User::factory()->create(['role' => 'staff']);
        $this->actingAs($plainStaff)->get(route('action-plans.index'))->assertForbidden();

        // Return to Tutor 1 -> layout still collapsed and Action Plans accessible
        $this->actingAs($tutor1)->get(route('action-plans.index'))
            ->assertOk()
            ->assertSee('data-sidebar-collapsed="true"', false);

        // Verify separate overdue vs upcoming due dates within grouped apprentice rows on Action Plans
        SmartAction::factory()->create([
            'apprentice_id' => $apprentice1->id,
            'created_by' => $tutor1->id,
            'action_number' => 1,
            'title' => 'Overdue brake bled check',
            'owner' => 'Apprentice',
            'due_date' => '2026-12-01',
            'status' => 'To do',
        ]);
        SmartAction::factory()->create([
            'apprentice_id' => $apprentice1->id,
            'created_by' => $tutor1->id,
            'action_number' => 2,
            'title' => 'Upcoming suspension torque target',
            'owner' => 'Apprentice',
            'due_date' => '2026-12-22',
            'status' => 'To do',
        ]);

        $this->actingAs($tutor1)->get(route('action-plans.index'))
            ->assertOk()
            ->assertSee('Earliest overdue: 1 Dec 2026')
            ->assertSee('Next due: 22 Dec 2026');
    }

    public function test_c3_t02_admin_opens_unified_risk_of_leaving_from_home_with_caseload_comparison_rules_and_restores_filters_on_return(): void
    {
        $this->travelTo(Carbon::parse('2026-12-13 10:00:00', 'Europe/London'));

        $admin = User::factory()->create(['role' => 'admin']);
        $highRisk = Apprentice::factory()->create(['reference' => 'C3-ROL-HIGH', 'first_name' => 'Riley', 'last_name' => 'Priority']);
        $lowRisk = Apprentice::factory()->create(['reference' => 'C3-ROL-LOW', 'first_name' => 'Casey', 'last_name' => 'Steady']);

        $rule = RiskOfLeaving::ensureActiveRuleVersion($admin->id);
        RolScore::create([
            'apprentice_id' => $highRisk->id,
            'rule_version_id' => $rule->id,
            'rule_version_code' => $rule->version_code,
            'calculated_at' => now(),
            'source_period_start' => '2026-09-01',
            'source_period_end' => '2026-12-13',
            'run_key' => 'c3-t02-high',
            'trigger_source' => 'manual',
            'assessed' => true,
            'score' => 68,
            'band' => RolScore::BAND_PRIORITY,
            'points_by_factor' => [],
            'reasons' => ['Attendance below 85%'],
            'missing_inputs' => [],
            'inputs_snapshot' => [],
        ]);
        RolScore::create([
            'apprentice_id' => $lowRisk->id,
            'rule_version_id' => $rule->id,
            'rule_version_code' => $rule->version_code,
            'calculated_at' => now(),
            'source_period_start' => '2026-09-01',
            'source_period_end' => '2026-12-13',
            'run_key' => 'c3-t02-low',
            'trigger_source' => 'manual',
            'assessed' => true,
            'score' => 12,
            'band' => RolScore::BAND_LOW,
            'points_by_factor' => [],
            'reasons' => [],
            'missing_inputs' => [],
            'inputs_snapshot' => [],
        ]);

        // Support Register toolbar has ONE Risk of Leaving link (duplicates gone)
        $supportHtml = $this->actingAs($admin)->get(route('support.worklist', ['register' => 'retention']))->assertOk()->getContent();
        $this->assertStringNotContainsString('Risk of Leaving rules &amp; comparison', $supportHtml);

        // Open Home with query/anchor state, follow single Risk of Leaving link, filter caseload + compare rules, and return
        $homeOrigin = route('home.index', ['focus' => 'retention']).'#home120-areas-heading';
        $this->actingAs($admin)->get(route('home.index', ['focus' => 'retention']))
            ->assertOk()
            ->assertSee('data-home-rol-link', false);

        $rolPage = $this->actingAs($admin)->get(route('rol.index', [
            'band' => 'priority',
            'compare_version' => $rule->id,
            'return' => $homeOrigin,
        ]))
            ->assertOk()
            ->assertSee('id="rol-row-'.$highRisk->id.'"', false)
            ->assertDontSee('id="rol-row-'.$lowRisk->id.'"', false)
            ->assertSee('Mondays 09:00 Europe/London')
            ->assertSee('Version comparison')
            ->assertSee('Active scoring rule version')
            ->assertSee($homeOrigin, false);

        // Open-redirect protection on return parameter
        $safePage = $this->actingAs($admin)->get(route('rol.index', ['return' => 'https://evil.example/phish']))
            ->assertOk();
        $this->assertStringNotContainsString('https://evil.example', $safePage->getContent());
    }

    public function test_c3_t03_apprentice_journey_separates_current_block_from_latest_pass_collapses_future_blocks_and_matches_road(): void
    {
        $this->travelTo(Carbon::parse('2026-12-13 10:00:00', 'Europe/London'));

        $programme = Programme::factory()->create([
            'name' => 'Autocare Technician',
            'standard_code' => 'ST0499',
            'version' => '1.3',
            'active' => true,
        ]);
        $learnerUser = User::factory()->create(['role' => 'apprentice']);
        $tutor = User::factory()->create(['role' => 'tutor']);
        $apprentice = Apprentice::factory()->create([
            'user_id' => $learnerUser->id,
            'tutor_id' => $tutor->id,
            'programme_id' => $programme->id,
            'start_date' => '2026-06-01',
        ]);

        // Blocks 1..5 complete using exact Autocare TaskCatalogue references; Block 6 currently active (1 task approved on 11 Dec 2026, 4 remaining); Block 7 future unreleased
        $catalogueTasks = collect(\App\Support\TaskCatalogue::tasks('autocare'))->groupBy(fn (array $t): int => (int) $t['block']);
        for ($b = 1; $b <= 5; $b++) {
            foreach ($catalogueTasks->get($b, collect()) as $tplTask) {
                LearningTask::factory()->create([
                    'apprentice_id' => $apprentice->id,
                    'block' => $b,
                    'reference' => $tplTask['id'],
                    'title' => $tplTask['title'],
                    'status' => 'Approved',
                    'template' => ['kind' => 'task', 'catalogueId' => 'autocare'],
                    'submissions' => [['decision' => ['date' => sprintf('2026-%02d-15', $b + 5), 'feedback' => 'Approved']]],
                ]);
            }
        }

        // Current Block 6 started: first task passed on 2026-12-11, remaining 4 tasks still To do
        $block6Tasks = $catalogueTasks->get(6, collect())->values();
        foreach ($block6Tasks as $idx => $tplTask) {
            if ($idx === 0) {
                LearningTask::factory()->create([
                    'apprentice_id' => $apprentice->id,
                    'block' => 6,
                    'reference' => $tplTask['id'],
                    'title' => 'Inspection job card passed',
                    'status' => 'Approved',
                    'template' => ['kind' => 'task', 'catalogueId' => 'autocare'],
                    'submissions' => [['decision' => ['date' => '2026-12-11', 'feedback' => 'Your tutor approved the inspection findings.']]],
                ]);
            } else {
                LearningTask::factory()->create([
                    'apprentice_id' => $apprentice->id,
                    'block' => 6,
                    'reference' => $tplTask['id'],
                    'title' => $tplTask['title'],
                    'status' => 'To do',
                    'due_date' => '2026-12-20',
                    'template' => ['kind' => 'task', 'catalogueId' => 'autocare'],
                ]);
            }
        }

        // Future Block 7 task (unreleased because Block 6 is not complete)
        $block7First = $catalogueTasks->get(7, collect())->first();
        LearningTask::factory()->create([
            'apprentice_id' => $apprentice->id,
            'block' => 7,
            'reference' => $block7First['id'],
            'title' => 'Future Block 7 steering task',
            'status' => 'To do',
            'template' => ['kind' => 'task', 'catalogueId' => 'autocare'],
        ]);

        // Formal KSB assessment + seeded private safeguarding concern (MUST NEVER leak onto Journey!)
        FormalKsbAssessment::create([
            'apprentice_id' => $apprentice->id,
            'recorded_by' => $tutor->id,
            'curriculum_key' => 'ST0499:1.3',
            'code' => 'K4',
            'outcome' => 'Pass',
            'assessed_on' => '2026-12-10',
            'evidence_reference' => 'PRIVATE-KSB-REF-DO-NOT-LEAK',
        ]);
        SupportConcern::factory()->create([
            'apprentice_id' => $apprentice->id,
            'code' => 'IM1',
            'initial_note' => 'PRIVATE-SAFEGUARDING-SENTINEL-C3T03',
            'status' => 'Open',
        ]);

        $response = $this->actingAs($learnerUser)->get(route('journey.show', $apprentice))
            ->assertOk()
            ->assertSee('Block 6 of 12')
            ->assertSee('Block 6 –')
            ->assertSee('Inspection job card passed')
            ->assertSee('KSB assessment K4: Pass')
            ->assertSee('data-collapsed-future-blocks', false)
            ->assertSee('data-journey-road-vehicle="car"', false)
            ->assertSee('data-journey-completion-flag', false)
            ->assertDontSee('PRIVATE-SAFEGUARDING-SENTINEL-C3T03')
            ->assertDontSee('PRIVATE-KSB-REF-DO-NOT-LEAK');

        // Future blocks disclosure is closed (not open) by default
        $this->assertStringNotContainsString('data-collapsed-future-blocks open', $response->getContent());
    }

    public function test_c3_t04_employer_inspects_timeline_after_transfer_and_same_day_changes_while_former_employer_is_denied(): void
    {
        $this->travelTo(Carbon::parse('2026-12-13 10:00:00', 'Europe/London'));

        $admin = User::factory()->create(['role' => 'admin']);
        $tutor1 = User::factory()->create(['role' => 'tutor', 'name' => 'Original Tutor']);
        $tutor2 = User::factory()->create(['role' => 'tutor', 'name' => 'Replacement Tutor']);
        $empA = Employer::factory()->create(['name' => 'Alpha Motors', 'reference' => 'EMP-A', 'active' => true]);
        $empB = Employer::factory()->create(['name' => 'Bravo Garage', 'reference' => 'EMP-B', 'active' => true]);
        $formerEmployerUser = User::factory()->create(['role' => 'employer', 'email_verified_at' => now()]);
        $currentEmployerUser = User::factory()->create(['role' => 'employer', 'email_verified_at' => now()]);

        $apprentice = Apprentice::factory()->create([
            'employer_id' => $empA->id,
            'employer' => $empA->name,
            'tutor_id' => $tutor1->id,
            'start_date' => '2026-09-01',
        ]);

        $formerGrant = EmployerActions::grant($admin, $admin->auth_version, $apprentice, [
            'user_id' => $formerEmployerUser->id,
            'version' => 0,
            'identity_reference' => 'Fictional Alpha employer identity check',
        ]);

        LearningTask::factory()->create([
            'apprentice_id' => $apprentice->id,
            'block' => 1,
            'reference' => 'B1-T1',
            'title' => 'Workshop safety inspection',
            'status' => 'Approved',
            'submissions' => [['decision' => ['date' => '2026-12-10', 'feedback' => 'INTERNAL-TUTOR-FEEDBACK-C3T04']]],
        ]);

        // Same-day transfer Alpha -> Bravo + Tutor change on 2026-12-13
        EmployerTransferService::applyTransfer($admin, $apprentice, $empB, '2026-12-13', 'PRIVATE-TRANSFER-REASON-1');
        $apprentice->refresh();

        $currentGrant = EmployerActions::grant($admin, $admin->auth_version, $apprentice, [
            'user_id' => $currentEmployerUser->id,
            'version' => 0,
            'identity_reference' => 'Fictional Bravo employer identity check',
        ]);

        $this->actingAs($admin)->post(route('apprentices.change-tutor.save', $apprentice), [
            'version' => $apprentice->version,
            'tutor_id' => $tutor2->id,
            'reason' => 'PRIVATE-TUTOR-SWAP-REASON',
            'confirm_tutor_change' => '1',
        ])->assertRedirect();

        // Former employer is denied 403
        $this->actingAs($formerEmployerUser)->get(route('journey.show', $apprentice))->assertForbidden();

        // Current authorised employer sees authorised timeline in deterministic order without private reasons or internal task feedback
        $timelineHtml = $this->actingAs($currentEmployerUser)->get(route('journey.show', $apprentice))
            ->assertOk()
            ->assertSee('Employer changed: Bravo Garage')
            ->assertSee('Tutor changed: Replacement Tutor')
            ->assertSee('Workshop safety inspection')
            ->assertDontSee('INTERNAL-TUTOR-FEEDBACK-C3T04')
            ->assertDontSee('PRIVATE-TRANSFER-REASON-1')
            ->assertDontSee('PRIVATE-TUTOR-SWAP-REASON')
            ->getContent();

        $roadSection = (string) substr($timelineHtml, (int) strpos($timelineHtml, 'id="journey-road"'));
        $this->assertLessThan(
            strpos($roadSection, 'Tutor changed: Replacement Tutor'),
            strpos($roadSection, 'Employer changed: Bravo Garage'),
            'Same-day chronological tie order on timeline must keep employer sort_order (50) before tutor change (52)'
        );
    }

    public function test_c3_t05_journey_road_colours_reduced_motion_static_override_and_narrow_stacked_timeline(): void
    {
        $learnerUser = User::factory()->create(['role' => 'apprentice']);
        $nonMotorProg = Programme::factory()->create(['standard_code' => 'ST0070', 'active' => true]);
        $apprentice = Apprentice::factory()->create([
            'user_id' => $learnerUser->id,
            'programme_id' => $nonMotorProg->id,
            'start_date' => '2026-09-01',
        ]);

        $html = $this->actingAs($learnerUser)->get(route('journey.show', $apprentice))
            ->assertOk()
            ->assertSee('stroke="#88d6b9"', false)
            ->assertSee('stroke="#d7e1e8"', false)
            ->assertSee('data-journey-road-vehicle="neutral"', false)
            ->getContent();

        $css = (string) file_get_contents(public_path('assets/journey-marker55.css'));
        $this->assertStringContainsString('prefers-reduced-motion: no-preference', $css);
        $this->assertStringContainsString('prefers-reduced-motion: reduce', $css);
        $this->assertStringContainsString('animation: none !important', $css);
        $this->assertStringContainsString('@media (max-width: 850px)', $css);
        $this->assertStringContainsString('.journey-timeline-list', $css);
    }

    public function test_c3_t06_status_icons_and_labels_brag_independence_sticky_table_headings_and_empty_states(): void
    {
        $this->assertSame('blue', BragAssessmentService::LABELS['Blue']['css']);
        $this->assertSame('green', BragAssessmentService::LABELS['Green']['css']);

        $css = (string) file_get_contents(public_path('assets/gta-blueprint-components.css'));
        $this->assertStringContainsString('position: sticky', $css);
        $this->assertStringContainsString('inset-block-start: 0', $css);

        // Render all four paired status pills (Completed, Awaiting, Warning, Locked) and verify vector SVG + explicit text
        foreach ([
            ['completed', 'Completed'],
            ['awaiting', 'Awaiting'],
            ['warning', 'Warning'],
            ['locked', 'Locked'],
        ] as [$state, $expectedText]) {
            $rendered = view('shared.status-pill', ['state' => $state])->render();
            $this->assertStringContainsString('<svg class="gta-status-svg"', $rendered);
            $this->assertStringContainsString('aria-hidden="true"', $rendered);
            $this->assertStringContainsString($expectedText, $rendered);
        }

        // Useful empty state on Action Plans for tutor with zero open targets
        $tutor = User::factory()->create(['role' => 'tutor']);
        $this->actingAs($tutor)->get(route('action-plans.index'))
            ->assertOk()
            ->assertSee('No apprentices match this Action Plans view');
    }

    public function test_c3_t07_tutor_moves_across_all_eight_profile_shortcuts_on_two_apprentices_without_re_searching(): void
    {
        $this->travelTo(Carbon::parse('2026-12-13 10:00:00', 'Europe/London'));

        $prog = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'active' => true]);
        $tutor = User::factory()->create(['role' => 'tutor', 'name' => 'Pat Workshop']);
        $emp1 = Employer::factory()->create(['name' => 'Doncaster Tyres']);
        $emp2 = Employer::factory()->create(['name' => 'Rotherham Motors']);

        $a1 = Apprentice::factory()->create([
            'tutor_id' => $tutor->id,
            'employer_id' => $emp1->id,
            'employer' => $emp1->name,
            'programme_id' => $prog->id,
            'reference' => 'C3-SW-01',
            'first_name' => 'Alex',
            'last_name' => 'First',
            'start_date' => '2026-09-01',
        ]);
        $a2 = Apprentice::factory()->create([
            'tutor_id' => $tutor->id,
            'employer_id' => $emp2->id,
            'employer' => $emp2->name,
            'programme_id' => $prog->id,
            'reference' => 'C3-SW-02',
            'first_name' => 'Sam',
            'last_name' => 'Second',
            'start_date' => '2026-10-01',
        ]);

        LearningTask::factory()->create(['apprentice_id' => $a1->id, 'block' => 2, 'status' => 'To do', 'template' => ['kind' => 'task', 'catalogueId' => 'autocare']]);
        LearningTask::factory()->create(['apprentice_id' => $a2->id, 'block' => 4, 'status' => 'To do', 'template' => ['kind' => 'task', 'catalogueId' => 'autocare']]);

        $routesFor = fn (Apprentice $a): array => [
            route('apprentices.show', $a),
            route('journey.show', $a),
            route('progress66.index', ['apprentice' => $a->id, 'from_record' => 1]),
            route('attendance.apprentice', $a),
            route('learning.index', $a),
            route('reviews.history', $a),
            route('actions.index', $a),
            route('delivery.show', $a),
        ];

        foreach ($routesFor($a1) as $url) {
            $this->actingAs($tutor)->get($url)
                ->assertOk()
                ->assertSee('data-apprentice-profile-header="'.$a1->id.'"', false)
                ->assertSee('Alex First')
                ->assertSee('Block 2 –')
                ->assertSee('Doncaster Tyres')
                ->assertSee('Pat Workshop')
                ->assertSee('C3-SW-02'); // Direct switcher link to second apprentice without re-searching!
        }

        foreach ($routesFor($a2) as $url) {
            $this->actingAs($tutor)->get($url)
                ->assertOk()
                ->assertSee('data-apprentice-profile-header="'.$a2->id.'"', false)
                ->assertSee('Sam Second')
                ->assertSee('Block 4 –')
                ->assertSee('Rotherham Motors')
                ->assertSee('Pat Workshop')
                ->assertSee('C3-SW-01');
        }
    }

    public function test_c3_t08_tutor_one_click_from_search_list_and_home_preserving_drafts(): void
    {
        $this->travelTo(Carbon::parse('2026-12-13 10:00:00', 'Europe/London'));

        $tutor = User::factory()->create(['role' => 'tutor']);
        $group = TutorGroup::factory()->create(['tutor_id' => $tutor->id]);
        $apprentice = Apprentice::factory()->create([
            'tutor_id' => $tutor->id,
            'tutor_group_id' => $group->id,
            'reference' => 'C3-1CLK-01',
            'first_name' => 'Jordan',
            'last_name' => 'Unique',
        ]);

        // 1. From search open apprentice in 1 click (direct=1)
        $this->actingAs($tutor)->get(route('apprentices.index', ['direct' => 1, 'search' => 'C3-1CLK-01']))
            ->assertRedirect(route('apprentices.show', $apprentice));

        // 2. From list open Journey in 1 click
        $this->actingAs($tutor)->get(route('apprentices.index'))
            ->assertOk()
            ->assertSee(route('journey.show', $apprentice), false);

        // 3. From Home open today's register, start marking, and continue review (1 click each, preserving existing draft)
        $olderSession = TrainingSession::factory()->create([
            'tutor_group_id' => $group->id,
            'session_date' => '2026-12-06',
            'start_time' => '09:00',
            'end_time' => '15:30',
            'state' => 'Published',
            'members' => [$apprentice->id],
        ]);
        $todaySession = TrainingSession::factory()->create([
            'tutor_group_id' => $group->id,
            'session_date' => '2026-12-13',
            'start_time' => '09:00',
            'end_time' => '15:30',
            'state' => 'Published',
            'members' => [$apprentice->id],
        ]);
        $taskToMark = LearningTask::factory()->create([
            'apprentice_id' => $apprentice->id,
            'status' => 'Awaiting marking',
            'submitted_at' => now()->subDay(),
        ]);
        $draft = ProgressReviewDraft::factory()->create([
            'apprentice_id' => $apprentice->id,
            'author_id' => $tutor->id,
            'state' => 'Draft',
            'version' => 1,
            'fields' => ['reviewDate' => '2026-12-13', 'summary' => 'Preserved review draft text'],
        ]);

        $draftCountBefore = ProgressReviewDraft::count();

        foreach ([route('home.index'), route('attention.index')] as $homeUrl) {
            $this->actingAs($tutor)->get($homeUrl)
                ->assertOk()
                ->assertSee(route('attendance.show', $todaySession), false)
                ->assertSee(route('tasks.show', ['task' => $taskToMark, 'from_marking' => 1]), false)
                ->assertSee(route('reviews.edit', [$apprentice->id, $draft->id]), false);
        }

        // Opening Continue review link preserves draft without inserting any new ProgressReviewDraft
        $this->actingAs($tutor)->get(route('reviews.edit', [$apprentice, $draft]))
            ->assertOk()
            ->assertSee('Preserved review draft text');
        $this->assertSame($draftCountBefore, ProgressReviewDraft::count());
    }

    public function test_c3_t09_staff_one_click_smart_actions_report_details_raise_concern_and_completed_pdf(): void
    {
        [$apprentice, $admin, $ceo, $tutor, $mentor, $learnerUser, $employer, $employerUser, $authority] = $this->approvedEmployerReviewFixture();

        $fields = [
            'reviewDate' => today()->subDays(5)->toDateString(),
            'trainingFrom' => today()->subDays(65)->toDateString(),
            'mentor' => $mentor->name,
            'tutor' => $tutor->name,
            'employerRep' => $employerUser->name,
            'method' => 'Face to face',
            'attendance' => 'Present',
            'judgement' => 'Behind plan',
            'previousCheck' => 'Existing action plan checked',
            'planChange' => 'No',
            'summary' => 'C3-T09 completed review PDF test',
            'learning' => 'Checked',
            'progressDiscussion' => 'Checked',
            'previousNotes' => 'N/A',
            'planChangeNotes' => 'N/A',
            'sharedSupport' => 'N/A',
            'absence' => 'N/A',
            'newNeeds' => 'No',
            'trainingChecked' => 1,
            'targetsAgreed' => 1,
            'providerPrepared' => 1,
            'safetyAnswer' => 'no',
        ];
        $this->actingAs($tutor)->post('/apprentices/'.$apprentice->id.'/reviews', ['fields' => $fields])->assertSessionHasNoErrors();
        $draft = ProgressReviewDraft::where('apprentice_id', $apprentice->id)->latest('id')->firstOrFail();
        $this->actingAs($tutor)->post('/apprentices/'.$apprentice->id.'/reviews/'.$draft->id.'/ready', ['version' => 1, 'confirmed' => 1])->assertSessionHasNoErrors();

        $packet = ElectronicReviews::prepare($tutor, $tutor->auth_version, $draft->fresh(), [
            'version' => $draft->fresh()->version,
            'authority_id' => $authority->id,
            'expires_on' => today()->addDays(14)->toDateString(),
        ]);
        ElectronicReviews::release($tutor, $tutor->auth_version, $packet->fresh(), $packet->fresh()->version);

        foreach ([
            [$mentor, 'mentor'],
            [$employerUser, 'employer'],
            [$learnerUser, 'apprentice'],
        ] as [$signerUser, $roleKey]) {
            $slot = ElectronicReviewSigner::where('packet_id', $packet->id)->where('role', $roleKey)->firstOrFail();
            $this->actingAs($signerUser)->post(route('electronic-reviews.respond', $packet), [
                'version' => $slot->version,
                'document_hash' => $packet->fresh()->snapshot_hash,
                'decision' => 'Signed',
                'typed_name' => $signerUser->name,
                'current_password' => 'password',
                'confirmed' => '1',
            ])->assertRedirect();
        }
        $packet->refresh();
        $this->assertSame('Checked', $packet->state);

        // Profile summary exposes 1-click SMART actions, Raise a concern, and Completed PDF
        $this->actingAs($tutor)->get(route('apprentices.show', $apprentice))
            ->assertOk()
            ->assertSee(route('actions.index', $apprentice), false)
            ->assertSee(route('support.index', $apprentice).'#support-new-concern', false)
            ->assertSee(route('electronic-reviews.pdf', $packet), false);

        // Reviews index, history, and electronic-reviews index expose 1-click Completed PDF
        $this->actingAs($tutor)->get(route('reviews.index'))
            ->assertOk()
            ->assertSee(route('electronic-reviews.pdf', $packet), false);
        $this->actingAs($tutor)->get(route('reviews.history', $apprentice))
            ->assertOk()
            ->assertSee(route('electronic-reviews.pdf', $packet), false);
        $this->actingAs($tutor)->get(route('electronic-reviews.index', ['filter' => 'Checked']))
            ->assertOk()
            ->assertSee(route('electronic-reviews.pdf', $packet), false);

        // Reports summary exposes 1-click report detail links
        $this->actingAs($admin)->get(route('reports.index'))
            ->assertOk()
            ->assertSee(route('dashboard.report'), false);

        // Unrelated tutor gets 403 on all apprentice-scoped 1-click targets
        $otherTutor = User::factory()->create(['role' => 'tutor']);
        $this->actingAs($otherTutor)->get(route('actions.index', $apprentice))->assertForbidden();
        $this->actingAs($otherTutor)->get(route('electronic-reviews.pdf', $packet))->assertForbidden();
    }

    public function test_c3_t10_and_t13_employer_home_one_click_signature_no_other_requests_clears_on_completion_and_shows_progress_delivery_dates_and_contact(): void
    {
        $this->travelTo(Carbon::parse('2026-12-13 10:00:00', 'Europe/London'));
        [$apprentice, $admin, $ceo, $tutor, $mentor, $learnerUser, $employer, $employerUser, $authority] = $this->approvedEmployerReviewFixture();

        // Prepare and release an electronic review packet awaiting the employer's signature
        $fields = [
            'reviewDate' => '2026-12-13',
            'trainingFrom' => '2026-10-01',
            'mentor' => $mentor->name,
            'tutor' => $tutor->name,
            'employerRep' => $employerUser->name,
            'method' => 'Face to face',
            'attendance' => 'Present',
            'judgement' => 'Behind plan',
            'previousCheck' => 'Existing action plan checked',
            'planChange' => 'No',
            'summary' => 'C3-T13 employer signing test',
            'learning' => 'Checked',
            'progressDiscussion' => 'Checked',
            'previousNotes' => 'N/A',
            'planChangeNotes' => 'N/A',
            'sharedSupport' => 'N/A',
            'absence' => 'N/A',
            'newNeeds' => 'No',
            'trainingChecked' => 1,
            'targetsAgreed' => 1,
            'providerPrepared' => 1,
            'safetyAnswer' => 'no',
        ];
        $this->actingAs($tutor)->post('/apprentices/'.$apprentice->id.'/reviews', ['fields' => $fields])->assertSessionHasNoErrors();
        $review = ProgressReviewDraft::where('apprentice_id', $apprentice->id)->latest('id')->firstOrFail();
        $this->actingAs($tutor)->post('/apprentices/'.$apprentice->id.'/reviews/'.$review->id.'/ready', ['version' => 1, 'confirmed' => 1])->assertSessionHasNoErrors();

        $packet = ElectronicReviews::prepare($tutor, $tutor->auth_version, $review->fresh(), [
            'version' => $review->fresh()->version,
            'authority_id' => $authority->id,
            'expires_on' => today()->addDays(14)->toDateString(),
        ]);
        ElectronicReviews::release($tutor, $tutor->auth_version, $packet->fresh(), $packet->fresh()->version);
        $packet->refresh();

        // Both /employer-actions and /home show 1-click Read and sign the review, No other requests., progress/delivery/dates, and GTA contact 01302 832831
        foreach ([route('employer-actions.index'), route('home.index')] as $url) {
            $html = $this->actingAs($employerUser)->get($url)
                ->assertOk()
                ->assertSee('Read and sign the review')
                ->assertSee(route('electronic-reviews.show', $packet), false)
                ->assertSee('No other requests.')
                ->assertSee($apprentice->reference)
                ->assertSee('01302 832831')
                ->getContent();
            $this->assertStringNotContainsString('No current requests.', $html);
        }

        // Employer signs the review -> prompt immediately clears on both /employer-actions and /home!
        $empSigner = ElectronicReviewSigner::where('packet_id', $packet->id)->where('role', 'employer')->firstOrFail();
        $this->actingAs($employerUser)->post(route('electronic-reviews.respond', $packet), [
            'version' => $empSigner->version,
            'document_hash' => $packet->fresh()->snapshot_hash,
            'decision' => 'Signed',
            'typed_name' => $employerUser->name,
            'current_password' => 'password',
            'confirmed' => '1',
        ])->assertRedirect();

        foreach ([route('employer-actions.index'), route('home.index')] as $url) {
            $this->actingAs($employerUser)->get($url)
                ->assertOk()
                ->assertDontSee('Read and sign the review')
                ->assertSee($apprentice->reference)
                ->assertSee('01302 832831');
        }
    }

    public function test_c3_t11_admin_starts_employer_transfer_and_separate_tutor_change_from_profile_within_two_clicks_retaining_preview_and_confirmation(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $tutor1 = User::factory()->create(['role' => 'tutor', 'name' => 'Tutor Alpha']);
        $tutor2 = User::factory()->create(['role' => 'tutor', 'name' => 'Tutor Beta']);
        $emp1 = Employer::factory()->create(['name' => 'First Garage', 'reference' => 'FG-01', 'active' => true, 'record_version' => 1]);
        $emp2 = Employer::factory()->create(['name' => 'Second Garage', 'reference' => 'SG-02', 'active' => true, 'record_version' => 1]);

        $apprentice = Apprentice::factory()->create([
            'employer_id' => $emp1->id,
            'employer' => $emp1->name,
            'tutor_id' => $tutor1->id,
        ]);
        LearningTask::factory()->create(['apprentice_id' => $apprentice->id, 'status' => 'Awaiting marking']);

        // Profile exposes separate 1-click buttons for Transfer employer and Change Tutor
        $this->actingAs($admin)->get(route('apprentices.show', $apprentice))
            ->assertOk()
            ->assertSee('data-profile-transfer-employer', false)
            ->assertSee('data-profile-change-tutor', false);

        // Flow 1: Transfer employer (Click 1 -> impact preview; Click 2 -> requires confirmation checkbox)
        $this->actingAs($admin)->get(route('employer68.show', ['apprentice' => $apprentice->id]))
            ->assertOk()
            ->assertSee('data-transfer-impact-preview', false)
            ->assertSee('First Garage');

        $this->actingAs($admin)->post(route('employer68.change', $apprentice), [
            'version' => $apprentice->version,
            'employer_choice' => $emp2->id.':'.$emp2->record_version,
            'effective_on' => today()->toDateString(),
            'require_confirmation' => '1',
        ])->assertSessionHasErrors('confirm_transfer');

        $this->actingAs($admin)->post(route('employer68.change', $apprentice), [
            'version' => $apprentice->version,
            'employer_choice' => $emp2->id.':'.$emp2->record_version,
            'effective_on' => today()->toDateString(),
            'require_confirmation' => '1',
            'confirm_transfer' => '1',
        ])->assertSessionHasNoErrors();

        $this->assertSame($emp2->id, $apprentice->fresh()->employer_id);

        // Flow 2: Change Tutor (Click 1 -> impact preview; Click 2 -> requires confirmation checkbox; Tutor role denied 403)
        $this->actingAs($tutor1)->get(route('apprentices.change-tutor', $apprentice))->assertForbidden();

        $this->actingAs($admin)->get(route('apprentices.change-tutor', $apprentice->fresh()))
            ->assertOk()
            ->assertSee('data-tutor-impact-preview', false)
            ->assertSee('Tutor Alpha')
            ->assertSee('Submissions awaiting marking to transfer: <strong>1</strong>', false);

        $this->actingAs($admin)->post(route('apprentices.change-tutor.save', $apprentice->fresh()), [
            'version' => $apprentice->fresh()->version,
            'tutor_id' => $tutor2->id,
        ])->assertSessionHasErrors('confirm_tutor_change');

        $this->actingAs($admin)->post(route('apprentices.change-tutor.save', $apprentice->fresh()), [
            'version' => $apprentice->fresh()->version,
            'tutor_id' => $tutor2->id,
            'reason' => 'Rebalanced workshop caseload',
            'confirm_tutor_change' => '1',
        ])->assertRedirect(route('apprentices.show', $apprentice));

        $this->assertSame($tutor2->id, $apprentice->fresh()->tutor_id);
        $this->assertGreaterThan(0, DB::table('assignment_change_events')->where('apprentice_id', $apprentice->id)->count());
    }
}
