@php
    $dailyUser = auth()->user();
    $todayRegisterSession = null;
    $nextMarkingTask = null;
    $activeReviewDraft = null;
    if (in_array($dailyUser->role, ['admin', 'ceo', 'tutor'], true)) {
        $todayStr = today(config('app.timezone'))->toDateString();
        $todayQuery = \App\Models\TrainingSession::whereDate('session_date', $todayStr)->where('state', '!=', 'Cancelled');
        if ($dailyUser->role === 'tutor') {
            $tGroupIds = \App\Models\TutorGroup::where('tutor_id', $dailyUser->id)->pluck('id');
            $todayQuery->where(fn ($q) => $q->whereIn('tutor_group_id', $tGroupIds)->orWhere('cover_tutor_id', $dailyUser->id));
        }
        $todayRegisterSession = $todayQuery->orderBy('start_time')->orderBy('id')->first();

        $visibleIds = \App\Models\Apprentice::visibleTo($dailyUser)->pluck('id');
        if ($visibleIds->isNotEmpty()) {
            $nextMarkingTask = \App\Models\LearningTask::whereIn('apprentice_id', $visibleIds)
                ->where('status', 'Awaiting marking')
                ->orderBy('submitted_at')
                ->orderBy('id')
                ->first(['id', 'apprentice_id', 'reference', 'title']);
            $activeReviewDraft = \App\Models\ProgressReviewDraft::whereIn('apprentice_id', $visibleIds)
                ->whereIn('state', ['Draft', 'Ready for signatures'])
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->first(['id', 'apprentice_id', 'state']);
        }
    }
@endphp
<nav aria-label="Daily work" class="toolbar">
    @if(in_array($dailyUser->role, ['admin', 'ceo', 'tutor'], true))
        @if($todayRegisterSession)
            <a class="button primary" href="{{ route('attendance.show', $todayRegisterSession) }}">Open today’s register</a>
        @endif
        @if(!$todayRegisterSession || ($nextRegister && (int) $nextRegister['session']->id !== (int) $todayRegisterSession->id))
            <a class="button" href="{{ $nextRegister ? route('attendance.show', $nextRegister['session']) : route('attendance.index') }}">
                {{ $nextRegister ? 'Open next register' : 'Apprentice registers' }}
            </a>
        @endif
        @if($nextMarkingTask)
            <a class="button" href="{{ route('tasks.show', ['task' => $nextMarkingTask, 'from_marking' => 1]) }}">Start marking</a>
        @endif
        @if($activeReviewDraft)
            <a class="button" href="{{ route('reviews.edit', [$activeReviewDraft->apprentice_id, $activeReviewDraft->id]) }}">Continue review</a>
        @else
            <a class="button" href="{{ route('reviews.index', ['view' => 'upcoming']) }}">Upcoming reviews</a>
        @endif
    @endif
    @if(\App\Support\SavedPortalWork::allowed($dailyUser))
        <a class="button" href="{{ route('saved-work.index') }}">Continue a draft</a>
    @endif
    <details>
        <summary>More work lists</summary>
        <ul>
            <li><a href="{{ route('operations-desk.index', ['q' => $q]) }}">Recorded staff follow-ups</a></li>
            @if(in_array($dailyUser->role, ['admin', 'ceo', 'tutor'], true))
                <li><a href="{{ route('dashboard.index') }}">All listed work</a></li>
            @endif
        </ul>
    </details>
</nav>
