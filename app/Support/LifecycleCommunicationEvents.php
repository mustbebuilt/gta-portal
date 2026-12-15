<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\CommunicationDelivery;
use App\Models\EmployerApprenticeGrant;
use App\Models\LearningTask;
use App\Models\PostCompletionAccess;
use App\Models\ProgrammeOutcome;
use App\Models\SmartAction;
use App\Models\SupportConcern;
use App\Models\TrainingSession;
use App\Models\User;
use Carbon\CarbonInterface;

use Illuminate\Support\Facades\Schema;

/**
 * Unified Patch 08.2 lifecycle event dispatcher for CN-05..07, CN-11, CN-15..28, CN-30, CN-32..35.
 * Every notification uses CommunicationDispatcher with workflow='lifecycle_events' and idempotent send_key.
 */
class LifecycleCommunicationEvents
{
    public static function isRoutineSuspended(Apprentice $apprentice): bool
    {
        if (BreakInLearningService::isOnActiveBreak($apprentice)) {
            return true;
        }

        if (Schema::hasTable('post_completion_access')
            && PostCompletionAccess::where('apprentice_id', $apprentice->id)->exists()) {
            return true;
        }

        $outcome = ProgrammeOutcome::where('apprentice_id', $apprentice->id)->first();

        return in_array($outcome?->context['status'] ?? null, ['Break in learning', 'Completed', 'Withdrawn', 'Transferred'], true);
    }

    /** @return list<User> */
    public static function authorisedEmployerUsers(Apprentice $apprentice): array
    {
        $grants = EmployerApprenticeGrant::where('apprentice_id', $apprentice->id)
            ->where('active', true)
            ->orderBy('id')
            ->get();

        $users = [];
        foreach ($grants as $grant) {
            if (! EmployerActions::valid($grant, $apprentice)) {
                continue;
            }
            $u = User::find($grant->user_id);
            if ($u && $u->active) {
                $users[$u->id] = $u;
            }
        }

        return array_values($users);
    }

    /** CN-05: First training day (Both; separate apprentice & employer, 2-working-day reminder if booked earlier, Tutor alert on missing info). */
    public static function notifyFirstTrainingDay(
        Apprentice $apprentice,
        string $trainingDate,
        string $time,
        string $centre,
        array $kitList = [],
        ?CarbonInterface $bookedAt = null,
    ): array {
        $booked = UkWorkingCalendar::toUk($bookedAt ?? now());
        $sessionDay = UkWorkingCalendar::toUk($trainingDate)->startOfDay();
        $workingDaysAhead = UkWorkingCalendar::workingDaysBetween($booked, $sessionDay);
        $missing = trim($centre) === '' || trim($time) === '' || $kitList === [];
        $deliveries = [];

        if ($missing && $apprentice->tutor_id && ($tutor = User::find($apprentice->tutor_id))) {
            $deliveries[] = self::sendBoth('CN-05', 'apprentice', $apprentice->id, 1, $tutor, 'missing_arrangements_'.$trainingDate, [
                'subject' => 'Missing first training day arrangements for '.$apprentice->first_name.' '.$apprentice->last_name,
                'lines' => ['Centre, arrival time, or kit list details are missing for '.$trainingDate.'.'],
                'action_label' => 'Check apprentice profile',
                'action_url' => route('apprentices.show', $apprentice->id),
            ], portalOnly: true);
        }

        $recipients = [];
        if ($apprentice->user_id && ($learner = User::find($apprentice->user_id))) {
            $recipients[] = [$learner, 'Your first training day is '.$trainingDate.' at '.$time.', '.$centre.'. Bring: '.($kitList !== [] ? implode(', ', $kitList) : 'confirmed kit items').'.'];
        }
        foreach (self::authorisedEmployerUsers($apprentice) as $emp) {
            $recipients[] = [$emp, 'Apprentice first training day for '.$apprentice->first_name.' is booked for '.$trainingDate.' at '.$time.', '.$centre.'.'];
        }

        foreach ($recipients as [$user, $line]) {
            foreach (self::sendBoth('CN-05', 'apprentice', $apprentice->id, 1, $user, 'induction_booked_'.$trainingDate, [
                'subject' => 'First training day details – '.$trainingDate,
                'lines' => [$line],
                'action_label' => 'Open my GTA Portal',
                'action_url' => route('home.index'),
            ]) as $d) {
                $deliveries[] = $d;
            }

            if ($workingDaysAhead > 2) {
                foreach (self::sendBoth('CN-05', 'apprentice', $apprentice->id, 1, $user, 'reminder_2wd_'.$trainingDate, [
                    'subject' => 'Reminder: first training day in 2 working days ('.$trainingDate.')',
                    'lines' => [$line],
                    'action_label' => 'Open my GTA Portal',
                    'action_url' => route('home.index'),
                ]) as $d) {
                    $deliveries[] = $d;
                }
            }
        }

        return $deliveries;
    }

    /** CN-06: Training plan ready / materially amended (Portal per version; email ONLY if actionRequired). */
    public static function notifyTrainingPlan(Apprentice $apprentice, int $planVersion, bool $actionRequired = false): array
    {
        $deliveries = [];
        $recipients = array_filter([
            $apprentice->user_id ? User::find($apprentice->user_id) : null,
            ...self::authorisedEmployerUsers($apprentice),
        ]);

        foreach ($recipients as $user) {
            $channels = $actionRequired ? ['portal', 'email'] : ['portal'];
            foreach ($channels as $ch) {
                $d = CommunicationDispatcher::queue(
                    'CN-06',
                    'lifecycle_events',
                    'delivery_plan',
                    $apprentice->id,
                    max(1, $planVersion),
                    $user,
                    $actionRequired ? 'action_required' : 'informational',
                    $ch,
                    [
                        'subject' => 'Training plan update (v'.$planVersion.')',
                        'action_url' => route('home.index'),
                        'payload' => [
                            'recipient_first_name' => strtok(trim((string) $user->name), ' ') ?: 'there',
                            'lines' => ['Your training plan (version '.$planVersion.') is ready. Check training dates, agreed hours, and next steps.'],
                            'action_label' => 'Open my GTA Portal',
                        ],
                    ]
                );
                $deliveries[] = CommunicationDispatcher::dispatch($d);
            }
        }

        return $deliveries;
    }

