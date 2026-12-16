<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\ElectronicReviewPacket;
use App\Models\ProgrammeOutcome;
use App\Models\SignedReviewRecord;
use App\Models\SmartAction;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class ApprenticeProfileHeader
{
    /** @var array<string, array<string, mixed>|null> */
    private static array $memo = [];

    public static function flush(): void
    {
        self::$memo = [];
    }

    /**
     * Build the persistent C3.4 apprentice profile summary and 8 authorised shortcut links.
     *
     * @return array<string, mixed>|null
     */
    public static function for(User $user, Apprentice $apprentice, ?Request $request = null, ?string $activeTab = null): ?array
    {
        $request ??= request();
        $canViewProfile = Gate::forUser($user)->allows('view', $apprentice);
        $hasTraining = LearningAccess::training($user, $apprentice);
        $canJourney = JourneyOverview::allowed($user, $apprentice);

        if (! $canViewProfile && ! $hasTraining && ! $canJourney) {
            return null;
        }

        $memoKey = $user->id.':'.$user->role.':'.$apprentice->id.':'.($activeTab ?? $request->route()?->getName() ?? '');
        if (array_key_exists($memoKey, self::$memo)) {
            return self::$memo[$memoKey];
        }

        $apprentice->loadMissing(['tutor:id,name', 'employerRecord:id,name,reference,active', 'programmeRecord:id,name,standard_code,version,active', 'groupRecord:id,name', 'mentor:id,name']);

        $computeMetrics = function () use ($apprentice, $hasTraining): array {
            $brag = $hasTraining ? BragAssessmentService::forApprentice($apprentice) : null;
            $attendancePct = null;
            $otjHeadline = null;
            $currentBlockLabel = null;
            $openActionsCount = null;

            if ($hasTraining) {
                $todayStr = today(config('app.timezone'))->toDateString();
                $ledger = AttendanceLedger::forIds([$apprentice->id], false);
                $attRows = array_values(array_filter(
                    $ledger[$apprentice->id]['rows'] ?? [],
                    fn (array $r): bool => ($r['date'] ?? '') <= $todayStr
                ));
                $attendancePct = AttendanceMath::report($attRows)['percent'];
                $otjHeadline = OtjPosition::headline(OtjPosition::forApprentice($apprentice));

                $openActionsCount = SmartAction::where('apprentice_id', $apprentice->id)
                    ->get()
                    ->reject(fn (SmartAction $s): bool => in_array($s->currentStatus(), ['Completed', 'Closed'], true))
                    ->count();
            }

            $blocks = ApprenticeExperience::blocks($apprentice);
            $trainingBlocks = collect($blocks)->filter(fn (array $b): bool => (int) ($b['block'] ?? 0) >= 1 && (int) ($b['block'] ?? 0) <= 10);
            if ($trainingBlocks->contains(fn (array $b): bool => (int) ($b['allocated'] ?? 0) > 0)) {
                $currentBlock = $trainingBlocks
                    ->first(fn (array $b): bool => ! ($b['complete'] ?? false) && (int) ($b['allocated'] ?? 0) > 0)
                    ?? $trainingBlocks
                        ->first(fn (array $b): bool => ! ($b['complete'] ?? false) && (bool) ($b['released'] ?? false));
                if ($currentBlock) {
                    $currentBlockLabel = BlockTitleResolver::format($apprentice, (int) $currentBlock['block']);
                } elseif ($trainingBlocks->every(fn (array $b): bool => (bool) ($b['complete'] ?? false))) {
                    $currentBlockLabel = 'Gateway preparation';
                }
            }

            return [$brag, $attendancePct, $otjHeadline, $currentBlockLabel, $openActionsCount];
        };

        [$brag, $attendancePct, $otjHeadline, $currentBlockLabel, $openActionsCount] = ReportRead85::ids() !== null
            ? $computeMetrics()
            : ReportRead85::run(collect([$apprentice]), $computeMetrics);

        $dueSummary = SignedReviews::dueDateSummary($apprentice);
        $nextReviewLabel = $dueSummary['short_display'] ?? 'Check review history';

        $completedPdfUrl = self::latestCompletedReviewPdfUrl($user, $apprentice);

        $activeKey = $activeTab ?? self::detectActiveTab($request);
        $listOrigin = ApprenticeList::origin($request);

        $canProgress = in_array($user->role, ['admin', 'ceo', 'tutor', 'apprentice', 'employer', 'mentor'], true)
            || StaffDuties::has($user, 'mentor')
            || ($user->role === 'manager' && CentreManagerAccess::workspace($user));

        $canReviews = ReviewReminders::allowed($user) || in_array($user->role, ['apprentice', 'employer'], true);
        $reviewsHref = ReviewReminders::allowed($user)
            ? route('reviews.history', $apprentice)
            : (in_array($user->role, ['apprentice', 'employer'], true) ? route('electronic-reviews.index') : null);

        $shortcuts = [];
        if ($canViewProfile) {
            $shortcuts[] = ['key' => 'profile', 'label' => 'Profile', 'href' => route('apprentices.show', ['apprentice' => $apprentice] + $listOrigin), 'current' => $activeKey === 'profile'];
        }
        if ($canJourney) {
            $shortcuts[] = ['key' => 'journey', 'label' => 'Journey', 'href' => route('journey.show', $apprentice), 'current' => $activeKey === 'journey'];
        }
        if ($canProgress) {
            $shortcuts[] = ['key' => 'progress', 'label' => 'Progress', 'href' => route('progress66.index', ['apprentice' => $apprentice->id, 'from_record' => 1] + $listOrigin), 'current' => $activeKey === 'progress'];
        }
        if ($hasTraining) {
            $shortcuts[] = ['key' => 'attendance', 'label' => 'Attendance', 'href' => route('attendance.apprentice', $apprentice), 'current' => $activeKey === 'attendance'];
            $shortcuts[] = ['key' => 'tasks', 'label' => 'Tasks', 'href' => route('learning.index', $apprentice), 'current' => $activeKey === 'tasks'];
        }
        if ($canReviews && $reviewsHref) {
            $shortcuts[] = ['key' => 'reviews', 'label' => 'Reviews', 'href' => $reviewsHref, 'current' => $activeKey === 'reviews'];
        }
        if ($hasTraining) {
            $shortcuts[] = ['key' => 'actions', 'label' => 'Actions', 'href' => route('actions.index', $apprentice), 'current' => $activeKey === 'actions'];
        }
        if ($canViewProfile || $hasTraining) {
            $shortcuts[] = ['key' => 'training_plan', 'label' => 'Training Plan', 'href' => route('delivery.show', $apprentice), 'current' => $activeKey === 'training_plan'];
        }

        $switcher = [];
        if ($user->role !== 'apprentice' && Gate::forUser($user)->allows('viewAny', Apprentice::class)) {
            $candidates = Apprentice::visibleTo($user)
                ->whereNotIn('id', ProgrammeOutcome::closed()->select('apprentice_id'))
                ->orderBy('last_name')->orderBy('first_name')
                ->limit(30)
                ->get(['id', 'reference', 'first_name', 'last_name', 'tutor_id', 'employer_id', 'tutor_group_id', 'user_id']);
            foreach ($candidates as $candidate) {
                if ((int) $candidate->id === (int) $apprentice->id) {
                    continue;
                }
                if (! Gate::forUser($user)->allows('view', $candidate)) {
                    continue;
                }
                $switcher[] = [
                    'id' => $candidate->id,
                    'label' => $candidate->first_name.' '.$candidate->last_name.' ('.$candidate->reference.')',
                    'href' => self::tabUrlFor($user, $candidate, $activeKey, $listOrigin),
                ];
            }
        }

        return self::$memo[$memoKey] = [
            'apprentice' => $apprentice,
            'brag' => $brag,
            'attendance_pct' => $attendancePct,
            'otj_headline' => $otjHeadline,
            'current_block' => $currentBlockLabel ?? 'Not yet allocated',
            'next_review' => $nextReviewLabel,
            'open_actions_count' => $openActionsCount,
            'employer_label' => $apprentice->employerLabel() ?? 'Not recorded',
            'tutor_label' => $apprentice->tutor?->name ?? 'Not assigned',
            'completed_pdf_url' => $completedPdfUrl,
            'shortcuts' => $shortcuts,
            'switcher' => $switcher,
            'active_key' => $activeKey,
        ];
    }

    public static function latestCompletedReviewPdfUrl(User $user, Apprentice $apprentice): ?string
    {
        $packet = ElectronicReviewPacket::where('apprentice_id', $apprentice->id)
            ->where('state', 'Checked')
            ->orderByDesc('updated_at')
            ->first();
        if ($packet && ElectronicReviews::visible($user, $packet)) {
            return route('electronic-reviews.pdf', $packet);
        }

        $signed = SignedReviewRecord::where('apprentice_id', $apprentice->id)
            ->whereNotNull('checked_at')
            ->whereNull('withdrawn_at')
            ->orderByDesc('meeting_date')
            ->orderByDesc('id')
            ->first();
        if ($signed && SignedReviews::allowed($user, $apprentice) && SignedReviews::intact($signed)) {
            return route('reviews.signed.download', $signed);
        }

        return null;
    }

    private static function detectActiveTab(Request $request): string
    {
        return match (true) {
            $request->routeIs('apprentices.show') => 'profile',
            $request->routeIs('journey.*') => 'journey',
            $request->routeIs('progress66.*') => 'progress',
            $request->routeIs('attendance.apprentice', 'otj.*') => 'attendance',
            $request->routeIs('learning.*', 'tasks.*') => 'tasks',
            $request->routeIs('reviews.*', 'electronic-reviews.*', 'review-appointments.*') => 'reviews',
            $request->routeIs('actions.*') => 'actions',
            $request->routeIs('delivery.*', 'plans.*') => 'training_plan',
            default => '',
        };
    }

    /**
     * @param  array<string, mixed>  $listOrigin
     */
    private static function tabUrlFor(User $user, Apprentice $target, string $activeKey, array $listOrigin): string
    {
        $hasTraining = LearningAccess::training($user, $target);

        return match ($activeKey) {
            'journey' => JourneyOverview::allowed($user, $target) ? route('journey.show', $target) : route('apprentices.show', $target),
            'progress' => route('progress66.index', ['apprentice' => $target->id, 'from_record' => 1] + $listOrigin),
            'attendance' => $hasTraining ? route('attendance.apprentice', $target) : route('apprentices.show', $target),
            'tasks' => $hasTraining ? route('learning.index', $target) : route('apprentices.show', $target),
            'reviews' => ReviewReminders::allowed($user) ? route('reviews.history', $target) : route('apprentices.show', $target),
            'actions' => $hasTraining ? route('actions.index', $target) : route('apprentices.show', $target),
            'training_plan' => route('delivery.show', $target),
            default => route('apprentices.show', ['apprentice' => $target] + $listOrigin),
        };
    }
}
