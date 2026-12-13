@extends('layout')
@section('title','Staff assignment overview')
@section('content')
<p><a href="{{ route('staff-handovers.index') }}">Back to staff handovers</a> · <a href="{{ route('attendance.index') }}">Session cover &amp; registers</a></p>
<h1>Staff assignment overview &amp; workloads</h1>
<p>{{ $snapshot['meaning'] }}</p>
@include('learning.errors')
<form method="get"><label for="search">Staff name</label><input id="search" name="search" maxlength="100" value="{{ $search }}"><button>Find staff</button>@if($search!=='')<a class="button" href="{{ route('staff-handovers.workload') }}">Clear</a>@endif</form>
<section class="panel"><h2>Not assigned</h2>@foreach(\App\Support\StaffHandover::SLOTS as $slot=>$label)<p>{{ $label }}: {{ $snapshot['unassigned'][$slot] }} <a href="{{ route('staff-handovers.create',['slot'=>$slot,'from'=>0]) }}">Check unassigned records</a></p>@endforeach</section>
@foreach($snapshot['rows'] as $row)<section class="panel">
<h2>{{ $row['user']->name }}</h2>
<p>{{ $row['user']->active?'Active':'Inactive' }} · {{ $row['user']->role }} · {{ $row['total'] }} saved assignments across responsibilities.</p>
<p class="muted">Marking queue: <a href="{{ route('marking.index', ['tutor' => $row['user']->id, 'return_workload' => route('staff-handovers.workload', ['search' => $search])]) }}">{{ $row['awaiting_marking'] ?? 0 }} awaiting ({{ $row['overdue_marking'] ?? 0 }} overdue)</a> · Open reviews: <a href="{{ route('reviews.index') }}">{{ $row['open_reviews'] ?? 0 }}</a></p>
<p><strong>BRAG:</strong> @foreach(['Blue','Green','Amber','Red','Grey'] as $bragLabel)<span class="status {{ strtolower($bragLabel) === 'red' ? 'red' : (strtolower($bragLabel) === 'amber' ? 'amber' : (strtolower($bragLabel) === 'green' || strtolower($bragLabel) === 'blue' ? 'achieved' : 'neutral')) }}">{{ $bragLabel }} {{ $row['brag'][$bragLabel] ?? 0 }}</span> @endforeach</p>
@foreach($row['slots'] as $slot=>$value)<p>{{ \App\Support\StaffHandover::SLOTS[$slot] }}: {{ $value['count'] }} · {{ $value['eligible']?'Currently eligible for this assignment':'Not eligible for new assignments' }} @if($value['count'])<a href="{{ route('staff-handovers.create',['slot'=>$slot,'from'=>$row['user']->id]) }}">Review this caseload</a>@endif</p>@endforeach
</section>@endforeach
<section class="panel" id="temporary-delegation"><h2>Temporary tutor delegation</h2>
<form method="post" action="{{ route('staff-handovers.temporary.store') }}">@csrf
<div class="form-grid">
<div><label for="del-apprentice">Apprentice</label><select id="del-apprentice" name="apprentice_id" required><option value="">Choose</option>@foreach($apprentices as $ap)<option value="{{ $ap->id }}">{{ $ap->reference }} · {{ $ap->first_name }} {{ $ap->last_name }}</option>@endforeach</select></div>
<div><label for="del-tutor">Temporary delegate tutor</label><select id="del-tutor" name="delegate_user_id" required><option value="">Choose</option>@foreach($tutors as $t)<option value="{{ $t->id }}">{{ $t->name }}</option>@endforeach</select></div>
<div><label for="del-expires">Expires at</label><input id="del-expires" name="expires_at" type="datetime-local" required></div>
<div><label for="del-reason">Reason</label><input id="del-reason" name="reason" maxlength="1000" required></div>
</div>
<button class="primary">Grant temporary delegation</button>
</form>
@if(($snapshot['active_delegations'] ?? collect())->isNotEmpty())
<h3>Active temporary delegations</h3>
@foreach($snapshot['active_delegations'] as $del)<article class="work-row"><div><p><strong>{{ $del->apprentice?->reference }} · {{ $del->apprentice?->first_name }} {{ $del->apprentice?->last_name }}</strong> → {{ $del->delegate?->name }}</p><p class="muted">Expires {{ $del->expires_at?->format('d M Y H:i') }} · {{ $del->reason }}</p></div><form method="post" action="{{ route('staff-handovers.temporary.revoke', $del) }}">@csrf<input type="hidden" name="reason" value="Ended by manager"><button>Revoke delegation</button></form></article>@endforeach
@endif
</section>
@endsection