    /** CN-07: Questionnaires (Summary on release; 1 reminder 3d before required deadline; voluntary forms NEVER chase). */
    public static function notifyQuestionnaire(
        Apprentice $apprentice,
        int $assignmentId,
        string $title,
        bool $voluntary,
        ?string $dueDate = null,
        bool $isThreeDayReminder = false,
        bool $isOverdue = false,
        ?User $owner = null,
    ): array {
        $deliveries = [];
        if ($voluntary && ($isThreeDayReminder || $isOverdue)) {
            return [];
        }

        if ($isOverdue && ! $voluntary && $owner) {
            $deliveries[] = self::sendSingle('CN-07', 'questionnaire_assignment', $assignmentId, 1, $owner, 'overdue_owner', 'portal', [
                'subject' => 'Overdue required questionnaire: '.$title,
                'lines' => [$apprentice->first_name.' '.$apprentice->last_name.' has an overdue required questionnaire ('.$title.').'],
                'action_label' => 'Review questionnaires',
                'action_url' => route('home.index'),
            ]);

            return $deliveries;
        }

        $learner = $apprentice->user_id ? User::find($apprentice->user_id) : null;
        if (! $learner) {
            return [];
        }

        $stage = $isThreeDayReminder ? 'reminder_3d' : 'released';
        $line = $isThreeDayReminder
            ? 'Reminder: required questionnaire "'.$title.'" is due in 3 days ('.$dueDate.').'
            : ($voluntary ? 'Optional questionnaire available: "'.$title.'" (voluntary).' : 'Required questionnaire available: "'.$title.'"'.($dueDate ? ' (due '.$dueDate.').' : '.'));

        $deliveries[] = self::sendSingle('CN-07', 'questionnaire_assignment', $assignmentId, 1, $learner, $stage, 'portal', [
            'subject' => 'Questionnaire: '.$title,
            'lines' => [$line],
            'action_label' => 'Open questionnaire',
            'action_url' => route('home.index'),
        ]);

        return $deliveries;
    }

    /** CN-11: Missing register marks after session end (Tutor portal prompt + cover/manager next working day; 0 apprentice alerts). */
    public static function processIncompleteRegisterPrompts(?CarbonInterface $now = null): array
    {
        $ukNow = UkWorkingCalendar::toUk($now ?? now());
        $sessions = TrainingSession::with(['marks', 'group'])
            ->where('state', '!=', 'Cancelled')
            ->whereDate('session_date', '<=', $ukNow->toDateString())
            ->orderBy('id')
            ->get();

        $deliveries = [];
        foreach ($sessions as $session) {
            if (! $session->ended()) {
                continue;
            }
            $members = array_unique(array_map('intval', is_array($session->members) ? $session->members : []));
            $markedCount = $session->marks->filter(fn ($m) => filled($m->code))->count();
            $missing = max(0, count($members) - $markedCount);
            if ($missing === 0) {
                CommunicationDispatcher::cancelPendingForSource('training_session_missing_mark', $session->id, null, 'marks_completed');

                continue;
            }

            $tutor = $session->group?->tutor_id ? User::find($session->group->tutor_id) : ($session->created_by ? User::find($session->created_by) : null);
            if ($tutor) {
                $deliveries[] = self::sendSingle('CN-11', 'training_session_missing_mark', $session->id, max(1, (int) $session->version), $tutor, 'missing_after_end', 'portal', [
                    'subject' => $session->name.' has '.$missing.' missing attendance mark(s)',
                    'lines' => ['Session "'.$session->name.'" has '.$missing.' missing attendance mark(s). Complete the register or request cover.'],
                    'action_label' => 'Open register',
                    'action_url' => route('attendance.index'),
                ]);
            }

            if (UkWorkingCalendar::workingDaysBetween($session->session_date, $ukNow) >= 1) {
                $escalationUser = ($session->cover_tutor_id ? User::find($session->cover_tutor_id) : null)
                    ?? (CommunicationDispatcher::selectStaffRecipients(
                        User::where('active', true)->whereIn('role', ['manager', 'admin'])->orderBy('id')->get(),
                        single: true
                    )[0] ?? null);
                if ($escalationUser && $escalationUser->id !== $tutor?->id) {
                    $deliveries[] = self::sendSingle('CN-11', 'training_session_missing_mark', $session->id, max(1, (int) $session->version), $escalationUser, 'next_working_day_cover_manager', 'portal', [
                        'subject' => 'Overdue unmarked register: '.$session->name,
                        'lines' => ['Session "'.$session->name.'" still has '.$missing.' missing mark(s) on the next working day.'],
                        'action_label' => 'Review registers',
                        'action_url' => route('attendance.index'),
                    ]);
                }
            }
        }

        return $deliveries;
    }

