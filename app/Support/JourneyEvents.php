<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\Employer;
use App\Models\EntryContextEvent;
use App\Models\LearningTask;
use App\Models\ProgrammeOutcome;
use App\Models\Qualification;
use App\Models\ReviewAppointment;
use App\Models\SmartAction;
use App\Models\TrainingTopic;

class JourneyEvents
{
    public static function recordedDate(mixed $date):bool
    {
        return is_string($date)&&preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$date,$m)===1&&checkdate((int)$m[2],(int)$m[3],(int)$m[1])&&$date<=today()->toDateString();
    }

    public static function validCalendarDate(mixed $date): bool
    {
        return is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    public static function for(Apprentice $a): array
    {
        $events = [];
        if ($a->start_date) {
            $events[] = ['date' => $a->start_date->toDateString(), 'type' => 'Induction', 'title' => 'First day in learning', 'detail' => 'Recorded start date', 'url' => route('apprentices.show', $a)];
        }
        $approvedPlan = DeliveryPlan::approved($a);
        if ($approvedPlan && filled($approvedPlan['approved_at'] ?? null)) {
            $planDate = substr((string) $approvedPlan['approved_at'], 0, 10);
            if (self::recordedDate($planDate)) {
                $events[] = [
                    'date' => $planDate,
                    'type' => 'Training plan',
                    'title' => 'Individual plan agreed',
                    'detail' => 'Starting point, prior learning, training hours and Maths and English targets recorded.',
                    'url' => route('delivery.show', $a),
                ];
            }
        }
        foreach (LearningTask::where('apprentice_id', $a->id)->where('status', 'Approved')->get() as $t) {
            $decision = collect($t->submissions ?? [])->last()['decision'] ?? null;
            if ($decision && filled($decision['date'] ?? null)) {
                $events[] = ['date' => $decision['date'], 'type' => 'Task approved', 'title' => $t->title, 'detail' => $decision['feedback'] ?? 'Tutor approval recorded', 'url' => route('tasks.show', $t)];
            }
        }
        foreach (TrainingTopic::where('apprentice_id', $a->id)->where('status', 'Completed')->whereNotNull('completion_date')->get() as $t) {
            $events[] = ['date' => $t->completion_date->toDateString(), 'type' => ucfirst($t->subject).' training', 'title' => $t->topic, 'detail' => 'Assigned training topic completed; qualification results remain separate', 'url' => route('topics.show', $t)];
        }
        foreach (Qualification::where('apprentice_id', $a->id)->where('status', 'Achieved')->whereNotNull('achievement_date')->get() as $q) {
            $events[] = ['date' => $q->achievement_date->toDateString(), 'type' => 'Qualification result', 'title' => $q->title.' achieved', 'detail' => 'Verified result: '.($q->result ?? 'Achieved').' (recorded separately from topic completion)', 'url' => route('em.index', $a)];
        }
        foreach (SmartAction::where('apprentice_id', $a->id)->whereNull('learning_task_id')->where('status', 'Completed')->whereNotNull('completion_date')->get() as $action) {
            $events[] = ['date' => $action->completion_date->toDateString(), 'type' => 'Agreed target completed', 'title' => $action->title, 'detail' => $action->measure, 'url' => route('actions.index', $a).'#action-'.$action->id];
        }
        foreach(ApprenticeExperience::blocks($a) as $block) {
            if(!$block['complete']){continue;}
            $dates=LearningTask::where('apprentice_id',$a->id)->where('block',$block['block'])->get()->map(fn($t)=>collect($t->submissions??[])->last()['decision']['date']??null)->filter()->values();
            if($dates->count()===5){$events[]=['date'=>$dates->max(),'type'=>'Training block tasks approved','title'=>'Block '.$block['block'].' task milestone','detail'=>'All five allocated source tasks have tutor approval. Other programme requirements remain separate.','url'=>route('learning.index',$a)];}
        }
        foreach(\App\Models\ApprenticeExperienceEntry::where('apprentice_id',$a->id)->where('kind','achievement')->where('state','Approved')->whereNotNull('happened_on')->get() as $e) {
            $events[]=['date'=>$e->happened_on->toDateString(),'type'=>'Checked workplace achievement','title'=>$e->title,'detail'=>$e->detail.' — Tutor response: '.$e->response,'url'=>route('experience.index',['filter'=>'achievement'])];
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
                    'url' => route('apprentices.show', $a),
                ];
            }
        }
        $outcome = ProgrammeOutcome::where('apprentice_id', $a->id)->first();
        $ctx = is_array($outcome?->context) ? $outcome->context : [];
        $flow = is_array($ctx['close_down'] ?? null) ? $ctx['close_down'] : [];
        if (filled($flow['gateway']['confirmed_on'] ?? null) && self::recordedDate($flow['gateway']['confirmed_on'])) {
            $events[] = [
                'date' => $flow['gateway']['confirmed_on'],
                'type' => 'Gateway',
                'title' => 'Gateway confirmed',
                'detail' => 'Required qualifications, evidence and Gateway readiness confirmed.',
                'url' => route('gateway.show', $a),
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
                'url' => null,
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
                    'url' => null,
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
                    'url' => null,
                ];
            }
        }
        // Malformed legacy dates must not become milestones or break date rendering.
        $events=array_values(array_filter($events,fn($e)=>self::recordedDate($e['date']??null)));
        usort($events, fn ($x, $y) => strcmp($x['date'], $y['date']) ?: strcmp($x['title'], $y['title']));

        return array_values(array_filter($events, fn ($e) => $e['date'] <= today()->toDateString()));
    }

    public static function upcoming(Apprentice $a): array
    {
        $items = [];
        $reviewAppointments = ReviewAppointment::where('apprentice_id', $a->id)
            ->where('state', 'Published')
            ->where('starts_at', '>=', now())
            ->orderBy('starts_at')
            ->get();
        foreach ($reviewAppointments as $appt) {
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
