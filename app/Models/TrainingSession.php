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

    protected $fillable = ['tutor_group_id', 'cover_tutor_id', 'cover_authorized_by', 'cover_authorized_at', 'cover_reason', 'created_by', 'name', 'session_date', 'start_time', 'end_time', 'planned_learning', 'planned_sow_week_id', 'planned_lesson_plan', 'breaks', 'members', 'replaces_session_id', 'centre_name', 'room_name', 'delivery_mode'];

    protected function casts(): array
    {
        return ['session_date' => 'date', 'breaks' => 'array', 'members' => 'array', 'history' => 'array', 'planned_lesson_plan' => 'array', 'version' => 'integer', 'cover_authorized_at' => 'datetime'];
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

    public function coverTutor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cover_tutor_id');
    }

    public function marks(): HasMany
    {
        return $this->hasMany(AttendanceMark::class);
    }

    public function replacesSession(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_session_id');
    }

    public function replacementSessions(): HasMany
    {
        return $this->hasMany(self::class, 'replaces_session_id');
    }

    public function changeRevisions(): HasMany
    {
        return $this->hasMany(SessionChangeRevision::class);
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
        $marks = $this->relationLoaded('marks') ? $this->marks : $this->marks()->get(['apprentice_id', 'code', 'otj_confirmed']);
        $marked = $marks->filter(fn ($m) => filled($m->code));
        if ($marked->isEmpty()) {
            return 'Ended — register not marked';
        }

        $hasSubmissionEvent = collect($this->history ?? [])->contains(fn ($e) => in_array($e['event'] ?? null, ['register_saved', 'attendance_saved', 'submitted', 'attendance_corrected'], true));
        $attended = $marked->filter(fn ($m) => in_array($m->code, ['O', 'T'], true));
        $allAttendedConfirmed = $attended->isNotEmpty() && $attended->every(fn ($m) => (bool) $m->otj_confirmed);

        if (! $hasSubmissionEvent && ! $allAttendedConfirmed) {
            return 'Marked — awaiting submission';
        }

        $memberCount = is_array($this->members) ? count(array_unique(array_map('intval', $this->members))) : 0;

        return $memberCount > 0 && $marked->count() >= $memberCount ? 'Submitted' : 'Partially marked';
    }
}
