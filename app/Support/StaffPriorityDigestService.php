<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\DailyPriorityDigest;
use App\Models\ElectronicReviewPacket;
use App\Models\LearningTask;
use App\Models\SmartAction;
use App\Models\TrainingSession;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class StaffPriorityDigestService
{
    /**
     * Send at most one combined daily priorities email + linked portal snapshot per active staff member
     * on UK working days at 09:00, deduplicating across overlapping StaffDuties and cover assignments (CN-09).
     *
     * @return array{status: string, date: string, sent: int, skipped_empty: int, already_sent: int}
     */
    public static function run(?CarbonInterface $at = null): array
    {
        $now = UkWorkingCalendar::toUk($at ?? now());
        $targetDate = $now->toDateString();
        $base = ['date' => $targetDate, 'sent' => 0, 'skipped_empty' => 0, 'already_sent' => 0];

        if (! UkWorkingCalendar::isWorkingDay($now)) {
            return ['status' => 'skipped_non_working_day'] + $base;
        }

        if ($now->hour >= 16) {
            return ['status' => 'deferred_stale_window'] + $base;
        }

        $roles = array_values(array_unique(array_merge(
            DirectoryCatalog::MANAGED_STAFF_ROLES,
            ['admin', 'ceo', 'manager']
        )));

        $staffUsers = User::where('active', true)
            ->whereIn('role', $roles)
            ->orderBy('id')
            ->get();

        $stats = ['status' => 'completed'] + $base;

        foreach ($staffUsers as $user) {
            if (AccountLifecycle::blocked($user)) {
                continue;
            }

            $items = self::itemsForStaff($user, $now);
            if ($items === []) {
                $stats['skipped_empty']++;

                continue;
            }

            $key = hash('sha256', "staff_priorities:{$user->id}:{$targetDate}");
            $already = DailyPriorityDigest::where('notification_key', $key)->exists();
            if ($already) {
                $stats['already_sent']++;

                continue;
            }

            DB::transaction(function () use ($user, $targetDate, $key, $items): void {
                DailyPriorityDigest::create([
                    'user_id' => $user->id,
                    'digest_date' => $targetDate,
                    'notification_key' => $key,
                    'channel' => 'portal',
                    'item_count' => count($items),
                    'items' => $items,
                    'sent_at' => now(),
                ]);
            });

            $lines = array_map(fn ($item) => $item['label'], $items);
            $delivery = CommunicationDispatcher::queue(
                'CN-09',
                'staff_priorities',
                'daily_priority_digest',
                $user->id,
                1,
                $user,
                'weekday_'.$targetDate,
                'email',
                [
                    'subject' => 'Today’s GTA staff priorities – '.$now->format('j F Y'),
                    'action_url' => route('staff-priorities.show'),
                    'payload' => [
                        'recipient_first_name' => strtok(trim((string) $user->name), ' ') ?: 'Colleague',
                        'lines' => $lines,
                        'action_label' => 'Open your priorities',
                    ],
                ]
            );

            CommunicationDispatcher::dispatch($delivery, fn () => $user->fresh()->active);
            $stats['sent']++;
        }

        return $stats;
    }

    /**
     * Collect deduplicated priorities across primary role, extra StaffDuties, cover sessions, and review roles.
     *
     * @return list<array{kind: string, label: string, count: int, url: string}>
     */
    public static function itemsForStaff(User $user, ?CarbonInterface $now = null): array
    {
        $ukNow = UkWorkingCalendar::toUk($now ?? now());
        $duties = StaffDuties::summaryFor($user);
        $items = [];

        if (MarkingReminders::allowed($user)) {
            $awaitingTasks = MarkingReminders::query($user)
                ->select(['learning_tasks.id', 'learning_tasks.status', 'learning_tasks.submitted_at', 'learning_tasks.submissions', 'learning_tasks.resit_date'])
                ->get();
            $awaiting = $awaitingTasks->count();
            $overdueMarking = $awaitingTasks->filter(fn (LearningTask $task) => MarkingSla::isLate($task, $ukNow))->count();
            if ($awaiting > 0) {
                $items[] = [
                    'kind' => 'marking',
                    'label' => $awaiting.' task submission(s) awaiting marking ('.$overdueMarking.' overdue — 5wd initial / 3wd resubmission)',
                    'count' => $awaiting,
                    'url' => route('marking.index', [], false),
                ];
            }
        }

        // Ended registers with missing attendance marks (never alerts the apprentice).
        $endedSessions = TrainingSession::with('marks')
            ->where('state', '!=', 'Cancelled')
            ->whereDate('session_date', '<=', $ukNow->toDateString())
            ->where(function ($q) use ($user): void {
                $q->where('cover_tutor_id', $user->id)
                    ->orWhereHas('group', fn ($g) => $g->where('tutor_id', $user->id));
            })
            ->get();

        $incompleteCount = 0;
        $escalatedRegisterCount = 0;
        foreach ($endedSessions as $session) {
            if (! $session->ended()) {
                continue;
            }
            $members = array_unique(array_map('intval', is_array($session->members) ? $session->members : []));
            $markedCount = $session->marks->filter(fn ($m) => filled($m->code))->count();
            if ($members !== [] && $markedCount < count($members)) {
                $incompleteCount++;
                if (UkWorkingCalendar::workingDaysBetween($session->session_date, $ukNow) >= 1) {
                    $escalatedRegisterCount++;
                }
            }
        }
        if ($incompleteCount > 0) {
            $items[] = [
                'kind' => 'incomplete_registers',
                'label' => $incompleteCount.' ended session(s) missing attendance marks ('.$escalatedRegisterCount.' overdue)',
                'count' => $incompleteCount,
                'url' => route('attendance.index', [], false),
            ];
        }

        // Review signatures waiting on this staff member (or prepared/lead).
        $pendingSign = ElectronicReviewPacket::where('state', 'Released')
            ->whereHas('signers', fn ($q) => $q->where('user_id', $user->id)->where('state', 'Pending'))
            ->count();
        if ($pendingSign > 0) {
            $items[] = [
                'kind' => 'review_signing',
                'label' => $pendingSign.' released progress review(s) awaiting signature',
                'count' => $pendingSign,
                'url' => route('electronic-reviews.index', [], false),
            ];
        }

        // Mentor workplace verification tasks (if mentor role or StaffDuty mentor flag).
        $isMentor = $user->role === 'mentor' || in_array('Learning & Progress Mentor', $duties['additional'] ?? [], true);
        if ($isMentor) {
            $mentorTasks = LearningTask::whereHas('apprentice', fn ($q) => $q->where('mentor_id', $user->id))
                ->where('status', 'Awaiting marking')
                ->count();
            if ($mentorTasks > 0) {
                $items[] = [
                    'kind' => 'workplace_check',
                    'label' => $mentorTasks.' workplace job card item(s) for mentor review',
                    'count' => $mentorTasks,
                    'url' => route('attention.index', [], false),
                ];
            }
        }

        // Open overdue SMART actions for Tutor/Admin scope.
        if (in_array($user->role, ['admin', 'ceo', 'tutor'], true)) {
            $overdueActions = SmartAction::whereHas('apprentice', fn ($q) => $user->role === 'tutor' ? $q->where('tutor_id', $user->id) : $q)
                ->whereIn('status', ['To do', 'In progress'])
                ->whereDate('due_date', '<', $ukNow->toDateString())
                ->count();
            if ($overdueActions > 0) {
                $items[] = [
                    'kind' => 'smart_actions',
                    'label' => $overdueActions.' overdue SMART priority action(s)',
                    'count' => $overdueActions,
                    'url' => route('action-plans.index', [], false),
                ];
            }
        }

        return $items;
    }
}
