@extends('layout')
@section('title',$report['title'])
@section('content')
@php($exportParams = array_filter(\Illuminate\Support\Arr::except($report['filters'], ['page']), fn ($v) => $v !== null && $v !== ''))
@php($pageParams = array_filter($report['filters'], fn ($v) => $v !== null && $v !== ''))
@php($pg = $report['pagination'] ?? ['overall_count' => $report['record_count'], 'page_count' => $report['page_record_count'] ?? $report['record_count'], 'current_page' => 1, 'last_page' => 1, 'showing_from' => 1, 'showing_to' => $report['record_count']])
<header class="page-heading">
    <div>
        <h1>{{ $report['title'] }}</h1>
        <p>{{ $report['scope_label'] }} · Showing {{ $pg['showing_from'] }}–{{ $pg['showing_to'] }} of {{ $pg['overall_count'] }} matching apprentice records ({{ $pg['page_count'] }} on this page; totals &amp; charts cover all {{ $pg['overall_count'] }}).</p>
        <p>Data captured {{ \Carbon\Carbon::parse($report['captured_at'])->timezone('Europe/London')->format('d M Y H:i') }} UK time.</p>
    </div>
    <div class="toolbar">
        <a class="button primary" href="{{ route('visual-reports.pdf', $exportParams) }}">Download full PDF</a>
        <a class="button" href="{{ route('visual-reports.csv', $exportParams) }}">Download CSV</a>
        <button type="button" data-print>Print report</button>
        <a class="button" href="{{ auth()->user()->role === 'manager' ? route('centre-oversight.index') : route('dashboard.index', array_filter(request()->only('group', 'apprentice'))) }}">Back to dashboard</a>
    </div>
</header>
@include('learning.errors')
<form class="panel search" method="get" action="{{ route('visual-reports.index') }}">
    @if($report['filters']['apprentice'])<input type="hidden" name="apprentice" value="{{ $report['filters']['apprentice'] }}">@endif
    <label>Attendance from <input type="date" name="from" value="{{ $report['attendance_from'] }}" required></label>
    <label>Attendance to <input type="date" name="to" value="{{ $report['attendance_to'] }}" required></label>
    @if(auth()->user()->role !== 'apprentice' && $report['groups']->isNotEmpty())
        <label>Tutor group (optional)
            <select name="group">
                <option value="">All authorised groups</option>
                @foreach($report['groups'] as $group)
                    <option value="{{ $group->id }}" @selected((int) ($report['filters']['group'] ?? 0) === $group->id)>{{ $group->name }}</option>
                @endforeach
            </select>
        </label>
        <label>Reference (optional) <input type="text" name="reference" value="{{ $report['filters']['reference'] ?? '' }}" maxlength="40"></label>
    @endif
    <button type="submit">Apply filters</button>
    <a class="button" href="{{ route('visual-reports.index') }}">Clear filters</a>
</form>
<p>Charts and overall totals cover the entire authorised selection ({{ $pg['overall_count'] }} apprentice record(s)); only the detail rows below are paged. Attendance covers {{ $report['attendance_from'] }} to {{ $report['attendance_to'] }}. Unknown values are shown explicitly.</p>
@php($attendanceChart = collect($report['charts'])->firstWhere('key', 'attendance-trend'))
@if($report['attendance_blocked'])
    <p class="notice" role="status">Attendance figures are unavailable for this period. Ask an administrator to check the apprentice lists on the saved registers. The other findings are available below.</p>
@endif
@php($attendance = $report['attendance_total'])
@php($pageAttendance = $report['page_attendance_total'] ?? $attendance)
@php($rating = \App\Support\ReportThresholds::internal($attendance['percent'] ?? null, 'attendance', $attendance['expected'] ?? null))
@if($attendanceChart)
    @include('visuals.panel', ['chart' => $attendanceChart])
