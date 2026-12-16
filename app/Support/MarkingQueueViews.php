<?php
namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class MarkingQueueViews
{
    public const VIEWS=['overdue','today','all','date-check','needs-owner'];

    public const TYPES = ['', 'practical', 'knowledge', 'jobcard', 'resubmission', 'overdue'];

    public static function parameters(mixed $input): array
    {
        if (!is_array($input)) {
            $input = [];
        }
        $type = in_array($input['type'] ?? null, self::TYPES, true) ? $input['type'] : '';
        $params = [
            'view'=>in_array($input['view'] ?? null, self::VIEWS, true) ? $input['view'] : 'all',
            'search'=>is_string($input['search'] ?? null) ? trim(mb_substr($input['search'], 0, 250)) : '',
            'tutor'=>is_string($input['tutor'] ?? null) ? mb_substr($input['tutor'], 0, 30) : '',
        ];
        if ($type !== '') {
            $params['type'] = $type;
        }

        return $params;
    }

    public static function filter(Builder $query, string $search, string $tutor, string $type = ''): Builder
    {
        if ($tutor === 'unassigned') {
            $query->whereHas('apprentice', fn ($a) => $a->whereNull('tutor_id'));
        } elseif ($tutor !== '') {
            $query->whereHas('apprentice', fn ($a) => $a->where('tutor_id', $tutor));
        }
        $search = trim($search);
        if ($search !== '') {
            foreach (preg_split('/\s+/u', $search, -1, PREG_SPLIT_NO_EMPTY) as $term) {
                $pattern = '%'.$term.'%';
                $query->where(function (Builder $q) use ($term, $pattern): void {
                    if (ctype_digit($term)) {
                        $q->orWhere('learning_tasks.id', (int) $term);
                    }
                    $q->orWhere('learning_tasks.reference', 'like', $pattern)
                        ->orWhere('learning_tasks.title', 'like', $pattern)
                        ->orWhereHas('apprentice', fn (Builder $name) => $name
                            ->where('reference', 'like', $pattern)
                            ->orWhere('first_name', 'like', $pattern)
                            ->orWhere('last_name', 'like', $pattern));
                });
            }
        }
        if ($type === 'practical') {
            $query->whereIn('template_kind', ['practical', 'jobcard']);
        } elseif ($type === 'knowledge') {
            $query->where('template_kind', 'knowledge');
        } elseif ($type === 'jobcard') {
            $query->where('template_kind', 'jobcard');
        } elseif ($type === 'overdue') {
            $query->where('submitted_at', '<', now()->subDays(7));
        } elseif ($type === 'resubmission') {
            $resubIds = (clone $query)
                ->select(['learning_tasks.id', 'learning_tasks.submissions'])
                ->get()
                ->filter(fn ($task) => count((array) ($task->submissions ?? [])) > 1)
                ->pluck('id')
                ->all();
            $query->whereIn('learning_tasks.id', $resubIds ?: [0]);
        }

        return $query->distinct('learning_tasks.id');
    }

    public static function next(User $user, array $filters, int $previous): ?int
    {
        $query = MarkingReminders::query($user)->whereKeyNot($previous);
        $tutor = $filters['tutor'];
        if (!LearningAccess::manager($user)) {
            $tutor = '';
        } elseif ($tutor !== 'unassigned' && $tutor !== '' && !ctype_digit($tutor)) {
            return null;
        }

        return self::apply(self::filter($query, $filters['search'], $tutor, $filters['type'] ?? ''), $filters['view'])
            ->orderBy('submitted_at')->orderBy('id')->cursor()
            ->first(function ($task) {
                $attempt = collect($task->submissions ?? [])->last();
                return ($task->template['kind'] ?? 'source-pending') !== 'source-pending'
                    && is_array($attempt) && array_key_exists('decision', $attempt) && $attempt['decision'] === null
                    && ($attempt['template_hash'] ?? null) === ($task->template['sha256'] ?? null);
            })?->id;
    }

    public static function apply(Builder $query,string $view): Builder
    {
        if($view==='overdue'){return $query->where('submitted_at','<',now()->subDays(7));}
        if($view==='today'){
            // Valid, not-yet-overdue seven-calendar-day deadlines falling today.
            return $query->whereNotNull('submitted_at')->where('submitted_at','<=',now())
                ->where('submitted_at','>=',now()->subDays(7))
                ->where('submitted_at','>=',today()->subDays(7))
                ->where('submitted_at','<',today()->addDay()->subDays(7));
        }
        if($view==='date-check'){return $query->where(fn($q)=>$q->whereNull('submitted_at')->orWhere('submitted_at','>',now()));}
        if($view==='needs-owner'){return $query->whereDoesntHave('apprentice.tutor',fn($q)=>$q->where('active',true)->where('role','tutor'));}
        return $query;
    }
    public static function counts(Builder $query): array
    {
        return ['awaiting'=>(clone $query)->count(),'overdue'=>self::apply(clone $query,'overdue')->count(),'due_today'=>self::apply(clone $query,'today')->count(),'date_checks'=>self::apply(clone $query,'date-check')->count(),'owner_checks'=>self::apply(clone $query,'needs-owner')->count()];
    }
}
