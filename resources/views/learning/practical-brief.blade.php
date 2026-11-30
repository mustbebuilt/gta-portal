<section class="panel task-sheet-brief" aria-labelledby="task-sheet-brief">
    <dl class="task-sheet-meta">
        <div><dt>Time</dt><dd>{{ $brief['time'] }}</dd></div>
        <div><dt>Evidence</dt><dd>{{ $brief['evidence'] }}</dd></div>
        <div><dt>Programme point <small>(scheme of work)</small></dt><dd>{{ $brief['weeks'] }}</dd></div>
    </dl>
    <h2 id="task-sheet-brief">Your task</h2>
    <p>{{ $brief['scenario'] }}</p>
    @if($learner && $task->editable())
        <p><a href="#task-work">Go to practical record</a></p>
    @endif

    <h3>What you must do</h3>
    <ol class="task-sheet-steps">
        @foreach($brief['steps'] as $step)
            <li>{{ $step }}</li>
        @endforeach
    </ol>

    @if($brief['criteria'])
    <h3>What good evidence looks like</h3>
    <dl class="task-sheet-evidence-grid">
        @foreach($brief['criteria'] as $criterion)
            <div><dt>{{ $criterion['title'] }}</dt><dd>{{ $criterion['detail'] }}</dd></div>
        @endforeach
    </dl>

    @endif

    <h3>You will need</h3>
    <ul class="task-sheet-resources">
        @foreach($brief['resources'] as $resource)
            <li>{{ $resource }}</li>
        @endforeach
    </ul>

    @if(!empty($brief['notes']))
        <h3>Additional task guidance</h3>
        <p class="recorded-answer">{{ $brief['notes'] }}</p>
    @endif

    <details class="task-sheet-source">
        <summary>Linked knowledge, skills and behaviours (KSBs)</summary>
        @foreach($brief['alignment'] as $line)
            <p>{{ $line }}</p>
        @endforeach
    </details>
</section>
