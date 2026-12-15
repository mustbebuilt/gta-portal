<?php

namespace Tests\Feature;

use App\Mail\CompletedProgressReviewMail;
use App\Models\Apprentice;
use App\Models\ApprenticeExperienceEntry;
use App\Models\AttendanceMark;
use App\Models\CentreManagerAccessRequest;
use App\Models\ElectronicReviewPacket;
use App\Models\ElectronicReviewSigner;
use App\Models\Employer;
use App\Models\EmployerApprenticeGrant;
use App\Models\EmployerPortalAction;
use App\Models\IndividualDeliveryPlan;
use App\Models\LearningBlockControl;
use App\Models\LearningTask;
use App\Models\OperationalFollowup;
use App\Models\Programme;
use App\Models\ProgrammeOutcome;
use App\Models\ProgressReviewDraft;
use App\Models\ReviewSigningAuthority;
use App\Models\SignedReviewRecord;
use App\Models\SmartAction;
use App\Models\StaffTemporaryDelegation;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\BlockRelease;
use App\Support\BragAssessmentService;
use App\Support\CentreManagerAccess;
use App\Support\DeliveryPlan;
use App\Support\ElectronicReviews;
use App\Support\EmployerActions;
use App\Support\GatewayReadiness;
use App\Support\LearningAccess;
use App\Support\OtjPosition;
use App\Support\PortalVisualReport;
use App\Support\PrivateEvidence;
use App\Support\ProgrammeCloseDown;
use App\Support\ReviewedImports;
use App\Support\SignedReviews;
use App\Support\StaffAttention;
use App\Support\StaffDuties;
use App\Support\StaffTrainingRecords;
use App\Support\TaskAvailability;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesOperationalPlan;
use Tests\TestCase;

class Patch08CloseOutVerificationTest extends TestCase
{
    use CreatesOperationalPlan, LazilyRefreshDatabase;

