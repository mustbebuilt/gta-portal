<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\ApprenticeSetupDraft68;
use App\Models\CareerDiscussion;
use App\Models\EmployerPortalAction;
use App\Models\LearningTask;
use App\Models\SupportConcern;
use App\Models\SupportPlan;
use App\Models\TrainingTopic;
use App\Models\User;
use Illuminate\Http\Request;

/** Server-side Home hub for Pack 120 Area 1. Uses existing permissions and live records only. */
class PortalHome120
{
    public static function build(User $user, Request $request): array
    {
        $menu = FriendlyTheme117::menu($user, $request);
        $areas = collect($menu['daily'])
            ->map(fn (array $link): array => [
                'label' => FriendlyTheme117::label($link['label']),
                'source_label' => $link['label'],
                'href' => $link['href'],
            ])
            ->reject(fn (array $tile): bool => in_array($tile['label'], ['Home', 'My next step', 'Help and how to'], true))
            ->values()
            ->all();

        $isCentreManager = ! LearningAccess::manager($user) && CentreManagerAccess::workspace($user);

        $data = match (true) {
            $user->role === 'apprentice' => self::apprentice($user),
            $user->role === 'admin' => self::admin($user),
            $user->role === 'ceo' => self::ceo($user),
            $user->role === 'tutor' => self::tutor($user),
            $user->role === 'employer' => self::employer($user),
            $user->role === 'mentor' => self::mentor($user),
            in_array($user->role, ['inclusion_lead', 'inclusion_member'], true) => self::inclusion($user),
            $user->role === 'functional_skills_tutor' => self::functionalSkills($user),
            $user->role === 'careers_adviser' => self::careers($user),
            $isCentreManager => self::centreManager($user),
            default => self::staffOrManager($user),
        };

        $primaryFallback = $areas[0] ?? ($menu['daily'][0] ?? ['label' => 'Help and how to', 'href' => route('help.index')]);
        $empty = $data['do_now'] === null && $data['due_soon'] === null && $data['continue_draft'] === null;

        return [
            'title' => $user->role === 'apprentice' ? 'My next step' : 'Home',
            'scope' => $data['scope'],
            'areas' => $areas,
            'do_now' => $data['do_now'],
            'due_soon' => $data['due_soon'],
            'continue_draft' => $data['continue_draft'],
            'chart' => $data['chart'],
            'empty' => $empty,
            'fallback_area' => [
                'label' => FriendlyTheme117::label($primaryFallback['label']),
                'href' => $primaryFallback['href'],
            ],
            'quick_actions' => $data['quick_actions'] ?? [],
            'no_other_requests' => $data['no_other_requests'] ?? false,
            'employer_apprentices' => $data['employer_apprentices'] ?? [],
        ];
    }

    private static function admin(User $user): array
    {
        $unlinkedCount = Apprentice::whereNull('user_id')->count();
        $firstUnlinked = $unlinkedCount > 0
            ? Apprentice::whereNull('user_id')->orderBy('id')->first(['id', 'first_name', 'last_name', 'reference'])
            : null;
        $draftSetups = ApprenticeSetupDraft68::where('state', 'Draft')->count();
        $readySetups = ApprenticeSetupDraft68::where('state', 'Ready')->count();
        $nextRegister = Workday83::nextRegister($user);
        $draft = self::latestDraft($user);

        $endedUnmarked = ($nextRegister && ($nextRegister['bucket'] ?? null) === 'needs-register') ? $nextRegister : null;
        $notEndedRegister = ($nextRegister && ($nextRegister['bucket'] ?? null) === 'not-ended') ? $nextRegister : null;

        $unlinkedCard = $firstUnlinked
            ? [
                'title' => 'Set up apprentice login',
                'detail' => trim($firstUnlinked->first_name.' '.$firstUnlinked->last_name).' · '.$firstUnlinked->reference,
                'cta' => 'Open login setup',
                'href' => route('apprentice-onboarding.show', $firstUnlinked),
            ]
            : null;

        if ($endedUnmarked) {
            $doNow = self::registerCard($endedUnmarked, 'Register needs attention');
            $dueSoon = $unlinkedCard
                ?? ($notEndedRegister ? self::registerCard($notEndedRegister, 'Check open register') : self::overdueMarkingCard(null));
        } else {
            $doNow = $unlinkedCard;
            $dueSoon = $notEndedRegister
                ? self::registerCard($notEndedRegister, 'Check open register')
                : self::overdueMarkingCard(null);
        }

        return [
            'scope' => 'Portal administration and authorised records.',
            'do_now' => $doNow,
            'due_soon' => $dueSoon,
            'continue_draft' => $draft,
            'chart' => [
                'title' => 'Apprentice setups and logins',
                'scope' => 'Current live records in administrator scope',
                'unit' => 'records',
                'bars' => [
                    ['label' => 'Need a login link', 'count' => $unlinkedCount, 'tone' => $unlinkedCount > 0 ? 'attention' : 'complete', 'href' => route('apprentice-onboarding.index', ['state' => 'unlinked'])],
                    ['label' => 'Setup in progress', 'count' => $draftSetups, 'tone' => 'active', 'href' => $draftSetups > 0 ? route('setup68.index', ['state' => 'Draft']) : null],
                    ['label' => 'Ready to confirm', 'count' => $readySetups, 'tone' => 'complete', 'href' => $readySetups > 0 ? route('setup68.index', ['state' => 'Ready']) : null],
                ],
            ],
        ];
    }

