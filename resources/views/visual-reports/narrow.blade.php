@extends('layout')
@section('title', 'Visual reports')
@section('content')
<header class="page-heading">
    <div>
        <h1>Visual reports</h1>
        <p>Choose a smaller report</p>
    </div>
    <div class="toolbar">
        <a class="button" href="{{ route('reports.index') }}">Reports</a>
    </div>
</header>
<section class="panel" aria-labelledby="visual-report-limit">
    <h2 id="visual-report-limit">{{ $report['count'] }} apprentice records in this selection</h2>
    <p>Visual reports display up to 200 apprentice records per page. Choose a group, open an individual apprentice’s report, or view the paginated multi-page report.</p>
    <p><a class="button primary" href="{{ route('visual-reports.index', array_filter(['group' => $report['group'], 'from' => $report['from'], 'to' => $report['to'], 'page' => 1])) }}">View paginated report (200 per page · {{ $report['count'] }} total)</a></p>
    @if($report['groups']->isNotEmpty())
        <form method="get" action="{{ route('visual-reports.index') }}">
            <label for="visual-report-group">Group</label>
            <select id="visual-report-group" name="group" required>
                <option value="">Choose a group</option>
                @foreach($report['groups'] as $group)
                    <option value="{{ $group->id }}" @selected($report['group'] === $group->id)>{{ $group->name }}</option>
                @endforeach
            </select>
            <input type="hidden" name="from" value="{{ $report['from'] }}">
            <input type="hidden" name="to" value="{{ $report['to'] }}">
            <button class="primary">Run group report</button>
        </form>
    @endif
    <p><a href="{{ route('apprentices.index') }}">Find an apprentice</a></p>
</section>
@endsection