    private function legacyStaffAttentionFor(User $u): array
    {
        $people = StaffAttention::people($u);
        $ids = $people->pluck('id');
        $training = $people->filter(fn ($a) => LearningAccess::manager($u) || LearningAccess::tutor($u, $a))->pluck('id');
        $tasks = LearningTask::whereIn('apprentice_id', $training)
            ->orderBy('id')
            ->get([
                'id', 'apprentice_id', 'reference', 'block', 'status', 'due_date', 'submitted_at',
                'template->kind as template_kind', 'template->catalogueId as template_catalogue_id',
            ])
            ->each(function (LearningTask $task): void {
                $template = [];
                if ($task->template_kind !== null) {
                    $template['kind'] = $task->template_kind;
                }
                if ($task->template_catalogue_id !== null) {
                    $template['catalogueId'] = $task->template_catalogue_id;
                }
                $task->setAttribute('template', $template);
            })
            ->groupBy('apprentice_id');
        $actions = SmartAction::with('task')->whereIn('apprentice_id', $training)->whereNull('learning_task_id')->orderBy('id')->get()->groupBy('apprentice_id');
        $outcomes = ProgrammeOutcome::whereIn('apprentice_id', $ids)->get()->keyBy('apprentice_id');
        $entries = \App\Support\ApprenticeExperience::queue($u)->where('kind', '!=', 'help_private')->where('state', 'New')->orderBy('id')->get(['id', 'apprentice_id', 'kind', 'created_at'])->groupBy('apprentice_id');
        $reviewDrafts = ProgressReviewDraft::whereIn('apprentice_id', $ids)->where('state', 'Draft')
            ->orderByDesc('updated_at')->orderByDesc('id')->get(['id', 'apprentice_id'])->groupBy('apprentice_id')->map->first();
        $rows = [];
        $employerReplies = EmployerPortalAction::whereIn('apprentice_id', $training)->where('state', 'Responded')->get(['id', 'apprentice_id', 'responded_at'])->groupBy('apprentice_id');

        $trainingSet = array_flip($training->all());
        $activeIds = [];
        $activeTrainingIds = [];
        $dueTasks = collect();
        $approvedCheckIds = [];
        foreach ($people as $a) {
            $context = $outcomes->get($a->id)?->context ?? [];
            $known = in_array($context['status'] ?? null, ['Active', 'Break in learning', 'Completed', 'Withdrawn', 'Transferred'], true) && filled($context['sourceRef'] ?? null);
            if ($known && $context['status'] === 'Active') {
                $activeIds[] = $a->id;
                if (isset($trainingSet[$a->id])) {
                    $activeTrainingIds[] = $a->id;
                    $own = $tasks->get($a->id, collect());
                    foreach ($own as $task) {
                        if ($task->status !== 'Awaiting marking' && ($task->editable() || $task->status === 'Source required')
                            && ($task->template['kind'] ?? 'source-pending') !== 'source-pending'
                            && $task->due_date && $task->due_date->lte(today())) {
                            $dueTasks->push($task);
                        }
                    }
                    $approvedCount = $own->where('status', 'Approved')->count();
                    if ($approvedCount > 0 && $approvedCount < $own->count()) {
                        $approvedCheckIds[] = $a->id;
                    }
                }
            }
        }
        $reviewDueByApprentice = SignedReviews::nextDueByApprentice($activeIds);
        $blockReleases = BlockRelease::states($dueTasks);
        $approvedSummary = [];
        if ($approvedCheckIds) {
            LearningTask::whereIn('apprentice_id', $approvedCheckIds)
                ->where('status', 'Approved')
                ->orderBy('id')
                ->select(['id', 'apprentice_id', 'submissions'])
                ->chunkById(200, function ($chunk) use (&$approvedSummary): void {
                    foreach ($chunk as $t) {
                        $date = collect($t->submissions ?? [])->last()['decision']['date'] ?? null;
                        $approvedSummary[$t->apprentice_id] ??= ['dates' => [], 'unknown' => false];
                        if (! StaffTrainingRecords::validDate($date)) {
                            $approvedSummary[$t->apprentice_id]['unknown'] = true;
                        } else {
                            $approvedSummary[$t->apprentice_id]['dates'][] = $date;
                        }
                    }
                });
        }
        $attendanceByApprentice = StaffTrainingRecords::attendanceForMany(
            $activeTrainingIds,
            today()->subWeeks(6)->startOfWeek()->toDateString(),
            today()->toDateString()
        );
        $pendingSignaturesByApprentice = ElectronicReviewPacket::whereIn('apprentice_id', $ids)
            ->where('state', 'Released')
            ->whereHas('signers', fn ($q) => $q->where('user_id', $u->id)->where('state', 'Pending'))
            ->get(['id', 'apprentice_id', 'expires_on'])
            ->groupBy('apprentice_id');

        $workCounts = [
            'awaiting_marking' => 0,
            'overdue_marking' => 0,
            'overdue_marking_percent' => 0,
            'marking_people' => 0,
            'registers_due' => 0,
            'reviews_due' => 0,
            'signatures_due' => 0,
            'actions_due' => 0,
            'interventions_due' => 0,
        ];
        $markingPeopleIds = [];

        foreach ($people as $a) {
            $reasons = [];
            $add = function (string $kind, string $bucket, string $text, ?string $date, string $url) use (&$reasons): void {
                $reasons[] = ['kind' => $kind, 'bucket' => $bucket, 'text' => $text, 'date' => $date, 'url' => $url];
            };
            $context = $outcomes->get($a->id)?->context ?? [];
            $known = in_array($context['status'] ?? null, ['Active', 'Break in learning', 'Completed', 'Withdrawn', 'Transferred'], true) && filled($context['sourceRef'] ?? null);
            $active = $known && $context['status'] === 'Active';
            $reviewUrl = ($draft = $reviewDrafts->get($a->id))
                ? route('reviews.edit', [$a, $draft]) : route('reviews.create', $a);
            if (! $known) {
                $programmeUrl = ProgrammeCloseDown::mayOpen($u, $a)
                    ? route('apprentices.close-down', $a)
                    : route('apprentices.show', $a);
                $add('programme', 'checks', 'Programme status/source needs checking', null, $programmeUrl);
            }
            if ($active) {
                $due = $reviewDueByApprentice[$a->id] ?? null;
                if (! $due) {
                    $add('review', 'checks', 'Completed-review history needs checking; no reliable due reference', null, $reviewUrl);
                } elseif ($due <= today()->toDateString()) {
                    $workCounts['reviews_due']++;
                    $add('review', $due < today()->toDateString() ? 'overdue' : 'today', 'Review due reference from latest checked signed copy', $due, $reviewUrl);
                }
            }
            foreach ($pendingSignaturesByApprentice->get($a->id, collect()) as $packet) {
                $workCounts['signatures_due']++;
                $expires = $packet->expires_on?->toDateString();
                $bucket = $expires && $expires < today()->toDateString() ? 'overdue' : 'today';
                $add('review', $bucket, 'Review signature awaiting your sign-off', $expires, route('electronic-reviews.show', $packet));
            }
            if ($active && isset($trainingSet[$a->id])) {
                $own = $tasks->get($a->id, collect());
                foreach ($own as $task) {
                    $url = route('tasks.show', $task);
                    if ($task->status === 'Awaiting marking') {
                        $workCounts['awaiting_marking']++;
                        $markingPeopleIds[$a->id] = true;
                        if (! $task->submitted_at || $task->submitted_at->gt(now())) {
                            $add('marking', 'checks', 'Submission date needs checking: '.$task->reference, null, $url);
                        } elseif ($task->markingOverdue()) {
                            $workCounts['overdue_marking']++;
                            $add('marking', 'overdue', 'Tutor marking past seven-day reference: '.$task->reference, $task->submitted_at->copy()->addDays(7)->toDateString(), $url);
                        } elseif ($task->submitted_at->copy()->addDays(7)->isToday()) {
                            $add('marking', 'today', 'Tutor marking reaches seven-day reference today: '.$task->reference, today()->toDateString(), $url);
                        }

                        continue;
                    }
                    if (! $task->editable() && $task->status !== 'Source required') {
                        continue;
                    }
                    if (($task->template['kind'] ?? 'source-pending') === 'source-pending') {
                        $add('task', 'checks', 'Task source not loaded: '.$task->reference, null, $url);

                        continue;
                    }
                    if (! $task->due_date) {
                        $add('task', 'checks', 'Task deadline not recorded: '.$task->reference, null, $url);

                        continue;
                    }
                    if ($task->due_date->lte(today())) {
                        $state = TaskAvailability::for($task, $blockReleases[$task->id] ?? null);
                        $add('task', ! $state['available'] ? 'checks' : ($task->due_date->lt(today()) ? 'overdue' : 'today'), (! $state['available'] ? $state['label'].'; check the plan: ' : 'Task due: ').$task->reference, $task->due_date->toDateString(), $url);
                    }
                }
                foreach ($actions->get($a->id, collect()) as $x) {
                    if (! in_array($x->currentStatus(), ['To do', 'With tutor'], true)) {
                        continue;
                    }$date = $x->deadline()?->toDateString();
                    if (! $date || $date <= today()->toDateString()) {
                        $workCounts['actions_due']++;
                        $add('action', ! $date ? 'checks' : ($date < today()->toDateString() ? 'overdue' : 'today'), 'Agreed action: '.$x->title, $date, route('actions.index', $a).'#action-'.$x->id);
                    }
                }
                $sessions = $attendanceByApprentice[$a->id] ?? [];
                $report = StaffTrainingRecords::report($sessions);
                $pair = collect($report['pairs'])->last();
                $attendanceUrl = route('attendance.index');
                if ($pair) {
                    $workCounts['interventions_due']++;
                    $add('attendance', 'overdue', 'Recorded non-attendance in two consecutive completed weeks (holiday/sickness/kept-at-work included)', $pair['to'], $attendanceUrl);
                } else {
                    foreach ($sessions as $s) {
                        if ($s['ended'] && $s['state'] !== 'Cancelled' && $s['date'] >= today()->subDays(14)->toDateString() && in_array($s['code'], ['A', 'H', 'S', 'W'], true)) {
                            $workCounts['interventions_due']++;
                            $add('attendance', 'followup', 'Recorded missed session: '. \App\Support\AttendanceMath::CODES[$s['code']], $s['date'], $attendanceUrl);
                        }
                    }
                }
                foreach ($sessions as $s) {
                    if ($s['state'] !== 'Cancelled' && (! $s['valid'] || ($s['ended'] && ! $s['code']))) {
                        $workCounts['registers_due']++;
                        $add('attendance', 'checks', 'The saved register or apprentice list needs checking; not assumed absence.', $s['date'], $attendanceUrl);
                    }
                }
                if ($own->isNotEmpty() && $own->where('status', 'Approved')->count() < $own->count()) {
                    $dates = $approvedSummary[$a->id]['dates'] ?? [];
                    $unknown = $approvedSummary[$a->id]['unknown'] ?? false;
                    if ($unknown || ! $a->start_date || $a->start_date->gt(today())) {
                        $add('progress', 'checks', 'Task-approval/start dates need checking before a progress-gap flag', null, route('learning.index', $a));
                    } else {
                        $last = $dates ? max($dates) : $a->start_date->toDateString();
                        if ($last <= today()->subDays(30)->toDateString()) {
                            $add('progress', 'followup', 'No dated task approval for at least 30 days; check actual progress', $last, route('learning.index', $a));
                        }
                    }
                }
            }
            foreach ($entries->get($a->id, collect()) as $e) {
                $achievement = $e->kind === 'achievement';
                $add($achievement ? 'achievement' : 'help', 'followup', $achievement ? 'Workplace achievement awaiting check' : 'Help request awaiting first staff response', $e->created_at->toDateString(), route('experience.index', ['filter' => 'all']).'#entry-'.$e->id);
            }
            foreach ($employerReplies->get($a->id, collect()) as $reply) {
                $add('employer', 'followup', 'Employer reply awaiting staff check', $reply->responded_at?->toDateString(), route('employer-actions.staff', $a).'#employer-action-'.$reply->id);
            }
            if (! $reasons) {
                continue;
            }
            usort($reasons, fn ($x, $y) => [StaffAttention::RANK[$x['bucket']], $x['date'] ?? '9999', $x['kind'], $x['text']] <=> [StaffAttention::RANK[$y['bucket']], $y['date'] ?? '9999', $y['kind'], $y['text']]);
            $rows[] = ['apprentice' => $a, 'reasons' => $reasons, 'bucket' => $reasons[0]['bucket']];
        }
        usort($rows, fn ($x, $y) => [StaffAttention::RANK[$x['bucket']], $x['reasons'][0]['date'] ?? '9999', $x['apprentice']->reference, $x['apprentice']->id] <=> [StaffAttention::RANK[$y['bucket']], $y['reasons'][0]['date'] ?? '9999', $y['apprentice']->reference, $y['apprentice']->id]);
        $workCounts['marking_people'] = count($markingPeopleIds);
        $workCounts['overdue_marking_percent'] = $workCounts['awaiting_marking'] > 0
            ? (int) round(100 * $workCounts['overdue_marking'] / $workCounts['awaiting_marking'])
            : 0;
        $counts = ['all' => count($rows)];
        foreach (array_keys(StaffAttention::RANK) as $bucket) {
            $counts[$bucket] = count(array_filter($rows, fn ($row) => collect($row['reasons'])->contains('bucket', $bucket)));
        }

        return ['rows' => collect($rows), 'counts' => $counts, 'work_counts' => $workCounts, 'scope_count' => $people->count()];
    }

