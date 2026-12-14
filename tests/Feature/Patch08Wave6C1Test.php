<?php

namespace Tests\Feature;

use App\Models\Apprentice;
use App\Models\AttendanceMark;
use App\Models\CentreManagerGrant;
use App\Models\Employer;
use App\Models\LearningTask;
use App\Models\ManagementPack;
use App\Models\Programme;
use App\Models\ProgrammeOutcome;
use App\Models\SavedReportFilter;
use App\Models\SupportConcern;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\CentreManagerAccess;
use App\Support\ReportTargetsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesOperationalPlan;
use Tests\TestCase;

class Patch08Wave6C1Test extends TestCase
{
    use CreatesOperationalPlan, LazilyRefreshDatabase;

    private function grantCentreManager(User $admin, User $checker, User $manager, array $groupIds): CentreManagerGrant
    {
        $expires = today()->addDays(90)->toDateString();
        $areas = ['training', 'attendance', 'reviews', 'coordination'];
        $preview = CentreManagerAccess::preview($admin, $manager, $groupIds, $areas, $expires, false);
        $request = CentreManagerAccess::prepare(
            $admin,
            1,
            $manager,
            $groupIds,
            $areas,
            $expires,
            false,
            $preview['source_hash'],
            (string) Str::uuid(),
            'Fictional Wave 6 C1 Centre Manager scope'
        );
        CentreManagerAccess::review($checker, 1, $request, 1, true, 'Independent scope approval');

        return CentreManagerAccess::apply($admin, 1, $request->fresh(), 2);
    }

