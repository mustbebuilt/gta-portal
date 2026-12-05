<header class="page-heading gta-overview-heading">
    <div>
        <h1>Staff Overview &amp; Caseload</h1>
        <p>Welcome back, {{ auth()->user()->name }}. Here is your current training activity and compliance status.</p>
    </div>
</header>

<dl class="gta-overview-stats" aria-label="Caseload figures">
    <div><dt>Apprentices in this view</dt><dd>{{ $metrics['apprentices'] }}</dd></div>
    <div><dt>Pending Marking</dt><dd class="pending">{{ $metrics['awaiting'] }}</dd></div>
    <div><dt>SLA Overdue (&gt; 7 Days)</dt><dd class="late">{{ $metrics['overdue_marking'] }}</dd></div>
    <div><dt>Approved Case Studies</dt><dd class="approved">{{ $staffOverview['approvedCases'] }}</dd></div>
</dl>

<section class="panel gta-marking-recent" aria-labelledby="gta-marking-recent-title">
    <header class="gta-marking-heading">
        <div>
            <h2 id="gta-marking-recent-title">Recent Submissions Waiting Review</h2>
            <p class="muted">Tasks awaiting whole-task approval by an assigned GTA tutor.</p>
        </div>
        <a href="{{ route('marking.index', ['kind' => 'vocational']) }}">View Full Marking Queue →</a>
    </header>

    @if($staffOverview['recent']->isNotEmpty())
        <div class="table-scroll" tabindex="0" role="region" aria-labelledby="gta-marking-recent-title">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Apprentice</th>
                        <th scope="col">Block &amp; Task</th>
                        <th scope="col">Submitted At</th>
                        <th scope="col">Waiting</th>
                        <th scope="col">SLA Rating</th>
                        <th scope="col">Action</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($staffOverview['recent'] as $task)
                        <tr>
                            <th scope="row">{{ $task->apprentice->first_name }} {{ $task->apprentice->last_name }}</th>
                            <td>Block {{ $task->block }} · {{ $task->title }}</td>
                            <td><time datetime="{{ $task->submitted_at->toDateString() }}">{{ $task->submitted_at->format('d M Y') }}</time></td>
                            <td>{{ trans_choice(':count day|:count days', (int) $task->submitted_at->diffInDays(now())) }}</td>
                            <td><span class="status {{ $task->markingOverdue() ? 'red' : 'amber' }}">{{ $task->markingOverdue() ? 'Overdue' : 'Pending' }}</span></td>
                            <td><a href="{{ route('tasks.show', $task) }}" aria-label="Review {{ $task->title }} for {{ $task->apprentice->first_name }} {{ $task->apprentice->last_name }}">Review</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @else
        <p>No dated submissions waiting for review in this view.</p>
    @endif
</section>
