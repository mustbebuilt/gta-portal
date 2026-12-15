<section class="panel" aria-labelledby="save-notify-preview-heading">
    <h2 id="save-notify-preview-heading">Save and notify preview</h2>
    @if(! $preview['has_changes'])
        <p class="muted" role="status">No session changes to save yet. Saving unchanged or draft details sends no notifications.</p>
    @elseif(! $preview['notifies'])
        <p class="notice" role="status">Internal note / session plan change only. Saving will record <strong>Save note</strong> with <strong>0 external notifications</strong>.</p>
    @else
        @php
            $tierLabel = match ($preview['urgency_tier']) {
                'portal_only' => 'Portal update (room/cover only — attendance arrangements unchanged)',
                'standard_gt_48h' => 'More than 48 hours ahead — Email & Portal (30-second undo available)',
                'alert_le_48h' => '48 hours or less — Prominent Portal alert & Email (30-second undo available)',
                'receipt_le_24h' => '24 hours or less — Explicit one-tap receipt required',
                'same_day_emergency' => 'Same-day cancellation / emergency — Immediate dispatch & call list (bypasses undo delay)',
                default => $preview['urgency_tier'],
            };
        @endphp
        <p class="{{ $preview['prominent_alert'] ? 'errors' : 'notice' }}" role="status">
            <strong>Notification tier:</strong> {{ $tierLabel }}.
            Distinct authorised recipients: <strong>{{ $preview['recipient_count'] }}</strong>.
            Channels: <strong>{{ implode(', ', array_map('strtoupper', $preview['channels'])) }}</strong>.
        </p>

        <h3>Changed values</h3>
        <ul>
            @foreach($preview['changed_fields'] as $field => $diff)
                <li><strong>{{ ucfirst(str_replace('_', ' ', $field)) }}:</strong> {{ $diff['from'] ?? 'Not set' }} → {{ $diff['to'] ?? 'Not set' }}</li>
            @endforeach
        </ul>

        <details>
            <summary>View {{ $preview['recipient_count'] }} authorised recipient(s) and channels</summary>
            <ul>
                @foreach($preview['recipients'] as $recipient)
                    <li>{{ $recipient['name'] }} ({{ $recipient['role_label'] }}) — {{ implode(', ', $recipient['channels']) }}</li>
                @endforeach
            </ul>
        </details>
    @endif
</section>