    /** CN-15: Work released (digest by default; direct email ONLY if due before next digest; missing due date alerts Tutor). */
    public static function notifyWorkReleased(LearningTask $task, string $blockTitle, CarbonInterface $nextDigestAt): array
    {
        $apprentice = $task->apprentice;
        if (! $apprentice || self::isRoutineSuspended($apprentice)) {
            return [];
        }

        $deliveries = [];
        if (! $task->due_date) {
            if ($apprentice->tutor_id && ($tutor = User::find($apprentice->tutor_id))) {
                $deliveries[] = self::sendSingle('CN-15', 'learning_task', $task->id, max(1, (int) $task->version), $tutor, 'missing_due_date', 'portal', [
                    'subject' => 'Task missing due date: '.$task->title,
                    'lines' => ['Released task "'.$task->title.'" is missing a due date. Set one for '.$apprentice->first_name.'.'],
                    'action_label' => 'Open task',
                    'action_url' => route('tasks.show', $task->id),
                ]);
            }

            return $deliveries;
        }

        $learner = $apprentice->user_id ? User::find($apprentice->user_id) : null;
        if (! $learner) {
            return [];
        }

        $earlyDeadline = UkWorkingCalendar::toUk($task->due_date)->lt(UkWorkingCalendar::toUk($nextDigestAt));
        $payload = [
            'subject' => $blockTitle.' is open: '.$task->title,
            'lines' => [$blockTitle.' is open. Start "'.$task->title.'" before '.$task->due_date->format('j F Y').'.'],
            'action_label' => 'Open task',
            'action_url' => route('tasks.show', $task->id),
        ];

        $deliveries[] = self::sendSingle('CN-15', 'learning_task', $task->id, max(1, (int) $task->version), $learner, 'released_summary', 'portal', $payload);
        if ($earlyDeadline) {
            $deliveries[] = self::sendSingle('CN-15', 'learning_task', $task->id, max(1, (int) $task->version), $learner, 'released_early_direct', 'email', $payload);
        }

        return $deliveries;
    }

    /** CN-16: Deadline or overdue (2d before due -> portal; overdue next wd -> email; 3wd overdue -> Tutor; stops on submit/extend). */
    public static function processTaskDeadlinePrompts(LearningTask $task, ?CarbonInterface $now = null): array
    {
        $ukNow = UkWorkingCalendar::toUk($now ?? now());
        $apprentice = $task->apprentice;
        if (! $apprentice || ! $task->due_date || self::isRoutineSuspended($apprentice)) {
            return [];
        }

        if (! $task->editable()) {
            CommunicationDispatcher::cancelPendingForSource('learning_task_deadline', $task->id, null, 'task_no_longer_open');

            return [];
        }

        $learner = $apprentice->user_id ? User::find($apprentice->user_id) : null;
        if (! $learner) {
            return [];
        }

        $deliveries = [];
        $due = UkWorkingCalendar::toUk($task->due_date)->startOfDay();
        $daysUntilDue = (int) round($ukNow->startOfDay()->diffInDays($due, false));
        $dueKey = $task->due_date->toDateString().'_v'.$task->version;

        if ($daysUntilDue === 2) {
            $deliveries[] = self::sendSingle('CN-16', 'learning_task_deadline', $task->id, max(1, (int) $task->version), $learner, 'due_2d_'.$dueKey, 'portal', [
                'subject' => $task->title.' is due '.$task->due_date->format('j F Y'),
                'lines' => ['"'.$task->title.'" is due on '.$task->due_date->format('j F Y').'. Submit your work or ask your Tutor for help.'],
                'action_label' => 'Open task',
                'action_url' => route('tasks.show', $task->id),
            ]);
        }

        if ($ukNow->startOfDay()->gt($due)) {
            $wdOverdue = UkWorkingCalendar::workingDaysBetween($due, $ukNow);
            if ($wdOverdue >= 1) {
                $deliveries[] = self::sendSingle('CN-16', 'learning_task_deadline', $task->id, max(1, (int) $task->version), $learner, 'overdue_1wd_'.$dueKey, 'email', [
                    'subject' => $task->title.' was due '.$task->due_date->format('j F Y'),
                    'lines' => ['"'.$task->title.'" was due on '.$task->due_date->format('j F Y').'. Submit your work or ask your Tutor for help.'],
                    'action_label' => 'Submit work',
                    'action_url' => route('tasks.show', $task->id),
                ]);
            }
            if ($wdOverdue >= 3 && $apprentice->tutor_id && ($tutor = User::find($apprentice->tutor_id))) {
                $deliveries[] = self::sendSingle('CN-16', 'learning_task_deadline', $task->id, max(1, (int) $task->version), $tutor, 'tutor_overdue_3wd_'.$dueKey, 'portal', [
                    'subject' => 'Learner follow-up needed: '.$task->title.' (3+ working days overdue)',
                    'lines' => [$apprentice->first_name.' '.$apprentice->last_name.' has overdue task "'.$task->title.'" (due '.$task->due_date->format('j F Y').').'],
                    'action_label' => 'Open task',
                    'action_url' => route('tasks.show', $task->id),
                ]);
            }
        }

        return $deliveries;
    }

    /** CN-17: Work submitted (1 receipt per attempt; 5wd initial / 3wd resubmission alerts Tutor & Manager ONLY, never apprentice). */
    public static function notifyWorkSubmitted(LearningTask $task, int $attempt = 1): array
    {
        $apprentice = $task->apprentice;
        if (! $apprentice || self::isRoutineSuspended($apprentice)) {
            return [];
        }

        CommunicationDispatcher::cancelPendingForSource('learning_task_deadline', $task->id, null, 'task_submitted');

        $deliveries = [];
        $recipients = [];
        foreach (array_filter([
            $apprentice->user_id ? User::find($apprentice->user_id) : null,
            $apprentice->tutor_id ? User::find($apprentice->tutor_id) : null,
        ]) as $user) {
            $recipients[$user->id] = $user;
        }

        foreach ($recipients as $user) {
            $deliveries[] = self::sendSingle('CN-17', 'learning_task_submission', $task->id, max(1, $attempt), $user, 'submitted_attempt_'.$attempt, 'portal', [
                'subject' => 'Submission received: '.$task->title,
                'lines' => ['We received "'.$task->title.'" (attempt '.$attempt.'). It is now with the Tutor for marking.'],
                'action_label' => 'Open task',
                'action_url' => route('tasks.show', $task->id),
            ]);
        }

        return $deliveries;
    }

