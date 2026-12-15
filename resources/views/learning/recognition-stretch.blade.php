@extends('layout')
@section('title', 'BRAG Recognition & Optional Stretch · '.$apprentice->first_name.' '.$apprentice->last_name)
@section('content')
@include('learning.errors')
<header class="page-heading">
    <div>
        <p class="eyebrow">{{ $apprentice->reference }} · {{ $apprentice->programmeLabel() ?? 'Programme not recorded' }}</p>
        <h1>BRAG recognition &amp; optional stretch</h1>
        <p>{{ $apprentice->first_name }} {{ $apprentice->last_name }} · {{ $apprentice->employerLabel() ?? 'Employer not recorded' }} · Tutor {{ $apprentice->tutor?->name ?? 'Not assigned' }}</p>
    </div>
    <div class="toolbar">
        <a class="button" href="{{ route('apprentices.show', $apprentice) }}">Apprentice profile</a>
        <a class="button" href="{{ route('learning.index', $apprentice) }}">Learning tasks</a>
        @if($isLearner)
            <a class="button" href="{{ route('experience.home') }}">Apprentice home</a>
        @endif
    </div>
</header>

@if(session('status'))
    <p class="status green">{{ session('status') }}</p>
@endif

<section class="panel" id="brag-status">
    <h2>Current BRAG status &amp; recognition check</h2>
    <p>@include('shared.brag-badge', ['brag' => $brag])</p>
    <p>{{ $brag['meta']['summary'] }}</p>
    <p class="test-notice">Blue means exceeding expectations for the apprentice's current stage. It is confirmed only by the apprentice's Tutor, is reconsidered at the next progress review, and does not predict an EPA grade, alter Gateway readiness or change mandatory task totals.</p>
    @if(!empty($brag['attendance_warning']))
        <p class="muted" data-attendance-warning>Attendance (shown separately; it does not change BRAG or Blue): {{ $brag['attendance_warning'] }}</p>
    @endif
    @if(($brag['excluded_unreleased_count'] ?? 0) > 0 || ($brag['excluded_marking_delay_count'] ?? 0) > 0)
        <p class="muted">
            Fairness exclusions applied:
            @if(($brag['excluded_unreleased_count'] ?? 0) > 0)
                {{ $brag['excluded_unreleased_count'] }} unreleased future block task(s) excluded from risk and blockers.
            @endif
            @if(($brag['excluded_marking_delay_count'] ?? 0) > 0)
                {{ $brag['excluded_marking_delay_count'] }} submitted task(s) awaiting marking excluded from overdue penalties.
            @endif
        </p>
    @endif
    @if(!empty($brag['blockers']))
        <h3>Current evidence / core blockers</h3>
        <ul>
            @foreach($brag['blockers'] as $blocker)
                <li>{{ $blocker }}</li>
            @endforeach
        </ul>
    @endif
    @if($brag['blue_suggested'] ?? false)
        <p class="status achieved">Blue recognition candidate: core progress is on track and recent qualifying examples are available for the Tutor to consider.</p>
    @endif
    @if(($brag['current_record']?->rating ?? null) === 'Blue' && ($brag['revisit_flagged'] ?? false) && !($brag['blue_suspended'] ?? false))
        <p class="notice" data-blue-reconsider-due>Blue recognition (confirmed {{ $brag['current_record']->effective_date?->format('d M Y') }}) is to be reconsidered at the next progress review.</p>
    @endif
</section>

@php($pendingNomination = $nominations->firstWhere('status', 'Pending'))
@if($nominations->isNotEmpty() && ($canManage || $canNominate))
    <section class="panel" id="blue-nominations">
        <h2>Blue nominations</h2>
        @foreach($nominations as $nomination)
            <article class="record">
                <p><strong>{{ $nomination->status }}</strong> · Nominated by {{ $nomination->nominator?->name ?? 'recorded account' }} on {{ $nomination->created_at?->format('d M Y') }}</p>
                <p class="recorded-answer">{{ $nomination->note }}</p>
                <ul>@foreach($nomination->evidence_items ?? [] as $item)<li><a href="{{ $item['url'] ?? '#' }}">{{ $item['label'] ?? $item['ref'] }}</a></li>@endforeach</ul>
                @if($nomination->status !== 'Pending')<p class="muted">Decided by {{ $nomination->decider?->name ?? 'recorded account' }} on {{ $nomination->decided_at?->format('d M Y') }}{{ $nomination->decision_note ? ' · '.$nomination->decision_note : '' }}</p>@endif
                @if($canConfirmBlue && $nomination->status === 'Pending')
                    <p class="muted">Review the nomination below. Confirming Blue still needs your own explanation and two recent qualifying examples.</p>
                    <form method="post" action="{{ route('recognition-stretch.blue.decline', [$apprentice, $nomination]) }}">
                        @csrf
                        <label for="decline-note-{{ $nomination->id }}">Reason for not confirming Blue now</label>
                        <textarea id="decline-note-{{ $nomination->id }}" name="note" required></textarea>
                        <button type="submit">Decline nomination</button>
                    </form>
                @endif
            </article>
        @endforeach
    </section>
