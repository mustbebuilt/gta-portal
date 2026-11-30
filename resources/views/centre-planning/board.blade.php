@extends('layout')
@section('title','Centre timetable')
@section('content')
<link rel="stylesheet" href="{{ asset('assets/centre-planning.css') }}?v=120">
<header class="page-heading">
    <div>
        <h1>{{ $safe_shared ? 'Staff timetable' : ($planner ? 'Centre timetable' : 'My timetable') }}</h1>
        <p class="timetable120-access">{{ $planner && !$safe_shared ? 'View and edit · '.($site ?: 'All centres') : 'View only · published sessions' }}</p>
    </div>
    @if($planner && !$safe_shared)<a class="button primary" href="{{ route('centre-planning.form', ['date' => max($week, today()->toDateString())]) }}">Plan an activity</a>@endif
</header>
@php($currentWeek = \Carbon\CarbonImmutable::parse($week))
<section class="panel timetable120-toolbar" aria-label="Timetable week and quick filters">
    <nav class="toolbar" aria-label="Timetable weeks">
        <a class="button" href="{{ route('centre-planning.index', [...request()->except('week'), 'week' => $currentWeek->subWeek()->toDateString()]) }}">Previous week</a>
        <strong class="timetable120-week-label">{{ $currentWeek->format('j M') }} – {{ \Carbon\CarbonImmutable::parse(end($dates))->format('j M Y') }}</strong>
        <a class="button" href="{{ route('centre-planning.index', [...request()->except('week'), 'week' => today()->startOfWeek()->toDateString()]) }}">This week</a>
        <a class="button" href="{{ route('centre-planning.index', [...request()->except('week'), 'week' => $currentWeek->addWeek()->toDateString()]) }}">Next week</a>
    </nav>
    @if($planner || $safe_shared)
        <form method="get" class="toolbar timetable120-quick-filters" aria-label="Quick centre and resource filter">
            <input type="hidden" name="scope" value="{{ $scope }}">
            <input type="hidden" name="week" value="{{ $week }}">
            <input type="hidden" name="mode" value="{{ $mode }}">
            <input type="hidden" name="resource_mode" value="{{ $mode }}">
            <input type="hidden" name="layout" value="{{ $day_cards ? 'day' : 'timeline' }}">
            <label>Centre
                <select name="site">
                    <option value="">All centres</option>
                    @foreach(['Doncaster','Sheffield'] as $v)<option value="{{ $v }}" @selected($site===$v)>{{ $v }}</option>@endforeach
                </select>
            </label>
            <label>{{ $mode === 'staff' ? 'Tutor' : ucfirst($mode) }}
                <select name="resource">
                    <option value="">All {{ $mode === 'staff' ? 'tutors' : $mode.'s' }}</option>
                    @foreach($options as $option)<option value="{{ $option['id'] }}" @selected($selected===$option['id'])>{{ $option['name'] }}</option>@endforeach
                </select>
            </label>
            <button>Apply</button>
        </form>
    @endif
</section>
@if($planner || $safe_shared)
    <nav class="toolbar" aria-label="Timetable views">
        @foreach(['staff' => 'Staff', 'room' => 'Rooms', 'group' => 'Groups'] as $key => $label)
            <a class="button" @if($mode === $key) aria-current="page" @endif href="{{ route('centre-planning.index', [...request()->except('resource', 'resource_mode', 'mode'), 'mode' => $key, 'week' => $week]) }}">{{ $label }}</a>
        @endforeach
    </nav>