@endif
<div class="dashboard-grid">
    <section class="panel" data-visual-overall-totals>
        <h2>Overall selection totals ({{ $report['overall_totals']['apprentices'] ?? $pg['overall_count'] }} apprentices)</h2>
        <p><strong>{{ isset($attendance['percent']) ? number_format($attendance['percent'], 1).'%' : 'Unknown' }}</strong>
            <span class="report-rag report-rag-{{ $rating['status'] }}">{{ $rating['label'] }}</span></p>
        @if($attendance)<p>{{ $attendance['attended'] }} of {{ $attendance['expected'] }} expected apprentice-sessions · {{ $attendance['unmarked'] }} unmarked.</p>@endif
        <details><summary>GTA attendance thresholds</summary><p>{{ $rating['rule'] }}</p></details>
    </section>
    <section class="panel" data-visual-page-totals>
        <h2>This page totals (rows {{ $pg['showing_from'] }}–{{ $pg['showing_to'] }} of {{ $pg['overall_count'] }})</h2>
        <p><strong>{{ isset($pageAttendance['percent']) ? number_format($pageAttendance['percent'], 1).'%' : 'Unknown' }}</strong>
            ({{ $pg['page_count'] }} apprentice(s) shown on page {{ $pg['current_page'] }} of {{ $pg['last_page'] }})</p>
        @if($pageAttendance)<p>{{ $pageAttendance['attended'] }} of {{ $pageAttendance['expected'] }} expected apprentice-sessions · {{ $pageAttendance['unmarked'] }} unmarked.</p>@endif
    </section>
</div>
@include('visuals.controls')
<h2 id="report-comparisons">Review and training measures</h2>
<div class="visual-grid" aria-labelledby="report-comparisons">
    @foreach(collect($report['charts'])->where('compact', true) as $chart)
        @include('visuals.panel')
    @endforeach
</div>
@php($taskChart=collect($report['charts'])->firstWhere('key','tasks'))
@if($taskChart)@include('visuals.task-summary')@endif
<div class="visual-grid">@foreach($report['charts'] as $chart)@continue($chart['key'] === 'attendance-trend' || !empty($chart['compact']))@include('visuals.panel')@endforeach</div>
@include('reports.headline', [
    'title' => 'Off-the-job training follow-up',
    'basis' => 'Source checks on the current occupational training ledger across the whole authorised selection.',
    'items' => [
        ["Apprentices with pending OTJ sources", $report['overall_totals']['otj_pending_apprentices'] ?? collect($report['details'])->where('otj_pending', '>', 0)->count(), 'exceptions'],
        ["Apprentices with invalid OTJ sources", $report['overall_totals']['otj_checks_apprentices'] ?? collect($report['details'])->where('otj_checks', '>', 0)->count(), 'exceptions']
    ],
])
@if(auth()->user()->role !== 'apprentice')
@include('visual-reports.otj-followup')
@endif
@if($pg['last_page'] > 1)
<nav class="panel toolbar" aria-label="Detail rows pagination" data-visual-pagination>
    <span>Page {{ $pg['current_page'] }} of {{ $pg['last_page'] }} (showing {{ $pg['showing_from'] }}–{{ $pg['showing_to'] }} of {{ $pg['overall_count'] }} apprentices)</span>
    @if($pg['current_page'] > 1)<a class="button" href="{{ route('visual-reports.index', [...$exportParams, 'page' => $pg['current_page'] - 1]) }}">Previous page</a>@endif
    @if($pg['current_page'] < $pg['last_page'])<a class="button" href="{{ route('visual-reports.index', [...$exportParams, 'page' => $pg['current_page'] + 1]) }}">Next page</a>@endif
</nav>
@endif
@include('visual-reports.tables')
@if($pg['last_page'] > 1)
<nav class="panel toolbar" aria-label="Detail rows pagination bottom">
    <span>Page {{ $pg['current_page'] }} of {{ $pg['last_page'] }} (showing {{ $pg['showing_from'] }}–{{ $pg['showing_to'] }} of {{ $pg['overall_count'] }} apprentices)</span>
    @if($pg['current_page'] > 1)<a class="button" href="{{ route('visual-reports.index', [...$exportParams, 'page' => $pg['current_page'] - 1]) }}">Previous page</a>@endif
    @if($pg['current_page'] < $pg['last_page'])<a class="button" href="{{ route('visual-reports.index', [...$exportParams, 'page' => $pg['current_page'] + 1]) }}">Next page</a>@endif
</nav>
@endif
<details class="panel" data-print-expand><summary>Definitions and limits</summary><ul>@foreach($report['definitions'] as $text)<li>{{ $text }}</li>@endforeach</ul></details>
@endsection
