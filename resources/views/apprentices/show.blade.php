@extends('layout')
@section('title', $apprentice->reference)
@section('content')
@include('apprentices.profile-header', ['apprentice' => $apprentice, 'activeTab' => 'profile'])
<header class="page-heading">
    <div>
        <h1 class="rol-name-line">
            <span>{{ $apprentice->first_name }} {{ $apprentice->last_name }}</span>
            @if(($canRetention ?? false) && ($rolScore?->assessed) && ($rolScore->score ?? 0) >= 30)
                <span class="rol-badge" data-rol-badge="{{ $rolScore->score }}" aria-label="Risk of Leaving, {{ $rolScore->score }}%">RoL {{ $rolScore->score }}%</span>
            @endif
            @if(\App\Support\LearningAccess::training(auth()->user(), $apprentice))
                @include('shared.brag-badge', ['brag' => \App\Support\BragAssessmentService::forApprentice($apprentice)])
            @endif
        </h1>
        <p class="eyebrow">{{ $apprentice->reference }}</p>
        <p>{{ $apprentice->programmeLabel() ?? 'Programme not recorded' }} · {{ $apprentice->groupLabel() ?? 'Group not assigned' }}</p>
        <p class="muted">{{ $apprentice->employerLabel() ?? 'Employer not recorded' }} · Main tutor {{ $apprentice->tutor?->name ?? 'not assigned' }}</p>
        @if($canRetention ?? false)
            <p class="muted" data-rol-profile-details>
                <strong>RoL score: {{ ($rolMovement['label'] ?? null) ?: ($rolScore ? $rolScore->displayLabel() : 'Not yet assessed') }}</strong>
                @if($rolScore?->calculated_at) · Calculated {{ $rolScore->calculated_at->timezone('Europe/London')->format('j M Y H:i') }} UK @endif
                @if($rolScore && !empty($rolScore->reasons)) · {{ implode(' · ', array_slice($rolScore->reasons, 0, 3)) }} @endif
                @if(($rolAction?->priority ?? null) === 'urgent') · <span class="status red">Urgent employer loss review</span> @elseif($rolAction) · Next: {{ ucfirst($rolAction->priority) }} Retention review @endif
                · <a href="{{ route('support.index', [$apprentice, 'register' => 'retention']) }}">Retention record</a>
            </p>
        @endif
    </div>
    @if($workUrl = \App\Support\Workday83::returnUrl(request()))
        <a class="button" href="{{ $workUrl }}">{{ auth()->user()->role === 'apprentice' ? 'Back to your next steps' : 'Back to Work today' }}</a>
    @else
        <a class="button" href="{{ $listUrl }}">Back to apprentices</a>
    @endif
</header>
@if($next = $overview83['next'])
    <section class="panel" aria-labelledby="record-next">
        <div class="work-row">
            <div>
                <h2 id="record-next">Next action</h2>
                <p>{{ $next['title'] }} · {{ \App\Support\Workday83::STATUSES[$next['bucket']] }}</p>
            </div>
            <a class="button primary" href="{{ $next['url'] }}">{{ match ($next['kind']) {
                'review' => 'Open review', 'marking' => 'Mark work', 'task' => 'Open task',
                'action' => 'Open target', default => 'Open next action',
            } }}</a>
        </div>
    </section>
