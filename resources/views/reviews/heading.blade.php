<header class="r121-heading">
    <h1>{{ $apprenticeName }}</h1>
    <p class="muted">{{ $programmeName ?? 'Programme not recorded' }}@if($groupName) · {{ $groupName }}@endif · {{ $reference }}</p>
</header>
@include('reviews.context-bar')