    private static function ceo(User $user): array
    {
        $overdueMarking = LearningTask::where('status', 'Awaiting marking')
            ->whereNotNull('submitted_at')
            ->where('submitted_at', '<', now()->subDays(7))
            ->count();
        $awaitingRecent = LearningTask::where('status', 'Awaiting marking')
            ->where(fn ($q) => $q->whereNull('submitted_at')->orWhere('submitted_at', '>=', now()->subDays(7)))
            ->count();
        $approvedTasks = LearningTask::where('status', 'Approved')->count();
        $nextRegister = Workday83::nextRegister($user);

        return [
            'scope' => 'Provider-level oversight and authorised records.',
            'do_now' => $overdueMarking > 0
                ? [
                    'title' => 'Review overdue marking',
                    'detail' => $overdueMarking.' submission(s) past the seven-day reference',
                    'cta' => 'Open operational report',
                    'href' => route('dashboard.report').'#report-marking',
                ]
                : ($nextRegister ? self::registerCard($nextRegister, 'Check outstanding register') : null),
            'due_soon' => $nextRegister && $overdueMarking > 0
                ? self::registerCard($nextRegister, 'Check outstanding register')
                : [
                    'title' => 'Check provider reports',
                    'detail' => 'Review current headlines across attendance, marking and support',
                    'cta' => 'Open reports',
                    'href' => route('reports.index'),
                ],
            'continue_draft' => self::latestDraft($user),
            'chart' => [
                'title' => 'Marking queue across all groups',
                'scope' => 'Current allocated learning tasks',
                'unit' => 'tasks',
                'bars' => [
                    ['label' => 'Overdue marking (>7 days)', 'count' => $overdueMarking, 'tone' => $overdueMarking > 0 ? 'attention' : 'complete', 'href' => route('marking.index', ['view' => 'overdue'])],
                    ['label' => 'Within 7-day window', 'count' => $awaitingRecent, 'tone' => 'active', 'href' => route('marking.index')],
                    ['label' => 'Approved tasks', 'count' => $approvedTasks, 'tone' => 'complete', 'href' => route('dashboard.report')],
                ],
            ],
        ];
    }

