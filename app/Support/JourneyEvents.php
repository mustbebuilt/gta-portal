<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\Employer;
use App\Models\EntryContextEvent;
use App\Models\LearningTask;
use App\Models\Qualification;
use App\Models\SmartAction;
use App\Models\TrainingTopic;

class JourneyEvents
{
    public static function recordedDate(mixed $date):bool
    {
        return is_string($date)&&preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$date,$m)===1&&checkdate((int)$m[2],(int)$m[3],(int)$m[1])&&$date<=today()->toDateString();
    }

    public static function for(Apprentice $a): array
    {
        $events = [];
        if ($a->start_date) {
            $events[] = ['date' => $a->start_date->toDateString(), 'type' => 'Programme start', 'title' => 'First day in learning', 'detail' => 'Recorded start date', 'url' => route('apprentices.show', $a)];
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
        foreach (Qualification::where('apprentice_id', $a->id)->whereIn('status', ['Achieved', 'Already held'])->whereNotNull('achievement_date')->get() as $q) {
            $events[] = ['date' => $q->achievement_date->toDateString(), 'type' => 'Qualification result', 'title' => $q->title, 'detail' => $q->status.' · '.$q->result, 'url' => route('em.index', $a)];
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
                    'title' => $employerName ? 'Employer changed: '.$employerName : 'Employer changed',
                    'detail' => 'Recorded employer change effective '.$ev->effective_on->format('d/m/Y').'.',
                    'url' => route('apprentices.show', $a),
                ];
            }
        }
        // Malformed legacy dates must not become milestones or break date rendering.
        $events=array_values(array_filter($events,fn($e)=>self::recordedDate($e['date']??null)));
        usort($events, fn ($x, $y) => strcmp($x['date'], $y['date']) ?: strcmp($x['title'], $y['title']));

        return array_values(array_filter($events, fn ($e) => $e['date'] <= today()->toDateString()));
    }
}