    /** CN-17 late marking escalation (staff only: 5 UK working days initial / 3 UK working days resubmission). */
    public static function processLateMarkingPrompts(LearningTask $task, ?CarbonInterface $now = null): array
    {
        $ukNow = UkWorkingCalendar::toUk($now ?? now());
        if (! MarkingSla::isLate($task, $ukNow)) {
            return [];
        }

        $apprentice = $task->apprentice;
        if (! $apprentice || self::isRoutineSuspended($apprentice)) {
            return [];
        }

        $isResub = MarkingSla::isResubmission($task);
        $slaDays = MarkingSla::slaWorkingDays($task);
        $stage = $isResub ? 'late_3wd_resubmission_marking' : 'late_5wd_initial_marking';
        $kindLabel = $isResub ? 'resubmission' : 'initial submission';

        $candidates = array_filter([
            $apprentice->tutor_id ? User::find($apprentice->tutor_id) : null,
            ...CommunicationDispatcher::selectStaffRecipients(
                User::where('active', true)->whereIn('role', ['manager', 'admin'])->orderBy('id')->get(),
                single: true
            ),
        ]);
        $staff = [];
        foreach ($candidates as $recipient) {
            if ($recipient->active && ! AccountLifecycle::blocked($recipient)) {
                $staff[$recipient->id] = $recipient;
            }
        }

        $deliveries = [];
        foreach ($staff as $recipient) {
            $deliveries[] = self::sendSingle('CN-17', 'learning_task_late_marking', $task->id, max(1, (int) $task->version), $recipient, $stage, 'portal', [
                'subject' => 'Marking overdue ('.$slaDays.'+ working days '.$kindLabel.'): '.$task->title,
                'lines' => ['Submission for "'.$task->title.'" has waited '.$slaDays.'+ UK working days ('.$kindLabel.') for marking.'],
                'action_label' => 'Open marking queue',
                'action_url' => route('marking.index'),
            ]);
        }

        return $deliveries;
    }

    /** Sweep all tasks awaiting marking against the 5wd initial / 3wd resubmission SLA (CN-17). */
    public static function processAllLateMarkingPrompts(?CarbonInterface $now = null): array
    {
        $deliveries = [];
        LearningTask::where('status', 'Awaiting marking')
            ->whereNotNull('submitted_at')
            ->orderBy('id')
            ->chunkById(100, function ($tasks) use (&$deliveries, $now): void {
                foreach ($tasks as $task) {
                    foreach (self::processLateMarkingPrompts($task, $now) as $delivery) {
                        $deliveries[] = $delivery;
                    }
                }
            });

        return $deliveries;
    }

    /** CN-18: Marking outcome (Approved -> portal summary; Referred -> immediate portal + email with revised date). */
    public static function notifyMarkingOutcome(LearningTask $task): array
    {
        $apprentice = $task->apprentice;
        $learner = $apprentice?->user_id ? User::find($apprentice->user_id) : null;
        if (! $apprentice || ! $learner || ! in_array($task->status, ['Approved', 'Referred'], true)) {
            return [];
        }

        CommunicationDispatcher::cancelPendingForSource('learning_task_late_marking', $task->id, null, 'task_marked');

        $isReferred = $task->status === 'Referred';
        $revised = $task->resit_date?->format('j F Y') ?? $task->due_date?->format('j F Y') ?? 'as agreed with your Tutor';
        $payload = [
            'subject' => $isReferred ? 'Changes needed: '.$task->title : 'Feedback ready: '.$task->title,
            'lines' => [
                $isReferred
                    ? '"'.$task->title.'" has been marked (Referred). Please make the agreed changes and resubmit by '.$revised.'.'
                    : '"'.$task->title.'" has been approved. Read your Tutor feedback in the portal.',
            ],
            'action_label' => 'Read feedback',
            'action_url' => route('tasks.show', $task->id),
        ];

        return $isReferred
            ? self::sendBoth('CN-18', 'learning_task_outcome', $task->id, max(1, (int) $task->version), $learner, 'referred', $payload)
            : [self::sendSingle('CN-18', 'learning_task_outcome', $task->id, max(1, (int) $task->version), $learner, 'approved_summary', 'portal', $payload)];
    }

    /** CN-19: Workplace check (authorised mentor on pub + day 3 + day 7 Tutor referral; stops on response or authority loss). */
    public static function processWorkplaceVerification(
        LearningTask $task,
        ?User $mentor,
        bool $mentorAuthorised,
        bool $responded,
        int $daysSincePublished = 0,
    ): array {
        if ($responded || ! $mentorAuthorised || ! $mentor || ! $mentor->active) {
            CommunicationDispatcher::cancelPendingForSource('task_workplace_check', $task->id, null, $responded ? 'mentor_responded' : 'mentor_authority_changed');

            return [];
        }

        $apprentice = $task->apprentice;
        if (! $apprentice || self::isRoutineSuspended($apprentice)) {
            return [];
        }

        $deliveries = self::sendBoth('CN-19', 'task_workplace_check', $task->id, max(1, (int) $task->version), $mentor, 'published', [
            'subject' => 'Workplace check needed for '.$apprentice->first_name.' '.$apprentice->last_name,
            'lines' => ['Please check the workplace activity "'.$task->title.'" for '.$apprentice->first_name.'.'],
            'action_label' => 'Record workplace observation',
            'action_url' => route('tasks.show', $task->id),
        ]);

        if ($daysSincePublished >= 3) {
            foreach (self::sendBoth('CN-19', 'task_workplace_check', $task->id, max(1, (int) $task->version), $mentor, 'reminder_day3', [
                'subject' => 'Reminder: workplace check needed for '.$apprentice->first_name,
                'lines' => ['Day 3 reminder to check "'.$task->title.'" for '.$apprentice->first_name.'.'],
                'action_label' => 'Record workplace observation',
                'action_url' => route('tasks.show', $task->id),
            ]) as $d) {
                $deliveries[] = $d;
            }
        }

        if ($daysSincePublished >= 7 && $apprentice->tutor_id && ($tutor = User::find($apprentice->tutor_id))) {
            $deliveries[] = self::sendSingle('CN-19', 'task_workplace_check', $task->id, max(1, (int) $task->version), $tutor, 'refer_tutor_day7', 'portal', [
                'subject' => 'Day 7 escalation: workplace check unanswered for '.$apprentice->first_name,
                'lines' => ['Workplace check for "'.$task->title.'" remains unanswered after 7 days.'],
                'action_label' => 'Open task',
                'action_url' => route('tasks.show', $task->id),
            ]);
        }

        return $deliveries;
    }

