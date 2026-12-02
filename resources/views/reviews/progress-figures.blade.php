@if(isset($snapshot['programme_dates']))
    @php($dates = $snapshot['programme_dates'])
    <details>
        <summary>Programme dates</summary>
        <p>Apprenticeship start {{ $dates['start'] ?? 'Not recorded' }} · Expected practical finish date {{ $dates['practical_end'] ?? 'Not recorded' }} · Expected apprenticeship end date {{ $dates['apprenticeship_end'] ?? 'Not recorded' }}</p>
    </details>
@endif
<details data-print-expand>
    <summary>Supporting figures</summary>
    @if($editable)
        <p>Review period: {{ $periodPreview['trainingFrom'] ?? 'Start date needed' }} to {{ $periodPreview['reviewDate'] ?? 'Meeting date needed' }}. Save changes to the dates to update this period.</p>
        @if(\App\Support\LearningAccess::training(auth()->user(), $apprentice))
            <p><a href="{{ route('attendance.apprentice', $apprentice) }}" target="_blank" rel="noopener">Open attendance and OTJ records (new tab)</a></p>
        @endif
    @endif
    @if(isset($snapshot['review_summary']['progress']))
        @include('reviews.progress-comparison', ['summary' => $snapshot['review_summary']])
    @endif
    @php($position = $snapshot['otj_position'] ?? [])
    @include('attendance.otj-headline', ['otjHeadline' => \App\Support\OtjPosition::summaryHeadline($position)])
    @if(isset($position['progressive_expected_hours']))
        <p class="muted">{{ $position['progressive_basis'] }} Check pending records before acting on a shortfall.</p>
    @endif
    @if($attendance = $snapshot['review_summary']['attendance'] ?? null)
        <p>Review-period attendance: {{ $attendance['attended'] }} attended · {{ $attendance['missed'] }} missed · {{ $attendance['unmarked'] }} unmarked.</p>
    @endif
    @include('reviews.supporting-learning', ['inlineSupportingLearning' => true])
</details>
@unless($forParticipant)
    @if(!($snapshot['delivery_plan'] ?? null))
        <p class="warn">A current approved training plan is needed before preparing signatures.</p>
        @if($editable && \App\Support\LearningAccess::manager(auth()->user()))
            <p><a href="{{ route('delivery.show', $apprentice) }}">Open individual delivery plan</a></p>
        @endif
    @elseif(($snapshot['delivery_plan']['hash'] ?? null) !== (\App\Support\DeliveryPlan::approved($apprentice)['hash'] ?? null))
        <p class="warn">{{ $editable ? 'The linked plan changed. Save and check the refreshed draft before preparing signatures.' : 'This frozen review retains its original plan. Use the correction workflow if needed.' }}</p>
    @endif
@endunless