@endif

@if($canManage || $canNominate)
    <section class="panel" id="brag-tutor-controls">
        <h2>Blue recognition and BRAG status</h2>
        <div class="form-grid">
            <div>
                @if($canConfirmBlue)
                    <h3>Confirm Blue — Exceeding expectations</h3>
                    @if(!$brag['blue_eligible'])
                        <div class="notice"><p>Blue confirmation is not available yet:</p><ul>@foreach($brag['blue_requirements'] ?? [] as $requirement)<li>{{ $requirement }}</li>@endforeach</ul><p>Routine topic completions, perfect attendance or the same evidence twice cannot earn Blue.</p></div>
                    @endif
                    @if(($brag['current_record']?->rating ?? null) === 'Blue' && !($brag['blue_suspended'] ?? false))
                        <form method="post" action="{{ route('recognition-stretch.blue.reconsider', $apprentice) }}" data-blue-reconsider-form>
                            @csrf
                            <h4>Reconsider at this review</h4>
                            <label for="reconsider-decision">Decision</label>
                            <select id="reconsider-decision" name="decision" required>
                                <option value="keep">Keep Blue (criteria still met)</option>
                                <option value="step_down">Step down to the current core rating</option>
                            </select>
                            <label for="reconsider-note">Review discussion</label>
                            <textarea id="reconsider-note" name="note" required></textarea>
                            <button type="submit">Record reconsideration</button>
                        </form>
                        <hr>
                    @endif
                    <form method="post" action="{{ route('recognition-stretch.blue.confirm', $apprentice) }}">
                        @csrf
                        @if($pendingNomination)<input type="hidden" name="nomination_id" value="{{ $pendingNomination->id }}">@endif
                        @php($windowLabel = $brag['recent_window_label'] ?? ('from the last '.($brag['recent_days'] ?? 120).' days'))
                        @php($staleLabel = ($brag['bounded_by_last_review'] ?? false) ? ' · before last completed review ('.$brag['last_review_meeting'].')' : ' · older than '.($brag['recent_days'] ?? 120).' days')
                        <p><strong>Select two distinct assessed examples {{ $windowLabel }}, including at least one practical or workplace example:</strong></p>
                        @forelse($brag['candidates'] as $candidate)
                            <label class="check">
                                <input type="checkbox" name="evidence_refs[]" value="{{ $candidate['ref'] }}" @checked(in_array($candidate['ref'], old('evidence_refs', collect($pendingNomination?->evidence_items ?? [])->pluck('ref')->all()), true)) @disabled(!$candidate['recent'])>
                                <span><strong>{{ $candidate['kind'] }}</strong> · <a href="{{ $candidate['url'] }}">{{ $candidate['label'] }}</a> ({{ $candidate['outcome'] }}{{ $candidate['date'] ? ', '.$candidate['date'] : '' }}){{ $candidate['recent'] ? '' : $staleLabel }}</span>
                            </label>
                        @empty
                            <p class="muted">No Tutor-approved tasks, approved workplace achievements or completed stretch challenges are available yet.</p>
                        @endforelse
                        <label for="blue-effective-date">Recognition date</label>
                        <input id="blue-effective-date" type="date" name="effective_date" value="{{ old('effective_date', today()->toDateString()) }}" max="{{ today()->toDateString() }}" required>
                        <label for="blue-reason">What exceeded the expected standard for this apprentice's current stage?</label>
                        <textarea id="blue-reason" name="reason" minlength="20" required>{{ old('reason') }}</textarea>
                        <label class="check">
                            <input type="checkbox" name="date_confirmed" value="1" required>
                            <span>I confirm the recognition date and that both examples were assessed {{ $windowLabel }}.</span>
                        </label>
                        <p class="muted">Blue is reconsidered at the next progress review.</p>
                        <button type="submit" class="primary" @disabled(!$brag['blue_eligible'])>Confirm Blue recognition</button>
                    </form>

                    <hr>
                    <h3>Defer Blue decision to next progress review</h3>
                    <form method="post" action="{{ route('recognition-stretch.blue.defer', $apprentice) }}">
                        @csrf
                        <label for="defer-reason">Note for next review</label>
                        <textarea id="defer-reason" name="reason" required placeholder="Record what additional assessed evidence will be checked at the next review."></textarea>
                        <button type="submit">Flag revisit at next review</button>
                    </form>
                @elseif($canNominate)
                    <h3>Nominate for Tutor review</h3>
                    <p class="muted">Only the apprentice's Tutor can confirm Blue. A nomination asks the Tutor to consider it and does not change the rating.</p>
                    @if($pendingNomination)
                        <p class="notice">A nomination is already waiting for the Tutor's decision.</p>
                    @else
                        <form method="post" action="{{ route('recognition-stretch.blue.nominate', $apprentice) }}">
                            @csrf
                            @forelse($brag['candidates'] as $candidate)
                                <label class="check"><input type="checkbox" name="evidence_refs[]" value="{{ $candidate['ref'] }}"><span><strong>{{ $candidate['kind'] }}</strong> · <a href="{{ $candidate['url'] }}">{{ $candidate['label'] }}</a> ({{ $candidate['date'] ?? 'date not recorded' }})</span></label>
                            @empty
                                <p class="muted">No assessed examples are available to nominate yet.</p>
                            @endforelse
                            <label for="nominate-note">Why should the Tutor consider Blue?</label>
                            <textarea id="nominate-note" name="note" required></textarea>
                            <button type="submit" @disabled(count($brag['candidates']) === 0)>Nominate for Tutor review</button>
                        </form>
                    @endif
                @endif
            </div>

            @if($canManage)
                <div>
                    <h3>Record BRAG rating change</h3>
                    <p class="muted">Updating status to Green, Amber, Red, or Grey preserves any earlier Blue recognition milestone on the Apprentice Journey timeline.</p>
                    <form method="post" action="{{ route('recognition-stretch.rating', $apprentice) }}">
                        @csrf
                        <label for="rating-select">New BRAG rating</label>
                        <select id="rating-select" name="rating" required>
                            @foreach(['Green', 'Amber', 'Red', 'Grey'] as $opt)
                                <option value="{{ $opt }}" @selected(old('rating', $brag['base_rating']) === $opt)>{{ $opt }}</option>
                            @endforeach
                        </select>
                        <label for="rating-date">Effective date</label>
                        <input id="rating-date" type="date" name="effective_date" value="{{ old('effective_date', today()->toDateString()) }}" max="{{ today()->toDateString() }}" required>
                        <label for="rating-reason">Reason for update</label>
                        <textarea id="rating-reason" name="reason" required></textarea>
                        <button type="submit">Update BRAG rating</button>
                    </form>
                </div>
            @endif
        </div>
    </section>