    /** CN-20: SMART actions (summary + due date portal prompt + overdue next wd; stops cleanly on completion keeping action_number). */
    public static function notifySmartAction(SmartAction $action, ?CarbonInterface $now = null): array
    {
        $ukNow = UkWorkingCalendar::toUk($now ?? now());
        if ($action->status === 'Completed') {
            CommunicationDispatcher::cancelPendingForSource('smart_action', $action->id, null, 'action_completed');

            return [];
        }

        $apprentice = $action->apprentice;
        if (! $apprentice || self::isRoutineSuspended($apprentice)) {
            return [];
        }

        $ownerUser = match ($action->owner) {
            'Apprentice' => $apprentice->user_id ? User::find($apprentice->user_id) : null,
            'Learning & Progress Mentor' => $apprentice->mentor_id ? User::find($apprentice->mentor_id) : null,
            default => $apprentice->tutor_id ? User::find($apprentice->tutor_id) : null,
        };

        $deliveries = [];
        $label = 'Action '.$action->action_number.' · '.$action->title;

        if ($ownerUser) {
            $deliveries[] = self::sendSingle('CN-20', 'smart_action', $action->id, max(1, (int) $action->version), $ownerUser, 'assigned', 'portal', [
                'subject' => $label,
                'lines' => [$label.' (Due '.($action->due_date?->format('j F Y') ?? 'date TBC').').'],
                'action_label' => 'Update SMART action',
                'action_url' => route('action-plans.index'),
            ]);
        }

        if ($action->due_date) {
            $due = UkWorkingCalendar::toUk($action->due_date)->startOfDay();
            if ($ownerUser && $due->isSameDay($ukNow)) {
                $deliveries[] = self::sendSingle('CN-20', 'smart_action', $action->id, max(1, (int) $action->version), $ownerUser, 'due_today', 'portal', [
                    'subject' => 'Due today: '.$label,
                    'lines' => [$label.' is due today. Update progress or contact '.$action->owner.'.'],
                    'action_label' => 'Update SMART action',
                    'action_url' => route('action-plans.index'),
                ]);
            } elseif ($ukNow->startOfDay()->gt($due) && $apprentice->tutor_id && ($lead = User::find($apprentice->tutor_id))) {
                $deliveries[] = self::sendSingle('CN-20', 'smart_action', $action->id, max(1, (int) $action->version), $lead, 'overdue_lead', 'portal', [
                    'subject' => 'Overdue SMART action: '.$label,
                    'lines' => [$label.' passed its due date ('.$action->due_date->format('j F Y').').'],
                    'action_label' => 'Review SMART actions',
                    'action_url' => route('action-plans.index'),
                ]);
            }
        }

        return $deliveries;
    }

    /** CN-21: Maths & English (Maintaining skills suppresses qualification/exam prompts!). */
    public static function notifyFunctionalSkills(
        Apprentice $apprentice,
        string $subject,
        string $requirementMode,
        ?string $examDate = null,
        ?string $venue = null,
        ?User $skillsTutor = null,
        ?CarbonInterface $now = null,
    ): array {
        $ukNow = UkWorkingCalendar::toUk($now ?? now());
        if (str_contains(strtolower($requirementMode), 'maintaining')) {
            return [];
        }

        $learner = $apprentice->user_id ? User::find($apprentice->user_id) : null;
        if (! $learner) {
            return [];
        }

        $deliveries = [self::sendSingle('CN-21', 'functional_skills', $apprentice->id, 1, $learner, strtolower($subject).'_feedback', 'portal', [
            'subject' => ucfirst($subject).' feedback is ready',
            'lines' => [ucfirst($subject).' topic feedback is ready in your portal.'],
            'action_label' => 'Open Maths & English',
            'action_url' => route('home.index'),
        ])];

        if ($examDate !== null) {
            if (trim((string) $venue) === '' && $skillsTutor) {
                $deliveries[] = self::sendSingle('CN-21', 'functional_skills_exam', $apprentice->id, 1, $skillsTutor, strtolower($subject).'_missing_venue_'.$examDate, 'portal', [
                    'subject' => ucfirst($subject).' exam venue missing for '.$apprentice->first_name,
                    'lines' => ['Add exam venue arrangements for '.$examDate.'.'],
                    'action_label' => 'Update exam details',
                    'action_url' => route('home.index'),
                ]);
            } else {
                $msg = [
                    'subject' => ucfirst($subject).' exam booked: '.$examDate,
                    'lines' => ['Your '.ucfirst($subject).' exam is '.$examDate.' at '.($venue ?: 'GTA Centre').'.'],
                    'action_label' => 'Check exam details',
                    'action_url' => route('home.index'),
                ];
                foreach (self::sendBoth('CN-21', 'functional_skills_exam', $apprentice->id, 1, $learner, strtolower($subject).'_booked_'.$examDate, $msg) as $d) {
                    $deliveries[] = $d;
                }
                if (UkWorkingCalendar::workingDaysBetween($ukNow, $examDate) >= 2) {
                    foreach (self::sendBoth('CN-21', 'functional_skills_exam', $apprentice->id, 1, $learner, strtolower($subject).'_2wd_'.$examDate, $msg) as $d) {
                        $deliveries[] = $d;
                    }
                }
            }
        }

        return $deliveries;
    }

