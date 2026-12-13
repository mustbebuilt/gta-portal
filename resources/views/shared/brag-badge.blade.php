@php($resolvedRating = is_array($brag ?? null) ? ($brag['rating'] ?? 'Grey') : (string) ($rating ?? 'Grey'))
@php($meta = is_array($brag ?? null) && isset($brag['meta']) ? $brag['meta'] : \App\Support\BragAssessmentService::meta($resolvedRating))
@php($preservedCount = is_array($brag ?? null) ? collect($brag['preserved_milestones'] ?? [])->count() : 0)
<span class="status {{ $meta['css'] }}" data-brag-badge="{{ $resolvedRating }}" aria-label="BRAG status: {{ $meta['title'] }}">{{ $meta['badge_text'] }}</span>
@if($preservedCount > 0 && $resolvedRating !== 'Blue')
    <span class="status achieved" title="Prior Blue recognition milestone preserved on Journey">★ Blue milestone on record ({{ $preservedCount }})</span>
@endif
@if(is_array($brag ?? null) && ($brag['revisit_flagged'] ?? false))
    <span class="status neutral">Revisit Blue at next review</span>
@endif
