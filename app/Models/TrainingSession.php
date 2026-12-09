<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TrainingSession extends Model
{
    use HasFactory;

    protected $attributes = ['version' => 1, 'state' => 'Planned'];

    protected $fillable = ['tutor_group_id', 'created_by', 'name', 'session_date', 'start_time', 'end_time', 'planned_learning', 'planned_sow_week_id', 'planned_lesson_plan', 'breaks', 'members'];

    protected function casts(): array
    {
        return ['session_date' => 'date', 'breaks' => 'array', 'members' => 'array', 'history' => 'array', 'planned_lesson_plan' => 'array', 'version' => 'integer'];
    }

    public function getPlannedSubjectsAttribute(): array
    {
        $plan = collect($this->history ?? [])->firstWhere('event', 'session_planned_subjects');

        return $plan['subjects'] ?? [];
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(TutorGroup::class, 'tutor_group_id');
    }

    public function marks(): HasMany
    {
        return $this->hasMany(AttendanceMark::class);
    }

    public function ended(): bool
    {
        return now()->gte(Carbon::parse($this->session_date->toDateString().' '.$this->end_time, config('app.timezone')));
    }

    public function registerStatusLabel(): string
    {
        if ($this->state === 'Cancelled') {
            return 'Cancelled';
        }
        if (! $this->ended()) {
            return 'Planned';
        }
        $marks = $this->relationLoaded('marks') ? $this->marks : $this->marks()->get(['apprentice_id', 'code']);
        $markedCount = $marks->filter(fn ($m) => filled($m->code))->count();
        if ($markedCount === 0) {
            return 'Ended — register not marked';
        }
        $memberCount = is_array($this->members) ? count(array_unique(array_map('intval', $this->members))) : 0;

        return $memberCount > 0 && $markedCount >= $memberCount ? 'Submitted' : 'Partially marked';
    }
}
