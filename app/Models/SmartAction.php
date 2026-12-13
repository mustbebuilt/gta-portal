<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SmartAction extends Model
{
    use HasFactory;

    public const OTJ_CATCHUP = 'otj';

    public const OWNERS = ['Apprentice', 'Tutor', 'Learning & Progress Mentor', 'Employer / workplace mentor'];

    protected $attributes = ['status' => 'To do', 'version' => 1];

    protected $fillable = ['apprentice_id', 'learning_task_id', 'linked_task_ids', 'created_by', 'title', 'owner', 'due_date', 'method', 'measure', 'evidence_method', 'relevance', 'learning_reference', 'support', 'smart_data', 'action_number', 'creation_token', 'closure_reason', 'closed_without_achievement_at', 'closed_by', 'completion_source'];

    protected function casts(): array
    {
        return ['due_date' => 'date', 'completion_date' => 'date', 'linked_task_ids' => 'array', 'closed_without_achievement_at' => 'datetime', 'smart_data' => 'array', 'history' => 'array', 'version' => 'integer', 'action_number' => 'integer'];
    }

    public function apprentice(): BelongsTo
    {
        return $this->belongsTo(Apprentice::class);
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(LearningTask::class, 'learning_task_id');
    }

    /** @return list<int> */
    public function allLinkedTaskIds(): array
    {
        $ids = [];
        if ($this->learning_task_id) {
            $ids[] = (int) $this->learning_task_id;
        }
        foreach ((array) ($this->linked_task_ids ?? []) as $id) {
            $intId = (int) $id;
            if ($intId > 0 && ! in_array($intId, $ids, true)) {
                $ids[] = $intId;
            }
        }

        return $ids;
    }

    /** @return ?array{total: int, approved: int, awaiting_marking: int, remaining_ids: list<int>, label: string} */
    public function groupedProgress(): ?array
    {
        $ids = $this->allLinkedTaskIds();
        if (count($ids) < 2 && empty($this->linked_task_ids)) {
            return null;
        }

        $tasks = LearningTask::where('apprentice_id', $this->apprentice_id)
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get(['id', 'status']);

        $total = count($ids);
        $approved = $tasks->where('status', 'Approved')->count();
        $awaiting = $tasks->where('status', 'Awaiting marking')->count();
        $remainingIds = $tasks->where('status', '!=', 'Approved')->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        return [
            'total' => $total,
            'approved' => $approved,
            'awaiting_marking' => $awaiting,
            'remaining_ids' => $remainingIds,
            'label' => $approved.' of '.$total.' approved',
        ];
    }

    public function currentStatus(): string
    {
        if ($this->status === 'Closed' || $this->closed_without_achievement_at !== null) {
            return 'Closed';
        }

        $linkedIds = $this->allLinkedTaskIds();
        if (count($linkedIds) > 1 || ! empty($this->linked_task_ids)) {
            $tasks = LearningTask::where('apprentice_id', $this->apprentice_id)
                ->whereIn('id', $linkedIds)
                ->get(['id', 'status']);
            if ($tasks->count() === count($linkedIds) && $tasks->every(fn (LearningTask $t) => $t->status === 'Approved')) {
                return 'Completed';
            }
            if ($tasks->contains(fn (LearningTask $t) => $t->status === 'Awaiting marking')) {
                return 'With tutor';
            }

            return 'To do';
        }

        if (! $this->learning_task_id) {
            return $this->status;
        }
        if ($this->method !== 'linked-task' && in_array($this->status, ['Completed', 'With tutor'], true)) {
            return $this->status;
        }

        return match ($this->task?->status) {
            'Approved' => 'Completed', 'Awaiting marking' => 'With tutor', default => $this->status
        };
    }

    public function completedOn(): ?Carbon
    {
        $linkedIds = $this->allLinkedTaskIds();
        if (count($linkedIds) > 1 || ! empty($this->linked_task_ids)) {
            $tasks = LearningTask::where('apprentice_id', $this->apprentice_id)
                ->whereIn('id', $linkedIds)
                ->get();
            if ($tasks->count() !== count($linkedIds) || ! $tasks->every(fn (LearningTask $t) => $t->status === 'Approved')) {
                return null;
            }
            $dates = $tasks->map(function (LearningTask $t): ?Carbon {
                $latest = collect($t->submissions ?? [])->last();
                $date = $latest['decision']['date'] ?? null;

                return ($latest['decision']['status'] ?? null) === 'Approved' && is_string($date) && Carbon::canBeCreatedFromFormat($date, 'Y-m-d')
                    ? Carbon::createFromFormat('!Y-m-d', $date)
                    : null;
            })->filter();

            return $dates->sort()->last() ?: $this->completion_date;
        }

        if (! $this->learning_task_id) {
            return $this->completion_date;
        }
        if ($this->task?->status !== 'Approved') {
            return ($this->method !== 'linked-task' && $this->status === 'Completed')
                ? $this->completion_date
                : null;
        }

        $latest = collect($this->task->submissions ?? [])->last();
        $decision = $latest['decision'] ?? [];
        $date = $decision['date'] ?? null;

        return ($decision['status'] ?? null) === 'Approved' && is_string($date) && Carbon::canBeCreatedFromFormat($date, 'Y-m-d')
            ? Carbon::createFromFormat('!Y-m-d', $date)
            : $this->completion_date;
    }

    public function deadline(): ?Carbon
    {
        return $this->due_date ?? $this->task?->due_date;
    }

    public function overdue(): bool
    {
        return ! in_array($this->currentStatus(), ['Completed', 'Closed'], true)
            && $this->deadline()
            && $this->deadline()->lt(today());
    }
}