@endif

<section class="panel" id="brag-history">
    <h2>Preserved Blue milestones &amp; BRAG history</h2>
    @if(collect($brag['preserved_milestones'] ?? [])->isNotEmpty())
        <h3>Journey-preserved Blue recognition milestones</h3>
        <ul>
            @foreach($brag['preserved_milestones'] as $milestone)
                <li>
                    <strong>★ Blue recognition confirmed · {{ $milestone->effective_date?->format('d M Y') }}</strong>
                    — {{ $milestone->reason }}
                    <ul data-blue-evidence-links>@foreach($milestone->evidence_items ?? [] as $item)<li><a href="{{ $item['url'] ?? '#' }}">{{ $item['label'] ?? $item['ref'] ?? 'Assessed example' }}</a>{{ !empty($item['date']) ? ' ('.$item['date'].')' : '' }}</li>@endforeach</ul>
                </li>
            @endforeach
        </ul>
    @else
        <p class="muted">No Blue recognition milestone has been confirmed for this apprentice yet.</p>
    @endif

    @if(collect($brag['history_rows'] ?? [])->isNotEmpty())
        <div class="table-scroll">
            <table>
                <thead>
                    <tr>
                        <th>Effective date</th>
                        <th>Rating</th>
                        <th>Previous</th>
                        <th>Source</th>
                        <th>Journey milestone</th>
                        <th>Current</th>
                        <th>Reason</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($brag['history_rows'] as $row)
                        <tr>
                            <td>{{ $row->effective_date?->format('d M Y') ?? '—' }}</td>
                            <td>{{ $row->rating }}</td>
                            <td>{{ $row->previous_rating ?? '—' }}</td>
                            <td>{{ str_replace('_', ' ', $row->source) }}</td>
                            <td>{{ $row->milestone_preserved ? 'Preserved' : 'No' }}</td>
                            <td>{{ $row->is_current ? 'Current' : 'Historical' }}</td>
                            <td>{{ $row->reason }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>

<section class="panel" id="stretch-challenges">
    <h2>Optional stretch &amp; challenge practice</h2>
    <p class="test-notice">{{ $practiceDisclaimer }}</p>

    @if($canManage)
        @if(in_array($brag['rating'] ?? null, ['Green', 'Blue'], true) && $assignments->isEmpty())
            <p class="status green">On-track {{ $brag['rating'] }} progress: consider offering an optional programme stretch challenge below.</p>
        @endif
        @if($library->isNotEmpty())
            <form method="post" action="{{ route('recognition-stretch.offer', $apprentice) }}">
                @csrf
                <div class="form-grid">
                    <div>
                        <label for="challenge-select">Programme-matched optional challenge</label>
                        <select id="challenge-select" name="challenge_id" required>
                            <option value="">Choose challenge</option>
                            @foreach($library as $item)
                                <option value="{{ $item->id }}">{{ $item->standard_code }} v{{ $item->standard_version }} · {{ $item->title }} ({{ implode(', ', $item->ksb_codes ?? []) ?: 'Practice' }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="suggested-due-date">Suggested practice date (optional until accepted)</label>
                        <input id="suggested-due-date" type="date" name="suggested_due_date" min="{{ today()->toDateString() }}">
                    </div>
                </div>
                <button type="submit" class="primary">Offer optional stretch challenge</button>
            </form>
        @else
            <p class="muted">No stretch challenge library entries are mapped to this apprentice’s current programme key.</p>
        @endif
    @endif

    @if($assignments->isNotEmpty())
        <div class="work-list">
            @foreach($assignments as $assignment)
                <article class="work-row">
                    <div>
                        <h3>{{ $assignment->challenge?->title ?? 'Stretch challenge #'.$assignment->id }}</h3>
                        <p class="muted">
                            {{ $assignment->challenge?->standard_code ?? '' }} {{ $assignment->challenge?->standard_version ? 'v'.$assignment->challenge->standard_version : '' }} · {{ implode(', ', $assignment->challenge?->ksb_codes ?? []) ?: 'Practice' }}
                            · Offered at {{ $assignment->offered_at_brag ?? 'Unknown' }}
                            · Status: <strong>{{ $assignment->status }}</strong>
                            @if($assignment->agreed_due_date)
                                · Agreed date {{ $assignment->agreed_due_date->format('d M Y') }}
                            @endif
                        </p>
                        @if($assignment->challenge?->higher_grade_criteria)
                            <p class="muted">{{ $assignment->challenge->higher_grade_criteria }}</p>
                        @endif
                        @if($assignment->challenge?->prompt)
                            <p>{{ $assignment->challenge->prompt }}</p>
                        @endif
                        @if($assignment->submission_text)
                            <p><strong>Apprentice response:</strong></p>
                            <p class="recorded-answer">{{ $assignment->submission_text }}</p>
                        @endif
                        @if($assignment->tutor_feedback)
                            <p><strong>Tutor feedback:</strong></p>
                            <p class="recorded-answer">{{ $assignment->tutor_feedback }}</p>
                        @endif
                        @if($assignment->decline_note && $assignment->status === 'Declined')
                            <p class="muted">Decline note: {{ $assignment->decline_note }}</p>
                        @endif

                        @if(($isLearner || $canManage) && in_array($assignment->status, ['Offered', 'Accepted', 'Declined'], true))
                            <div class="toolbar">
                                <form method="post" action="{{ route('recognition-stretch.respond', $assignment) }}">
                                    @csrf
                                    <input type="hidden" name="decision" value="accept">
                                    <label for="agree-date-{{ $assignment->id }}">Agreed target date</label>
                                    <input id="agree-date-{{ $assignment->id }}" type="date" name="agreed_due_date" value="{{ $assignment->agreed_due_date?->toDateString() ?? today()->addDays(14)->toDateString() }}" min="{{ today()->toDateString() }}" required>
                                    <button type="submit">Accept challenge</button>
                                </form>
                                <form method="post" action="{{ route('recognition-stretch.respond', $assignment) }}">
                                    @csrf
                                    <input type="hidden" name="decision" value="decline">
                                    <input type="hidden" name="decline_note" value="Declined without penalty">
                                    <button type="submit">Decline without penalty</button>
                                </form>
                            </div>
                        @endif

                        @if($isLearner && in_array($assignment->status, ['Offered', 'Accepted'], true))
                            <form method="post" action="{{ route('recognition-stretch.submit', $assignment) }}">
                                @csrf
                                <label for="submission-{{ $assignment->id }}">Practice challenge response</label>
                                <textarea id="submission-{{ $assignment->id }}" name="submission_text" required></textarea>
                                <button type="submit" class="primary">Submit practice response</button>
                            </form>
                        @endif

                        @if($canManage && in_array($assignment->status, ['Accepted', 'Submitted'], true))
                            <form method="post" action="{{ route('recognition-stretch.complete', $assignment) }}">
                                @csrf
                                <label for="feedback-{{ $assignment->id }}">Tutor feedback &amp; completion confirmation</label>
                                <textarea id="feedback-{{ $assignment->id }}" name="tutor_feedback" required></textarea>
                                <button type="submit" class="primary">Confirm completion with feedback</button>
                            </form>
                        @endif
                    </div>
                </article>
            @endforeach
        </div>
    @else
        <p class="muted">No optional stretch challenges have been offered yet.</p>
    @endif
</section>
@endsection