    /** CN-22: Tutor-confirmed Blue recognition or optional stretch (declining triggers ZERO chases). */
    public static function notifyRecognitionOrStretch(Apprentice $apprentice, int $sourceId, string $kind, bool $tutorConfirmed, bool $declined = false): array
    {
        if (! $tutorConfirmed || $declined) {
            return [];
        }
        $learner = $apprentice->user_id ? User::find($apprentice->user_id) : null;
        if (! $learner) {
            return [];
        }

        return [self::sendSingle('CN-22', 'recognition_stretch', $sourceId, 1, $learner, $kind, 'portal', [
            'subject' => $kind === 'blue' ? 'Your Tutor confirmed Blue recognition' : 'Optional stretch challenge offered',
            'lines' => [$kind === 'blue' ? 'Your Tutor recognised your work as exceeding expectations (Blue).' : 'Your Tutor offered an optional stretch challenge you can accept or decline without penalty.'],
            'action_label' => 'View achievement',
            'action_url' => route('recognition-stretch.show', $apprentice->id),
        ])];
    }

    /** CN-23: Review due unbooked prompts at 14d, 7d, and manager escalation on due date; booking stops all prompts. */
    public static function processReviewDueUnbooked(Apprentice $apprentice, string $dueDate, bool $hasActiveBooking, User $reviewLead, ?CarbonInterface $now = null): array
    {
        if (self::isRoutineSuspended($apprentice)) {
            CommunicationDispatcher::cancelPendingForSource('review_due_unbooked', $apprentice->id, null, 'routine_suspended');

            return [];
        }
        $ukNow = UkWorkingCalendar::toUk($now ?? now());
        if ($hasActiveBooking) {
            CommunicationDispatcher::cancelPendingForSource('review_due_unbooked', $apprentice->id, null, 'review_booked');

            return [];
        }

        $due = UkWorkingCalendar::toUk($dueDate)->startOfDay();
        $daysLeft = (int) round($ukNow->startOfDay()->diffInDays($due, false));
        $deliveries = [];

        if (in_array($daysLeft, [14, 7], true)) {
            $deliveries[] = self::sendSingle('CN-23', 'review_due_unbooked', $apprentice->id, 1, $reviewLead, 'unbooked_'.$daysLeft.'d_'.$dueDate, 'portal', [
                'subject' => $apprentice->first_name.' has a progress review due on '.$due->format('j M Y'),
                'lines' => ['Book the progress review before '.$due->format('j F Y').' ('.$daysLeft.' days remaining).'],
                'action_label' => 'Book review',
                'action_url' => route('apprentices.show', $apprentice->id),
            ]);
        } elseif ($daysLeft <= 0 && ($mgr = CommunicationDispatcher::selectStaffRecipients(
            User::where('active', true)->whereIn('role', ['manager', 'admin'])->orderBy('id')->get(),
            single: true
        )[0] ?? null)) {
            $deliveries[] = self::sendSingle('CN-23', 'review_due_unbooked', $apprentice->id, 1, $mgr, 'escalate_due_'.$dueDate, 'portal', [
                'subject' => 'Review due date reached unbooked: '.$apprentice->first_name.' '.$apprentice->last_name,
                'lines' => ['No progress review booking exists as of due reference '.$due->format('j F Y').'.'],
                'action_label' => 'Open apprentice record',
                'action_url' => route('apprentices.show', $apprentice->id),
            ]);
        }

        return $deliveries;
    }

    /** CN-24: Review appointment booking/change/cancel (replaces old notices on change; stops all on cancel). */
    public static function notifyReviewAppointment(int $appointmentId, int $version, string $state, array $participants, string $whenWhere, ?string $appointmentDate = null): array
    {
        CommunicationDispatcher::cancelPendingForSource('review_appointment', $appointmentId, null, $state === 'Cancelled' ? 'appointment_cancelled' : 'appointment_updated_v'.$version);

        if ($state === 'Cancelled') {
            return [];
        }

        $deliveries = [];
        foreach ($participants as $user) {
            if (! $user instanceof User || ! $user->active) {
                continue;
            }
            $msg = [
                'subject' => 'Progress review appointment: '.$whenWhere,
                'lines' => ['Your progress review is booked for '.$whenWhere.'. Check previous actions and let GTA know if you cannot attend.'],
                'action_label' => 'Open appointment',
                'action_url' => route('home.index'),
            ];
            foreach (self::sendBoth('CN-24', 'review_appointment', $appointmentId, max(1, $version), $user, 'booked', $msg) as $d) {
                $deliveries[] = $d;
            }
            if ($appointmentDate && UkWorkingCalendar::workingDaysBetween(now(), $appointmentDate) >= 2) {
                foreach (self::sendBoth('CN-24', 'review_appointment', $appointmentId, max(1, $version), $user, 'reminder_2wd', $msg) as $d) {
                    $deliveries[] = $d;
                }
            }
        }

        return $deliveries;
    }

    /** CN-25: Signature needed (remote email only if NOT already signed in-person on tablet). */
    public static function notifySignatureNeeded(string $packetId, int $reviewVersion, User $signer, bool $signedInPersonOnTablet): array
    {
        if ($signedInPersonOnTablet) {
            return [];
        }

        return self::sendBoth('CN-25', 'electronic_review_release', abs(crc32($packetId)), max(1, $reviewVersion), $signer, 'release', [
            'subject' => 'Progress review ready for your signature',
            'lines' => ['Your review (version '.$reviewVersion.') is ready. Read the agreed version and sign if accurate.'],
            'action_label' => 'Read and sign review',
            'action_url' => route('electronic-reviews.show', $packetId),
        ]);
    }

