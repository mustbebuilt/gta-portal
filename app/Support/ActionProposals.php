<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\LearningTask;
use App\Models\SmartAction;
use App\Models\SmartActionDismissal;

class ActionProposals
{
    public static function binding(LearningTask $task): string
    {
        return hash('sha256', json_encode([
            $task->id,
            $task->apprentice_id,
            $task->version,
            $task->status,
            $task->due_date?->toDateString(),
            $task->template['sha256'] ?? null,
            collect($task->submissions ?? [])->last(),
        ], JSON_THROW_ON_ERROR));
    }

    public static function forApprentice(Apprentice $a): array
    {
        $actions = [];
        foreach (SmartAction::where('apprentice_id', $a->id)->get() as $action) {
            foreach ($action->allLinkedTaskIds() as $taskId) {
                $actions[$taskId] ??= $action;
            }
        }
        $actions = collect($actions);

        $tasks = LearningTask::where('apprentice_id', $a->id)->where('status', 'Referred')->orderBy('block')->orderBy('reference')->get();
        $corrections = $tasks->map(fn ($t) => [
            'task' => $t,
            'action' => $actions->get($t->id),
            'binding' => self::binding($t),
            'feedback' => collect($t->submissions ?? [])->last()['decision']['feedback'] ?? null,
            'block_label' => BlockTitleResolver::format($a, (int) $t->block),
        ]);
        $next = LearningTask::where('apprentice_id', $a->id)
            ->whereNotIn('status', ['Approved', 'Referred', 'Source required'])
            ->whereNotNull('due_date')
            ->whereDate('due_date', '>=', today())
            ->whereDate('due_date', '<=', today()->addDays(70))
            ->orderBy('due_date')
            ->get();

        return [
            'corrections' => $corrections,
            'nextTasks' => $next,
            'grouped' => self::groupedSuggestions($a, $actions),
        ];
    }

    /**
     * Group compatible referred/unfinished tasks (same block, outcome status, and deadline) into one
     * editable SMART action proposal, excluding tasks already covered or explicitly dismissed.
     */
    public static function groupedSuggestions(Apprentice $a, $existingActions = null): array
    {
        if ($existingActions === null) {
            $map = [];
            foreach (SmartAction::where('apprentice_id', $a->id)->get() as $action) {
                foreach ($action->allLinkedTaskIds() as $taskId) {
                    $map[$taskId] ??= $action;
                }
            }
            $existingActions = collect($map);
        }

        $dismissed = SmartActionDismissal::where('apprentice_id', $a->id)
            ->pluck('suggestion_key')
            ->flip()
            ->all();

        $candidates = LearningTask::where('apprentice_id', $a->id)
            ->where('status', 'Referred')
            ->whereNotNull('due_date')
            ->orderBy('block')
            ->orderBy('due_date')
            ->orderBy('id')
            ->get()
            ->filter(fn (LearningTask $t) => ! $existingActions->has($t->id));

        $plan = DeliveryPlan::approved($a);
        $groups = [];
        foreach ($candidates->groupBy(fn (LearningTask $t) => $t->block.'|'.$t->status.'|'.$t->due_date->toDateString()) as $key => $rows) {
            if ($rows->count() < 2) {
                continue;
            }
            $taskIds = $rows->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
            $suggestionKey = hash('sha256', $a->id.'|'.$key.'|'.implode(',', $taskIds));
            if (isset($dismissed[$suggestionKey])) {
                continue;
            }
            $first = $rows->first();
            $blockLabel = BlockTitleResolver::format($a, (int) $first->block, $plan);
            $refs = $rows->pluck('reference')->implode(', ');
            $groups[] = [
                'suggestion_key' => $suggestionKey,
                'block' => (int) $first->block,
                'block_label' => $blockLabel,
                'status' => $first->status,
                'due_date' => $first->due_date->toDateString(),
                'task_ids' => $taskIds,
                'tasks' => $rows,
                'title' => 'Complete '.$rows->count().' referred tasks in '.$blockLabel.' ('.$refs.')',
                'owner' => 'Apprentice',
            ];
        }

        return $groups;
    }
}
