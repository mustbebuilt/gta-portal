@extends('layout')
@section('title', 'Action Plans')
@section('content')
<header class="page-heading">
    <div>
        <p class="eyebrow">Training &amp; Reviews</p>
        <h1>Action Plans</h1>
        <p class="muted">Grouped SMART targets across your authorised apprentices, keeping overdue items and upcoming due dates separate.</p>
    </div>
</header>

<section class="panel" aria-labelledby="action-plans-summary">
    <h2 id="action-plans-summary">Summary</h2>
    <div class="priority-summary">
        <a class="status {{ $totals['overdue'] > 0 ? 'red' : 'neutral' }}" href="{{ route('action-plans.index', array_filter(['filter' => 'overdue', 'search' => $search])) }}">
            @include('shared.status-icon', ['kind' => $totals['overdue'] > 0 ? 'warning' : 'completed'])
            <span><strong>{{ $totals['overdue'] }}</strong> Overdue targets ({{ $totals['overdue'] > 0 ? 'Warning' : 'None overdue' }})</span>
        </a>
        <a class="status {{ $totals['due_upcoming'] > 0 ? 'amber' : 'neutral' }}" href="{{ route('action-plans.index', array_filter(['filter' => 'due', 'search' => $search])) }}">
            @include('shared.status-icon', ['kind' => 'awaiting'])
            <span><strong>{{ $totals['due_upcoming'] }}</strong> Upcoming / awaiting targets</span>
        </a>
        <a class="status blue" href="{{ route('action-plans.index', array_filter(['filter' => 'open', 'search' => $search])) }}">
            <span><strong>{{ $totals['people_open'] }}</strong> Apprentices with open targets</span>
        </a>
        <a class="status green" href="{{ route('action-plans.index', array_filter(['filter' => 'completed', 'search' => $search])) }}">
            @include('shared.status-icon', ['kind' => 'completed'])
            <span><strong>{{ $totals['completed'] }}</strong> Completed targets</span>
        </a>
    </div>

    <form method="get" action="{{ route('action-plans.index') }}" class="form-grid" style="margin-top: 1rem;">
        <div>
            <label for="action-plans-search">Apprentice name or reference</label>
            <input id="action-plans-search" type="search" name="search" value="{{ $search }}" maxlength="100">
        </div>
        <div>
            <label for="action-plans-filter">View</label>
            <select id="action-plans-filter" name="filter">
                @foreach(['open' => 'Apprentices with open targets', 'overdue' => 'Overdue targets', 'due' => 'Upcoming / due targets', 'with_tutor' => 'With tutor for review', 'completed' => 'With completed targets', 'all' => 'All authorised apprentices'] as $key => $label)
                    <option value="{{ $key }}" @selected($filter === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="form-actions">
            <button class="primary" type="submit">Apply filter</button>
            @if($search !== '' || $filter !== 'open')
                <a class="button" href="{{ route('action-plans.index') }}">Reset</a>
            @endif
        </div>
    </form>
</section>

<section class="panel" aria-labelledby="action-plans-list">
    <h2 id="action-plans-list">Apprentices ({{ count($rows) }})</h2>
    @if(count($rows) === 0)
        <p>No apprentices match this Action Plans view. Select <a href="{{ route('action-plans.index', ['filter' => 'all']) }}">All authorised apprentices</a> to open an individual apprentice action plan and add a SMART target.</p>
    @else
        <div class="table-scroll" tabindex="0" role="region" aria-labelledby="action-plans-list">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Apprentice</th>
                        <th scope="col">Overdue targets</th>
                        <th scope="col">Upcoming due dates</th>
                        <th scope="col">Completed</th>
                        <th scope="col">Action</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($rows as $row)
                        @php($person = $row['apprentice'])
                        <tr>
                            <th scope="row">
                                <div>
                                    <strong>{{ $person->first_name }} {{ $person->last_name }}</strong>
                                    <div class="muted">{{ $person->reference }} · {{ $person->groupLabel() ?? 'Group not assigned' }}</div>
                                    @if($row['open']->isNotEmpty())
                                        <details style="margin-top: .35rem;">
                                            <summary>Show {{ $row['open']->count() }} open {{ \Illuminate\Support\Str::plural('target', $row['open']->count()) }}</summary>
                                            <ul>
                                                @foreach($row['open'] as $item)
                                                    <li>
                                                        @if($item->action_number)#{{ $item->action_number }} · @endif
                                                        {{ $item->title }} ({{ $item->owner }}) —
                                                        @if($item->overdue())
                                                            <strong>Overdue: {{ $item->deadline()?->format('j M Y') }}</strong>
                                                        @elseif($item->deadline())
                                                            Due: {{ $item->deadline()->format('j M Y') }}
                                                        @else
                                                            No deadline set
                                                        @endif
                                                    </li>
                                                @endforeach
                                            </ul>
                                        </details>
                                    @endif
                                </div>
                            </th>
                            <td>
                                @if($row['overdue']->isNotEmpty())
                                    <span class="status red">
                                        @include('shared.status-icon', ['kind' => 'warning'])
                                        <span>Warning · {{ $row['overdue']->count() }} overdue</span>
                                    </span>
                                    @if($row['earliest_overdue'])
                                        <div class="muted">Earliest overdue: {{ \Carbon\Carbon::parse($row['earliest_overdue'])->format('j M Y') }}</div>
                                    @endif
                                @else
                                    <span class="status neutral">None overdue</span>
                                @endif
                            </td>
                            <td>
                                @if($row['upcoming']->isNotEmpty())
                                    <span class="status amber">
                                        @include('shared.status-icon', ['kind' => 'awaiting'])
                                        <span>Awaiting · {{ $row['upcoming']->count() }} upcoming</span>
                                    </span>
                                    <div class="muted">Next due: {{ $row['next_due'] ? \Carbon\Carbon::parse($row['next_due'])->format('j M Y') : 'No deadline set' }}</div>
                                @else
                                    <span class="status neutral">None due</span>
                                @endif
                            </td>
                            <td>
                                @if($row['completed_count'] > 0)
                                    <span class="status green">
                                        @include('shared.status-icon', ['kind' => 'completed'])
                                        <span>Completed · {{ $row['completed_count'] }}</span>
                                    </span>
                                @else
                                    <span class="muted">0</span>
                                @endif
                            </td>
                            <td>
                                <a class="button primary" href="{{ route('actions.index', $person) }}">Open SMART actions<span class="sr-only"> for {{ $person->reference }}</span></a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
@endsection