    private static function tutor(User $user): array
    {
        $delegatedIds = StaffDelegationService::delegatedApprenticeIds($user);
        $apprenticeIds = Apprentice::where('tutor_id', $user->id)->pluck('id')
            ->merge($delegatedIds)
            ->unique()
            ->values();
        $overdueMarking = $apprenticeIds->isEmpty() ? 0 : LearningTask::whereIn('apprentice_id', $apprenticeIds)
            ->where('status', 'Awaiting marking')
            ->whereNotNull('submitted_at')
            ->where('submitted_at', '<', now()->subDays(7))
            ->count();
        $awaitingRecent = $apprenticeIds->isEmpty() ? 0 : LearningTask::whereIn('apprentice_id', $apprenticeIds)
            ->where('status', 'Awaiting marking')
            ->where(fn ($q) => $q->whereNull('submitted_at')->orWhere('submitted_at', '>=', now()->subDays(7)))
            ->count();
        $approvedTasks = $apprenticeIds->isEmpty() ? 0 : LearningTask::whereIn('apprentice_id', $apprenticeIds)
            ->where('status', 'Approved')
            ->count();

        $nextRegister = Workday83::nextRegister($user);
        $nextToMark = $apprenticeIds->isEmpty() ? null : LearningTask::with('apprentice:id,first_name,last_name,reference')
            ->whereIn('apprentice_id', $apprenticeIds)
            ->where('status', 'Awaiting marking')
            ->orderBy('submitted_at')
            ->orderBy('id')
            ->first(['id', 'apprentice_id', 'reference', 'title', 'submitted_at']);

        $markingCard = $nextToMark ? [
            'title' => 'Mark '.$nextToMark->title,
            'detail' => trim(($nextToMark->apprentice?->first_name ?? '').' '.($nextToMark->apprentice?->last_name ?? '')).' · '.$nextToMark->reference,
            'cta' => 'Start marking',
            'href' => route('tasks.show', ['task' => $nextToMark, 'from_marking' => 1]),
        ] : null;

        $todayStr = today(config('app.timezone'))->toDateString();
        $groupIds = \App\Models\TutorGroup::where('tutor_id', $user->id)->pluck('id');
        $todayRegister = \App\Models\TrainingSession::whereDate('session_date', $todayStr)
            ->where('state', '!=', 'Cancelled')
            ->where(function ($q) use ($groupIds, $user): void {
                $q->whereIn('tutor_group_id', $groupIds)
                    ->orWhere('cover_tutor_id', $user->id);
            })
            ->orderBy('start_time')
            ->orderBy('id')
            ->first();

        $activeReviewDraft = $apprenticeIds->isEmpty() ? null : \App\Models\ProgressReviewDraft::whereIn('apprentice_id', $apprenticeIds)
            ->openWork()
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first();

        $quickActions = [];
        if ($todayRegister) {
            $quickActions[] = ['key' => 'today_register', 'label' => 'Open today’s register', 'href' => route('attendance.show', $todayRegister)];
        } elseif ($nextRegister) {
            $quickActions[] = ['key' => 'today_register', 'label' => 'Open next register', 'href' => route('attendance.show', $nextRegister['session'])];
        }
        if ($nextToMark) {
            $quickActions[] = ['key' => 'start_marking', 'label' => 'Start marking', 'href' => route('tasks.show', ['task' => $nextToMark, 'from_marking' => 1])];
        }
        if ($activeReviewDraft) {
            $quickActions[] = ['key' => 'continue_review', 'label' => 'Continue review', 'href' => route('reviews.edit', [$activeReviewDraft->apprentice_id, $activeReviewDraft->id])];
        }

        return [
            'scope' => 'Your groups and assigned apprentices ('.$apprenticeIds->count().' in caseload).',
            'do_now' => $nextRegister ? self::registerCard($nextRegister, 'Submit open register') : $markingCard,
            'due_soon' => $nextRegister ? $markingCard : ($activeReviewDraft ? [
                'title' => 'Continue progress review draft',
                'detail' => 'Review '.$activeReviewDraft->id.' · Version '.$activeReviewDraft->version,
                'cta' => 'Continue review',
                'href' => route('reviews.edit', [$activeReviewDraft->apprentice_id, $activeReviewDraft->id]),
            ] : ($apprenticeIds->isNotEmpty() ? [
                'title' => 'Check upcoming progress reviews',
                'detail' => 'Review due dates and drafts for your assigned apprentices',
                'cta' => 'Open reviews',
                'href' => route('reviews.index', ['view' => 'upcoming']),
            ] : null)),
            'continue_draft' => self::latestDraft($user),
            'quick_actions' => $quickActions,
            'chart' => [
                'title' => 'Marking queue',
                'scope' => 'Your assigned apprentices ('.$apprenticeIds->count().')',
                'unit' => 'tasks',
                'bars' => [
                    ['label' => 'Overdue (>7 days)', 'count' => $overdueMarking, 'tone' => $overdueMarking > 0 ? 'attention' : 'complete', 'href' => route('marking.index', ['view' => 'overdue'])],
                    ['label' => 'Within 7-day window', 'count' => $awaitingRecent, 'tone' => 'active', 'href' => route('marking.index')],
                    ['label' => 'Approved', 'count' => $approvedTasks, 'tone' => 'complete', 'href' => route('apprentices.index')],
                ],
            ],
        ];
    }

