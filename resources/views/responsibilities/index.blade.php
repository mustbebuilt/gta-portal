@extends('layout')
@section('title','My responsibilities')
@section('content')
<header class="page-heading"><div><h1>My responsibilities</h1><p>Your recorded apprentice assignments in one place.</p></div></header>
<section class="panel"><h2>Your assignments</h2><p><strong>{{ $total }}</strong> different apprentices across your eligible tutor, Careers, mentor and subject assignments. One apprentice may appear under several duties but is listed once below.</p><p>Counts cover all your current recorded assignments before search, responsibility filters and pagination. They are not overdue-work counts or an active-programme measure. A duty without an apprentice assignment adds no names. This page does not grant access or change any record.</p>
<div class="toolbar">@forelse($roles as $key=>$label)<a class="button" href="{{ \App\Support\MyResponsibilities::destination($key) }}">{{ $label }} worklist ({{ $counts[$key] }})</a>@empty<p>No eligible tutor, Careers, mentor or subject duties are recorded on this account. Ask your administrator to review your role and intended assignments.</p>@endforelse</div>
@if(\App\Support\SupportAccess::team(auth()->user()))<p><a class="button" href="{{ route('support.worklist') }}">Open Support worklist</a> Inclusion cases and support-plan coordination use their separate permissions and are not counted on this page.</p>@endif
@can('manage-directories')<p>For management oversight, use <a href="{{ route('assignment-checks.index') }}">Assignment checks</a> or <a href="{{ route('setup.index') }}">Portal setup</a>. Management access alone does not create a personal caseload here.</p>@endcan
</section>
@if($attendanceActions->isNotEmpty())
<section class="panel">
    <h2>Your attendance follow-up actions</h2>
    @foreach($attendanceActions as $action)
        <p><strong>{{ $action->apprentice->first_name }} {{ $action->apprentice->last_name }}</strong> · {{ $action->details['summary'] }} · Due {{ $action->due_date->format('j M Y') }} ·
            <a href="{{ route('support.index', ['apprentice' => $action->apprentice, 'area' => 'actions']).'#support-action-'.$action->id }}">Review action</a>
        </p>
    @endforeach
</section>
@endif
<section class="panel"><h2>Find your apprentices</h2>@include('learning.errors')
<form class="search" method="get"><div><label for="responsibility-search">Name or reference</label><input id="responsibility-search" name="search" value="{{ $search }}" maxlength="100"></div><div><label for="responsibility-role">Responsibility</label><select id="responsibility-role" name="role"><option value="all">All my responsibilities</option>@foreach($roles as $key=>$label)<option value="{{ $key }}" @selected($selectedRole===$key)>{{ $label }}</option>@endforeach</select></div><button class="primary">Apply filters</button><a class="button" href="{{ route('responsibilities.index') }}">Reset</a></form>
<p>{{ $rows->total() }} matching apprentices.</p><div class="table-scroll"><table><thead><tr><th>Apprentice</th><th>Your responsibilities and work</th></tr></thead><tbody>@forelse($rows as $row)<tr><td><strong>{{ $row['apprentice']->first_name }} {{ $row['apprentice']->last_name }}</strong><br>{{ $row['apprentice']->reference }}</td><td><ul>@foreach($row['duties'] as $key=>$label)<li><a href="{{ \App\Support\MyResponsibilities::destination($key,$row['apprentice']) }}">{{ $label }}<span class="sr-only"> work for {{ $row['apprentice']->reference }}</span></a></li>@endforeach</ul></td></tr>@empty<tr><td colspan="2">No apprentices match these choices. An empty list does not mean the work is complete. Check your assignments with your administrator if you expect a caseload.</td></tr>@endforelse</tbody></table></div>
<div class="pagination">@if($rows->previousPageUrl())<a class="button" href="{{ $rows->previousPageUrl() }}">Previous page</a>@endif<span>Page {{ $rows->currentPage() }} of {{ $rows->lastPage() }}</span>@if($rows->nextPageUrl())<a class="button" href="{{ $rows->nextPageUrl() }}">Next page</a>@endif</div>
</section>
@endsection
