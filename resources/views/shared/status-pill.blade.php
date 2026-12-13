@php
    $normalizedState = strtolower((string) ($state ?? 'awaiting'));
    [$pillKind, $pillTone, $defaultText] = match ($normalizedState) {
        'completed', 'approved', 'achieved', 'checked', 'signed', 'complete', 'met' => ['completed', 'green', 'Completed'],
        'warning', 'overdue', 'referred', 'missing', 'attention', 'urgent' => ['warning', 'red', 'Warning'],
        'locked', 'unreleased', 'closed', 'withdrawn' => ['locked', 'neutral', 'Locked'],
        default => ['awaiting', 'amber', 'Awaiting'],
    };
    $pillLabel = (string) ($label ?? $defaultText);
@endphp
<span class="status {{ $tone ?? $pillTone }}" data-status-pill="{{ $pillKind }}">
    @include('shared.status-icon', ['kind' => $pillKind])
    <span>{{ $pillLabel }}</span>
</span>