    private static function apprentice(User $user): array
    {
        $apprentice = ApprenticeExperience::profile($user);
        if (! $apprentice) {
            return [
                'scope' => 'Your apprentice profile link needs checking by GTA.',
                'do_now' => null,
                'due_soon' => null,
                'continue_draft' => null,
                'chart' => null,
            ];
        }

        $home = ApprenticeExperience::home($apprentice);
        $next = $home['next'] ?? null;
        $allTasks = LearningTask::where('apprentice_id', $apprentice->id)->get();
        $releaseStates = BlockRelease::states($allTasks);
        $approved = $allTasks->where('status', 'Approved')->count();
        $awaiting = $allTasks->where('status', 'Awaiting marking')->count();
        $releasedTodo = $allTasks->filter(fn (LearningTask $t) => in_array($t->status, ['Draft', 'Referred'], true) && ($releaseStates[$t->id]['open'] ?? true))->count();
        $lockedFuture = $allTasks->filter(fn (LearningTask $t) => in_array($t->status, ['Draft', 'Referred'], true) && ! ($releaseStates[$t->id]['open'] ?? true))->count();

        $bars = [
            ['label' => 'Completed', 'count' => $approved, 'tone' => 'complete', 'href' => route('learning.index', ['apprentice' => $apprentice, 'status' => 'Approved'])],
            ['label' => 'Awaiting marking', 'count' => $awaiting, 'tone' => 'active', 'href' => route('learning.index', ['apprentice' => $apprentice, 'status' => 'Awaiting marking'])],
            ['label' => 'Open to work on', 'count' => $releasedTodo, 'tone' => 'neutral', 'href' => route('learning.index', ['apprentice' => $apprentice, 'scope' => 'released'])],
        ];
        if ($lockedFuture > 0) {
            $bars[] = ['label' => 'Future blocks (locked)', 'count' => $lockedFuture, 'tone' => 'neutral', 'href' => route('learning.index', ['apprentice' => $apprentice, 'status' => 'Draft'])];
        }

        return [
            'scope' => 'You can see your own training, feedback and review actions.',
            'do_now' => $next ? [
                'title' => $next['title'],
                'detail' => $next['detail'] ?? 'Your next step in your learning plan',
                'cta' => 'Open task',
                'href' => $next['url'],
            ] : null,
            'due_soon' => [
                'title' => 'Check your progress',
                'detail' => 'Attendance, off-the-job hours and training tasks',
                'cta' => 'Open My progress',
                'href' => route('progress66.index'),
            ],
            'continue_draft' => null,
            'chart' => [
                'title' => 'Assigned learning tasks',
                'scope' => 'Your current programme tasks',
                'unit' => 'tasks',
                'bars' => $bars,
            ],
        ];
    }