    public function test_item1_needs_attention_matches_counts_permissions_ordering_at_263_records_under_two_seconds(): void
    {
        $this->travelTo(Carbon::parse('2026-12-15 11:00:00', 'Europe/London'));

        $admin = $this->newActor('admin');
        $ceo = $this->newActor('ceo');
        $tutor = $this->newActor('tutor');
        $delegateTutor = $this->newActor('tutor');
        $mentor = $this->newActor('mentor');
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'name' => 'Fictional Autocare', 'active' => true]);
        $group = TutorGroup::factory()->create(['programme_id' => $programme->id, 'tutor_id' => $tutor->id, 'active' => true]);

        $apprentices = [];
        $session = TrainingSession::factory()->create([
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'session_date' => '2026-12-08',
            'start_time' => '09:00',
            'end_time' => '12:00',
            'members' => [],
        ]);
        $sessionMembers = [];

        for ($i = 1; $i <= 263; $i++) {
            $u = User::factory()->create(['role' => 'apprentice', 'active' => true]);
            $a = Apprentice::factory()->create([
                'reference' => sprintf('FICT-263-%03d', $i),
                'user_id' => $u->id,
                'programme_id' => $programme->id,
                'tutor_group_id' => $group->id,
                'tutor_id' => $i <= 200 ? $tutor->id : $delegateTutor->id,
                'mentor_id' => $i <= 40 ? $mentor->id : null,
                'start_date' => '2026-09-01',
            ]);
            $apprentices[] = $a;

            $status = $i % 20 === 0 ? 'Withdrawn' : ($i % 15 === 0 ? 'Unknown' : 'Active');
            if ($status !== 'Unknown') {
                ProgrammeOutcome::create(['apprentice_id' => $a->id, 'version' => 1, 'context' => ['status' => $status, 'sourceRef' => 'FICT-REF-'.$i]]);
            }

            if ($i % 5 === 1) {
                $t1 = LearningTask::factory()->create([
                    'apprentice_id' => $a->id,
                    'block' => 1,
                    'reference' => 'AT01',
                    'status' => 'Approved',
                    'template' => ['kind' => 'task', 'catalogueId' => 'autocare'],
                    'submissions' => [['submitted_at' => '2026-10-10T09:00:00Z', 'decision' => ['status' => 'Pass', 'date' => '2026-10-12']]],
                ]);
                $t2 = LearningTask::factory()->create([
                    'apprentice_id' => $a->id,
                    'block' => 1,
                    'reference' => 'AT02',
                    'status' => 'Awaiting marking',
                    'submitted_at' => now()->subDays(9),
                    'template' => ['kind' => 'task', 'catalogueId' => 'autocare'],
                ]);
                LearningTask::factory()->create([
                    'apprentice_id' => $a->id,
                    'block' => 1,
                    'reference' => 'AT03',
                    'status' => 'Draft',
                    'due_date' => today()->subDays(2),
                    'template' => ['kind' => 'task', 'catalogueId' => 'autocare'],
                ]);
                SmartAction::factory()->create([
                    'apprentice_id' => $a->id,
                    'created_by' => $tutor->id,
                    'title' => 'Catch up overdue work '.$i,
                    'owner' => 'Apprentice',
                    'due_date' => today()->subDay(),
                    'method' => 'Coaching',
                    'measure' => 'Complete task',
                    'evidence_method' => 'Portal submission',
                    'relevance' => 'Progress',
                    'learning_reference' => 'Block 1 AT01',
                    'support' => 'Tutor feedback',
                    'linked_task_ids' => [$t1->id, $t2->id],
                ]);
            } elseif ($i % 5 === 2) {
                // Insert with raw JSON (null template_kind) on 1 row in 25 to verify null covering column fallback!
                LearningTask::factory()->create([
                    'apprentice_id' => $a->id,
                    'block' => 1,
                    'reference' => 'AT04',
                    'status' => 'Draft',
                    'due_date' => today(),
                    'template' => ['kind' => 'practical', 'catalogueId' => 'autocare'],
                ]);
                if ($i % 25 === 2) {
                    DB::table('learning_tasks')->where('apprentice_id', $a->id)->update(['template_kind' => null]);
                }
            }

            if ($i % 12 === 1) {
                $sessionMembers[] = $a->id;
            }
            if ($i % 30 === 3) {
                ApprenticeExperienceEntry::create([
                    'apprentice_id' => $a->id,
                    'requester_id' => $u->id,
                    'request_token' => (string) Str::uuid(),
                    'kind' => 'achievement',
                    'title' => 'Fictional milestone '.$i,
                    'detail' => 'Fictional workplace milestone',
                    'state' => 'New',
                    'history' => [],
                ]);
            }
        }
        $session->update(['members' => $sessionMembers]);

        // Delegate 5 apprentices to $tutor so delegation equivalence is proven too
        foreach (array_slice($apprentices, 200, 5) as $delegatedApprentice) {
            StaffTemporaryDelegation::create([
                'apprentice_id' => $delegatedApprentice->id,
                'from_user_id' => $delegateTutor->id,
                'delegate_user_id' => $tutor->id,
                'scope' => 'tutor_all',
                'starts_at' => now()->subDay(),
                'expires_at' => now()->addDays(7),
                'reason' => 'Fictional temporary cover',
                'created_by' => $admin->id,
                'history' => [],
            ]);
        }

        // Prove exact equivalence across Admin, CEO, Tutor (with delegation), and Mentor
        foreach ([$admin, $ceo, $tutor, $mentor] as $roleUser) {
            $expected = $this->legacyStaffAttentionFor($roleUser);
            $actual = StaffAttention::for($roleUser);

            $this->assertSame($expected['scope_count'], $actual['scope_count']);
            $this->assertSame($expected['counts'], $actual['counts']);
            $this->assertSame($expected['work_counts'], $actual['work_counts']);

            $expRows = $expected['rows']->map(fn ($r) => [
                'id' => $r['apprentice']->id,
                'bucket' => $r['bucket'],
                'reasons' => $r['reasons'],
            ])->values()->all();
            $actRows = $actual['rows']->map(fn ($r) => [
                'id' => $r['apprentice']->id,
                'bucket' => $r['bucket'],
                'reasons' => $r['reasons'],
            ])->values()->all();

            $this->assertSame($expRows, $actRows, "Mismatch for role {$roleUser->role}");
        }

        // Prove HTTP /needs-attention completes in < 2.0s on first and repeat loads at 263 records
        $t0 = microtime(true);
        $this->actingAs($admin)->get('/needs-attention')->assertOk()->assertSee('Who needs attention today?');
        $firstMs = (microtime(true) - $t0) * 1000;

        $t1 = microtime(true);
        $this->actingAs($admin)->get('/needs-attention')->assertOk()->assertSee('Who needs attention today?');
        $repeatMs = (microtime(true) - $t1) * 1000;

        $this->assertLessThan(2000, $firstMs, "First /needs-attention load took {$firstMs} ms");
        $this->assertLessThan(2000, $repeatMs, "Repeat /needs-attention load took {$repeatMs} ms");
    }

    private function approvedPlanFor(Apprentice $a, User $admin, User $ceo): IndividualDeliveryPlan
    {
        $start = $a->start_date ?? today()->subDays(200);
        $blocks = collect(range(0, 11))->map(fn ($n) => [
            'start' => $start->copy()->addDays($n * 20)->toDateString(),
            'end' => $start->copy()->addDays($n * 20 + 19)->toDateString(),
            'hours' => $n === 11 ? 0 : 10,
        ])->all();
        $url = '/apprentices/'.$a->id.'/delivery-plan';
        $this->actingAs($admin)->post($url.'/calendar', ['version' => 0, 'blocks' => $blocks])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url.'/details', ['version' => 1, 'source_ref' => 'Fictional reviewed plan', 'ksb_ref' => 'Fictional reviewed mapping', 'qualifications_ref' => 'Fictional qualification requirements', 'release_ref' => 'Fictional employer release', 'target_hours' => 110, 'basis' => 'Full training retained'])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($ceo)->post($url.'/approve', ['version' => 2, 'source_checked' => 1, 'hours_checked' => 1, 'curriculum_checked' => 1, 'release_checked' => 1])->assertRedirect()->assertSessionHasNoErrors();

        return IndividualDeliveryPlan::where('apprentice_id', $a->id)->firstOrFail();
    }

    public function test_item2_review5_display_separation_and_fictional_three_party_completion_with_controlled_inboxes(): void
    {
        Storage::fake('local');
        Mail::fake();
        $this->travelTo(Carbon::parse('2026-12-15 11:00:00', 'Europe/London'));

        // Part A: Reconciled legacy Review 5 display separation (display only, zero resend, locked v9 & due date preserved)
        $admin = $this->newActor('admin');
        $ceo = $this->newActor('ceo');
        $tutor = $this->newActor('tutor');
        $tutor->update(['email' => 'jonmace+p08-tutor@doncastergta.co.uk', 'email_verified_at' => now()]);
        $learner = User::factory()->create(['role' => 'apprentice', 'name' => 'Fictional Apprentice', 'email' => 'jonmace+p08-apprentice@doncastergta.co.uk', 'email_verified_at' => now()]);
        $employer = Employer::factory()->create(['name' => 'Fictional Signing Employer']);
        $employerUser = User::factory()->create(['role' => 'employer', 'name' => 'Fictional Employer Representative', 'email' => 'jonmace+p08-employer@doncastergta.co.uk', 'email_verified_at' => now()]);
        $mentor = User::factory()->create(['role' => 'mentor', 'name' => 'Fictional Progress Mentor', 'email_verified_at' => now()]);
        $p = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3']);
        $a = Apprentice::factory()->create([
            'first_name' => 'Fictional',
            'last_name' => 'Apprentice',
            'programme_id' => $p->id,
            'start_date' => '2026-09-01',
            'employer' => 'Fictional Signing Employer',
            'employer_id' => $employer->id,
            'tutor_id' => $tutor->id,
            'mentor_id' => $mentor->id,
            'user_id' => $learner->id,
        ]);
        $plan = $this->approvedPlanFor($a, $admin, $ceo);
        $sessionGroup = TutorGroup::factory()->create(['programme_id' => $p->id, 'tutor_id' => $tutor->id, 'active' => true]);
        $a->update(['tutor_group_id' => $sessionGroup->id]);
        $otjSession = TrainingSession::factory()->create([
            'tutor_group_id' => $sessionGroup->id,
            'created_by' => $tutor->id,
            'session_date' => '2026-10-01',
            'start_time' => '09:00',
            'end_time' => '16:00',
            'members' => [$a->id],
        ]);
        AttendanceMark::create([
            'training_session_id' => $otjSession->id,
            'apprentice_id' => $a->id,
            'recorded_by' => $tutor->id,
            'code' => 'O',
            'otj_confirmed' => true,
            'otj_decision' => 'eligible',
            'otj_minutes' => 6600,
        ]);

        $grant = EmployerActions::grant($admin, (int) ($admin->auth_version ?? 0), $a->fresh(), [
            'user_id' => $employerUser->id,
            'version' => 0,
            'identity_reference' => 'Fictional controlled employer verification',
        ]);
        $authority = ElectronicReviews::saveAuthority($admin, (int) ($admin->auth_version ?? 0), $a->fresh(), $grant, [
            'version' => 0,
            'authority_reference' => 'Fictional authority check',
            'expires_on' => '2027-03-11',
        ]);

        $fields = [
            'reviewDate' => '2026-12-09', 'trainingFrom' => '2026-09-01',
            'mentor' => $mentor->name, 'tutor' => $tutor->name, 'employerRep' => $employerUser->name,
            'method' => 'Face to face', 'attendance' => 'Present', 'judgement' => 'On track',
            'previousCheck' => 'First review — no previous review actions', 'planChange' => 'No',
            'summary' => 'Fictional Review 5 test', 'learning' => 'Checked', 'progressDiscussion' => 'Checked',
            'previousNotes' => 'N/A', 'planChangeNotes' => 'N/A', 'sharedSupport' => 'N/A', 'absence' => 'N/A',
            'newNeeds' => 'No', 'trainingChecked' => 1, 'targetsAgreed' => 1, 'providerPrepared' => 1, 'safetyAnswer' => 'no',
        ];
        $this->actingAs($tutor)->post('/apprentices/'.$a->id.'/reviews', ['fields' => $fields])->assertSessionHasNoErrors();
        $draft = ProgressReviewDraft::where('apprentice_id', $a->id)->latest('id')->firstOrFail();
        $this->post('/apprentices/'.$a->id.'/reviews/'.$draft->id.'/ready', ['version' => 1, 'confirmed' => 1, 'prepare_plan_hash' => $plan->approved['hash']])->assertSessionHasNoErrors();
        $draft->refresh();
        // Bump to version 9 to mirror v9 scenario
        DB::table('progress_review_drafts')->where('id', $draft->id)->update(['version' => 9]);
        $draft->refresh();

        $packet = ElectronicReviews::prepare($tutor, (int) ($tutor->auth_version ?? 0), $draft, [
            'version' => $draft->version,
            'authority_id' => $authority->id,
            'expires_on' => '2026-12-19',
        ]);
        ElectronicReviews::release($tutor, (int) ($tutor->auth_version ?? 0), $packet->fresh(), 1);
        $packet->refresh();

        // Record three legacy signatures ending at 2026-12-12 11:18:35 UTC, simulate legacy All signed packet reconciled at 2026-12-14 10:33:57 UTC
        $this->travelTo(Carbon::parse('2026-12-12 10:31:10', 'UTC'));
        $mentorSigner = ElectronicReviewSigner::where('packet_id', $packet->id)->where('role', 'mentor')->firstOrFail();
        $this->signLegacy($mentorSigner, $packet, $mentor);

        $this->travelTo(Carbon::parse('2026-12-12 11:09:03', 'UTC'));
        $employerSigner = ElectronicReviewSigner::where('packet_id', $packet->id)->where('role', 'employer')->firstOrFail();
        $this->signLegacy($employerSigner, $packet, $employerUser);

        $this->travelTo(Carbon::parse('2026-12-12 11:18:35', 'UTC'));
        $apprenticeSigner = ElectronicReviewSigner::where('packet_id', $packet->id)->where('role', 'apprentice')->firstOrFail();
        $this->signLegacy($apprenticeSigner, $packet, $learner);

        $packet->refresh();
        $packet->state = 'All signed';
        $packet->save();

        $this->travelTo(Carbon::parse('2026-12-14 10:33:57', 'UTC'));
        [$reconcileRecord, $reconcileProblem] = ElectronicReviews::reconcileLegacy($packet->fresh(), $admin);
        $this->assertNotNull($reconcileRecord);
        $this->assertNull($reconcileProblem);
        Mail::assertNothingSent();

        $packet->refresh();
        $record = SignedReviewRecord::findOrFail($packet->signed_review_record_id);
        $originalPdfSha = $record->file['sha256'];

        $this->actingAs($admin)
            ->get(route('electronic-reviews.show', $packet))
            ->assertOk()
            ->assertSee('Final signature recorded on 12 Dec 2026 11:18')
            ->assertSee('Legacy completion reconciled on 14 Dec 2026 10:33')
            ->assertDontSee('Uploaded by');

        $this->actingAs($admin)
            ->get(route('reviews.signed.form', $draft))
            ->assertOk()
            ->assertSee('Final signature recorded 12 Dec 2026 11:18')
            ->assertSee('Reconciled on 14 Dec 2026 10:33')
            ->assertDontSee('Uploaded by');

        $this->actingAs($admin)
            ->get(route('reviews.history', $a))
            ->assertOk()
            ->assertSee('Final signature 12 Dec 2026 11:18')
            ->assertSee('Reconciled 14 Dec 2026 10:33');

        $this->assertSame($originalPdfSha, $record->fresh()->file['sha256']);
        $this->assertSame(9, $draft->fresh()->version);
        $this->assertSame('2027-02-17', SignedReviews::cycle($a)['next_due']);

        // Part B: Fresh fictional 3-party signing -> auto completion at 3rd signature -> 1 PDF per controlled inbox -> retry idempotence -> optional sampling -> separate paper completion
        $this->travelTo(Carbon::parse('2026-12-15 11:05:00', 'Europe/London'));
        $draft2Fields = [...$fields, 'reviewDate' => '2026-12-15', 'trainingFrom' => '2026-12-10'];
        $this->actingAs($tutor)->post('/apprentices/'.$a->id.'/reviews', ['fields' => $draft2Fields])->assertSessionHasNoErrors();
        $draft2 = ProgressReviewDraft::where('apprentice_id', $a->id)->latest('id')->firstOrFail();
        $this->post('/apprentices/'.$a->id.'/reviews/'.$draft2->id.'/ready', ['version' => 1, 'confirmed' => 1, 'prepare_plan_hash' => $plan->approved['hash']])->assertSessionHasNoErrors();
        $draft2->refresh();

        $packet2 = ElectronicReviews::prepare($tutor, (int) ($tutor->auth_version ?? 0), $draft2, [
            'version' => $draft2->version,
            'authority_id' => $authority->id,
            'expires_on' => '2026-12-22',
        ]);
        ElectronicReviews::release($tutor, (int) ($tutor->auth_version ?? 0), $packet2->fresh(), 1);
        $packet2->refresh();

        foreach (['apprentice' => $learner, 'mentor' => $mentor, 'employer' => $employerUser] as $role => $signerUser) {
            $signerRow = ElectronicReviewSigner::where('packet_id', $packet2->id)->where('role', $role)->firstOrFail();
            $this->withSession(['auth_version' => $signerUser->auth_version ?? 0])
                ->actingAs($signerUser)
                ->post(route('electronic-reviews.respond', $packet2), [
                    'version' => $signerRow->version,
                    'document_hash' => $packet2->snapshot_hash,
                    'typed_name' => $signerUser->name,
                    'current_password' => 'password',
                    'confirmed' => 1,
                    'decision' => 'Signed',
                ])
                ->assertSessionHasNoErrors();
        }

        $packet2->refresh();
        $this->assertSame('Checked', $packet2->state);
        Mail::assertSent(CompletedProgressReviewMail::class, 3);
        foreach (['jonmace+p08-tutor@doncastergta.co.uk', 'jonmace+p08-apprentice@doncastergta.co.uk', 'jonmace+p08-employer@doncastergta.co.uk'] as $inbox) {
            Mail::assertSent(CompletedProgressReviewMail::class, fn (CompletedProgressReviewMail $m) => $m->hasTo($inbox));
        }

        // Retry submission & PDF distribution: zero duplicate signatures or emails
        $lastSigner = ElectronicReviewSigner::where('packet_id', $packet2->id)->where('role', 'employer')->firstOrFail();
        $this->withSession(['auth_version' => $employerUser->auth_version ?? 0])
            ->actingAs($employerUser)
            ->post(route('electronic-reviews.respond', $packet2), [
                'version' => $lastSigner->version,
                'document_hash' => $packet2->snapshot_hash,
                'typed_name' => $employerUser->name,
                'current_password' => 'password',
                'confirmed' => 1,
                'decision' => 'Signed',
            ])
            ->assertSessionHasNoErrors();
        Mail::assertSent(CompletedProgressReviewMail::class, 3);

        // Optional quality sample leaves signatures, PDF, and due date untouched
        $record2Id = $packet2->signed_review_record_id;
        $record2Sha = SignedReviewRecord::findOrFail($record2Id)->file['sha256'];
        $this->withSession(['auth_version' => $admin->auth_version ?? 0])
            ->actingAs($admin)
            ->post(route('electronic-reviews.sample', $packet2), [
                'version' => $packet2->version,
                'finding' => 'No issues',
                'notes' => 'Fictional optional quality sample check.',
            ])
            ->assertSessionHasNoErrors();
        $this->assertSame($record2Sha, SignedReviewRecord::findOrFail($record2Id)->file['sha256']);
        $this->assertSame(today()->addDays(70)->toDateString(), SignedReviews::cycle($a)['next_due']);

        // Separate paper completion once by Tutor (different meeting date)
        $draft3Fields = [...$fields, 'reviewDate' => '2026-12-11', 'trainingFrom' => '2026-12-09'];
        $this->actingAs($tutor)->post('/apprentices/'.$a->id.'/reviews', ['fields' => $draft3Fields])->assertSessionHasNoErrors();
        $draft3 = ProgressReviewDraft::where('apprentice_id', $a->id)->latest('id')->firstOrFail();
        $this->post('/apprentices/'.$a->id.'/reviews/'.$draft3->id.'/ready', ['version' => 1, 'confirmed' => 1, 'prepare_plan_hash' => $plan->approved['hash']])->assertSessionHasNoErrors();
        $draft3->refresh();

        $pdfBytes = $this->actingAs($tutor)->get('/apprentices/'.$a->id.'/reviews/'.$draft3->id.'/draft.pdf')->assertOk()->getContent();
        $this->actingAs($tutor)->post('/review-signed-copies/'.$draft3->id, [
            'version' => $draft3->version,
            'file' => UploadedFile::fake()->createWithContent('paper-fictional.pdf', $pdfBytes),
            'source_reference' => 'Paper review signed copy REF-P08',
            'identity_reference' => 'Verified Tutor/Learner/Employer paper IDs',
            'copy_checked' => 1,
            'signatures_checked' => 1,
            'apprentice_name' => $a->first_name.' '.$a->last_name,
            'apprentice_date' => '2026-12-11',
            'employer_name' => $employerUser->name,
            'employer_date' => '2026-12-11',
            'mentor_name' => $mentor->name,
            'mentor_date' => '2026-12-11',
        ])->assertSessionHasNoErrors();
        $paperRecord = SignedReviewRecord::where('progress_review_draft_id', $draft3->id)->firstOrFail();
        $this->assertSame($tutor->id, $paperRecord->checked_by);
        Mail::assertSent(CompletedProgressReviewMail::class, 6);
    }

    private function signLegacy(ElectronicReviewSigner $signer, ElectronicReviewPacket $packet, User $user): void
    {
        $at = now()->startOfSecond();
        $payload = [
            'packet_id' => $packet->id,
            'snapshot_hash' => $packet->snapshot_hash,
            'role' => $signer->role,
            'user_id' => $user->id,
            'name' => $signer->expected_name,
            'identity_hash' => $signer->identity_hash,
            'auth_version' => $user->auth_version ?? 0,
            'decision' => 'Signed',
            'at' => $at->toIso8601String(),
            'intent' => ElectronicReviews::INTENT,
            'private_reason' => null,
            'authentication' => 'current authenticated account and password recheck',
        ];
        $signer->state = 'Signed';
        $signer->attested_at = $at;
        $signer->attestation = $payload;
        $signer->attestation_hash = hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), (string) config('app.key'));
        $signer->version++;
        $signer->save();
    }

    public function test_item3_reopened_register_displays_saved_otj_basis_stage_b_preview_and_two_session_arithmetic(): void
    {
        $this->travelTo(Carbon::parse('2026-12-15 17:00:00', 'Europe/London'));

        $admin = $this->newActor('admin');
        $tutor = $this->newActor('tutor');
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'active' => true]);
        $group = TutorGroup::factory()->create(['programme_id' => $programme->id, 'tutor_id' => $tutor->id, 'active' => true]);
        $a = Apprentice::factory()->create([
            'reference' => 'FICT-OTJ-ZERO-01',
            'programme_id' => $programme->id,
            'tutor_group_id' => $group->id,
            'tutor_id' => $tutor->id,
            'start_date' => '2026-09-01',
        ]);

        // Zero hours initially
        $this->assertSame(0, OtjPosition::forApprentice($a)['summary']['recorded_minutes']);

        // Disposable Session A: 09:00-16:00 with 60 min break (12:00-13:00) = 360 min (6.0h)
        $sessionA = TrainingSession::factory()->create([
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'name' => 'Fictional Day 1',
            'session_date' => '2026-12-10',
            'start_time' => '09:00',
            'end_time' => '16:00',
            'breaks' => [['start' => '12:00', 'end' => '13:00']],
            'members' => [$a->id],
            'room_name' => 'Apex room',
            'centre_name' => 'Doncaster',
        ]);
        // Save with mixed = 360 min -> 0 -> 6 hours
        $this->actingAs($tutor)->post(route('attendance.save', $sessionA), [
            'version' => $sessionA->version,
            'otj_basis' => 'mixed',
            'group_otj_minutes' => 360,
            'weekly_confirmed' => 1,
            'delivered_learning' => 'Engine diagnostics block',
            'marks' => [$a->id => ['code' => 'O']],
        ])->assertSessionHasNoErrors();
        $this->assertSame(360, OtjPosition::forApprentice($a)['summary']['recorded_minutes']); // 6h

        // Reopening Session A shows 'mixed' and 360 pre-filled
        $this->actingAs($tutor)->get(route('attendance.show', $sessionA))
            ->assertOk()
            ->assertSee('value="mixed" selected', false)
            ->assertSee('value="360"', false);

        // Repeat save with identical payload leaves version/history untouched without demanding correction_reason
        $vBefore = $sessionA->fresh()->version;
        $this->actingAs($tutor)->post(route('attendance.save', $sessionA->fresh()), [
            'version' => $vBefore,
            'otj_basis' => 'mixed',
            'group_otj_minutes' => 360,
            'weekly_confirmed' => 1,
            'delivered_learning' => 'Engine diagnostics block',
            'marks' => [$a->id => ['code' => 'O']],
        ])->assertSessionHasNoErrors();
        $this->assertSame($vBefore, $sessionA->fresh()->version);

        // Disposable Session B: 09:00-16:00 with 60 min break -> 360 min -> 6 -> 12 hours
        $sessionB = TrainingSession::factory()->create([
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'name' => 'Fictional Day 2',
            'session_date' => '2026-12-11',
            'start_time' => '09:00',
            'end_time' => '16:00',
            'breaks' => [['start' => '12:00', 'end' => '13:00']],
            'members' => [$a->id],
            'room_name' => 'Apex room',
            'centre_name' => 'Doncaster',
        ]);
        $this->actingAs($tutor)->post(route('attendance.save', $sessionB), [
            'version' => $sessionB->version,
            'otj_basis' => 'mixed',
            'group_otj_minutes' => 360,
            'weekly_confirmed' => 1,
            'delivered_learning' => 'Electrical diagnostics block',
            'marks' => [$a->id => ['code' => 'O']],
        ])->assertSessionHasNoErrors();
        $this->assertSame(720, OtjPosition::forApprentice($a)['summary']['recorded_minutes']); // 12h

        // Switch Session B to otj_basis='none' -> 12 -> 6 hours; reopen shows value="none" selected!
        $this->actingAs($tutor)->post(route('attendance.save', $sessionB->fresh()), [
            'version' => $sessionB->fresh()->version,
            'otj_basis' => 'none',
            'weekly_confirmed' => 1,
            'correction_reason' => 'Testing transition to none',
            'delivered_learning' => 'Non-OTJ induction day',
            'marks' => [$a->id => ['code' => 'O']],
        ])->assertSessionHasNoErrors();
        $this->assertSame(360, OtjPosition::forApprentice($a)['summary']['recorded_minutes']); // 6h
        $this->actingAs($tutor)->get(route('attendance.show', $sessionB->fresh()))
            ->assertOk()
            ->assertSee('value="none" selected', false);

        // Switch Session B to 'individual' (confirmed 360) -> 6 -> 12 hours -> reopen shows 'individual' selected!
        $this->actingAs($tutor)->post(route('attendance.save', $sessionB->fresh()), [
            'version' => $sessionB->fresh()->version,
            'otj_basis' => 'individual',
            'correction_reason' => 'Testing transition to individual',
            'delivered_learning' => 'Verified individual practical',
            'marks' => [$a->id => ['code' => 'O', 'arrival' => '09:00', 'departure' => '16:00', 'otj_confirmed' => 1, 'minutes' => 360]],
        ])->assertSessionHasNoErrors();
        $this->assertSame(720, OtjPosition::forApprentice($a)['summary']['recorded_minutes']); // 12h
        $this->actingAs($tutor)->get(route('attendance.show', $sessionB->fresh()))
            ->assertOk()
            ->assertSee('value="individual" selected', false);

        // Repeat save on Session B leaves 12 hours intact
        $this->actingAs($tutor)->post(route('attendance.save', $sessionB->fresh()), [
            'version' => $sessionB->fresh()->version,
            'otj_basis' => 'individual',
            'delivered_learning' => 'Verified individual practical',
            'marks' => [$a->id => ['code' => 'O', 'arrival' => '09:00', 'departure' => '16:00', 'otj_confirmed' => 1, 'minutes' => 360]],
        ])->assertSessionHasNoErrors();
        $this->assertSame(720, OtjPosition::forApprentice($a)['summary']['recorded_minutes']); // 12h

        // Stage B preview check (Register 1309 unconfirmed explicit_none -> outputs before & proposed_after without writes)
        $r1309 = TrainingSession::factory()->create([
            'id' => 1309,
            'tutor_group_id' => $group->id,
            'created_by' => $tutor->id,
            'session_date' => '2026-12-08',
            'start_time' => '09:00',
            'end_time' => '12:00',
            'members' => [$a->id],
            'history' => [['event' => 'register_saved', 'otj_basis' => 'none', 'at' => '2026-12-08T12:15:00+00:00']],
        ]);
        AttendanceMark::create([
            'training_session_id' => 1309,
            'apprentice_id' => $a->id,
            'recorded_by' => $tutor->id,
            'code' => 'O',
            'otj_confirmed' => false,
            'otj_decision' => null,
            'otj_minutes' => 0,
        ]);
        $exit = Artisan::call('gta:otj-stage-b-preview');
        $this->assertSame(0, $exit);
        $preview = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertFalse($preview['writes_performed']);
        $this->assertSame('explicit_none', $preview['register_1309']['stage_b_change_preview'][0]['proposed_after']['otj_decision']);
        $this->assertNull($preview['register_1309']['stage_b_change_preview'][0]['before']['otj_decision']);
    }

    public function test_item4_policy_confirmations_blue_window_since_last_review_capped_120_and_plan_vs_gateway_rules(): void
    {
        $this->travelTo(Carbon::parse('2026-12-15 11:00:00', 'Europe/London'));
        $admin = $this->newActor('admin');
        $ceo = $this->newActor('ceo');
        $tutor = $this->newActor('tutor');
        $mentor = $this->newActor('mentor');
        $p = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3']);
        $a = Apprentice::factory()->create([
            'programme_id' => $p->id,
            'start_date' => '2026-07-01',
            'employer' => 'Fictional plan employer',
            'tutor_id' => $tutor->id,
            'mentor_id' => $mentor->id,
        ]);
        $plan = $this->approvedPlanFor($a, $admin, $ceo);
        $sessionGroup = TutorGroup::factory()->create(['programme_id' => $p->id, 'tutor_id' => $tutor->id, 'active' => true]);
        $a->update(['tutor_group_id' => $sessionGroup->id]);
        $otjSession = TrainingSession::factory()->create([
            'tutor_group_id' => $sessionGroup->id,
            'created_by' => $tutor->id,
            'session_date' => '2026-10-01',
            'start_time' => '09:00',
            'end_time' => '16:00',
            'members' => [$a->id],
        ]);
        AttendanceMark::create([
            'training_session_id' => $otjSession->id,
            'apprentice_id' => $a->id,
            'recorded_by' => $tutor->id,
            'code' => 'O',
            'otj_confirmed' => true,
            'otj_decision' => 'eligible',
            'otj_minutes' => 6600,
        ]);

        // Record a completed review on 2026-11-20 (25 days ago, within 120d cap)
        $fields = [
            'reviewDate' => '2026-11-20', 'trainingFrom' => '2026-09-01',
            'mentor' => $mentor->name, 'tutor' => $tutor->name, 'employerRep' => 'Fictional Employer Rep',
            'method' => 'Face to face', 'attendance' => 'Present', 'judgement' => 'On track',
            'previousCheck' => 'First review — no previous review actions', 'planChange' => 'No',
            'summary' => 'Completed review', 'learning' => 'Checked', 'progressDiscussion' => 'Checked',
            'previousNotes' => 'N/A', 'planChangeNotes' => 'N/A', 'sharedSupport' => 'N/A', 'absence' => 'N/A',
            'newNeeds' => 'No', 'trainingChecked' => 1, 'targetsAgreed' => 1, 'providerPrepared' => 1, 'safetyAnswer' => 'no',
        ];
        $this->actingAs($tutor)->post('/apprentices/'.$a->id.'/reviews', ['fields' => $fields])->assertSessionHasNoErrors();
        $r = ProgressReviewDraft::where('apprentice_id', $a->id)->latest('id')->firstOrFail();
        $this->post('/apprentices/'.$a->id.'/reviews/'.$r->id.'/ready', ['version' => 1, 'confirmed' => 1, 'prepare_plan_hash' => $plan->approved['hash']])->assertSessionHasNoErrors();
        $r->refresh();
        $pdf = $this->actingAs($tutor)->get('/apprentices/'.$a->id.'/reviews/'.$r->id.'/draft.pdf')->assertOk()->getContent();
        Storage::fake('local');
        SignedReviews::prepare($r, $tutor, UploadedFile::fake()->createWithContent('paper.pdf', $pdf), [
            'version' => $r->version,
            'source_reference' => 'Paper ref',
            'identity_reference' => 'ID check ref',
            'signatures_checked' => 1,
            'apprentice_name' => $a->first_name.' '.$a->last_name,
            'apprentice_date' => '2026-11-20',
            'employer_name' => 'Fictional Employer Rep',
            'employer_date' => '2026-11-20',
            'mentor_name' => $mentor->name,
            'mentor_date' => '2026-11-20',
        ]);

        // Pre-review tasks (2026-11-10) must be excluded; post-review tasks (2026-11-25 & 2026-12-01) make Blue eligible
        LearningTask::factory()->create([
            'apprentice_id' => $a->id, 'block' => 1, 'reference' => 'AT01', 'status' => 'Approved',
            'template' => ['kind' => 'practical', 'catalogueId' => 'autocare'],
            'submissions' => [['submitted_at' => '2026-11-08T10:00:00Z', 'decision' => ['status' => 'Pass', 'date' => '2026-11-10']]],
        ]);
        LearningTask::factory()->create([
            'apprentice_id' => $a->id, 'block' => 1, 'reference' => 'AT02', 'status' => 'Approved',
            'template' => ['kind' => 'knowledge', 'catalogueId' => 'autocare'],
            'submissions' => [['submitted_at' => '2026-11-24T10:00:00Z', 'decision' => ['status' => 'Pass', 'date' => '2026-11-25']]],
        ]);
        $beforePost = BragAssessmentService::forApprentice($a);
        $this->assertFalse($beforePost['blue_eligible']);
        $this->assertTrue($beforePost['bounded_by_last_review']);
        $this->assertSame('2026-11-20', $beforePost['recent_from']);

        LearningTask::factory()->create([
            'apprentice_id' => $a->id, 'block' => 1, 'reference' => 'AT03', 'status' => 'Approved',
            'template' => ['kind' => 'practical', 'catalogueId' => 'autocare'],
            'submissions' => [['submitted_at' => '2026-11-30T10:00:00Z', 'decision' => ['status' => 'Pass', 'date' => '2026-12-01']]],
        ]);
        $afterPost = BragAssessmentService::forApprentice($a);
        $this->assertTrue($afterPost['blue_eligible']);

        // Preparer who is Admin confirms their own delivery plan (permitted), while Gateway dual-control stays separate
        $planRow = IndividualDeliveryPlan::where('apprentice_id', $a->id)->firstOrFail();
        $draft = $planRow->draft;
        $draft['authors'] = [$admin->id];
        $planRow->draft = $draft;
        $planRow->active = false;
        $planRow->approved = null;
        $planRow->save();

        $status = DeliveryPlan::approvalStatus($admin, $a, $planRow->fresh());
        $this->assertTrue($status['can_approve']);
        $gatewayDraft = new \App\Models\GatewayReadinessPlan(['created_by' => $admin->id, 'state' => 'Draft']);
        $this->assertStringContainsString('dual control', (string) GatewayReadiness::approvalBlocker($admin, $a, $gatewayDraft));
    }

    public function test_item5_restricted_centre_visual_attendance_totals_exports_and_employer_permissions(): void
    {
        $this->travelTo(Carbon::parse('2026-12-15 11:00:00', 'Europe/London'));

        $admin = $this->newActor('admin');
        $centreManager = User::factory()->create(['role' => 'manager', 'active' => true]);
        $programme = Programme::factory()->create(['standard_code' => 'ST0499', 'version' => '1.3', 'active' => true]);
        $tutor = $this->newActor('tutor');
        $donGroup = TutorGroup::factory()->create(['reference' => 'DON-01', 'name' => 'Doncaster Group', 'programme_id' => $programme->id, 'tutor_id' => $tutor->id, 'active' => true]);
        $shefGroup = TutorGroup::factory()->create(['reference' => 'SHEF-01', 'name' => 'Sheffield Group', 'programme_id' => $programme->id, 'tutor_id' => $tutor->id, 'active' => true]);

        $donLearner = Apprentice::factory()->create(['reference' => 'DON-A-01', 'first_name' => 'Doncaster', 'last_name' => 'Learner', 'programme_id' => $programme->id, 'tutor_group_id' => $donGroup->id, 'tutor_id' => $tutor->id]);
        $shefLearner = Apprentice::factory()->create(['reference' => 'SHEF-A-01', 'first_name' => 'Sheffield', 'last_name' => 'Learner', 'programme_id' => $programme->id, 'tutor_group_id' => $shefGroup->id, 'tutor_id' => $tutor->id]);

        $sDon = TrainingSession::factory()->create(['tutor_group_id' => $donGroup->id, 'created_by' => $tutor->id, 'session_date' => '2026-12-08', 'start_time' => '09:00', 'end_time' => '12:00', 'members' => [$donLearner->id]]);
        AttendanceMark::create(['training_session_id' => $sDon->id, 'apprentice_id' => $donLearner->id, 'recorded_by' => $tutor->id, 'code' => 'O']);
        $sShef = TrainingSession::factory()->create(['tutor_group_id' => $shefGroup->id, 'created_by' => $tutor->id, 'session_date' => '2026-12-08', 'start_time' => '09:00', 'end_time' => '12:00', 'members' => [$shefLearner->id]]);
        AttendanceMark::create(['training_session_id' => $sShef->id, 'apprentice_id' => $shefLearner->id, 'recorded_by' => $tutor->id, 'code' => 'A']);

        $preview = CentreManagerAccess::preview($admin, $centreManager, [$donGroup->id], ['attendance', 'training'], today()->addDays(60)->toDateString(), false);
        $grant = \App\Models\CentreManagerGrant::create([
            'user_id' => $centreManager->id,
            'version' => 1,
            'active' => true,
            'ceo_locked' => false,
            'expires_on' => today()->addDays(60),
            'updated_by' => $admin->id,
            'details' => [
                'fields' => ['user_id' => $centreManager->id, 'version' => 1, 'active' => true, 'ceo_locked' => false, 'updated_by' => $admin->id, 'expires_on' => today()->addDays(60)->toDateString()],
                'target' => $preview['target_seal'],
                'policy' => $preview['policy'],
                'group_identity' => $preview['group_identity'],
                'request' => (string) Str::uuid(),
                'history' => [],
            ],
            'details_hash' => '',
        ]);
        $grant->details_hash = ReviewedImports::hash($grant->details);
        $grant->save();

        // Restricted centre manager sees Doncaster only (100% attendance), CSV & PDF succeed; Sheffield returns 403
        $resp = $this->actingAs($centreManager)->get('/visual-reports?from=2026-12-01&to=2026-12-15')->assertOk();
        $resp->assertSee('DON-A-01')->assertDontSee('SHEF-A-01');

        $csvResp = $this->actingAs($centreManager)->get('/visual-reports.csv?from=2026-12-01&to=2026-12-15')->assertOk();
        $csvBody = $csvResp->streamedContent();
        $this->assertStringContainsString('DON-A-01', $csvBody);
        $this->assertStringNotContainsString('SHEF-A-01', $csvBody);

        $this->actingAs($centreManager)->get('/visual-reports.pdf?from=2026-12-01&to=2026-12-15')->assertOk();
        $this->actingAs($centreManager)->get('/visual-reports?group='.$shefGroup->id)->assertForbidden();
        $this->actingAs($centreManager)->get('/visual-reports?apprentice='.$shefLearner->id)->assertForbidden();

        // Employer permission boundaries
        $employer = Employer::factory()->create(['name' => 'Doncaster Workshop']);
        $donLearner->update(['employer_id' => $employer->id]);
        $empUser = User::factory()->create(['role' => 'employer', 'active' => true]);
        EmployerActions::grant($admin, (int) ($admin->auth_version ?? 0), $donLearner->fresh(), [
            'user_id' => $empUser->id,
            'version' => 0,
            'identity_reference' => 'Employer check ref',
        ]);

        $this->actingAs($empUser)->get('/employer-actions')->assertOk()->assertSee('No requests awaiting a reply.');
        $this->actingAs($empUser)->get('/home')->assertOk();
        $this->actingAs($empUser)->get('/apprentices/'.$shefLearner->id)->assertForbidden();
        $this->actingAs($empUser)->get('/apprentices/'.$donLearner->id.'/support')->assertForbidden();
        $this->actingAs($empUser)->get('/sessions')->assertForbidden();
        $this->actingAs($empUser)->get('/careers')->assertForbidden();
    }
}
