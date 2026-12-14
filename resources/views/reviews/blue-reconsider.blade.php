@if(($reviewBrag['current_record']?->rating ?? null) === 'Blue' && ($reviewBrag['revisit_flagged'] ?? false))
<p class="notice" data-blue-reconsider-due>Blue recognition (confirmed {{ $reviewBrag['current_record']->effective_date?->format('d M Y') }}) should be reconsidered at this review. @if($reviewBrag['blue_suspended'] ?? false)It is on hold because core progress is no longer on track.@endif <a href="{{ route('recognition-stretch.show', $apprentice) }}#brag-tutor-controls">Keep or step down Blue</a>. The earlier Blue milestone is always preserved.</p>
@endif