    private static function employer(User $user): array
    {
        EmployerTransferService::applyDue();
        $validGrants = [];
        foreach (\App\Models\EmployerApprenticeGrant::where('user_id', $user->id)->where('active', true)->get() as $grant) {
            $apprentice = Apprentice::find($grant->apprentice_id);
            if ($apprentice && EmployerActions::valid($grant, $apprentice)) {
                $validGrants[$grant->id] = [$grant, $apprentice];
            }
        }

        $grantIds = array_keys($validGrants);
        $actions = $grantIds === []
            ? collect()
            : EmployerPortalAction::whereIn('employer_apprentice_grant_id', $grantIds)
                ->where('state', '!=', 'Withdrawn')
                ->orderBy('due_date')
                ->orderBy('id')
                ->get()
                ->filter(fn (EmployerPortalAction $a): bool => isset($validGrants[$a->employer_apprentice_grant_id])
                    && EmployerActions::grantBinding($a, $validGrants[$a->employer_apprentice_grant_id][0]))
                ->values();

        $pending = $actions->where('state', 'Pending')->values();
        $open = $pending->count();
        $responded = $actions->where('state', 'Responded')->count();
        $closed = $actions->where('state', 'Checked')->count();
        $firstOpen = $pending->first();
        $nextSignature = ElectronicReviews::nextSignature($user);

        return [
            'scope' => 'Apprentices your organisation is authorised to access, with signing shown where permitted.',
            'do_now' => $firstOpen ? [
                'title' => $firstOpen->title ?: 'Respond to employer request',
                'detail' => $firstOpen->due_date ? 'Due '.$firstOpen->due_date->format('d M Y') : 'Awaiting your reply',
                'cta' => 'Open request',
                'href' => route('employer-actions.show', $firstOpen),
            ] : null,
            'due_soon' => (! $nextSignature && $grantIds !== []) ? [
                'title' => 'Check review signing',
                'detail' => 'View progress reviews awaiting employer confirmation',
                'cta' => 'Open review signing',
                'href' => route('electronic-reviews.index'),
            ] : null,
            'continue_draft' => null,
            'no_other_requests' => $open === 0 && $nextSignature !== null,
            'employer_apprentices' => self::employerApprenticeSummaries($user),
            'chart' => [
                'title' => 'Employer requests',
                'scope' => 'Requests assigned to your account',
                'unit' => 'requests',
                'bars' => [
                    ['label' => 'Awaiting your reply', 'count' => $open, 'tone' => $open > 0 ? 'attention' : 'complete', 'href' => route('employer-actions.index')],
                    ['label' => 'Responded', 'count' => $responded, 'tone' => 'active', 'href' => route('employer-actions.index')],
                    ['label' => 'Completed', 'count' => $closed, 'tone' => 'complete', 'href' => route('employer-actions.index')],
                ],
            ],
        ];
    }

