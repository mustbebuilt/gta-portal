<section class="panel" id="reflection-start">
    <h2>Task 5A · Before training</h2>
    <p><strong>{{ $reflection['label'] }}</strong>@if($reflection['baseline']) · {{ $reflection['baseline'] }}@endif</p>
    @if($reflection['brief'])
        <h3>What you’ll learn in this block</h3>
        <p>{{ $reflection['brief'] }}</p>
    @endif
    @if($reflectionLearner && !($release['open'] ?? true) && !$reflection['baseline'] && !$task->submissions)
        <p class="muted">{{ $release['label'] ?? 'This block is not yet open.' }}</p>
    @elseif($reflectionLearner && $task->editable() && !$reflection['baseline'] && !$task->submissions)
        <p>Rate what you can do before this block. Your answers are locked once saved.</p>
        <form method="post" action="{{ route('tasks.reflection-start', $task) }}">
            @csrf
            <input type="hidden" name="version" value="{{ $task->version }}">
            @include('learning.fields', ['fields' => $startFields, 'values' => $currentAnswers, 'readonly' => false])
            <button class="primary">Save starting assessment</button>
        </form>
    @elseif(collect($startFields)->contains(fn ($field) => filled($currentAnswers[$field['name']] ?? null)))
        <details @if($markingFocus) open @endif>
            <summary>View starting answers</summary>
            @include('learning.fields', ['fields' => $startFields, 'values' => $currentAnswers, 'readonly' => true])
        </details>
    @endif
</section>
