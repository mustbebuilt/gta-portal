@php($approved = $task->status === 'Approved')
@php($decision = collect($task->submissions ?? [])->reverse()->pluck('decision')->first(fn ($entry) => ($entry['status'] ?? null) === $task->status))
@php($feedback = \App\Support\TaskPresentation::decisionFeedback($task, $decision))
@php($marks = $decision['source_fields'] ?? [])
<section class="panel" aria-labelledby="apprentice-feedback">
    <h2 id="apprentice-feedback">{{ $isKnowledge ? ($approved ? 'Paper assessment passed' : 'Paper assessment referred') : ($approved ? 'Task approved' : 'Changes requested') }}</h2>
    @if(filled($decision['tutor_name'] ?? null))
        <p class="muted">{{ $decision['tutor_name'] }}@if(filled($decision['date'] ?? null)) · {{ $decision['date'] }}@endif</p>
    @endif
    @if($isKnowledge && is_numeric($marks['marks_achieved'] ?? null) && ($marks['marks_available'] ?? 0) > 0)
        <p><strong>{{ $marks['marks_achieved'] }} of {{ $marks['marks_available'] }}</strong> · {{ round(100 * $marks['marks_achieved'] / $marks['marks_available'], 1) }}%</p>
    @endif
    @if(filled($feedback))
        <h3>{{ $approved ? 'Tutor feedback' : 'Most recent referral feedback' }}</h3>
        <p class="recorded-answer">{{ $feedback }}</p>
    @elseif(!$approved)
        <p>Ask your tutor what to change before trying again.</p>
    @endif

    @if($approved)
        <p><a class="button primary" href="{{ route('learning.index', $apprentice) }}">Back to your training tasks</a></p>
    @elseif($isEditing)
        <p>Make the changes your tutor requested, then submit your work again.</p>
        <p><a class="button primary" href="#task-work">Make your changes</a></p>
    @elseif($isKnowledge)
        <p>Your tutor will tell you what to do before your next paper assessment.</p>
    @else
        <p>Ask your tutor when you can update this task.</p>
    @endif
</section>
