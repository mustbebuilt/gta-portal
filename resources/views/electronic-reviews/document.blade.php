@php
    $sections = \App\Support\ReviewPreparation::SIMPLE_SECTIONS;
    $fields = $document['fields'];
    $fullReview = $document['review_sections'] ?? null;
    $snapshot = $fullReview['snapshot'] ?? [];
    $forParticipant = true;
    $visible = \App\Support\ElectronicReviews::displayFields($document);
    $progress = array_intersect_key($visible, array_flip(['judgement', 'learning', 'progressDiscussion']));
    $meeting = array_intersect_key($visible, array_flip(['reviewDate', 'trainingFrom', 'method']));
    $discussion = array_intersect_key($visible, array_flip(['summary', 'attendance', 'absence', 'planChange', 'planChangeNotes', 'previousCheck', 'previousNotes']));
@endphp
<section id="participant-record" tabindex="-1" aria-labelledby="shared-review-heading">
    <h2 id="shared-review-heading">{{ $fullReview ? 'Apprentice Progress Review' : 'Participant review record' }}</h2>
    <p class="muted">Review {{ $document['review_id'] }} · Frozen source version {{ $document['review_version'] }}</p>
    @unless($forPdf ?? false)
    <nav class="section-nav" aria-label="Shared review sections">
        @foreach($sections as $id => $label)
            <a href="#shared-{{ $id }}">{{ $label }}</a>
        @endforeach
    </nav>
    @endunless

    <section class="panel" id="shared-review-1">
        <h3>{{ $sections['review-1'] }}</h3>
        @if($fullReview)
            @include('reviews.pack121-summary')
            @include('reviews.block-reflections')
            <section class="panel" aria-label="Monthly tutor check-ins">
                @include('reviews.monthly-development')
            </section>
            <section class="panel">
                <h3>Review period and supporting figures</h3>
                @if(isset($snapshot['review_summary']['progress']))
                    @include('reviews.progress-comparison', ['summary' => $snapshot['review_summary']])
                @endif
                @include('reviews.programme-dates')
                @if($snapshot['review_summary']['attendance'] ?? null)
                    <p>Review-period attendance: {{ $snapshot['review_summary']['attendance']['attended'] }} attended · {{ $snapshot['review_summary']['attendance']['missed'] }} missed · {{ $snapshot['review_summary']['attendance']['unmarked'] }} unmarked.</p>
                @endif
                @include('reviews.supporting-learning')
            </section>
        @endif
        @foreach($progress as $key => $label)
            <h4>{{ $label }}</h4>
            <p class="signoff-answer">{{ filled($fields[$key] ?? null) ? $fields[$key] : 'Not recorded' }}</p>
        @endforeach
    </section>

    <section class="panel" id="shared-review-2">
        <h3>{{ $sections['review-2'] }}</h3>
        <dl class="r121-context-bar">
            @foreach($meeting as $key => $label)
                <div><dt>{{ $label }}</dt><dd>{{ filled($fields[$key] ?? null) ? $fields[$key] : 'Not recorded' }}</dd></div>
            @endforeach
        </dl>
        @foreach($discussion as $key => $label)
            <h4>{{ $label }}</h4>
            <p class="signoff-answer">{{ filled($fields[$key] ?? null) ? $fields[$key] : 'Not recorded' }}</p>
        @endforeach
        @if($fullReview)
            <h4>Support follow-up needed?</h4>
            <p>{{ $fullReview['support_follow_up'] }}</p>
            <h4>Accidents, injuries and near misses</h4>
            <p>Since your last review, have you had any accidents or near misses? (Includes any injuries at work or in training.)</p>
            <p>{{ $fullReview['safety_answer'] }}</p>
        @endif
    </section>

    <section class="panel" id="shared-review-3">
        <h3>{{ $sections['review-3'] }}</h3>
        @forelse($document['actions'] as $action)
            <article class="work-row">
                <div>
                    <h4>@if(!empty($action['action_number']))Action {{ $action['action_number'] }} · @endif{{ $action['title'] }}</h4>
                    <p>{{ $action['owner'] }} · {{ $action['status'] }} · Due {{ $action['due_date'] ?? 'Not set' }}</p>
                    @if($action['completion_date'] ?? null)<p>Completed {{ $action['completion_date'] }}</p>@endif
                </div>
            </article>
        @empty
            <p>No targets were selected for this shared review.</p>
        @endforelse
    </section>

    <section class="panel" id="shared-review-4">
        <h3>{{ $sections['review-4'] }}</h3>
        @if($fullReview)<p>Provider check: {{ $fullReview['provider_checked'] ? 'Recorded' : 'Not recorded' }}</p>@endif
        <p><strong>{{ $visible['nextReview'] }}</strong> · {{ filled($fields['nextReview'] ?? null) ? $fields['nextReview'] : 'Not recorded' }}</p>
        <details @if($forPdf ?? false) open @endif>
            <summary>What this record covers</summary>
            <p>{{ $document['excluded'] }} This sign-off covers this participant record. Formal programme, qualification, funding and Gateway decisions remain in their own workflows.</p>
        </details>
    </section>
</section>
