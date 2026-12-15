@extends('layout')
@section('title', 'Session change revision #'.$revision->revision_number)
@section('content')
<header class="page-heading">
    <div>
        <p class="eyebrow">Session Change &amp; Confirmation</p>
        <h1>{{ $session->name }} — Revision #{{ $revision->revision_number }}</h1>
        <p class="muted">Recorded by {{ $revision->actor?->name ?? 'Staff' }} · Tier: <strong>{{ $revision->urgency_tier }}</strong></p>
    </div>
    <a class="button" href="{{ route('attendance.show', $session) }}">Back to session</a>
</header>

@if($revision->undone_at)
    <div class="notice" role="status">This revision was undone at {{ $revision->undone_at->format('d M Y H:i:s') }} and pending notifications were cancelled.</div>
@elseif($isStaff && $revision->undo_token && $revision->dispatched_at === null && $revision->undo_expires_at && now()->lte($revision->undo_expires_at))
    <section class="panel" aria-labelledby="undo-window-heading">
        <h2 id="undo-window-heading">30-second undo window</h2>
        <p role="status">Pending dispatch until {{ $revision->undo_expires_at->timezone('Europe/London')->format('H:i:s') }} UK time. You can reverse this edit and cancel queued notifications before sending begins.</p>
        <form method="post" action="{{ route('session-notify.undo', $revision->id) }}">
            @csrf
            <button type="submit">Undo session change</button>
        </form>
    </section>
@endif

@if($myReceipt)
<section class="panel" aria-labelledby="my-receipt-heading">
    <h2 id="my-receipt-heading">Your receipt confirmation</h2>
    @if($myReceipt->acknowledged_at)
        <p class="notice" role="status">Confirmed on {{ $myReceipt->acknowledged_at->timezone('Europe/London')->format('d M Y H:i') }}.</p>
    @else
        <p>Please confirm explicitly that you have received and understood this urgent session update.</p>
        <form method="post" action="{{ route('session-notify.acknowledge', $revision->id) }}">
            @csrf
            <button class="primary" type="submit">Confirm receipt</button>
        </form>
    @endif
</section>
@endif

<section class="panel" aria-labelledby="revision-changes-heading">
    <h2 id="revision-changes-heading">Recorded changes</h2>
    <ul>
        @foreach($revision->changed_fields ?? [] as $field => $diff)
            <li><strong>{{ ucfirst(str_replace('_', ' ', $field)) }}:</strong> {{ $diff['from'] ?? 'Not set' }} → {{ $diff['to'] ?? 'Not set' }}</li>
        @endforeach
    </ul>
    @if($revision->replacementSession)
        <p class="notice" role="status">Linked replacement session: <strong>#{{ $revision->replacementSession->id }} — {{ $revision->replacementSession->name }}</strong> ({{ $revision->replacementSession->session_date?->format('d M Y') }}).</p>
    @endif
</section>

@if($isStaff && $receipts->isNotEmpty())
<section class="panel" aria-labelledby="receipt-tracking-heading">
    <h2 id="receipt-tracking-heading">Receipt &amp; call follow-up tracking</h2>
    <p class="muted">Issued: <strong>{{ $counts['issued'] }}</strong> · Acknowledged: <strong>{{ $counts['acknowledged'] }}</strong> · Outstanding: <strong>{{ $counts['outstanding'] }}</strong> · Call needed: <strong>{{ $counts['call_needed'] }}</strong> · Escalated: <strong>{{ $counts['escalated'] }}</strong> · Failed: <strong>{{ $counts['failed'] }}</strong></p>

    <table>
        <caption>Authorised recipients requiring explicit confirmation</caption>
        <thead>
            <tr>
                <th scope="col">Recipient</th>
                <th scope="col">Role</th>
                <th scope="col">Status</th>
                <th scope="col">Call follow-up</th>
            </tr>
        </thead>
        <tbody>
            @foreach($receipts as $rcpt)
                <tr>
                    <td>{{ $rcpt->recipient?->name ?? 'User #'.$rcpt->recipient_user_id }}</td>
                    <td>{{ $rcpt->recipient_role }}</td>
                    <td>{{ $rcpt->status }}</td>
                    <td>
                        @if($canCallFollowup && ! in_array($rcpt->status, ['acknowledged', 'called_confirmed', 'cancelled'], true))
                            <form method="post" action="{{ route('session-notify.call-followup', [$revision->id, $rcpt->id]) }}">
                                @csrf
                                <label for="outcome-{{ $rcpt->id }}" class="visually-hidden">Call outcome</label>
                                <input id="outcome-{{ $rcpt->id }}" type="text" name="call_outcome" maxlength="255" placeholder="Call outcome note" required>
                                <label class="check"><input type="checkbox" name="confirmed" value="1"> Spoken confirmation</label>
                                <label class="check"><input type="checkbox" name="escalate" value="1"> Escalate to Centre Manager</label>
                                <button type="submit">Record call</button>
                            </form>
                        @else
                            {{ $rcpt->call_outcome ?? ($rcpt->acknowledged_at ? 'Confirmed' : 'Recorded') }}
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</section>
@endif
@endsection
