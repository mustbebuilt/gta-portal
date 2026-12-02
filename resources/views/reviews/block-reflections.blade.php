@if($snapshot['block_reflections'] ?? [])
    <section class="panel" aria-labelledby="review-capabilities">
        <h2 id="review-capabilities">What can they do now?</h2>
        <ul>
            @foreach($snapshot['block_reflections'] as $reflection)
                <li><strong>Block {{ $reflection['block'] }}</strong> · {{ $reflection['capability'] }} <span class="badge">{{ $reflection['status'] }}</span></li>
            @endforeach
        </ul>
    </section>
@endif
