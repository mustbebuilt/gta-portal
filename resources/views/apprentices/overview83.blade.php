<section class="panel" aria-labelledby="record-overview-title">
    <h2 id="record-overview-title">At a glance</h2>
    <div class="record-metrics">
        @foreach(['Apprenticeship tasks'=>null, 'Maths'=>'maths', 'English'=>'english'] as $label => $subject)
            @php($item = $overview83['learning'][$label])
            <div class="metric">
                {{ $subject ? $label.' topics' : 'Tasks approved' }}
                <strong>{{ $item['percent'] === null ? 'Not available' : $item['percent'].'%' }}</strong>
                <small>{{ $item['done'] }} of {{ $item['total'] }} assigned {{ $subject ? 'topics complete' : 'tasks approved' }}</small>
                @if($item['whole_percent'] !== null)
                    <small>{{ $item['whole_percent'] }}% of applicable {{ $subject ? 'topics' : 'tasks' }}</small>
                @elseif($item['whole_total'] === 0)
                    <small>No training required in the approved plan</small>
                @endif
                <a href="{{ $subject ? route('em.index', [$apprentice, 'subject'=>$subject]) : route('learning.index', $apprentice) }}">{{ $subject ? 'Open '.$label : (auth()->user()->role === 'apprentice' ? 'My training tasks' : 'Open training tasks') }}</a>
            </div>
        @endforeach
        <div class="metric">
            Attendance
            <strong>{{ $overview83['attendance_check'] ? 'Needs checking' : (($overview83['attendance']['percent'] ?? null) !== null ? round($overview83['attendance']['percent']).'%' : 'Not available') }}</strong>
            <a href="{{ route('attendance.apprentice', $apprentice) }}">Open attendance</a>
        </div>
        @if($otjHeadline)
            <div class="metric">
                @include('attendance.otj-headline', ['recordedLabel' => 'Recorded OTJ'])
                <a href="{{ route('otj.show', $apprentice) }}">Open OTJ record</a>
            </div>
        @endif
        @php($headerSummary = \App\Support\ApprenticeProfileHeader::for(auth()->user(), $apprentice, request()))
        @if($headerSummary)
            <div class="metric">
                Current block
                <strong>{{ $headerSummary['current_block'] }}</strong>
                <a href="{{ route('journey.show', $apprentice) }}">Open Journey</a>
            </div>
            @if($headerSummary['open_actions_count'] !== null)
                <div class="metric">
                    Open SMART actions
                    <strong>{{ $headerSummary['open_actions_count'] }}</strong>
                    <a href="{{ route('actions.index', $apprentice) }}">Open SMART actions</a>
                </div>
            @endif
        @endif
        <div class="metric">
            Review due
            <strong>{{ $overview83['review_due_summary']['short_display'] ?? $overview83['review_due'] ?? 'Check review history' }}</strong>
            @if(!empty($overview83['review_due_summary']['is_provisional']))
                <small>Provisional first-review reference (no completed review yet)</small>
            @endif
            @if(auth()->user()->role !== 'apprentice' && ($next['kind'] ?? null) !== 'review')
                <a href="{{ \App\Support\PortalActions::destination(auth()->user(), $apprentice, 'reviews') }}">Progress reviews</a>
            @endif
            @if(!empty($headerSummary['completed_pdf_url']))
                <a href="{{ $headerSummary['completed_pdf_url'] }}">Completed PDF</a>
            @endif
        </div>
    </div>
</section>

@if(\App\Support\LearningAccess::manager(auth()->user())
    && !$approvedPlan && !$archived)
    @php($setupDraft = \App\Models\ApprenticeSetupDraft68::where('apprentice_id', $apprentice->id)->whereIn('state', ['Draft', 'Ready'])->latest()->first())
    <section class="panel">
        <h2>Training plan setup incomplete</h2>
        @if(!empty($planStatus['reconciliation_warning']))
            <p class="errors" role="alert">{{ $planStatus['reconciliation_warning'] }}</p>
        @endif
        @if($setupDraft)
            <a class="button" href="{{ route('setup68.show', $setupDraft) }}">Continue setup</a>
        @else
            <form method="post" action="{{ route('setup68.resume-existing', $apprentice) }}">
                @csrf
                <button>Complete apprentice setup</button>
            </form>
        @endif
        <a href="{{ route('delivery.show', $apprentice) }}">Open individual delivery plan</a>
    </section>
@endif