@endif
@include('learning.errors')
@if($planner&&!$safe_shared)<details class="panel" data-workload-tools data-add-url="{{ route('centre-planning.form') }}" data-move-url="{{ url('/centre-planning/year/move') }}"><summary>Workload shortcuts</summary><p><a href="{{ route('work-moves.index') }}">Reschedule planned work</a> <a class="button" href="{{ route('help.index',['guide'=>'timetable-add']) }}#help-timetable-add">How to add workloads</a></p><p>1. Add a draft → 2. Check dates, working time and clashes → 3. Publish to the timetable. Drafts do not appear as published workloads.</p><label class="check"><input type="checkbox" data-enable-workload-drag>Enable optional drag-and-drop shortcuts</label><p>Drag a work type into a staff/date cell to open a prefilled draft. Drag an existing planned card to request a move at its current start time. Both open a form for checking; neither saves automatically. Buttons and Move workload links provide the same keyboard and touch-friendly route.</p><div class="toolbar" data-workload-palette>@foreach(\App\Support\CentrePlanning::NEW_ACTIVITIES as $type)<button type="button" data-new-workload="{{ $type }}">Add {{ $type }}</button>@endforeach</div><p role="status" data-workload-drag-status></p></details><script src="{{ asset('assets/timetable-workloads54.js') }}?v=102" defer></script>@endif
<p>@if($safe_shared)Shared staff view: published diary details only. Activity titles/shared notes, working-window gaps and private cover references are withheld. Use My timetable for your own fuller details.@endif</p><p>Week {{ $week }} · {{ config('app.timezone') }} · published planning and existing registers/appointments. Drafts are hidden. Planned time does not record attendance, OTJ or completed reviews.</p>
<details class="panel" @if(request()->filled('resource') || request()->filled('site') || request()->filled('section')) open @endif>
    <summary>Timetable filters and layout</summary>
<form method="get"><input type="hidden" name="scope" value="{{ $scope }}"><label>Layout <select name="layout"><option value="day" @selected($day_cards)>Day cards</option><option value="timeline" @selected(!$day_cards)>Time-positioned view</option></select></label><label>Week <input type="date" name="week" value="{{ $week }}" required></label>@if($planner||$safe_shared)<label>View <select name="mode">@foreach(['staff'=>'Staff & workloads','room'=>'Rooms','group'=>'Groups'] as $v=>$label)<option value="{{ $v }}" @selected($mode===$v)>{{ $label }}</option>@endforeach</select></label><label>Site <select name="site"><option value="">Both centres & other locations</option>@foreach(['Doncaster','Sheffield'] as $v)<option @selected($site===$v)>{{ $v }}</option>@endforeach</select></label><input type="hidden" name="resource_mode" value="{{ $mode }}"><label>{{ ucfirst($mode) }} <select name="resource"><option value="">All</option>@foreach($options as $option)<option value="{{ $option['id'] }}" @selected($selected===$option['id'])>{{ $option['name'] }}</option>@endforeach</select></label>@endif<label>Staff section <select name="section">@foreach(['all'=>'All staff','teaching'=>'Teaching tutors','other'=>'Other staff','review'=>'Section needs review'] as $k=>$v)<option value="{{ $k }}" @selected($section===$k)>{{ $v }}</option>@endforeach</select></label><button>Show week</button></form>
@if($planner)<p><a href="{{ route('centre-planning.export',request()->query()) }}">Download planned-status JSON</a></p>@endif
</details>
<details class="panel">
    <summary>Planning tools and settings</summary>
    <p class="notice">{{ \App\Support\TimetableDuties::POLICY }}</p>
    @include('centre-planning.links')
