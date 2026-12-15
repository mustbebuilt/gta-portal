<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\ApprenticeBragRecognition;
use App\Models\ApprenticeStretchAssignment;
use App\Models\LearningTask;
use App\Models\ProgrammeOutcome;
use App\Models\Qualification;
use App\Models\ReviewAppointment;
use App\Models\RolScore;
use App\Models\SmartAction;
use App\Models\TrainingSession;
use App\Models\TrainingTopic;
use App\Models\User;
use App\Models\WeeklyApprenticeSummary;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MondayApprenticeSummaryService
{
    public static function recordRefreshCompleted(?CarbonInterface $forDate = null, string $source = 'rol_weekly'): void
    {
        if (! Schema::hasTable('weekly_refresh_heartbeats')) {
            return;
        }

        $uk = UkWorkingCalendar::toUk($forDate ?? now());
        $monday = $uk->startOfWeek(CarbonInterface::MONDAY)->toDateString();

        DB::table('weekly_refresh_heartbeats')->updateOrInsert(
            ['week_commencing' => $monday],
            [
                'completed_at' => now(),
                'source' => $source,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );
    }

    public static function targetSendDateForWeek(CarbonInterface|string $weekMonday): CarbonImmutable
    {
        return UkWorkingCalendar::nextWorkingDay($weekMonday);
    }

    public static function refreshCompletedForWeek(CarbonInterface|string $weekMonday): bool
    {
        $monday = UkWorkingCalendar::toUk($weekMonday)->startOfWeek(CarbonInterface::MONDAY)->startOfDay();
        if (Schema::hasTable('weekly_refresh_heartbeats')
            && DB::table('weekly_refresh_heartbeats')->where('week_commencing', $monday->toDateString())->exists()) {
            return true;
        }

        return Schema::hasTable('rol_scores')
            && RolScore::where('calculated_at', '>=', $monday->utc())->exists();
    }

    /**
     * Run the Monday 09:30 UK personalised apprentice summary (or bank-holiday next working day).
     *
     * @return array{status: string, target_date: string, sent: int, skipped_break: int, skipped_ended: int, skipped_empty: int, already_recorded: int}
     */
    public static function run(?CarbonInterface $at = null, bool $requireRefresh = true): array
    {
        $now = UkWorkingCalendar::toUk($at ?? now());
        $weekMonday = $now->startOfWeek(CarbonInterface::MONDAY)->startOfDay();
        $targetDate = self::targetSendDateForWeek($weekMonday);
        $baseStats = [
            'target_date' => $targetDate->toDateString(),
            'sent' => 0,
            'skipped_break' => 0,
            'skipped_ended' => 0,
            'skipped_empty' => 0,
            'already_recorded' => 0,
        ];

        if ($now->toDateString() !== $targetDate->toDateString()) {
            return ['status' => 'deferred_not_target_working_day'] + $baseStats;
        }

        if ($now->hour >= 16) {
            self::alertAdmins(
                'stale_run_'.$weekMonday->toDateString(),
                $weekMonday->toDateString(),
                'Weekly apprentice summary deferred (ran past UK dispatch window)',
                'Scheduled summary ran after 16:00 UK time and was deferred to avoid stale alerts.'
            );

            return ['status' => 'deferred_stale_window'] + $baseStats;
        }

        if ($requireRefresh && ! self::refreshCompletedForWeek($weekMonday)) {
            self::alertAdmins(
                'refresh_delayed_'.$weekMonday->toDateString(),
                $weekMonday->toDateString(),
                'Weekly apprentice summary deferred (09:00 refresh pending)',
                'The 09:00 Monday refresh heartbeat was not recorded yet; summary dispatch has been paused.'
            );

            return ['status' => 'deferred_refresh_pending'] + $baseStats;
        }

        $stats = ['status' => 'completed'] + $baseStats;

        $apprentices = Apprentice::with(['tutor', 'groupRecord', 'programmeRecord'])
            ->whereNotNull('user_id')
            ->orderBy('id')
            ->get();

        foreach ($apprentices as $apprentice) {
            $user = User::find($apprentice->user_id);
            if (! $user || ! $user->active || $user->role !== 'apprentice' || AccountLifecycle::blocked($user)) {
                continue;
            }

            $outcomeStatus = self::latestOutcomeStatus($apprentice->id);
            if (BreakInLearningService::isOnActiveBreak($apprentice) || $outcomeStatus === 'Break in learning') {
                $stats['skipped_break']++;

                continue;
            }
            if (LifecycleCommunicationEvents::isRoutineSuspended($apprentice) || in_array($outcomeStatus, ['Completed', 'Withdrawn', 'Transferred'], true)) {
                $stats['skipped_ended']++;

                continue;
            }

            $payload = self::buildPayloadForApprentice($apprentice, $now);
            if (! $payload['has_useful_content']) {
                $stats['skipped_empty']++;

                continue;
            }

            $summaryKey = hash('sha256', 'monday_summary|'.$apprentice->id.'|'.$weekMonday->toDateString());
            $existing = WeeklyApprenticeSummary::where('apprentice_id', $apprentice->id)
                ->whereDate('week_commencing', $weekMonday->toDateString())
                ->first();

            if ($existing) {
                $stats['already_recorded']++;

                continue;
            }

            $subject = 'Your week at GTA – '.$now->format('j F Y');

            $summary = WeeklyApprenticeSummary::create([
                'apprentice_id' => $apprentice->id,
                'user_id' => $user->id,
                'week_commencing' => $weekMonday->toDateString(),
                'send_date' => $targetDate->toDateString(),
                'summary_key' => $summaryKey,
                'status' => 'prepared',
                'subject' => $subject,
                'payload' => $payload,
                'sent_at' => now(),
            ]);

            $lines = self::emailLinesFor($payload);
            $delivery = CommunicationDispatcher::queue(
                'CN-08',
                'monday_summary',
                'weekly_apprentice_summary',
                $summary->id,
                1,
                $user,
                'weekly_digest',
                'email',
                [
                    'subject' => $subject,
                    'action_url' => route('my-week.show', ['summary' => $summary->id]),
                    'payload' => [
                        'recipient_first_name' => $apprentice->first_name ?: (strtok(trim($user->name), ' ') ?: 'there'),
                        'lines' => $lines,
                        'action_label' => 'Open my GTA Portal',
                    ],
                ]
            );

            CommunicationDispatcher::dispatch($delivery, function () use ($apprentice, $user): bool {
                $status = self::latestOutcomeStatus($apprentice->id);

                return $user->fresh()->active && ! in_array($status, ['Break in learning', 'Completed', 'Withdrawn', 'Transferred'], true);
            });

            if ($payload['otj']['shortfall_alert']) {
                LifecycleCommunicationEvents::evaluateOtjShortfall(
                    $apprentice,
                    (float) ($payload['otj']['recorded_hours'] ?? 0),
                    (float) ($payload['otj']['expected_hours'] ?? 0)
                );
            }

            $stats['sent']++;
        }

        return $stats;
    }

    /**
     * Build apprentice-safe Monday summary payload. Strictly excludes SupportConcern notes & RolScore figures.
     *
     * @return array<string, mixed>
     */
    public static function buildPayloadForApprentice(Apprentice $apprentice, CarbonImmutable $now): array
    {
        $fromDate = $now->toDateString();
        $toDate = $now->addDays(6)->toDateString();

        $sessions = TrainingSession::where('state', '!=', 'Cancelled')
            ->whereDate('session_date', '>=', $fromDate)
            ->whereDate('session_date', '<=', $toDate)
            ->where(fn ($q) => $q->whereJsonContains('members', $apprentice->id)->orWhereJsonContains('members', (string) $apprentice->id))
            ->orderBy('session_date')
            ->orderBy('start_time')
            ->get()
            ->map(fn ($s) => [
                'id' => $s->id,
                'date' => $s->session_date->format('D j M Y'),
                'time' => substr((string) $s->start_time, 0, 5).'–'.substr((string) $s->end_time, 0, 5),
                'title' => $s->name,
                'centre' => $apprentice->groupLabel() ?: 'GTA Centre',
                'tutor' => $apprentice->tutor?->name ?? 'Assigned Tutor',
            ])->values()->all();

        $approvedPlan = DeliveryPlan::approved($apprentice);
        $blockTitle = CohortInsights::stage($approvedPlan, $now->toDateString());

        $ledger = AttendanceLedger::reportPeriod([$apprentice->id], $now->subDays(28)->toDateString(), $now->toDateString());
        $attRows = $ledger[$apprentice->id]['rows'] ?? [];
        $attStats = $ledger === null ? null : AttendanceMath::report($attRows);
        $attendanceDisplay = isset($attStats['percent']) ? number_format((float) $attStats['percent'], 1).'%' : 'Being updated';

        $position = OtjPosition::forApprentice($apprentice);
        $headline = OtjPosition::headline($position);
        $recordedOtj = $headline['recorded_hours'];
        $expectedOtj = $headline['expected_hours'];
        $shortfallAlert = false;
        if ($recordedOtj !== null && $expectedOtj !== null && $expectedOtj > 0 && $recordedOtj < $expectedOtj) {
            $gapPct = (($expectedOtj - $recordedOtj) / $expectedOtj) * 100;
            $shortfallAlert = round($gapPct, 2) >= 10.0;
        }

        $allTasks = LearningTask::where('apprentice_id', $apprentice->id)
            ->where(fn ($q) => $q->whereNull('template_kind')->orWhere('template_kind', '!=', 'source-pending'))
            ->get();
        $releaseStates = BlockRelease::states($allTasks->filter(fn ($t) => $t->editable()));

        $releasedOpenTasks = $allTasks->filter(fn ($t) => $t->editable() && ($releaseStates[$t->id]['released'] ?? false))
            ->sortBy('due_date')
            ->take(10)
            ->map(fn ($t) => [
                'id' => $t->id,
                'reference' => $t->reference,
                'title' => $t->title,
                'block' => 'Block '.$t->block,
                'status' => $t->status,
                'due_date' => $t->due_date?->format('j M Y') ?? 'Being updated',
            ])->values()->all();

        $recentFeedback = $allTasks->filter(fn ($t) => in_array($t->status, ['Approved', 'Referred'], true) && $t->updated_at && $t->updated_at->gte($now->subDays(7)))
            ->map(fn ($t) => [
                'id' => $t->id,
                'title' => $t->title,
                'status' => $t->status,
                'due_date' => $t->resit_date?->format('j M Y') ?? $t->due_date?->format('j M Y'),
            ])->values()->all();

        $actions = SmartAction::where('apprentice_id', $apprentice->id)
            ->whereIn('status', ['To do', 'In progress'])
            ->orderBy('due_date')
            ->limit(10)
            ->get()
            ->map(fn ($a) => [
                'id' => $a->id,
                'number' => $a->action_number,
                'title' => $a->title,
                'owner' => $a->owner,
                'due_date' => $a->due_date?->format('j M Y') ?? 'Agreed with Tutor',
            ])->values()->all();

        $appointments = ReviewAppointment::where('apprentice_id', $apprentice->id)
            ->where('state', 'Published')
            ->where('starts_at', '>=', $now->startOfDay()->utc())
            ->where('starts_at', '<=', $now->addDays(14)->endOfDay()->utc())
            ->orderBy('starts_at')
            ->get()
            ->map(fn ($ap) => [
                'id' => $ap->id,
                'date' => UkWorkingCalendar::toUk($ap->starts_at)->format('D j M Y H:i'),
                'location' => $ap->publication['location'] ?? 'Review venue / link in portal',
            ])->values()->all();

        $fsUpdates = Qualification::where('apprentice_id', $apprentice->id)
            ->whereNotIn('status', ['Achieved', 'Already held', 'Exemption confirmed'])
            ->get(['id', 'subject', 'title', 'status', 'start_date'])
            ->map(fn ($q) => ['subject' => $q->subject, 'title' => $q->title, 'status' => $q->status])
            ->values()->all();

        $recognitions = Schema::hasTable('apprentice_brag_recognitions')
            ? ApprenticeBragRecognition::where('apprentice_id', $apprentice->id)
                ->where('brag', 'Blue')
                ->where('is_current', true)
                ->where('created_at', '>=', $now->subDays(7)->utc())
                ->get(['id', 'effective_date', 'exceeded_standard'])
                ->map(fn ($r) => ['title' => 'Blue recognition', 'detail' => $r->exceeded_standard])
                ->values()->all()
            : [];

        $stretchOffers = Schema::hasTable('apprentice_stretch_assignments')
            ? ApprenticeStretchAssignment::where('apprentice_id', $apprentice->id)
                ->whereIn('status', ['Offered', 'Accepted'])
                ->get(['id', 'status', 'due_date'])
                ->map(fn ($st) => ['status' => $st->status, 'due_date' => $st->due_date])
                ->values()->all()
            : [];

        $brag = BragAssessmentService::forApprentice($apprentice);

        $hasUsefulContent = $sessions !== []
            || $releasedOpenTasks !== []
            || $recentFeedback !== []
            || $actions !== []
            || $appointments !== []
            || $recognitions !== []
            || $stretchOffers !== []
            || $shortfallAlert;

        return [
            'week_label' => $now->format('j F Y'),
            'tutor_name' => $apprentice->tutor?->name ?? 'your GTA Tutor',
            'block_title' => $blockTitle,
            'sessions' => $sessions,
            'attendance_display' => $attendanceDisplay,
            'otj' => [
                'recorded_hours' => $recordedOtj,
                'expected_hours' => $expectedOtj,
                'target_hours' => $headline['target_hours'],
                'display' => $recordedOtj === null ? 'Being updated' : number_format((float) $recordedOtj, 1).'h recorded',
                'shortfall_alert' => $shortfallAlert,
            ],
            'released_tasks' => $releasedOpenTasks,
            'recent_feedback' => $recentFeedback,
            'smart_actions' => $actions,
            'appointments' => $appointments,
            'functional_skills' => $fsUpdates,
            'recognitions' => $recognitions,
            'stretch_offers' => $stretchOffers,
            'brag_summary' => [
                'rating' => $brag['rating'] ?? 'Being updated',
                'note' => self::encouragingBragCopy($brag['rating'] ?? 'Grey'),
            ],
            'has_useful_content' => $hasUsefulContent,
        ];
    }

    /** @return list<string> */
    private static function emailLinesFor(array $payload): array
    {
        $lines = [];
        if ($payload['sessions'] !== []) {
            $first = $payload['sessions'][0];
            $lines[] = 'Next training session: '.$first['date'].' at '.$first['time'].' ('.$first['centre'].', Tutor: '.$first['tutor'].').';
        }
        if ($payload['released_tasks'] !== []) {
            $lines[] = count($payload['released_tasks']).' released task(s) in '.$payload['block_title'].' (first due '.$payload['released_tasks'][0]['due_date'].').';
        }
        if ($payload['recent_feedback'] !== []) {
            $lines[] = count($payload['recent_feedback']).' item(s) of new marking feedback ready to read.';
        }
        if ($payload['smart_actions'] !== []) {
            $lines[] = count($payload['smart_actions']).' SMART priority action(s) open.';
        }
        if ($payload['appointments'] !== []) {
            $lines[] = 'Upcoming progress review appointment: '.$payload['appointments'][0]['date'].'.';
        }
        if ($payload['otj']['shortfall_alert']) {
            $lines[] = 'Off-the-job training check: your confirmed hours are currently 10% or more behind the expected plan pace — discuss catch-up steps with '.$payload['tutor_name'].'.';
        }
        $lines[] = 'Attendance (last 28 days): '.$payload['attendance_display'].' · Progress indicator: '.$payload['brag_summary']['rating'].' ('.$payload['brag_summary']['note'].').';

        return $lines;
    }

    private static function encouragingBragCopy(string $brag): string
    {
        return match ($brag) {
            'Blue' => 'Exceeding expectations — keep up the strong work.',
            'Green' => 'On track against your current stage expectations.',
            'Amber' => 'Some actions need attention soon — agree next steps with your Tutor.',
            'Red' => 'Immediate focus needed with your Tutor to get back on track.',
            default => 'Progress measures are being updated.',
        };
    }

    private static function latestOutcomeStatus(int $apprenticeId): string
    {
        $latest = ProgrammeOutcome::where('apprentice_id', $apprenticeId)->orderByDesc('id')->first();

        return (string) ($latest?->context['status'] ?? 'Active');
    }

    private static function alertAdmins(string $stage, string $weekMonday, string $subject, string $body): void
    {
        $admins = CommunicationDispatcher::selectStaffRecipients(
            User::where('active', true)->whereIn('role', ['admin', 'ceo'])->orderBy('id')->get()
        );
        foreach ($admins as $admin) {
            $delivery = CommunicationDispatcher::queue(
                'CN-08',
                'monday_summary',
                'weekly_refresh_heartbeat',
                crc32($weekMonday),
                1,
                $admin,
                $stage.'_admin_'.$admin->id,
                'portal',
                [
                    'subject' => $subject,
                    'action_url' => route('home.index', [], false),
                    'payload' => ['lines' => [$body]],
                ]
            );
            CommunicationDispatcher::dispatch($delivery);
        }
    }
}
