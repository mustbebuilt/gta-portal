<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\ApprenticeBragRecognition;
use App\Models\ApprenticeExperienceEntry;
use App\Models\ApprenticeStretchAssignment;
use App\Models\DestinationProposal;
use App\Models\Employer;
use App\Models\EntryContextEvent;
use App\Models\FormalKsbAssessment;
use App\Models\LearningTask;
use App\Models\ProgrammeOutcome;
use App\Models\Qualification;
use App\Models\ReviewAppointment;
use App\Models\SmartAction;
use App\Models\TrainingPlanWorkspace;
use App\Models\TrainingTopic;
use App\Models\User;
use App\Models\WorkplaceSupportShare;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class JourneyEvents
{
    public static function recordedDate(mixed $date): bool
    {
        return is_string($date)
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            && $date <= today()->toDateString();
    }

    public static function validCalendarDate(mixed $date): bool
    {
        return is_string($date)
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    public static function for(Apprentice $a): array
    {
        $events = [];
        $outcome = ProgrammeOutcome::where('apprentice_id', $a->id)->first();
        $ctx = is_array($outcome?->context) ? $outcome->context : [];

        if ($a->start_date) {
            $events[] = [
                'date' => $a->start_date->toDateString(),
                'type' => 'Induction',
                'title' => 'First day in learning',
                'detail' => 'Recorded start date',
                'public_detail' => 'Recorded start date',
                'url' => route('apprentices.show', $a),
                'sort_order' => 0,
                'recorded_at' => $a->created_at?->toIso8601String() ?? '',
                'sequence' => 1,
                'employer_visible' => true,
            ];
        }

        // Initial assessments (Maths / English) when explicitly dated
        $fsSetup = is_array($ctx['functional_skills_setup82'] ?? null) ? $ctx['functional_skills_setup82'] : [];
        $iaSeq = 0;
        foreach (['maths' => 'Maths', 'english' => 'English'] as $subKey => $subLabel) {
            $ia = $fsSetup[$subKey]['initial_assessment'] ?? null;
            $iaDate = is_array($ia) ? substr((string) ($ia['date'] ?? $ia['assessed_on'] ?? ''), 0, 10) : null;
            if (self::recordedDate($iaDate)) {
                $iaSeq++;
                $levelText = is_array($ia) && filled($ia['level'] ?? $ia['result'] ?? null)
                    ? 'Recorded outcome: '.($ia['level'] ?? $ia['result'])
                    : 'Recorded initial assessment';
                $events[] = [
                    'date' => $iaDate,
                    'type' => 'Initial assessment',
                    'title' => $subLabel.' initial assessment recorded',
                    'detail' => $levelText,
                    'public_detail' => 'Recorded initial assessment',
                    'url' => route('em.index', [$a, 'subject' => $subKey]),
                    'sort_order' => 5,
                    'sequence' => $iaSeq,
                    'employer_visible' => true,
                ];
            }
        }

        // Prior learning (RPL) when explicitly dated on TrainingPlanWorkspace
        if (Schema::hasTable('training_plan_workspaces')) {
            $ws = TrainingPlanWorkspace::where('apprentice_id', $a->id)->first();
            $rpl = is_array($ws?->rpl) ? $ws->rpl : null;
            $rplDate = is_array($rpl)
                ? substr((string) ($rpl['assessed_at'] ?? $rpl['confirmed_at'] ?? $rpl['date'] ?? ''), 0, 10)
                : null;
            if (self::recordedDate($rplDate)) {
                $rplLabel = filled($rpl['status'] ?? null) ? (string) $rpl['status'] : 'Prior learning assessment recorded';
                $events[] = [
                    'date' => $rplDate,
                    'type' => 'Prior learning (RPL)',
                    'title' => 'Prior learning (RPL) assessed',
                    'detail' => $rplLabel,
                    'public_detail' => 'Prior learning assessment recorded.',
                    'url' => route('plans.show', $a),
                    'sort_order' => 8,
                    'recorded_at' => $ws?->updated_at?->toIso8601String() ?? '',
                    'sequence' => (int) ($ws?->id ?? 1),
                    'employer_visible' => true,
                ];
            }
        }

        $planSummary = DeliveryPlan::statusSummary($a);
        foreach ($planSummary['events'] as $idx => $planEvent) {
            if (self::recordedDate($planEvent['date'] ?? null)) {
                $events[] = [
                    'sort_order' => 10,
                    'sequence' => $idx + 1,
                    'employer_visible' => true,
                    'public_detail' => $planEvent['detail'] ?? 'Delivery plan milestone recorded.',
                    ...$planEvent,
                ];
            }
        }

        foreach (LearningTask::where('apprentice_id', $a->id)->where('status', 'Approved')->orderBy('id')->get() as $t) {
            $decision = collect($t->submissions ?? [])->last()['decision'] ?? null;
            if ($decision && filled($decision['date'] ?? null)) {
                $blockNum = $t->block ? (int) $t->block : null;
                $blockLabel = $blockNum ? BlockTitleResolver::format($a, $blockNum) : null;
                $isKnowledge = ($t->template['kind'] ?? null) === 'knowledge';
                $events[] = [
                    'date' => $decision['date'],
                    'type' => $isKnowledge ? 'Assessment result' : 'Task approved',
                    'title' => $t->title,
                    'block' => $blockNum,
                    'block_label' => $blockLabel,
                    'practical' => ! $isKnowledge,
                    'detail' => ($blockLabel ? $blockLabel.' · ' : '').($decision['feedback'] ?? 'Tutor approval recorded'),
                    'public_detail' => ($blockLabel ? $blockLabel.' · ' : '').'Tutor approval recorded.',
                    'url' => route('tasks.show', $t),
                    'sort_order' => 20,
                    'recorded_at' => $t->updated_at?->toIso8601String() ?? '',
                    'sequence' => (int) $t->id,
                    'employer_visible' => true,
                ];
            }
        }

        if (Schema::hasTable('formal_ksb_assessments')) {
            foreach (FormalKsbAssessment::where('apprentice_id', $a->id)->whereNotNull('assessed_on')->orderBy('assessed_on')->orderBy('id')->get() as $fka) {
                $fkaDate = $fka->assessed_on?->toDateString();
                if (self::recordedDate($fkaDate)) {
                    $events[] = [
                        'date' => $fkaDate,
                        'type' => 'Assessment result',
                        'title' => 'KSB assessment '.$fka->code.': '.$fka->outcome,
                        'detail' => 'Recorded formal KSB assessment outcome.',
                        'public_detail' => 'Recorded formal KSB assessment outcome.',
                        'url' => route('reviews.ksb.index', $a),
                        'sort_order' => 22,
                        'recorded_at' => $fka->created_at?->toIso8601String() ?? '',
                        'sequence' => (int) $fka->id,
                        'employer_visible' => true,
                    ];
                }
            }
        }

        foreach (ApprenticeExperience::blocks($a) as $block) {
            if (! $block['complete']) {
                continue;
            }
            $dates = LearningTask::where('apprentice_id', $a->id)
                ->where('block', $block['block'])
                ->get()
                ->map(fn ($t) => collect($t->submissions ?? [])->last()['decision']['date'] ?? null)
                ->filter()
                ->values();
            if ($dates->count() === 5) {
                $blockNum = (int) $block['block'];
                $blockTitle = BlockTitleResolver::format($a, $blockNum);
                $events[] = [
                    'date' => $dates->max(),
                    'type' => 'Training block tasks approved',
                    'title' => $blockTitle.' task milestone',
                    'block' => $blockNum,
                    'block_label' => $blockTitle,
                    'practical' => true,
                    'detail' => 'All five allocated source tasks have tutor approval. Other programme requirements remain separate.',
                    'public_detail' => 'All five allocated source tasks in '.$blockTitle.' have tutor approval.',
                    'url' => route('learning.index', $a),
                    'sort_order' => 25,
                    'sequence' => $blockNum,
                    'employer_visible' => true,
                ];
            }
        }

        foreach (TrainingTopic::where('apprentice_id', $a->id)->where('status', 'Completed')->whereNotNull('completion_date')->orderBy('id')->get() as $t) {
            $events[] = [
                'date' => $t->completion_date->toDateString(),
                'type' => ucfirst($t->subject).' training',
                'title' => $t->topic,
                'detail' => 'Assigned training topic completed; qualification results remain separate',
                'public_detail' => 'Assigned '.ucfirst($t->subject).' training topic completed.',
                'url' => route('topics.show', $t),
                'sort_order' => 30,
                'recorded_at' => $t->updated_at?->toIso8601String() ?? '',
                'sequence' => (int) $t->id,
                'employer_visible' => true,
            ];
        }

        foreach (Qualification::where('apprentice_id', $a->id)->where('status', 'Achieved')->whereNotNull('achievement_date')->orderBy('id')->get() as $q) {
            $events[] = [
                'date' => $q->achievement_date->toDateString(),
                'type' => 'Qualification result',
                'title' => $q->title.' achieved',
                'detail' => 'Verified result: '.($q->result ?? 'Achieved').' (recorded separately from topic completion)',
                'public_detail' => 'Verified result: '.($q->result ?? 'Achieved'),
                'url' => route('em.index', $a),
                'sort_order' => 32,
                'recorded_at' => $q->updated_at?->toIso8601String() ?? '',
                'sequence' => (int) $q->id,
                'employer_visible' => true,
            ];
        }

        if (Schema::hasTable('apprentice_brag_recognitions')) {
            foreach (ApprenticeBragRecognition::where('apprentice_id', $a->id)->where('rating', 'Blue')->where('milestone_preserved', true)->whereNotNull('effective_date')->orderBy('effective_date')->orderBy('id')->get() as $rec) {
                $events[] = [
                    'date' => $rec->effective_date->toDateString(),
                    'type' => 'Blue recognition',
                    'title' => 'Blue recognition milestone confirmed',
                    'detail' => 'Tutor-confirmed exceeding stage milestone ('.$rec->effective_date->format('d M Y').'). Preserved even if future ratings change; does not predict an EPA grade.',
                    'public_detail' => 'Tutor-confirmed exceeding stage milestone.',
                    'url' => route('recognition-stretch.show', $a),
                    'sort_order' => 35,
                    'recorded_at' => $rec->created_at?->toIso8601String() ?? '',
                    'sequence' => (int) $rec->id,
                    'employer_visible' => true,
                ];
            }
        }

        foreach (SmartAction::where('apprentice_id', $a->id)->where('status', 'Completed')->whereNotNull('completion_date')->orderBy('id')->get() as $action) {
            $numPrefix = $action->action_number ? 'Action #'.$action->action_number.' · ' : '';
            $events[] = [
                'date' => $action->completion_date->toDateString(),
                'type' => 'Agreed target completed',
                'title' => $action->title,
                'detail' => $numPrefix.($action->measure ?: 'Agreed SMART action completed'),
                'public_detail' => $numPrefix.'Agreed SMART action completed.',
                'url' => route('actions.index', $a).'#action-'.$action->id,
                'sort_order' => 38,
                'recorded_at' => $action->updated_at?->toIso8601String() ?? '',
                'sequence' => (int) $action->id,
                'employer_visible' => in_array($action->owner, ['Employer', 'Apprentice', 'Tutor'], true),
            ];
        }

        if (Schema::hasTable('apprentice_stretch_assignments')) {
            foreach (ApprenticeStretchAssignment::with('challenge')->where('apprentice_id', $a->id)->where('status', 'Completed')->whereNotNull('completed_at')->orderBy('completed_at')->orderBy('id')->get() as $stretch) {
                $sDate = $stretch->completed_at?->timezone(config('app.timezone'))->toDateString();
                if (self::recordedDate($sDate)) {
                    $events[] = [
                        'date' => $sDate,
                        'type' => 'Stretch challenge',
                        'title' => $stretch->challenge?->title ? 'Stretch completed: '.$stretch->challenge->title : 'Optional stretch challenge completed',
                        'detail' => 'Optional higher-grade stretch activity completed (separate from mandatory requirements and Gateway).',
                        'public_detail' => 'Optional stretch activity completed.',
                        'url' => route('recognition-stretch.show', $a),
                        'sort_order' => 40,
                        'recorded_at' => $stretch->completed_at?->toIso8601String() ?? '',
                        'sequence' => (int) $stretch->id,
                        'employer_visible' => true,
                    ];
                }
            }
        }

        foreach (ApprenticeExperienceEntry::where('apprentice_id', $a->id)->where('kind', 'achievement')->where('state', 'Approved')->whereNotNull('happened_on')->orderBy('id')->get() as $e) {
            $events[] = [
                'date' => $e->happened_on->toDateString(),
                'type' => 'Checked workplace achievement',
                'title' => $e->title,
                'practical' => true,
                'detail' => $e->detail.' — Tutor response: '.$e->response,
                'public_detail' => 'Checked workplace achievement recorded.',
                'url' => route('experience.index', ['filter' => 'achievement']),
                'sort_order' => 42,
                'recorded_at' => $e->updated_at?->toIso8601String() ?? '',
                'sequence' => (int) $e->id,
                'employer_visible' => true,
            ];
        }

        // Permitted support milestones only (explicitly shared workplace adjustment summaries — zero safeguarding, private concerns, marker codes, or counts)
        if (Schema::hasTable('workplace_support_shares')) {
            foreach (WorkplaceSupportShare::where('apprentice_id', $a->id)->whereNull('withdrawn_at')->whereIn('state', ['Released', 'Acknowledged'])->orderBy('id')->get() as $share) {
                $shareDate = ($share->acknowledged_at ?? $share->decided_at ?? $share->checked_at)?->timezone(config('app.timezone'))->toDateString();
                if (self::recordedDate($shareDate)) {
                    $events[] = [
                        'date' => $shareDate,
                        'type' => 'Support milestone',
                        'title' => 'Workplace support adjustment shared',
                        'detail' => 'Permitted workplace adjustment guidance shared with consented participants.',
                        'public_detail' => 'Permitted workplace adjustment guidance shared.',
                        'url' => route('workplace-support.index'),
                        'sort_order' => 45,
                        'recorded_at' => ($share->acknowledged_at ?? $share->decided_at ?? $share->created_at)?->toIso8601String() ?? '',
                        'sequence' => (int) $share->id,
                        'employer_visible' => true,
                    ];
                }
            }
        }

        $employmentChanges = EntryContextEvent::where('apprentice_id', $a->id)
            ->where('kind', 'Employment')
            ->whereNotNull('effective_on')
            ->orderBy('effective_on')
            ->orderBy('id')
            ->get();
        if ($employmentChanges->isNotEmpty()) {
            $employerIds = $employmentChanges->map(fn ($ev) => $ev->payload['after']['entry_employer_id'] ?? null)->filter()->unique()->values();
            $employerNames = $employerIds->isNotEmpty()
                ? Employer::whereIn('id', $employerIds)->pluck('name', 'id')
                : collect();
            foreach ($employmentChanges as $ev) {
                $employerId = $ev->payload['after']['entry_employer_id'] ?? null;
                $employerName = $employerId ? ($employerNames[$employerId] ?? null) : null;
                $events[] = [
                    'date' => $ev->effective_on->toDateString(),
                    'type' => 'Employer change',
                    'title' => $employerName ? 'Employer changed: '.$employerName : 'Employer change recorded',
                    'detail' => 'Recorded employer change effective '.$ev->effective_on->format('d/m/Y').'.',
                    'public_detail' => 'Recorded employer change effective '.$ev->effective_on->format('d/m/Y').'.',
                    'url' => route('apprentices.show', $a),
                    'sort_order' => 50,
                    'recorded_at' => $ev->created_at?->toIso8601String() ?? '',
                    'sequence' => (int) $ev->id,
                    'employer_visible' => true,
                ];
            }
        }

        // Tutor changes (and fallback employer assignment changes if EntryContextEvent was not used)
        if (Schema::hasTable('assignment_change_events')) {
            $assignRows = DB::table('assignment_change_events')
                ->where('apprentice_id', $a->id)
                ->orderBy('id')
                ->get(['id', 'before_links', 'after_links', 'created_at']);
            $tutorIds = [];
            $empIds = [];
            foreach ($assignRows as $ar) {
                $before = json_decode((string) ($ar->before_links ?? 'null'), true);
                $after = json_decode((string) ($ar->after_links ?? 'null'), true);
                if (! is_array($before) || ! is_array($after)) {
                    continue;
                }
                if (! empty($before['tutor_id']) && ! empty($after['tutor_id']) && (int) $before['tutor_id'] !== (int) $after['tutor_id']) {
                    $tutorIds[] = (int) $after['tutor_id'];
                }
                if ($employmentChanges->isEmpty() && ! empty($before['employer_id']) && ! empty($after['employer_id']) && (int) $before['employer_id'] !== (int) $after['employer_id']) {
                    $empIds[] = (int) $after['employer_id'];
                }
            }
            $tutorNames = $tutorIds !== [] ? User::whereIn('id', array_unique($tutorIds))->pluck('name', 'id') : collect();
            $fallbackEmployerNames = $empIds !== [] ? Employer::whereIn('id', array_unique($empIds))->pluck('name', 'id') : collect();

            foreach ($assignRows as $ar) {
                $before = json_decode((string) ($ar->before_links ?? 'null'), true);
                $after = json_decode((string) ($ar->after_links ?? 'null'), true);
                if (! is_array($before) || ! is_array($after)) {
                    continue;
                }
                $changeDate = substr((string) ($ar->created_at ?? ''), 0, 10);
                if (! self::recordedDate($changeDate)) {
                    continue;
                }
                if (! empty($before['tutor_id']) && ! empty($after['tutor_id']) && (int) $before['tutor_id'] !== (int) $after['tutor_id']) {
                    $newTutorName = $tutorNames[(int) $after['tutor_id']] ?? null;
                    $events[] = [
                        'date' => $changeDate,
                        'type' => 'Tutor change',
                        'title' => $newTutorName ? 'Tutor changed: '.$newTutorName : 'Main tutor changed',
                        'detail' => 'Recorded main tutor assignment update.',
                        'public_detail' => 'Recorded main tutor assignment update.',
                        'url' => route('apprentices.show', $a),
                        'sort_order' => 52,
                        'recorded_at' => (string) ($ar->created_at ?? ''),
                        'sequence' => (int) $ar->id,
                        'employer_visible' => true,
                    ];
                }
                if ($employmentChanges->isEmpty() && ! empty($before['employer_id']) && ! empty($after['employer_id']) && (int) $before['employer_id'] !== (int) $after['employer_id']) {
                    $newEmpName = $fallbackEmployerNames[(int) $after['employer_id']] ?? null;
                    $events[] = [
                        'date' => $changeDate,
                        'type' => 'Employer change',
                        'title' => $newEmpName ? 'Employer changed: '.$newEmpName : 'Employer change recorded',
                        'detail' => 'Recorded employer assignment update.',
                        'public_detail' => 'Recorded employer assignment update.',
                        'url' => route('apprentices.show', $a),
                        'sort_order' => 50,
                        'recorded_at' => (string) ($ar->created_at ?? ''),
                        'sequence' => (int) $ar->id,
                        'employer_visible' => true,
                    ];
                }
            }
        }

        // Breaks in learning and returns
        $breaks = is_array($ctx['break_events'] ?? null) ? $ctx['break_events'] : [];
        if ($breaks === [] && (filled($ctx['breakStartDate'] ?? null) || filled($ctx['returnDate'] ?? null))) {
            $breaks[] = ['start_date' => $ctx['breakStartDate'] ?? null, 'return_date' => $ctx['returnDate'] ?? null];
        }
        foreach ($breaks as $bIdx => $brk) {
            if (! is_array($brk)) {
                continue;
            }
            $bStart = $brk['start_date'] ?? $brk['date'] ?? null;
            if (self::recordedDate($bStart)) {
                $events[] = [
                    'date' => $bStart,
                    'type' => 'Break in learning',
                    'title' => 'Break in learning recorded',
                    'detail' => 'Paused programme delivery effective '.\Carbon\Carbon::parse($bStart)->format('d/m/Y').'.',
                    'public_detail' => 'Break in learning effective '.\Carbon\Carbon::parse($bStart)->format('d/m/Y').'.',
                    'url' => null,
                    'sort_order' => 55,
                    'sequence' => ($bIdx * 2) + 1,
                    'employer_visible' => true,
                ];
            }
            $bReturn = $brk['return_date'] ?? null;
            if (self::recordedDate($bReturn)) {
                $events[] = [
                    'date' => $bReturn,
                    'type' => 'Return to learning',
                    'title' => 'Returned from break in learning',
                    'detail' => 'Resumed programme delivery effective '.\Carbon\Carbon::parse($bReturn)->format('d/m/Y').'.',
                    'public_detail' => 'Returned to learning effective '.\Carbon\Carbon::parse($bReturn)->format('d/m/Y').'.',
                    'url' => null,
                    'sort_order' => 56,
                    'sequence' => ($bIdx * 2) + 2,
                    'employer_visible' => true,
                ];
            }
        }

        $flow = is_array($ctx['close_down'] ?? null) ? $ctx['close_down'] : [];
        if (filled($flow['gateway']['confirmed_on'] ?? null) && self::recordedDate($flow['gateway']['confirmed_on'])) {
            $events[] = [
                'date' => $flow['gateway']['confirmed_on'],
                'type' => 'Gateway',
                'title' => 'Gateway confirmed',
                'detail' => 'Required qualifications, evidence and Gateway readiness confirmed.',
                'public_detail' => 'Gateway readiness confirmed.',
                'url' => route('gateway.show', $a),
                'sort_order' => 70,
                'sequence' => 1,
                'employer_visible' => true,
            ];
        }

        $seenAttempts = [];
        foreach ($ctx['epa_attempts'] ?? [] as $idx => $attempt) {
            $res = $attempt['result'] ?? null;
            $attDate = $attempt['assessment_date'] ?? null;
            $num = (int) ($attempt['number'] ?? ($idx + 1));
            if (! $res || $res === 'Awaiting result' || ! self::recordedDate($attDate) || isset($seenAttempts[$num])) {
                continue;
            }
            $seenAttempts[$num] = true;
            $events[] = [
                'date' => $attDate,
                'type' => 'End-point assessment',
                'title' => 'EPA result recorded: '.$res,
                'detail' => 'Attempt '.$num.' outcome recorded.',
                'public_detail' => 'Attempt '.$num.' outcome recorded.',
                'url' => null,
                'sort_order' => 80,
                'sequence' => $num,
                'employer_visible' => true,
            ];
        }

        $status = $ctx['status'] ?? null;
        if (isset($ctx['epa_closure']) || $status === 'Completed') {
            $closeDate = $ctx['achievementDate'] ?? $ctx['endDate'] ?? (isset($ctx['epa_closure']['archived_at']) ? substr((string) $ctx['epa_closure']['archived_at'], 0, 10) : null);
            if (self::recordedDate($closeDate)) {
                $grade = $ctx['epa_closure']['grade'] ?? ($ctx['achievement'] ?? 'Completed');
                $events[] = [
                    'date' => $closeDate,
                    'type' => 'Close-down',
                    'title' => 'Apprenticeship closed',
                    'detail' => 'Confirmed outcome: '.$grade.'. Final records and evidence retained.',
                    'public_detail' => 'Confirmed outcome: '.$grade.'.',
                    'url' => null,
                    'sort_order' => 90,
                    'sequence' => 1,
                    'employer_visible' => true,
                ];
            }
        } elseif (in_array($status, ['Withdrawn', 'Transferred'], true)) {
            $endDate = $ctx['endDate'] ?? null;
            if (self::recordedDate($endDate)) {
                $events[] = [
                    'date' => $endDate,
                    'type' => 'Close-down',
                    'title' => $status === 'Withdrawn' ? 'Apprenticeship withdrawn' : 'Apprenticeship transferred',
                    'detail' => 'Programme ended without completion on '.\Carbon\Carbon::parse($endDate)->format('d/m/Y').'.',
                    'public_detail' => 'Programme ended on '.\Carbon\Carbon::parse($endDate)->format('d/m/Y').'.',
                    'url' => null,
                    'sort_order' => 90,
                    'sequence' => 1,
                    'employer_visible' => true,
                ];
            }
        }

        if (Schema::hasTable('destination_proposals')) {
            foreach (DestinationProposal::where('apprentice_id', $a->id)->where('state', 'Verified')->whereNull('withdrawn_at')->orderBy('id')->get() as $prop) {
                $destDate = substr((string) ($prop->payload['recorded_on'] ?? ($prop->checked_at?->toDateString() ?? $prop->updated_at?->toDateString() ?? '')), 0, 10);
                if (self::recordedDate($destDate)) {
                    $events[] = [
                        'date' => $destDate,
                        'type' => 'Destination',
                        'title' => 'Post-programme destination confirmed',
                        'detail' => 'Verified destination record held by GTA.',
                        'public_detail' => 'Verified destination record held by GTA.',
                        'url' => null,
                        'sort_order' => 95,
                        'recorded_at' => ($prop->checked_at ?? $prop->updated_at)?->toIso8601String() ?? '',
                        'sequence' => (int) $prop->id,
                        'employer_visible' => false,
                    ];
                }
            }
        }

        // Malformed legacy dates must not become milestones or break date rendering.
        $events = self::sortEvents(array_values(array_filter($events, fn ($e) => self::recordedDate($e['date'] ?? null))));

        return array_values(array_filter($events, fn ($e) => $e['date'] <= today()->toDateString()));
    }

    public static function filterForActor(User $user, Apprentice $apprentice, array $events): array
    {
        if (LearningAccess::training($user, $apprentice)) {
            return $events;
        }

        // Active authorised employer view: only employer-authorised events, public details, and employer-accessible URLs.
        $out = [];
        foreach ($events as $event) {
            if (($event['employer_visible'] ?? true) === false) {
                continue;
            }
            $event['detail'] = $event['public_detail'] ?? 'Recorded milestone.';
            $url = $event['url'] ?? null;
            if ($url !== null && ! str_contains($url, '/workplace-support') && ! str_contains($url, '/electronic-reviews') && ! str_contains($url, '/review-appointments')) {
                $event['url'] = null;
            }
            $out[] = $event;
        }

        return $out;
    }

    public static function sortEvents(array $events): array
    {
        usort($events, static function (array $x, array $y): int {
            $dateCmp = strcmp((string) ($x['date'] ?? ''), (string) ($y['date'] ?? ''));
            if ($dateCmp !== 0) {
                return $dateCmp;
            }
            $orderCmp = ((int) ($x['sort_order'] ?? 50)) <=> ((int) ($y['sort_order'] ?? 50));
            if ($orderCmp !== 0) {
                return $orderCmp;
            }
            $recX = (string) ($x['recorded_at'] ?? '');
            $recY = (string) ($y['recorded_at'] ?? '');
            if ($recX !== '' && $recY !== '') {
                $recCmp = strcmp($recX, $recY);
                if ($recCmp !== 0) {
                    return $recCmp;
                }
            }
            $seqCmp = ((int) ($x['sequence'] ?? 0)) <=> ((int) ($y['sequence'] ?? 0));
            if ($seqCmp !== 0) {
                return $seqCmp;
            }

            return strcmp((string) ($x['title'] ?? ''), (string) ($y['title'] ?? ''));
        });

        return $events;
    }

    public static function upcoming(Apprentice $a, ?User $viewer = null): array
    {
        $items = [];
        $reviewAppointments = ReviewAppointment::where('apprentice_id', $a->id)
            ->where('state', 'Published')
            ->where('starts_at', '>=', now())
            ->orderBy('starts_at')
            ->get();
        foreach ($reviewAppointments as $appt) {
            if ($viewer && ! ReviewAppointments::visible($viewer, $appt)) {
                continue;
            }
            $date = $appt->starts_at->timezone(config('app.timezone'))->toDateString();
            $items[] = [
                'date' => $date,
                'type' => 'Progress review',
                'title' => 'Booked progress review',
                'detail' => 'Scheduled for '.$appt->starts_at->timezone(config('app.timezone'))->format('d/m/Y H:i').'. Moves to recorded milestones once completed.',
                'url' => route('review-appointments.show', $appt),
            ];
        }
        $outcome = ProgrammeOutcome::where('apprentice_id', $a->id)->first();
        $ctx = is_array($outcome?->context) ? $outcome->context : [];
        $flow = is_array($ctx['close_down'] ?? null) ? $ctx['close_down'] : [];
        $booking = $flow['booking'] ?? null;
        if (is_array($booking) && self::validCalendarDate($booking['assessment_date'] ?? null) && empty($flow['final_result']) && empty($ctx['epa_closure'])) {
            $items[] = [
                'date' => $booking['assessment_date'],
                'type' => 'End-point assessment',
                'title' => 'EPA appointment',
                'detail' => 'Booked assessment date'.(! empty($booking['centre']) ? ' ('.$booking['centre'].')' : '').'. Outcome recorded separately after assessment.',
                'url' => null,
            ];
        }
        usort($items, fn ($x, $y) => strcmp($x['date'], $y['date']) ?: strcmp($x['title'], $y['title']));

        return $items;
    }
}
