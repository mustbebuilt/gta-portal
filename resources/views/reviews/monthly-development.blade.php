<h3>Monthly tutor snapshots</h3>
@forelse($snapshot['monthly_snapshots'] ?? [] as $monthly)
    @if($monthly['missing'] ?? false)
        <p><strong>{{ $monthly['month'] }}</strong> · Not recorded</p>
    @else
        @php
            $needsSupportAreas = [];
            if (isset($monthly['development']['ratings']) && is_array($monthly['development']['ratings'])) {
                foreach ($monthly['development']['ratings'] as $areaKey => $rating) {
                    if ($rating === 'Needs support') {
                        $needsSupportAreas[] = \App\Support\ApprenticeReviewData::DEVELOPMENT_AREAS[$areaKey] ?? $areaKey;
                    }
                }
            }
        @endphp
        <details @if(($forPdf ?? false) || !empty($needsSupportAreas)) open @endif>
            <summary>
                {{ $monthly['month'] }} · Recorded
                @if(!empty($needsSupportAreas))
                    <span class="r121-pill r121-pill--support">Needs support: {{ implode(', ', $needsSupportAreas) }}</span>
                @endif
            </summary>
            @if(isset($monthly['development']))
                @include('scorecards.development-ratings', ['development' => $monthly['development']])
            @else
                @foreach(\App\Http\Controllers\MonthlyScorecardController::AREAS as $key => $label)
                    @isset($monthly['scores'][$key])
                        <p>{{ $label }} · {{ $monthly['scores'][$key] }} / 5</p>
                    @endisset
                @endforeach
                <p>{{ $monthly['comment'] ?? 'No comment recorded' }}</p>
            @endif
        </details>
    @endif
@empty
    <p>No monthly tutor snapshots in this period.</p>
@endforelse