</details>
@if(!$safe_shared)<button type="button" id="planning-gap-toggle" aria-pressed="false" aria-controls="planning-board-grid">Highlight checked planning gaps</button><script src="{{ asset('assets/timetable-management.js') }}" defer></script>@endif
<p class="planning-legend"><span class="planning-teaching">Teaching</span> <span class="planning-review">Review</span> <span class="planning-admin">Other work</span> <span class="planning-travel">Travel</span> <span class="planning-non-working">Non-working</span> <span class="planning-gap-key">{{ $safe_shared?'Shared diary only':'Available within recorded working time' }}</span></p>
<p>Time scale {{ $scale['start'] }}–{{ $scale['end'] }} is shared across the grid. Empty room/group space is unbooked in these records, not confirmed availability. Existing registers/appointments without a room are not allocated to a room row. Check travel/site gaps for those sources.</p>
@foreach($uncertain as $problem)<p class="errors" role="alert">{{ $problem }} — available-time claims held until checked.</p>@endforeach
<p><a href="#timetable-list">Jump to the weekly list</a></p>
<div class="planning-scroll" tabindex="0" aria-label="Weekly timetable, scroll horizontally for all days"><table id="planning-board-grid" class="planning-grid {{ $day_cards?'planning-compact':'' }}"><thead><tr><th scope="col">{{ ucfirst($mode) }}{{ $day_cards?'':' · '.$scale['start'].'–'.$scale['end'] }}</th>@foreach($dates as $date)<th scope="col">{{ \Carbon\Carbon::parse($date)->format('D d M') }}</th>@endforeach</tr></thead><tbody>
@php($lastSection=null)
@foreach($resources as $res)@if($mode==='staff'&&$lastSection!==$res['section'])<tr class="planning-section"><th colspan="{{ count($dates)+1 }}" scope="rowgroup">{{ $res['section'] }}</th></tr>@php($lastSection=$res['section'])@endif<tr><th scope="row">{{ $res['name'] }}@if($mode==='staff'&&!$safe_shared)<p class="planning-total">{{ $totals[$res['id']]['teaching'] }}m teaching · {{ $totals[$res['id']]['other_work'] }}m other work within checked windows<br>{{ $totals[$res['id']]['available'] }}m available in known windows · {{ $totals[$res['id']]['unknown_days'] }} day(s) unknown</p><p>{{ $totals[$res['id']]['pattern']['ordinary_teaching_days'] }} ordinary teaching day(s) · {{ $totals[$res['id']]['pattern']['flexible_duties_days'] }} Flexible Duties Day(s). Pattern guide only; not a contractual or attendance measure.</p>@endif</th>
@foreach($dates as $date)@php($cell=$cells[$res['id']][$date])<td @if($planner&&!$safe_shared&&$mode==='staff')data-workload-target data-staff="{{ $res['id'] }}" data-date="{{ $date }}"@endif>@if($planner&&!$safe_shared&&$mode==='staff')<p><a class="button" href="{{ route('centre-planning.form',['staff_id'=>$res['id'],'date'=>$date]) }}">Add workload</a></p>@endif<div class="planning-day-state">@if($cell['flexible_current'])<strong>Flexible Duties Day</strong><br>For manager allocation<br>@elseif($cell['flexible']&&$cell['flexible']->state==='Active')<strong class="planning-warning">Flexible-day source needs checking</strong>@endif
@if($mode==='staff'){{ $safe_shared?'Published diary only; unbooked does not mean available':($cell['known']?($cell['window']->working?'Working time checked':'Not scheduled to work'):'Availability unknown / held') }}@else{{ count($cell['items']) }} planned item(s)@endif @if($cell['conflicts'])<strong class="planning-warning">CLASH — {{ count($cell['conflicts']) }}</strong>@endif</div><div class="planning-day" style="height:{{ max(300,$scale['minutes']*0.6) }}px">
@foreach($cell['gap_positions']??[] as $g)<div class="planning-gap" style="top:{{ $g['top'] }}%;height:{{ $g['height'] }}%" title="{{ $g['label'] }} {{ $g['start'] }}–{{ $g['end'] }} ({{ $g['minutes'] }} minutes)" aria-label="{{ $g['label'] }} {{ $g['start'] }}–{{ $g['end'] }} ({{ $g['minutes'] }} minutes)">{{ $g['label'] }}<br>{{ $g['start'] }}–{{ $g['end'] }}</div>@endforeach
@foreach($cell['positions'] as $item)<div @if($planner&&!$safe_shared&&$item['plan_id']&&!$item['stale']&&\App\Support\AnnualTimetable::shortcut(auth()->user(),$item['plan_id']))data-move-workload="{{ $item['plan_id'] }}"@endif class="planning-card planning-{{ str_replace(' ','-',strtolower($item['kind'])) }} {{ $item['stale']?'planning-stale':'' }}" style="top:{{ $item['top'] }}%;height:{{ $item['height'] }}%;left:{{ $item['left'] }}%;width:{{ $item['width'] }}%" title="{{ $item['start_time'] }}–{{ $item['end_time'] }} {{ $item['kind'] }} · {{ $item['title'] }} · {{ $item['site'] }}" aria-label="{{ $item['start_time'] }}–{{ $item['end_time'] }} {{ $item['kind'] }} {{ $item['title'] }} {{ $item['site'] }}"><strong>{{ $item['start_time'] }}–{{ $item['end_time'] }}</strong><br>{{ $item['kind'] }} · {{ $item['title'] }}@if($item['cover_current']??false)<br><strong>Cover: {{ $item['staff_name'] }}</strong>@endif<br>@if($item['group_context'])<strong>{{ $item['group_context']['name'] }}</strong><br>{{ $item['room_name']??'Room not recorded' }}<br>{{ $item['group_context']['count']??'Unknown' }} currently allocated · planned {{ $item['headcount']??'Unknown' }}<br>{{ $item['group_context']['start_label'] }}: {{ $item['group_context']['start']??'Unknown' }}@if($item['group_context']['programme'])<br>{{ $item['group_context']['programme'] }}@endif @if($item['group_context']['notes'])<details><summary>Shared planning note</summary><p>{{ $item['group_context']['notes'] }}</p></details>@endif @if(!$item['group_context']['brief_current'])<br>Shared note source needs checking @endif<br>@endif<small>{{ $item['site'] }} {{ $item['external']?'· existing source':'' }} {{ $item['stale']?'· source needs check':'' }}</small>@include('centre-planning.register-action', ['compactRegisterAction' => true])</div>@endforeach
</div></td>@endforeach</tr>@endforeach
</tbody></table></div>@if(!$resources)<p>No matching resources. Select another view/filter.</p>@endif
<section class="panel timetable120-mobile-days" aria-label="Timetable by day">
    @foreach($dates as $date)
        @php($dayItems = array_values(array_filter($rows, fn ($item) => $item['work_date'] === $date)))
        <div class="timetable120-day">
            <h2>{{ \Carbon\Carbon::parse($date)->format('l j M') }}</h2>
            @forelse($dayItems as $item)
                <article class="timetable120-session timetable120-session--{{ str_replace(' ', '-', strtolower($item['kind'])) }}">
                    <p><strong>{{ $item['kind'] }} · {{ $item['title'] }}</strong></p>
                    <p class="muted">{{ $item['start_time'] }}–{{ $item['end_time'] }} · {{ $item['staff_name'] }} · {{ $item['site'] }}@if($item['room_id']) · {{ $item['room_name'] }}@endif</p>
                    @if($item['group_context'])
                        <p class="muted">{{ $item['group_context']['count'] ?? 'Unknown' }} allocated · {{ $item['group_context']['start_label'] }}: {{ $item['group_context']['start'] ?? 'Unknown' }}</p>
                    @endif
                    <div class="toolbar">
                        @include('centre-planning.register-action', ['compactRegisterAction' => false])
                        @if($planner && $item['plan_id'])
                            <a class="button" href="{{ route('centre-planning.show', $item['plan_id']) }}">Open series</a>
                        @endif
                    </div>
                </article>
            @empty
                <p class="muted">No sessions</p>
            @endforelse
        </div>
    @endforeach