@endif
@include('apprentices.overview83')
<nav aria-label="Common apprentice actions" class="toolbar">
    <a @class(['button','primary'=>!$next]) href="{{ $progressUrl }}">View progress</a>
    @if(\App\Support\LearningAccess::training(auth()->user(), $apprentice))
        <a class="button" href="{{ route('journey.show', $apprentice) }}">Apprenticeship journey</a>
        <a class="button" href="{{ route('recognition-stretch.show', $apprentice) }}">Recognition &amp; stretch</a>
    @endif
    <a class="button" href="{{ route('delivery.show', $apprentice) }}">Delivery plan</a>
    <a class="button" href="{{ route('actions.index', $apprentice) }}">Action plan</a>
    @if(\App\Support\SupportAccess::anyRegister(auth()->user(), $apprentice) || \App\Support\LearningAccess::tutor(auth()->user(), $apprentice))
        <a class="button" href="{{ route('support.index', $apprentice) }}#support-new-concern">{{ \App\Support\SupportAccess::anyRegister(auth()->user(), $apprentice) ? 'Support &amp; retention' : 'Raise a concern' }}</a>
    @endif
    @if(\App\Support\LearningAccess::manager(auth()->user()) && !$archived)
        <a class="button" href="{{ route('apprentices.edit', $apprentice) }}">Edit apprentice</a>
        <a class="button" href="{{ route('apprentices.change-tutor', $apprentice) }}" data-profile-change-tutor>Change Tutor</a>
        <a class="button" href="{{ route('apprentices.edit', $apprentice) }}#tutor_group_id">Change teaching group</a>
        <a class="button" href="{{ route('employer68.show', ['apprentice' => $apprentice->id]) }}" data-profile-transfer-employer>{{ $apprentice->employerLabel() ? 'Transfer employer' : 'Link employer' }}</a>
        <a class="button" href="{{ route('apprentice-onboarding.show', $apprentice) }}">Apprentice login and password help</a>
        <a class="button" href="{{ $apprentice->employerRecord?->active
            ? route('apprentices.edit', ['apprentice' => $apprentice, 'link_employer' => $apprentice->employer_id]).'#workplace-access'
            : route('employer68.show', ['apprentice' => $apprentice->id]) }}">
            {{ $apprentice->employerRecord?->active ? 'Set up workplace access' : 'Link employer' }}
        </a>
        <a class="button" href="{{ route('retention.timeline', $apprentice) }}">History</a>
    @endif
</nav>
<details class="panel action-disclosure64"><summary>More record options</summary>
@include('apprentices.page-actions64')

</details>
<details class="panel"><summary>Apprentice details and staff contacts</summary><dl class="details-grid">
@php($approvedDateDetails = $approvedPlan['details'] ?? [])
@if(isset($approvedDateDetails['practical_end_date']))
<div><dt>Planned practical end</dt><dd>{{ $approvedDateDetails['practical_end_date'] }}</dd></div>
@endif
@foreach(['Learner reference' => $apprentice->reference, 'Email address' => $apprentice->email ?? 'Not recorded', 'First day in learning' => $apprentice->start_date?->format('d M Y') ?? 'Not recorded', ((isset($approvedDateDetails['apprenticeship_end_date'])) ? 'Planned apprenticeship end including EPA' : 'Planned training end date') => $apprentice->planned_end_date?->format('d M Y') ?? 'Not recorded', 'Employer' => $apprentice->employerLabel() ?? 'Not recorded', 'Tutor group' => $apprentice->groupLabel() ?? 'Not assigned', 'Main tutor' => $apprentice->tutor?->name ?? 'Not assigned', 'Learning & Progress Mentor' => $apprentice->mentor?->name ?? 'Not assigned', 'Careers adviser' => $apprentice->careersAdviser?->name ?? 'Not assigned', 'Maths tutor' => $apprentice->mathsTutor?->name ?? 'Not assigned', 'English tutor' => $apprentice->englishTutor?->name ?? 'Not assigned'] as $label => $value)<div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>@endforeach
</dl><p class="muted">Last saved {{ $apprentice->updated_at->format('d M Y H:i') }} (UK time).</p></details>
@include('setup68.record-summary')
@include('apprentices.training-coverage')
@if($trainingReceipts ?? [])
<details class="panel"><summary>Training received · {{ count($trainingReceipts) }} records</summary>
<ul>@foreach($trainingReceipts as $training)
<li>{{ $training['date'] }} · {{ $training['group'] }} · {{ $training['label'] }} @if($training['coverage'] === 'partial') · Partly received @endif</li>
@endforeach</ul></details>
@endif
@if($latestDevelopment ?? null)
<details class="panel">
    <summary>Latest personal development snapshot · {{ $developmentMonth }}</summary>
    @include('scorecards.development-ratings', ['development' => $latestDevelopment])
    <a href="{{ route('scorecards.index', ['apprentice' => $apprentice, 'month' => $developmentMonth]) }}">View monthly history</a>
</details>
@endif


@endsection
