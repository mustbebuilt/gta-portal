<section class="panel" aria-labelledby="review-gateway-heading">
    <h2 id="review-gateway-heading">Gateway preparation</h2>
    @if($gatewaySummary['current'])
        <p>{{ $gatewaySummary['counts']['Met'] }} of {{ $gatewaySummary['total'] }} configured checks met · {{ $gatewaySummary['counts']['Missing'] }} missing · {{ $gatewaySummary['counts']['Unknown'] }} to check.</p>
        @if($gatewaySummary['all_met'])
            <p>All configured checks are met. The formal Gateway decision is still due.</p>
        @else
            <ul>
                @foreach($gatewaySummary['preview'] as $item)
                    <li>
                        <a href="{{ $item['url'] }}">{{ $item['label'] }}</a>
                        · {{ $item['state'] === 'Unknown' ? 'To check' : 'Missing' }}
                        · {{ $item['owner'] }}
                        @if($item['source_url'] !== $item['url'])
                            · <a href="{{ $item['source_url'] }}">{{ $item['source_label'] }}</a>
                        @endif
                    </li>
                @endforeach
            </ul>
            @if(count($gatewaySummary['outstanding']) > count($gatewaySummary['preview']))
                <p>{{ count($gatewaySummary['outstanding']) - count($gatewaySummary['preview']) }} more checks on the preparation page.</p>
            @endif
        @endif
    @else
        <p>The assigned tutor needs to check the programme and cohort criteria and arrange independent approval.</p>
    @endif
    <a class="button" href="{{ $gatewaySummary['url'] }}">Open Gateway preparation</a>
</section>