</section>
<h2 id="timetable-list">Accessible item list</h2><p>Use this list for complete details, short appointments, printing or a small screen. Overlaps remain separate in the grid.</p>@forelse($rows as $item)<section class="panel"><p><strong>{{ $item['work_date'] }} {{ $item['start_time'] }}–{{ $item['end_time'] }} · {{ $item['kind'] }}</strong> · {{ $item['title'] }} · {{ $item['site'] }} · {{ $item['staff_name'] }} @if($item['room_id']) · {{ $item['room_name'] }}@endif @if($item['group_id']) · {{ $item['group_name'] }}@endif</p>@include('centre-planning.register-action', ['compactRegisterAction' => false])
@if($planner&&$item['plan_id'])<a href="{{ route('centre-planning.show',$item['plan_id']) }}">Open planning series</a>@if(\App\Support\AnnualTimetable::shortcut(auth()->user(),$item['plan_id'])) · <a class="button" href="{{ route('annual.move',$item['plan_id']) }}">Move workload</a>@endif @endif @if($item['group_context'])<p>{{ $item['group_context']['count'] }} currently allocated · {{ $item['group_context']['start_label'] }}: {{ $item['group_context']['start']??'Unknown' }}</p>@if($item['group_context']['notes'])<p>Current shared planning note: {{ $item['group_context']['notes'] }}</p>@endif @endif @if($item['cover_current']??false)<p>Checked planning cover. Permanent group Tutor and actual register permissions remain unchanged.</p>@endif @if($item['stale'])<p role="alert">Source changed; reservation retained until explicitly reconciled.</p>@endif</section>@empty<p>No published items in this selection. Working time may still be unknown.</p>@endforelse
@endsection