    /** CN-28: Weekly 10% OTJ shortfall check (off at 9.99%, active >= 10.0%, reuses one alert, clears on recovery). */
    public static function evaluateOtjShortfall(Apprentice $apprentice, float $confirmedHours, float $plannedDueHours): bool
    {
        if (self::isRoutineSuspended($apprentice)) {
            CommunicationDispatcher::cancelPendingForSource('otj_shortfall', $apprentice->id, null, 'routine_suspended');

            return false;
        }
        if ($plannedDueHours <= 0) {
            return false;
        }
        $gapPct = $confirmedHours < $plannedDueHours
            ? round((($plannedDueHours - $confirmedHours) / $plannedDueHours) * 100, 2)
            : 0.0;

        if ($gapPct < 10.0) {
            CommunicationDispatcher::cancelPendingForSource('otj_shortfall', $apprentice->id, null, 'otj_recovered_below_10pct');

            return false;
        }

        $candidates = array_filter([
            $apprentice->user_id ? User::find($apprentice->user_id) : null,
            $apprentice->tutor_id ? User::find($apprentice->tutor_id) : null,
            ...(CommunicationDispatcher::selectStaffRecipients(
                User::where('active', true)->whereIn('role', ['inclusion_lead', 'inclusion_member', 'admin'])->orderBy('id')->get(),
                single: true
            )),
        ]);
        $recipients = [];
        foreach ($candidates as $u) {
            $recipients[$u->id] = $u;
        }

        foreach ($recipients as $user) {
            self::sendSingle('CN-28', 'otj_shortfall', $apprentice->id, 1, $user, 'shortfall_alert', 'portal', [
                'subject' => 'Off-the-job training check ('.$gapPct.'% behind expected pace)',
                'lines' => ['Confirmed OTJ is '.number_format($confirmedHours, 1).'h against '.number_format($plannedDueHours, 1).'h expected ('.$gapPct.'% behind).'],
                'action_label' => 'Open OTJ record',
                'action_url' => route('apprentices.show', $apprentice->id),
            ]);
        }

        return true;
    }

    /** CN-30: Employer or Tutor change (cancels pending mail to former contact and notifies learner & new contact once). */
    public static function notifyEmployerOrTutorChange(Apprentice $apprentice, string $changeKind, User $newContact, string $effectiveDate, ?User $formerContact = null): array
    {
        if ($formerContact) {
            CommunicationDelivery::where('recipient_user_id', $formerContact->id)
                ->where('source_id', $apprentice->id)
                ->whereIn('status', ['queued', 'held'])
                ->update(['status' => 'cancelled', 'failure_reason' => 'contact_replaced']);
        }

        $deliveries = [];
        $recipients = array_filter([
            $apprentice->user_id ? User::find($apprentice->user_id) : null,
            $newContact,
        ]);
        foreach ($recipients as $user) {
            foreach (self::sendBoth('CN-30', 'assignment_change_'.$changeKind, $apprentice->id, max(1, (int) $apprentice->version), $user, $effectiveDate, [
                'subject' => ucfirst($changeKind).' update effective '.$effectiveDate,
                'lines' => ['Your '.$changeKind.' contact changes on '.$effectiveDate.'. View your updated details and training arrangements in the portal.'],
                'action_label' => 'Open my GTA Portal',
                'action_url' => route('home.index'),
            ]) as $d) {
                $deliveries[] = $d;
            }
        }

        return $deliveries;
    }

    /** CN-32: Gateway preparation (4 weeks before planned Gateway, gives each owner ONLY open missing items). */
    public static function processGatewayPreparation(Apprentice $apprentice, string $plannedGatewayDate, array $openMissingByUserId, User $programmeLead, ?CarbonInterface $now = null): array
    {
        if (self::isRoutineSuspended($apprentice)) {
            return [];
        }
        $ukNow = UkWorkingCalendar::toUk($now ?? now());
        $gwDay = UkWorkingCalendar::toUk($plannedGatewayDate)->startOfDay();
        if ($ukNow->startOfDay()->diffInDays($gwDay, false) > 28) {
            return [];
        }

        $deliveries = [];
        $hasOverdue = $ukNow->startOfDay()->gt($gwDay);

        foreach ($openMissingByUserId as $userId => $items) {
            $items = array_values(array_filter((array) $items, 'filled'));
            if ($items === []) {
                continue;
            }
            $user = User::find((int) $userId);
            if (! $user) {
                continue;
            }
            $deliveries[] = self::sendSingle('CN-32', 'gateway_prep', $apprentice->id, 1, $user, $plannedGatewayDate, 'portal', [
                'subject' => 'Gateway preparation requirements for '.$apprentice->first_name,
                'lines' => ['Outstanding items before '.$plannedGatewayDate.': '.implode('; ', $items).'.'],
                'action_label' => 'Open Gateway readiness',
                'action_url' => route('apprentices.show', $apprentice->id),
            ]);
        }

        if ($hasOverdue && $openMissingByUserId !== []) {
            $deliveries[] = self::sendSingle('CN-32', 'gateway_prep_escalation', $apprentice->id, 1, $programmeLead, $plannedGatewayDate, 'portal', [
                'subject' => 'Overdue Gateway preparation items: '.$apprentice->first_name.' '.$apprentice->last_name,
                'lines' => ['Planned Gateway date '.$plannedGatewayDate.' has passed with open items remaining.'],
                'action_label' => 'Open Gateway readiness',
                'action_url' => route('apprentices.show', $apprentice->id),
            ]);
        }

        return $deliveries;
    }

    /** CN-33: Gateway decision (requires recorded independent Admin/CEO verification; never uses approval wording when deferred). */
    public static function notifyGatewayDecision(Apprentice $apprentice, int $decisionVersion, bool $approved, bool $independentVerified, array $recipients): array
    {
        if (! $independentVerified) {
            return [];
        }

        $subject = $approved
            ? 'Gateway readiness confirmed'
            : 'Gateway outcome deferred – next steps agreed';
        $line = $approved
            ? 'Gateway is complete following independent verification. We will confirm your assessment arrangements shortly.'
            : 'Gateway readiness requires further steps before booking. Please review the agreed actions with your Tutor.';

        $deliveries = [];
        foreach ($recipients as $user) {
            if (! $user instanceof User || ! $user->active) {
                continue;
            }
            foreach (self::sendBoth('CN-33', 'gateway_decision', $apprentice->id, max(1, $decisionVersion), $user, $approved ? 'approved' : 'deferred', [
                'subject' => $subject,
                'lines' => [$line],
                'action_label' => 'View Gateway record',
                'action_url' => route('home.index'),
            ]) as $d) {
                $deliveries[] = $d;
            }
        }

        return $deliveries;
    }

