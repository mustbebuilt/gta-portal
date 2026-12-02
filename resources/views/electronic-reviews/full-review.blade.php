@php
    $fields = array_intersect_key($document['fields'], \App\Support\ElectronicReviews::displayFields($document));
    $fields['safetyAnswer'] = match ($fullReview['safety_answer']) {
        'Yes' => 'yes',
        'No' => 'no',
        'Discuss privately' => 'private',
        default => '',
    };
    $fields['newNeeds'] = match ($fullReview['support_follow_up']) {
        'No' => 'No',
        'Follow-up recorded separately' => 'Yes — follow up in restricted support record',
        default => '',
    };
    $fields['checked83'] = $fullReview['provider_checked'];
@endphp
<section id="participant-record" aria-label="Apprentice Progress Review" tabindex="-1">
    @include('reviews.simple83-content', [
        'forParticipant' => true,
        'editable' => false,
        'f' => $fields,
        'snapshot' => $fullReview['snapshot'],
        'targets' => $document['actions'],
    ])
    @if(filled($fields['previousNotes'] ?? null))
        <details class="panel">
            <summary>Additional recorded notes</summary>
            <h3>Previous action notes</h3>
            <p class="recorded-answer">{{ $fields['previousNotes'] }}</p>
        </details>
    @endif
</section>
