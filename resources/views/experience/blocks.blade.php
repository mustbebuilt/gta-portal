@php
    $releasedBlocks = collect($blocks ?? [])->filter(fn ($b) => ($b['released'] ?? true) || ($b['complete'] ?? false))->values();
    $collapsedFutureBlocks = collect($blocks ?? [])->reject(fn ($b) => ($b['released'] ?? true) || ($b['complete'] ?? false))->values();
@endphp
<section class="panel" aria-labelledby="progress-blocks-heading">
    <h2 id="progress-blocks-heading">Your progress journey</h2>
    <p>Five allocated tasks per training block. These task decisions do not confirm full programme completion or Gateway readiness.</p>
    <ol class="experience-blocks">
        @foreach($releasedBlocks as $block)
            @php($bTitle = \App\Support\BlockTitleResolver::format($apprentice, (int) $block['block']))
            <li class="{{ $block['complete'] ? 'experience-complete' : '' }}">
                <strong>
                    @include('shared.status-icon', ['kind' => $block['complete'] ? 'completed' : 'practical'])
                    <span>{{ $bTitle }}</span>
                </strong>
                <p>
                    @include('shared.status-pill', ['state' => $block['complete'] ? 'completed' : 'awaiting', 'label' => $block['complete'] ? 'Completed · '.$block['status'] : 'Awaiting · '.$block['status']])
                </p>
                @if($block['allocated'] !== null)
                    <progress max="{{ max(5, $block['allocated']) }}" value="{{ $block['approved'] }}" aria-label="Approved allocated tasks in {{ $bTitle }}">{{ $block['approved'] }}</progress>
                @endif
            </li>
        @endforeach
    </ol>
    @if($collapsedFutureBlocks->isNotEmpty())
        <details data-collapsed-future-blocks>
            <summary>Future &amp; unreleased blocks ({{ $collapsedFutureBlocks->count() }} collapsed — excluded from outstanding totals)</summary>
            <ol class="experience-blocks">
                @foreach($collapsedFutureBlocks as $block)
                    @php($bTitle = \App\Support\BlockTitleResolver::format($apprentice, (int) $block['block']))
                    <li>
                        <strong>{{ $bTitle }}</strong>
                        <p>@include('shared.status-pill', ['state' => 'locked', 'label' => 'Locked · '.($block['status'] ?? 'Future block')])</p>
                    </li>
                @endforeach
            </ol>
        </details>
    @endif
    <a class="button" href="{{ route('learning.index', $apprentice) }}">Open training blocks and tasks</a>
</section>