    public function test_t32_six_headline_groups_configurable_targets_permissions_and_undated_outcomes_counts_only(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'Europe/London'));

        $admin = $this->newActor('admin');
        $ceo = $this->newActor('ceo');
        $tutor = $this->newActor('tutor');
        $learner = $this->newActor('apprentice');
        $manager = $this->newActor('manager');
        $checker = $this->newActor('admin');
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'name' => 'Autocare L2', 'active' => true]);
        $group = TutorGroup::factory()->create(['name' => 'T32 Centre A', 'programme_id' => $programme->id, 'tutor_id' => $tutor->id, 'active' => true]);
        $this->grantCentreManager($admin, $checker, $manager, [$group->id]);

        // Seed 3 learners: 1 undated Completed, 1 undated Withdrawn, 1 Active.
        foreach (['Completed', 'Withdrawn', 'Active'] as $idx => $status) {
            $a = Apprentice::factory()->create([
                'reference' => 'P08-T32-00'.($idx + 1),
                'programme_id' => $programme->id,
                'tutor_group_id' => $group->id,
                'tutor_id' => $tutor->id,
                'start_date' => '2026-09-01',
            ]);
            ProgrammeOutcome::create([
                'apprentice_id' => $a->id,
                'version' => 1,
                'context' => [
                    'status' => $status,
                    'sourceRef' => 'T32-'.$status,
                    // Intentionally omit endDate / achievementDate on Completed/Withdrawn -> counts only, no false trend!
                ],
            ]);
        }

        $res = $this->actingAs($admin)->get(route('management-performance.index'))->assertOk();
        $res->assertSee('1. Apprentices &amp; Cohort', false)
            ->assertSee('2. Attendance')
            ->assertSee('3. Progress &amp; BRAG', false)
            ->assertSee('4. Achievement &amp; Early Leavers', false)
            ->assertSee('5. Support &amp; Retention', false)
            ->assertSee('6. Quality &amp; Delivery', false)
            ->assertSee('Counts only — outcome dates are incomplete or missing for reliable trend comparison');

        $report = $res->viewData('report');
        $this->assertCount(6, $report['areas']);
        $this->assertFalse($report['areas']['achievement']['trend_available']);
        $this->assertSame(1, $report['areas']['achievement']['achievers_count']);
        $this->assertSame(1, $report['areas']['achievement']['early_leavers_count']);
        $this->assertSame(90.0, $report['targets']['attendance_rate']['target']);
        $this->assertSame(95.0, $report['targets']['reviews_on_time']['target']);
        $this->assertSame(95.0, $report['targets']['marking_within_7_days']['target']);
        $this->assertSame(100.0, $report['targets']['registers_on_time']['target']);
        $this->assertSame(90.0, $report['targets']['apprentices_on_track']['target']);
        $this->assertSame(10.0, $report['targets']['otj_behind_plan_flag']['target']);

        // Permitted CEO adjusts attendance target to 92.5% with audit trail.
        $this->actingAs($ceo)->post(route('management-performance.targets.update'), [
            'metric_key' => 'attendance_rate',
            'target_value' => 92.5,
            'amber_floor' => 85.0,
            'reason' => 'Board agreed Q1 attendance target uplift',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $updated = ReportTargetsService::all();
        $this->assertSame(92.5, $updated['attendance_rate']['target']);
        $this->assertSame(2, $updated['attendance_rate']['version']);

        // Unauthorised users (tutor, apprentice, non-admin centre manager) cannot modify targets (403).
        foreach ([$tutor, $learner, $manager] as $unauthorised) {
            $this->actingAs($unauthorised)->post(route('management-performance.targets.update'), [
                'metric_key' => 'attendance_rate',
                'target_value' => 50.0,
                'reason' => 'Unauthorised attempt',
            ])->assertForbidden();
        }
        $this->assertSame(92.5, ReportTargetsService::all()['attendance_rate']['target']);
    }

    public function test_t33_263_rows_across_centres_pagination_favourite_filters_exports_and_scope_revocation(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'Europe/London'));

        $admin = $this->newActor('admin');
        $checker = $this->newActor('admin');
        $manager = $this->newActor('manager');
        $tutor = $this->newActor('tutor');
        $centreBTutor = User::factory()->create(['role' => 'tutor', 'name' => 'Centre B Restricted Tutor', 'active' => true]);
        $centreAEmployer = Employer::factory()->create(['name' => 'Centre A Employer']);
        $centreBEmployer = Employer::factory()->create(['name' => 'Centre B Restricted Employer']);
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'name' => 'Autocare L2', 'active' => true]);

        $centreAGroup1 = TutorGroup::factory()->create(['name' => 'Centre A Alpha', 'programme_id' => $programme->id, 'tutor_id' => $tutor->id, 'active' => true]);
        $centreAGroup2 = TutorGroup::factory()->create(['name' => 'Centre A Beta', 'programme_id' => $programme->id, 'tutor_id' => $tutor->id, 'active' => true]);
        $centreBGroup = TutorGroup::factory()->create(['name' => 'Centre B Outside', 'programme_id' => $programme->id, 'tutor_id' => $centreBTutor->id, 'active' => true]);

        // Seed exact 263 fictional apprentices across Centre A (210) and Centre B (53).
        $centreAGroup1People = Apprentice::factory()->count(150)->create([
            'programme_id' => $programme->id,
            'tutor_group_id' => $centreAGroup1->id,
            'tutor_id' => $tutor->id,
            'employer_id' => $centreAEmployer->id,
            'start_date' => '2026-09-01',
            'last_name' => 'AAA-CentreA',
        ]);
        $centreAGroup2People = Apprentice::factory()->count(60)->create([
            'programme_id' => $programme->id,
            'tutor_group_id' => $centreAGroup2->id,
            'tutor_id' => $tutor->id,
            'employer_id' => $centreAEmployer->id,
            'start_date' => '2026-09-01',
            'last_name' => 'MMM-CentreA',
        ]);
        $centreBPeople = Apprentice::factory()->count(53)->create([
            'programme_id' => $programme->id,
            'tutor_group_id' => $centreBGroup->id,
            'tutor_id' => $centreBTutor->id,
            'employer_id' => $centreBEmployer->id,
            'start_date' => '2026-09-01',
            'last_name' => 'ZZZ-CentreB',
        ]);

        // Give Centre A Page 1 (1 mark) and Centre B Page 2 (2 marks) distinct attendance marks.
        $sessionA = TrainingSession::factory()->create([
            'tutor_group_id' => $centreAGroup1->id,
            'created_by' => $admin->id,
            'session_date' => '2026-12-08',
            'start_time' => '09:00',
            'end_time' => '10:00',
            'members' => [$centreAGroup1People[0]->id],
        ]);
        AttendanceMark::create([
            'training_session_id' => $sessionA->id,
            'apprentice_id' => $centreAGroup1People[0]->id,
            'recorded_by' => $tutor->id,
            'code' => 'O',
            'otj_confirmed' => true,
        ]);
        $sessionB = TrainingSession::factory()->create([
            'tutor_group_id' => $centreBGroup->id,
            'created_by' => $admin->id,
            'session_date' => '2026-12-09',
            'start_time' => '09:00',
            'end_time' => '10:00',
            'members' => [$centreBPeople[0]->id, $centreBPeople[1]->id],
        ]);
        AttendanceMark::create([
            'training_session_id' => $sessionB->id,
            'apprentice_id' => $centreBPeople[0]->id,
            'recorded_by' => $centreBTutor->id,
            'code' => 'A',
            'otj_confirmed' => false,
        ]);
        AttendanceMark::create([
            'training_session_id' => $sessionB->id,
            'apprentice_id' => $centreBPeople[1]->id,
            'recorded_by' => $centreBTutor->id,
            'code' => 'O',
            'otj_confirmed' => true,
        ]);

        // Admin views all 263 rows paginated at 200 (Page 1 = 200, Page 2 = 63).
        $adminP1 = $this->actingAs($admin)->get(route('management-performance.index', ['page' => 1]))->assertOk();
        $r1 = $adminP1->viewData('report');
        $this->assertSame(263, $r1['overall_totals']['overall_count']);
        $this->assertSame(200, $r1['pagination']['page_count']);
        $this->assertSame(1, $r1['pagination']['showing_from']);
        $this->assertSame(200, $r1['pagination']['showing_to']);

        $adminP2 = $this->actingAs($admin)->get(route('management-performance.index', ['page' => 2]))->assertOk();
        $r2 = $adminP2->viewData('report');
        $this->assertSame(263, $r2['overall_totals']['overall_count']);
        $this->assertSame(63, $r2['pagination']['page_count']);
        $this->assertSame(201, $r2['pagination']['showing_from']);
        $this->assertSame(263, $r2['pagination']['showing_to']);

        // Home and Reports links open Attendance (/visual-reports) directly without any 200-record barrier.
        $this->actingAs($admin)->get(route('home.index'))
            ->assertOk()
            ->assertSee('data-home-attendance-link', false)
            ->assertSee(route('visual-reports.index'));
        $this->actingAs($admin)->get(route('reports.index'))
            ->assertOk()
            ->assertSee('Attendance')
            ->assertSee(route('visual-reports.index'));

        $vrP1 = $this->actingAs($admin)->get(route('visual-reports.index'))
            ->assertOk()
            ->assertDontSee('Choose a smaller report')
            ->assertSee('Overall selection totals')
            ->assertSee('This page totals');
        $vr1 = $vrP1->viewData('report');
        $this->assertSame(263, $vr1['overall_totals']['apprentices']);
        $this->assertCount(200, $vr1['details']);
        $this->assertSame(3, $vr1['overall_totals']['attendance']['expected']);
        $this->assertSame(1, $vr1['page_totals']['attendance']['expected']);

        $vrP2 = $this->actingAs($admin)->get(route('visual-reports.index', ['page' => 2]))
            ->assertOk()
            ->assertSee('Page 2 of 2 (showing 201–263 of 263 apprentices)');
        $vr2 = $vrP2->viewData('report');
        $this->assertCount(63, $vr2['details']);
        $this->assertSame(3, $vr2['overall_totals']['attendance']['expected']);
        $this->assertSame(2, $vr2['page_totals']['attendance']['expected']);

        $vrCsv = $this->actingAs($admin)->get(route('visual-reports.csv'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->streamedContent();
        $this->assertStringContainsString('Overall apprentices', $vrCsv);
        $this->assertStringContainsString($centreAGroup1People[0]->reference, $vrCsv);
        $this->assertStringContainsString($centreBPeople[0]->reference, $vrCsv);

        $vrPdf = $this->actingAs($admin)->get(route('visual-reports.pdf'))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $vrPdf->getContent());

        // Grant Centre Manager scope ONLY to Centre A (210 apprentices across group 1 + group 2).
        $grant = $this->grantCentreManager($admin, $checker, $manager, [$centreAGroup1->id, $centreAGroup2->id]);

        // Restricted Centre Manager sees Home & Reports attendance links scoped cleanly to 210 records (200 + 10) with zero Centre B leakage.
        $this->actingAs($manager)->get(route('home.index'))->assertOk()->assertSee('data-home-attendance-link', false);
        $this->actingAs($manager)->get(route('reports.index'))->assertOk()->assertSee(route('visual-reports.index'));

        $cmVr1 = $this->actingAs($manager)->get(route('visual-reports.index'))
            ->assertOk()
            ->assertDontSee('Choose a smaller report')
            ->assertDontSee('Centre B Outside')
            ->assertDontSee($centreBPeople[0]->reference);
        $cmVr1Data = $cmVr1->viewData('report');
        $this->assertSame(210, $cmVr1Data['overall_totals']['apprentices']);
        $this->assertCount(200, $cmVr1Data['details']);
        $this->assertCount(2, $cmVr1Data['groups']);

        $cmVr2 = $this->actingAs($manager)->get(route('visual-reports.index', ['page' => 2]))
            ->assertOk()
            ->assertDontSee('Centre B Outside');
        $this->assertCount(10, $cmVr2->viewData('report')['details']);

        $cmVrCsv = $this->actingAs($manager)->get(route('visual-reports.csv'))
            ->assertOk()
            ->streamedContent();
        $this->assertStringContainsString($centreAGroup1People[0]->reference, $cmVrCsv);
        $this->assertStringNotContainsString('Centre B Outside', $cmVrCsv);
        $this->assertStringNotContainsString($centreBPeople[0]->reference, $cmVrCsv);

        $this->actingAs($manager)->get(route('visual-reports.index', ['group' => $centreBGroup->id]))->assertForbidden();
        $this->actingAs($manager)->get(route('visual-reports.index', ['reference' => $centreBPeople[0]->reference]))->assertForbidden();
        $this->actingAs($manager)->get(route('visual-reports.csv', ['group' => $centreBGroup->id]))->assertForbidden();
        $this->actingAs($manager)->get(route('visual-reports.pdf', ['group' => $centreBGroup->id]))->assertForbidden();

        $cmP1 = $this->actingAs($manager)->get(route('management-performance.index', ['page' => 1]))
            ->assertOk()
            ->assertDontSee('Centre B Outside')
            ->assertDontSee('Centre B Restricted Tutor')
            ->assertDontSee('Centre B Restricted Employer');
        $cmReport1 = $cmP1->viewData('report');
        $this->assertSame(210, $cmReport1['overall_totals']['overall_count']);
        $this->assertSame(200, $cmReport1['pagination']['page_count']);

        $cmP2 = $this->actingAs($manager)->get(route('management-performance.index', ['page' => 2]))->assertOk();
        $this->assertSame(10, $cmP2->viewData('report')['pagination']['page_count']);

        // Requesting Centre B group directly or in export must return 403.
        $this->actingAs($manager)->get(route('management-performance.index', ['group' => $centreBGroup->id]))->assertForbidden();
        $this->actingAs($manager)->get(route('management-performance.export', ['format' => 'csv', 'group' => $centreBGroup->id]))->assertForbidden();

        // Save favourite filter on Centre A Group 2 (60 apprentices, including 'Grey' BRAG option), apply it, and export CSV.
        $this->actingAs($manager)->post(route('management-performance.favourites.store'), [
            'name' => 'Centre A Beta Favourite',
            'group' => $centreAGroup2->id,
            'brag' => 'Grey',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $fav = SavedReportFilter::where('user_id', $manager->id)->firstOrFail();
        $this->actingAs($manager)->get(route('management-performance.favourites.apply', $fav))
            ->assertRedirectContains('group='.$centreAGroup2->id);

        $csvBeforeRevoke = $this->actingAs($manager)
            ->get(route('management-performance.export', ['format' => 'csv', 'group' => $centreAGroup2->id]))
            ->assertOk()
            ->streamedContent();
        $this->assertStringContainsString('Centre A Beta', $csvBeforeRevoke);
        $this->assertStringNotContainsString('Centre B Outside', $csvBeforeRevoke);

        // Revoke Centre Manager access completely -> screens, saved favourite, and exports must all immediately return 403!
        CentreManagerAccess::revoke($admin, 1, $manager, $grant->version, 'End of Centre A oversight');

        $this->actingAs($manager)->get(route('visual-reports.index'))->assertForbidden();
        $this->actingAs($manager)->get(route('visual-reports.csv'))->assertForbidden();
        $this->actingAs($manager)->get(route('visual-reports.pdf'))->assertForbidden();
        $this->actingAs($manager)->get(route('management-performance.index'))->assertForbidden();
        $this->actingAs($manager)->get(route('management-performance.favourites.apply', $fav))->assertForbidden();
        $this->actingAs($manager)->get(route('management-performance.export', ['format' => 'csv', 'group' => $centreAGroup2->id]))->assertForbidden();
        $this->actingAs($manager)->get(route('management-performance.export', ['format' => 'excel', 'group' => $centreAGroup2->id]))->assertForbidden();
    }

    public function test_t34_frozen_monthly_pack_immutability_and_trustee_report_small_group_and_secondary_suppression(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'Europe/London'));

        $admin = $this->newActor('admin');
        $ceo = $this->newActor('ceo');
        $tutor = $this->newActor('tutor');
        $progA = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'name' => 'Autocare L2', 'active' => true]);
        $progB = Programme::factory()->create(['standard_code' => 'ST0500', 'version' => '1.1', 'name' => 'Specialist Diagnostics L3', 'active' => true]);
        $group = TutorGroup::factory()->create(['name' => 'T34 Trustee Pack Group', 'programme_id' => $progA->id, 'tutor_id' => $tutor->id, 'active' => true]);

        // Seed 22 apprentices: 19 in Prog A (Active) + 3 in Prog B (Withdrawn -> < 5 primary suppression + secondary suppression!).
        $progAPeople = Apprentice::factory()->count(19)->create([
            'first_name' => 'PRIVATE-LEARNER-NAME',
            'programme_id' => $progA->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutor->id,
            'start_date' => '2026-09-01',
        ]);
        foreach ($progAPeople as $idx => $person) {
            ProgrammeOutcome::create([
                'apprentice_id' => $person->id,
                'version' => 1,
                'context' => ['status' => 'Active', 'sourceRef' => 'T34-A-'.$idx],
            ]);
        }

        $progBPeople = Apprentice::factory()->count(3)->create([
            'first_name' => 'PRIVATE-WITHDRAWN-NAME',
            'programme_id' => $progB->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutor->id,
            'start_date' => '2026-09-01',
        ]);
        foreach ($progBPeople as $idx => $person) {
            ProgrammeOutcome::create([
                'apprentice_id' => $person->id,
                'version' => 1,
                'context' => ['status' => 'Withdrawn', 'endDate' => '2026-11-20', 'sourceRef' => 'T34-B-'.$idx],
            ]);
            SupportConcern::factory()->create([
                'apprentice_id' => $person->id,
                'initial_note' => 'PRIVATE-SAFEGUARDING-DETAIL-T34',
            ]);
        }

        $this->actingAs($admin)->post(route('management.capture'), [
            'title' => 'December Frozen Trustee Pack',
            'confirmed' => 1,
        ])->assertRedirect();
        $pack = ManagementPack::firstOrFail();

        // Attach pack commentary as CEO.
        $this->actingAs($ceo)->post(route('management-performance.commentary.store'), [
            'management_pack_id' => $pack->id,
            'period_key' => '2026-12',
            'area_key' => 'attendance',
            'reason_for_change' => 'Seasonal sickness in first cohort',
            'action_text' => 'Targeted tutor check-ins for impacted employers',
            'owner_id' => $tutor->id,
            'expected_improvement_date' => '2027-01-15',
        ])->assertRedirect()->assertSessionHasNoErrors();

        // Mutate live database AFTER freezing the monthly pack.
        $progAPeople[0]->update(['first_name' => 'MUTATED-LIVE-NAME']);
        $progBPeople[0]->update(['first_name' => 'MUTATED-WITHDRAWN-NAME']);
        Apprentice::factory()->count(5)->create(['programme_id' => $progA->id, 'tutor_group_id' => $group->id, 'tutor_id' => $tutor->id]);

        // Trustee HTML view & PDF remain frozen at 22 apprentices, exclude all PII & private notes, and apply primary + secondary suppression!
        $trusteeResp = $this->actingAs($ceo)->get(route('management.trustee', $pack))
            ->assertOk()
            ->assertSee('December Frozen Trustee Pack')
            ->assertSee('< 5 (suppressed)')
            ->assertSee('Suppressed (prevents small-group deduction)')
            ->assertSee('Targeted tutor check-ins for impacted employers')
            ->assertDontSee('PRIVATE-LEARNER-NAME')
            ->assertDontSee('PRIVATE-WITHDRAWN-NAME')
            ->assertDontSee('MUTATED-LIVE-NAME')
            ->assertDontSee('PRIVATE-SAFEGUARDING-DETAIL-T34');

        $trusteeData = $trusteeResp->viewData('trustee');
        $this->assertSame(22, $trusteeData['headline']['apprentices_total']);
        $this->assertTrue($trusteeData['programme_breakdown']['suppressed_any']);
        $this->assertTrue($trusteeData['programme_breakdown']['secondary_applied']);
        $this->assertTrue($trusteeData['outcome_breakdown']['secondary_applied']);
        // Neither 19 nor 3 should appear unmasked in programme breakdown so subtraction deduction is impossible!
        $progRows = collect($trusteeData['programme_breakdown']['rows'])->keyBy('label');
        $this->assertNull($progRows['Specialist Diagnostics L3']['count']);
        $this->assertNull($progRows['Autocare L2']['count']);

        $pdf = $this->actingAs($ceo)->get(route('management.trustee.pdf', $pack))->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        // Non-managers (tutor) cannot view Trustee report (403).
        $this->actingAs($tutor)->get(route('management.trustee', $pack))->assertForbidden();

        // Snapshot tampering must be detected via snapshot_hash (409).
        $tampered = $pack->snapshot;
        $tampered['summary']['apprentices'] = 999;
        $pack->snapshot = $tampered;
        $pack->save();
        $this->actingAs($ceo)->get(route('management.trustee', $pack))->assertStatus(409);
    }

    public function test_t35_pdf_excel_csv_print_parity_formula_injection_protection_and_sub_5s_speed(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'Europe/London'));

        $admin = $this->newActor('admin');
        $tutor = $this->newActor('tutor');
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'name' => 'Autocare L2', 'active' => true]);
        $group = TutorGroup::factory()->create(['name' => 'T35 Export Group', 'programme_id' => $programme->id, 'tutor_id' => $tutor->id, 'active' => true]);
        $employer = Employer::create(['reference' => 'EXP01', 'name' => '+SUM(1,1) Safe Employer', 'active' => true]);

        // Seed apprentice with formula-injection payload + bulk 263 rows to verify speed (<5s) and exact parity.
        $injected = Apprentice::factory()->create([
            'reference' => 'P08-T35-INJ',
            'first_name' => '=CMD|calc!A0',
            'last_name' => '@evil',
            'programme_id' => $programme->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutor->id,
            'employer_id' => $employer->id,
            'employer' => $employer->name,
            'start_date' => '2026-09-01',
        ]);
        Apprentice::factory()->count(262)->create([
            'programme_id' => $programme->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutor->id,
            'start_date' => '2026-09-01',
        ]);

        $this->actingAs($admin)->post(route('management-performance.commentary.store'), [
            'period_key' => '2026-09-01_2026-12-10',
            'area_key' => 'attendance',
            'reason_for_change' => '-cmd formula test reason',
            'action_text' => 'Verify export Parity 263',
            'owner_id' => $tutor->id,
            'expected_improvement_date' => '2027-01-20',
        ])->assertRedirect();

        $t0 = microtime(true);
        $screen = $this->actingAs($admin)->get(route('management-performance.index', ['from' => '2026-09-01', 'to' => '2026-12-10']))
            ->assertOk()
            ->assertSee('Doncaster, Rotherham &amp; District Motor Trades GTA', false)
            ->assertSee('class="table-scroll"', false)
            ->assertSee('2026-09-01 to 2026-12-10')
            ->assertSee(route('apprentices.show', $injected), false);
        $screenSeconds = microtime(true) - $t0;
        $this->assertLessThan(5.0, $screenSeconds, "263-row performance screen exceeded 5s ({$screenSeconds}s)");

        $csv = $this->actingAs($admin)->get(route('management-performance.export', ['format' => 'csv', 'from' => '2026-09-01', 'to' => '2026-12-10']))
            ->assertOk()
            ->streamedContent();
        $this->assertStringContainsString('2026-09-01 to 2026-12-10', $csv);
        $this->assertStringContainsString('263', $csv);
        // Formula injection cells must be prefixed with apostrophe.
        $this->assertStringContainsString("'=CMD|calc!A0 @evil", $csv);
        $this->assertStringContainsString("'+SUM(1,1) Safe Employer", $csv);
        $this->assertStringContainsString("'-cmd formula test reason", $csv);

        $excel = $this->actingAs($admin)->get(route('management-performance.export', ['format' => 'excel', 'from' => '2026-09-01', 'to' => '2026-12-10']))
            ->assertOk();
        $excelBody = $excel->getContent();
        $this->assertStringContainsString('<Workbook', $excelBody);
        $this->assertStringContainsString('2026-09-01 to 2026-12-10', $excelBody);
        $this->assertStringContainsString("'=CMD|calc!A0 @evil", $excelBody);
        $this->assertStringContainsString("'-cmd formula test reason", $excelBody);

        $pdf = $this->actingAs($admin)->get(route('management-performance.export', ['format' => 'pdf', 'from' => '2026-09-01', 'to' => '2026-12-10']))
            ->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_t36_null_vs_zero_attendance_26_unmarked_overdue_subset_brag_and_manager_commentary(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'Europe/London'));

        $admin = $this->newActor('admin');
        $ceo = $this->newActor('ceo');
        $tutor = $this->newActor('tutor');
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'name' => 'Autocare L2', 'active' => true]);

        // Case A: Group with NO scheduled sessions -> attendance must say "No scheduled sessions", NEVER "0.0%".
        $groupNoSessions = TutorGroup::factory()->create(['name' => 'No Sessions Group', 'programme_id' => $programme->id, 'tutor_id' => $tutor->id, 'active' => true]);
        $aNone = Apprentice::factory()->create(['programme_id' => $programme->id, 'tutor_group_id' => $groupNoSessions->id, 'tutor_id' => $tutor->id, 'start_date' => '2026-09-01']);
        ProgrammeOutcome::create(['apprentice_id' => $aNone->id, 'version' => 1, 'context' => ['status' => 'Active', 'sourceRef' => 'NONE-1']]);

        $resNone = $this->actingAs($admin)->get(route('management-performance.index', [
            'group' => $groupNoSessions->id,
            'from' => '2026-11-01',
            'to' => '2026-11-30',
        ]))->assertOk()->assertSee('No scheduled sessions');
        $this->assertNull($resNone->viewData('report')['areas']['attendance']['percent']);
        $this->assertSame('No scheduled sessions', $resNone->viewData('report')['areas']['attendance']['display']);

        // Case B: 26 unmarked sessions + 12 awaiting marking (5 overdue > 7 days).
        $groupUnmarked = TutorGroup::factory()->create(['name' => '26 Unmarked Group', 'programme_id' => $programme->id, 'tutor_id' => $tutor->id, 'active' => true]);
        $aUnmarked = Apprentice::factory()->create(['programme_id' => $programme->id, 'tutor_group_id' => $groupUnmarked->id, 'tutor_id' => $tutor->id, 'start_date' => '2026-09-01']);
        ProgrammeOutcome::create(['apprentice_id' => $aUnmarked->id, 'version' => 1, 'context' => ['status' => 'Active', 'sourceRef' => 'UNM-1']]);

        for ($d = 1; $d <= 26; $d++) {
            TrainingSession::factory()->create([
                'created_by' => $tutor->id,
                'tutor_group_id' => $groupUnmarked->id,
                'session_date' => sprintf('2026-11-%02d', $d),
                'start_time' => '09:00',
                'end_time' => '10:00',
                'members' => [$aUnmarked->id],
            ]);
        }
        // 12 awaiting marking, of which 5 are > 7 days overdue (12 distinct items, NOT 17).
        for ($i = 1; $i <= 5; $i++) {
            LearningTask::factory()->create([
                'apprentice_id' => $aUnmarked->id,
                'reference' => 'b1-ov-'.$i,
                'status' => 'Awaiting marking',
                'submitted_at' => now()->subDays(12),
                'template' => ['kind' => 'task', 'catalogueId' => 'AT01'],
            ]);
        }
        for ($i = 1; $i <= 7; $i++) {
            LearningTask::factory()->create([
                'apprentice_id' => $aUnmarked->id,
                'reference' => 'b1-aw-'.$i,
                'status' => 'Awaiting marking',
                'submitted_at' => now()->subDays(2),
                'template' => ['kind' => 'task', 'catalogueId' => 'AT01'],
            ]);
        }

        $resUnmarked = $this->actingAs($admin)->get(route('management-performance.index', [
            'group' => $groupUnmarked->id,
            'from' => '2026-11-01',
            'to' => '2026-11-30',
        ]))->assertOk()
            ->assertSee('Withheld — 26 unmarked')
            ->assertSee('12 awaiting marking (including 5 overdue &gt; 7 days)', false);

        $uReport = $resUnmarked->viewData('report');
        $this->assertNull($uReport['areas']['attendance']['percent']);
        $this->assertSame(26, $uReport['areas']['attendance']['unmarked']);
        $this->assertSame(12, $uReport['areas']['quality_delivery']['awaiting_marking']);
        $this->assertSame(5, $uReport['areas']['quality_delivery']['overdue_marking']);
        // Distinct workload items: 12 awaiting marking + 0 overdue reviews + 26 unmarked registers = 38 (NOT 43!).
        // Tasks awaiting Tutor marking are excluded from BRAG overdue penalties -> Grey (no assessed evidence yet).
        $this->assertSame(38, $uReport['areas']['quality_delivery']['distinct_workload_items']);
        $this->assertSame(1, $uReport['areas']['progress']['brag_counts']['Grey']);
        $this->assertSame(0, $uReport['areas']['progress']['brag_counts']['Red']);

        // Case C: Zero attended out of 5 marked sessions (0 unmarked) -> genuine 0.0%.
        $groupZero = TutorGroup::factory()->create(['name' => 'Genuine Zero Group', 'programme_id' => $programme->id, 'tutor_id' => $tutor->id, 'active' => true]);
        $aZero = Apprentice::factory()->create(['programme_id' => $programme->id, 'tutor_group_id' => $groupZero->id, 'tutor_id' => $tutor->id, 'start_date' => '2026-09-01']);
        ProgrammeOutcome::create(['apprentice_id' => $aZero->id, 'version' => 1, 'context' => ['status' => 'Active', 'sourceRef' => 'ZERO-1']]);
        for ($d = 1; $d <= 5; $d++) {
            $s = TrainingSession::factory()->create([
                'created_by' => $tutor->id,
                'tutor_group_id' => $groupZero->id,
                'session_date' => sprintf('2026-11-%02d', $d),
                'start_time' => '09:00',
                'end_time' => '10:00',
                'members' => [$aZero->id],
            ]);
            AttendanceMark::create([
                'training_session_id' => $s->id,
                'apprentice_id' => $aZero->id,
                'recorded_by' => $tutor->id,
                'code' => 'A',
            ]);
        }
        $resZero = $this->actingAs($admin)->get(route('management-performance.index', [
            'group' => $groupZero->id,
            'from' => '2026-11-01',
            'to' => '2026-11-30',
        ]))->assertOk()->assertSee('0.0%');
        $this->assertSame(0.0, $resZero->viewData('report')['areas']['attendance']['percent']);

        // Case D: CEO commentary saved & visible; Tutor commentary rejected with 403.
        $this->actingAs($ceo)->post(route('management-performance.commentary.store'), [
            'period_key' => '2026-11-01_2026-11-30',
            'area_key' => 'quality_delivery',
            'reason_for_change' => 'Backlog after block release week',
            'action_text' => 'Allocate Thursday morning marking surgery',
            'owner_id' => $tutor->id,
            'expected_improvement_date' => '2026-12-20',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($admin)->get(route('management-performance.index', [
            'group' => $groupUnmarked->id,
            'from' => '2026-11-01',
            'to' => '2026-11-30',
        ]))->assertOk()
            ->assertSee('Backlog after block release week')
            ->assertSee('Allocate Thursday morning marking surgery')
            ->assertSee('2026-12-20');

        $this->actingAs($tutor)->post(route('management-performance.commentary.store'), [
            'period_key' => '2026-11-01_2026-11-30',
            'area_key' => 'quality_delivery',
            'reason_for_change' => 'Unauthorised commentary',
            'action_text' => 'Should be refused',
            'owner_id' => $tutor->id,
            'expected_improvement_date' => '2026-12-20',
        ])->assertForbidden();
    }
}