    /**
     * Scoped apprentice summary (progress, delivery stage, key dates, and assigned GTA contact) for active employer grants.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function employerApprenticeSummaries(User $user): array
    {
        if ($user->role !== 'employer' || ! $user->active) {
            return [];
        }

        EmployerTransferService::applyDue();
        $summaries = [];
        $seenApprentices = [];

        $validRows = [];
        $seenApprentices = [];
        foreach (\App\Models\EmployerApprenticeGrant::where('user_id', $user->id)->where('active', true)->orderBy('id')->get() as $grant) {
            $apprentice = Apprentice::with(['tutor:id,name', 'mentor:id,name', 'programmeRecord:id,name,standard_code,version,active'])
                ->find($grant->apprentice_id);
            if (! $apprentice || ! EmployerActions::valid($grant, $apprentice)) {
                continue;
            }
            if ($apprentice->employer_id && (int) $grant->employer_id !== (int) $apprentice->employer_id) {
                continue;
            }
            if (isset($seenApprentices[$apprentice->id])) {
                continue;
            }
            $seenApprentices[$apprentice->id] = true;
            $validRows[] = $apprentice;
        }

        if ($validRows === []) {
            return [];
        }

        $appIds = array_map(fn (Apprentice $a): int => (int) $a->id, $validRows);
        $tasksByApprentice = LearningTask::whereIn('apprentice_id', $appIds)
            ->get(['id', 'apprentice_id', 'status', 'template'])
            ->groupBy('apprentice_id');
        $ledgersByApprentice = AttendanceLedger::forIds($appIds, false);
        $todayStr = today(config('app.timezone'))->toDateString();

        foreach ($validRows as $apprentice) {
            $blocks = ApprenticeExperience::blocks($apprentice);
            $currentBlock = collect($blocks)->first(fn (array $b): bool => (int) ($b['block'] ?? 0) <= 10 && ! ($b['complete'] ?? false));
            $currentBlockLabel = $currentBlock
                ? BlockTitleResolver::format($apprentice, (int) $currentBlock['block'])
                : ($blocks !== [] ? 'Gateway preparation' : 'Awaiting delivery plan');

            $tasks = $tasksByApprentice->get($apprentice->id, collect());
            $countedTasks = $tasks->reject(fn (LearningTask $t): bool => ($t->template['kind'] ?? 'source-pending') === 'source-pending');

            $attRows = array_values(array_filter(
                ($ledgersByApprentice[$apprentice->id]['rows'] ?? []),
                fn (array $r): bool => ($r['date'] ?? '') <= $todayStr
            ));
            $attPct = AttendanceMath::report($attRows)['percent'];
            $dueSummary = SignedReviews::dueDateSummary($apprentice);

            $summaries[] = [
                'id' => $apprentice->id,
                'name' => trim($apprentice->first_name.' '.$apprentice->last_name),
                'reference' => $apprentice->reference,
                'programme' => $apprentice->programmeLabel() ?? 'Programme not recorded',
                'current_block' => $currentBlockLabel,
                'tasks_approved' => $countedTasks->where('status', 'Approved')->count(),
                'tasks_total' => $countedTasks->count(),
                'attendance_pct' => $attPct,
                'start_date' => $apprentice->start_date?->format('j M Y') ?? 'Not recorded',
                'next_review' => $dueSummary['short_display'] ?? 'Check review history',
                'planned_end' => $apprentice->planned_end_date?->format('j M Y') ?? 'Not recorded',
                'tutor_name' => $apprentice->tutor?->name ?? 'GTA team',
                'mentor_name' => $apprentice->mentor?->name,
                'journey_url' => route('journey.show', $apprentice),
                'progress_url' => route('progress66.index', ['apprentice' => $apprentice->id]),
            ];
        }

        return $summaries;
    }

    private static function mentor(User $user): array
    {
        $assignedIds = Apprentice::where('mentor_id', $user->id)->pluck('id');

        return [
            'scope' => 'Your assigned apprentices ('.$assignedIds->count().') and progress reviews.',
            'do_now' => $assignedIds->isNotEmpty() ? [
                'title' => 'Check progress reviews',
                'detail' => $assignedIds->count().' assigned apprentice(s) in your mentor caseload',
                'cta' => 'Open reviews',
                'href' => route('reviews.index'),
            ] : null,
            'due_soon' => $assignedIds->isNotEmpty() ? [
                'title' => 'View apprentice progress',
                'detail' => 'Review attendance, targets and milestones for your mentees',
                'cta' => 'Open View progress',
                'href' => route('progress66.index'),
            ] : null,
            'continue_draft' => self::latestDraft($user),
            'chart' => [
                'title' => 'Assigned mentees',
                'scope' => 'Apprentices linked to your mentor account',
                'unit' => 'apprentices',
                'bars' => [
                    ['label' => 'Assigned apprentices', 'count' => $assignedIds->count(), 'tone' => 'active', 'href' => route('reviews.index')],
                ],
            ],
        ];
    }

    private static function inclusion(User $user): array
    {
        if (! SupportAccess::team($user)) {
            return [
                'scope' => 'Support and Retention access has not yet been enabled for this account.',
                'do_now' => null,
                'due_soon' => null,
                'continue_draft' => null,
                'chart' => null,
            ];
        }

        $scopedIds = SupportAccess::ids($user);
        $openConcerns = $scopedIds ? SupportConcern::whereIn('apprentice_id', $scopedIds)->where('status', '!=', 'Closed')->count() : 0;
        $activePlans = $scopedIds ? SupportPlan::whereIn('apprentice_id', $scopedIds)->where('status', 'Active')->count() : 0;
        $draftPlans = $scopedIds ? SupportPlan::whereIn('apprentice_id', $scopedIds)->where('status', 'Draft')->count() : 0;

        return [
            'scope' => 'One Support and Retention register. Your role determines which entries and details you can open.',
            'do_now' => ($openConcerns > 0 || $activePlans > 0) ? [
                'title' => 'Review Support and Retention caseload',
                'detail' => $openConcerns.' open concern(s) · '.$activePlans.' active plan(s)',
                'cta' => 'Open register',
                'href' => route('support.worklist'),
            ] : null,
            'due_soon' => [
                'title' => 'Check Support and Retention reporting',
                'detail' => 'Filter by group, tutor or review date',
                'cta' => 'Open report',
                'href' => route('support.report'),
            ],
            'continue_draft' => self::latestDraft($user),
            'chart' => [
                'title' => 'Support and Retention caseload',
                'scope' => 'Authorised apprentice scope',
                'unit' => 'records',
                'bars' => [
                    ['label' => 'Open concerns', 'count' => $openConcerns, 'tone' => $openConcerns > 0 ? 'attention' : 'complete', 'href' => route('support.worklist')],
                    ['label' => 'Active support plans', 'count' => $activePlans, 'tone' => 'active', 'href' => route('support.worklist')],
                    ['label' => 'Draft support plans', 'count' => $draftPlans, 'tone' => 'neutral', 'href' => route('saved-work.index', ['kind' => 'support'])],
                ],
            ],
        ];
    }

    private static function functionalSkills(User $user): array
    {
        $subjects = SubjectMarkingQueue::allowedSubjects($user);
        $query = TrainingTopic::query()->whereIn('subject', $subjects ?: ['__none__']);
        if (! LearningAccess::manager($user)) {
            $query->whereHas('apprentice', function ($q) use ($user, $subjects): void {
                $q->where(function ($sub) use ($user, $subjects): void {
                    if (in_array('maths', $subjects, true)) {
                        $sub->orWhere('maths_tutor_id', $user->id);
                    }
                    if (in_array('english', $subjects, true)) {
                        $sub->orWhere('english_tutor_id', $user->id);
                    }
                });
            });
        }
        $completed = (clone $query)->where('status', 'Completed')->count();
        $awaiting = (clone $query)->where('status', 'Awaiting marking')->count();
        $inProgress = (clone $query)->whereNotIn('status', ['Completed', 'Awaiting marking'])->count();

        return [
            'scope' => 'Your assigned Maths and English subjects and apprentices.',
            'do_now' => $awaiting > 0 ? [
                'title' => 'Review Maths and English evidence',
                'detail' => $awaiting.' topic submission(s) awaiting marking',
                'cta' => 'Open Work to mark',
                'href' => route('marking.index'),
            ] : null,
            'due_soon' => ($completed + $awaiting + $inProgress) > 0 ? [
                'title' => 'Check subject caseload',
                'detail' => 'Track topic progress and separate qualification results',
                'cta' => 'Open Maths and English',
                'href' => route('em.caseload'),
            ] : null,
            'continue_draft' => null,
            'chart' => [
                'title' => 'Assigned Maths and English topics',
                'scope' => 'Your subject caseload',
                'unit' => 'topics',
                'bars' => [
                    ['label' => 'Awaiting marking', 'count' => $awaiting, 'tone' => $awaiting > 0 ? 'attention' : 'complete', 'href' => route('marking.index')],
                    ['label' => 'Completed', 'count' => $completed, 'tone' => 'complete', 'href' => route('em.caseload')],
                    ['label' => 'In progress', 'count' => $inProgress, 'tone' => 'active', 'href' => route('em.caseload')],
                ],
            ],
        ];
    }

    private static function careers(User $user): array
    {
        $assignedIds = Apprentice::where('careers_adviser_id', $user->id)->pluck('id');
        $discussions = $assignedIds->isEmpty() ? 0 : CareerDiscussion::whereIn('apprentice_id', $assignedIds)->count();

        return [
            'scope' => 'Your assigned careers discussions and permitted destination records.',
            'do_now' => $assignedIds->isNotEmpty() ? [
                'title' => 'Review Careers worklist',
                'detail' => $assignedIds->count().' assigned apprentice(s) · '.$discussions.' recorded discussion(s)',
                'cta' => 'Open Careers',
                'href' => route('careers.worklist'),
            ] : null,
            'due_soon' => LeaverDestinations::allowed($user) ? [
                'title' => 'Check leaver follow-up',
                'detail' => 'Review recorded destination updates',
                'cta' => 'Open Leaver follow-up',
                'href' => route('destinations.index'),
            ] : null,
            'continue_draft' => null,
            'chart' => [
                'title' => 'Careers caseload',
                'scope' => 'Your assigned apprentices',
                'unit' => 'records',
                'bars' => [
                    ['label' => 'Assigned apprentices', 'count' => $assignedIds->count(), 'tone' => 'active', 'href' => route('careers.worklist')],
                    ['label' => 'Recorded discussions', 'count' => $discussions, 'tone' => 'complete', 'href' => route('careers.worklist')],
                ],
            ],
        ];
    }

    private static function centreManager(User $user): array
    {
        return [
            'scope' => 'Your assigned centre, groups and permitted oversight actions.',
            'do_now' => [
                'title' => 'Open Centre oversight',
                'detail' => 'Review permitted apprentice and group records in your centre scope',
                'cta' => 'Open Centre oversight',
                'href' => route('centre-oversight.index'),
            ],
            'due_soon' => CentreFollowups::inbox($user) ? [
                'title' => 'Review centre follow-ups',
                'detail' => 'Check open follow-up items assigned to your centre',
                'cta' => 'Open Centre follow-ups',
                'href' => route('centre-followups.index'),
            ] : null,
            'continue_draft' => null,
            'chart' => null,
        ];
    }

    private static function staffOrManager(User $user): array
    {
        return [
            'scope' => $user->role === 'manager'
                ? 'Your assigned staff development work and responsibilities.'
                : 'Your own staff development actions and shared resources.',
            'do_now' => [
                'title' => 'Open Staff development',
                'detail' => 'Review your development entries, actions and planned reviews',
                'cta' => 'Open Staff development',
                'href' => route('staff.index'),
            ],
            'due_soon' => MyResponsibilities::allowed($user) ? [
                'title' => 'Check My responsibilities',
                'detail' => 'Review any assigned portal responsibilities',
                'cta' => 'Open My responsibilities',
                'href' => route('responsibilities.index'),
            ] : null,
            'continue_draft' => null,
            'chart' => null,
        ];
    }

    private static function registerCard(array $nextRegister, string $title): array
    {
        $session = $nextRegister['session'];
        $detail = $session->name.' · '.$session->session_date->format('D j M Y');
        if (($nextRegister['bucket'] ?? null) === 'needs-register' && ($nextRegister['missing_codes'] ?? 0) > 0) {
            $missing = (int) $nextRegister['missing_codes'];
            $roster = (int) ($nextRegister['roster'] ?? $missing);
            $detail .= ' · '.$missing.' of '.$roster.' attendance '.($missing === 1 ? 'code' : 'codes').' missing';
        } elseif (($nextRegister['bucket'] ?? null) === 'not-ended') {
            $detail .= ' · Not yet ended';
        }

        return [
            'title' => $title,
            'detail' => $detail,
            'cta' => 'Open register',
            'href' => route('attendance.show', $session),
        ];
    }

    private static function overdueMarkingCard(?User $tutor): ?array
    {
        $query = LearningTask::with('apprentice:id,first_name,last_name,reference')
            ->where('status', 'Awaiting marking')
            ->orderBy('submitted_at')
            ->orderBy('id');
        if ($tutor) {
            $query->whereHas('apprentice', fn ($q) => $q->where('tutor_id', $tutor->id));
        }
        $task = $query->first(['id', 'apprentice_id', 'reference', 'title', 'submitted_at']);
        if (! $task) {
            return null;
        }

        return [
            'title' => 'Check waiting submission',
            'detail' => trim(($task->apprentice?->first_name ?? '').' '.($task->apprentice?->last_name ?? '')).' · '.$task->reference,
            'cta' => 'Open submission',
            'href' => route('tasks.show', $task),
        ];
    }

    private static function latestDraft(User $user): ?array
    {
        if (! SavedPortalWork::allowed($user)) {
            return null;
        }
        $saved = SavedPortalWork::read($user);
        $first = $saved['items']->first();
        if (! $first) {
            return null;
        }

        return [
            'title' => $first['label'],
            'detail' => trim($first['name'].($first['reference'] ? ' · '.$first['reference'] : '')),
            'cta' => 'Continue draft',
            'href' => $first['url'],
        ];
    }
}