    /** CN-34: EPA booking & reschedule (cancels old version reminders; sends booking + 7d & 1wd reminders). */
    public static function notifyEpaBooking(Apprentice $apprentice, int $bookingId, int $version, string $examDate, string $venue, array $recipients, ?CarbonInterface $now = null): array
    {
        $ukNow = UkWorkingCalendar::toUk($now ?? now());
        CommunicationDispatcher::cancelPendingForSource('epa_booking', $bookingId, null, 'rescheduled_v'.$version);

        $deliveries = [];
        $daysUntil = (int) round($ukNow->startOfDay()->diffInDays(UkWorkingCalendar::toUk($examDate)->startOfDay(), false));
        $wdUntil = UkWorkingCalendar::workingDaysBetween($ukNow, $examDate);

        foreach ($recipients as $user) {
            if (! $user instanceof User || ! $user->active) {
                continue;
            }
            $msg = [
                'subject' => 'End-Point Assessment booked: '.$examDate,
                'lines' => ['Your assessment is booked for '.$examDate.' at '.$venue.'. Check arrival instructions and ID.'],
                'action_label' => 'View booking details',
                'action_url' => route('home.index'),
            ];
            foreach (self::sendBoth('CN-34', 'epa_booking', $bookingId, max(1, $version), $user, 'confirmed', $msg) as $d) {
                $deliveries[] = $d;
            }
            if ($daysUntil >= 7) {
                foreach (self::sendBoth('CN-34', 'epa_booking', $bookingId, max(1, $version), $user, 'reminder_7d', $msg) as $d) {
                    $deliveries[] = $d;
                }
            }
            if ($wdUntil >= 1) {
                foreach (self::sendBoth('CN-34', 'epa_booking', $bookingId, max(1, $version), $user, 'reminder_1wd', $msg) as $d) {
                    $deliveries[] = $d;
                }
            }
        }

        return $deliveries;
    }

    /** CN-35: EPA result or retake (verified release only; Tutor 2wd contact prompt on retake; respects employer visibility). */
    public static function notifyEpaResult(
        Apprentice $apprentice,
        int $attemptId,
        string $outcome,
        bool $verifiedRelease,
        bool $needsRetake,
        User $tutor,
        ?User $employer = null,
        bool $shareWithEmployer = false,
    ): array {
        if (! $verifiedRelease) {
            return [];
        }

        $deliveries = [];
        $learner = $apprentice->user_id ? User::find($apprentice->user_id) : null;
        foreach (array_filter([$learner, $tutor]) as $user) {
            foreach (self::sendBoth('CN-35', 'epa_result', $attemptId, 1, $user, 'released', [
                'subject' => 'Assessment result available',
                'lines' => ['Your assessment result ('.$outcome.') is ready. Sign in to view it.'.($needsRetake ? ' Your Tutor will discuss next steps within 2 working days.' : '')],
                'action_label' => 'Sign in to view result',
                'action_url' => route('home.index'),
            ]) as $d) {
                $deliveries[] = $d;
            }
        }

        if ($needsRetake) {
            $deliveries[] = self::sendSingle('CN-35', 'epa_result', $attemptId, 1, $tutor, 'tutor_retake_2wd', 'portal', [
                'subject' => 'Contact apprentice within 2 working days about retake',
                'lines' => [$apprentice->first_name.' '.$apprentice->last_name.' requires further assessment support following '.$outcome.'.'],
                'action_label' => 'Open apprentice record',
                'action_url' => route('apprentices.show', $apprentice->id),
            ]);
        }

        if ($shareWithEmployer && $employer && $employer->active) {
            foreach (self::sendBoth('CN-35', 'epa_result', $attemptId, 1, $employer, 'employer_permitted', [
                'subject' => 'Assessment outcome notification',
                'lines' => ['Permitted assessment outcome for '.$apprentice->first_name.' '.$apprentice->last_name.': '.$outcome.'.'],
                'action_label' => 'Open GTA Employer Portal',
                'action_url' => route('home.index'),
            ]) as $d) {
                $deliveries[] = $d;
            }
        }

        return $deliveries;
    }

    /** @return list<CommunicationDelivery> */
    private static function sendBoth(string $eventCode, string $sourceType, int $sourceId, int $version, User $user, string $stage, array $msg): array
    {
        return [
            self::sendSingle($eventCode, $sourceType, $sourceId, $version, $user, $stage, 'portal', $msg),
            self::sendSingle($eventCode, $sourceType, $sourceId, $version, $user, $stage, 'email', $msg),
        ];
    }

    private static function sendSingle(string $eventCode, string $sourceType, int $sourceId, int $version, User $user, string $stage, string $channel, array $msg, ?bool $portalOnly = null): CommunicationDelivery
    {
        $actualChannel = ($portalOnly === true) ? 'portal' : $channel;
        $d = CommunicationDispatcher::queue(
            $eventCode,
            'lifecycle_events',
            $sourceType,
            $sourceId,
            $version,
            $user,
            $stage,
            $actualChannel,
            [
                'subject' => $msg['subject'],
                'action_url' => $msg['action_url'] ?? route('home.index'),
                'payload' => [
                    'recipient_first_name' => strtok(trim((string) $user->name), ' ') ?: 'there',
                    'lines' => $msg['lines'] ?? [],
                    'action_label' => $msg['action_label'] ?? 'Open my GTA Portal',
                ],
            ]
        );

        return CommunicationDispatcher::dispatch($d, fn () => $user->fresh()->active);
    }
}
