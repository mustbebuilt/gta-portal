@extends('layout')
@section('title', 'Individual delivery plan')
@section('content')
@include('quick-actions.context')
<header class="page-heading">
    <div>
        <p class="eyebrow">{{ $apprentice->reference }} · {{ $apprentice->first_name }} {{ $apprentice->last_name }}</p>
        <h1>Individual delivery plan</h1>
        <p>Actual block dates, planned occupational hours and controlled source references.</p>
    </div>
    <div class="toolbar">
        <a class="button" href="{{ route('apprentices.show', $apprentice) }}">Apprentice profile</a>
        <a class="button" href="{{ route('plans.show', $apprentice) }}">RPL and source preparation</a>
        @if($approved)
            <a class="button" href="{{ route('delivery.pdf', $apprentice) }}">Download approved delivery plan</a>
        @endif
    </div>
</header>
@include('learning.errors')
@include('learning.source-warnings')
@if($manage && (\App\Support\DeliveryPlan::hasStagingPlaceholderDetails($approved['details'] ?? null) || \App\Support\DeliveryPlan::hasStagingPlaceholderDetails($draft['details'] ?? null)))
    <p class="errors" role="alert"><strong>Action needed:</strong> One or more controlled plan references still contain staging or importer placeholder text. Refresh from approved live references before confirming.</p>
@endif
@if($manage && ($approvalStatus['needs_refresh'] ?? false))
    <section class="panel" role="alert" aria-labelledby="delivery-refresh-heading">
        <h2 id="delivery-refresh-heading">Refresh needed before confirmation</h2>
        <p>{{ $approvalStatus['blocker'] }}</p>
        <p class="muted">Refreshing keeps the agreed block dates and planned occupational hours, updates the apprentice profile details on the draft, and records you as the preparer of the refreshed version.</p>
        <form method="post" action="{{ route('delivery.refresh', $apprentice) }}">
            @csrf
            <input type="hidden" name="version" value="{{ $row?->version ?? 0 }}">
            <button class="primary">Refresh draft from current apprentice details</button>
        </form>
    </section>
@endif
<p class="notice">Provider approval covers this operational delivery plan. Participant signatures, funding/price approval and formal KSB achievement remain separate. Maths/English hours and EPA assessment do not count toward the occupational target here.</p>
<section class="panel">
    <h2>Current approved plan</h2>
    @if(!empty($planStatus['reconciliation_warning']))
        <p class="errors" role="alert" data-plan-reconciliation-warning>{{ $planStatus['reconciliation_warning'] }}</p>
    @endif
    @if(!empty($planStatus['original_confirmation_label']) && !empty($planStatus['has_distinct_events']))
        <p class="muted">Original confirmation: {{ $planStatus['original_confirmation_label'] }} · Latest provider approval: {{ $planStatus['provider_approval_label'] }}</p>
    @endif
    @if($approved)
        <p class="status achieved">Provider approved · {{ $approved['approved_at'] }}@if(!empty($planStatus['provider_approval_label'])) ({{ $planStatus['provider_approval_label'] }})@endif</p>
        <p>Controlled plan: {{ $approved['details']['source_ref'] }} · Occupational target: {{ $approved['details']['target_hours'] }} hours.</p>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Block</th>
                        <th>From</th>
                        <th>To</th>
                        <th>Planned hours</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($approved['blocks'] as $b)
                        <tr>
                            <td>{{ $b['number'] }} · {{ $b['title'] }}</td>
                            <td>{{ $b['start'] }}</td>
                            <td>{{ $b['end'] }}</td>
                            <td>{{ $b['hours'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @else
        <p>No current provider-approved plan. An earlier snapshot, if retained, may have been withdrawn or need refreshing after a programme, employer, start-date or RPL change.</p>
    @endif
</section>
@if($manage)
    <section class="panel">
        <h2>1. Draft block calendar</h2>
        <p>Enter actual agreed dates. Historical week labels are not used to generate dates. Partial drafts can be saved; confirmation needs all twelve rows. Gaps are allowed for holidays and breaks. Dates must stay in sequence without overlap.</p>
        <form method="post" action="{{ route('delivery.calendar', $apprentice) }}">
            @csrf
            <input type="hidden" name="version" value="{{ $row?->version ?? 0 }}">
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Block</th>
                            <th>Start</th>
                            <th>End</th>
                            <th>Occupational hours</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($blocks as $i => $b)
                            <tr>
                                <td>{{ $b['number'] }} · {{ $b['title'] }}</td>
                                <td>
                                    <label class="sr-only" for="block-start-{{ $i }}">Block {{ $b['number'] }} start</label>
                                    <input id="block-start-{{ $i }}" type="date" name="blocks[{{ $i }}][start]" value="{{ old('blocks.'.$i.'.start', $b['start']) }}">
                                </td>
                                <td>
                                    <label class="sr-only" for="block-end-{{ $i }}">Block {{ $b['number'] }} end</label>
                                    <input id="block-end-{{ $i }}" type="date" name="blocks[{{ $i }}][end]" value="{{ old('blocks.'.$i.'.end', $b['end']) }}">
                                </td>
                                <td>
                                    <label class="sr-only" for="block-hours-{{ $i }}">Block {{ $b['number'] }} hours</label>
                                    <input id="block-hours-{{ $i }}" type="number" min="0" step="0.01" name="blocks[{{ $i }}][hours]" value="{{ old('blocks.'.$i.'.hours', $b['hours']) }}" @if($i === 11) readonly @endif>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <button>Save draft calendar</button>
        </form>
    </section>

    <section class="panel" aria-labelledby="controlled-sources-heading">
        <h2 id="controlled-sources-heading">Controlled plan references and sources</h2>
        <p class="muted">References come from the programme template and Apprentice Setup. Update them at their source rather than editing them manually here; older references remain in the plan history.</p>
        @php($draftDetails = is_array($draft['details'] ?? null) ? $draft['details'] : [])
        @php($releaseInfo = $approvalStatus['release'] ?? ['value' => $draftDetails['release_ref'] ?? null, 'missing' => !filled($draftDetails['release_ref'] ?? null), 'source_label' => 'Apprentice Setup', 'source_url' => route('apprentices.edit', $apprentice)])
        <dl class="details-grid">
            <div>
                <dt>Controlled individual plan / version</dt>
                <dd>{{ $draftDetails['source_ref'] ?? 'Not recorded' }}</dd>
            </div>
            <div>
                <dt>Curriculum and primary KSB mapping</dt>
                <dd>{{ $draftDetails['ksb_ref'] ?? 'Not recorded' }}</dd>
            </div>
            <div>
                <dt>Maths/English and mandatory qualifications</dt>
                <dd>{{ $draftDetails['qualifications_ref'] ?? 'Not recorded' }}</dd>
            </div>
            <div>
                <dt>Employer release and delivery arrangements</dt>
                <dd>
                    @if(!empty($releaseInfo['value']))
                        {{ $releaseInfo['value'] }}
                        <br><span class="muted">Source: {{ $releaseInfo['source_label'] }}</span>
                    @else
                        <span class="status red">Missing</span>
                        Employer release arrangements are not recorded on the linked employer agreement.
                        <a href="{{ $releaseInfo['source_url'] }}">Complete in {{ $releaseInfo['source_label'] }}</a>
                    @endif
                </dd>
            </div>
            <div>
                <dt>Occupational target hours</dt>
                <dd>{{ isset($draftDetails['target_hours']) ? number_format((float) $draftDetails['target_hours'], 2).' hours' : 'Not recorded' }}</dd>
            </div>
            <div>
                <dt>Planning basis</dt>
                <dd>{{ $draftDetails['basis'] ?? 'Not recorded' }}</dd>
            </div>
            <div>
                <dt>Agreed practical finish date</dt>
                <dd>{{ $draftDetails['practical_end_date'] ?? 'Not recorded' }}</dd>
            </div>
            <div>
                <dt>Agreed apprenticeship finish date</dt>
                <dd>{{ $draftDetails['apprenticeship_end_date'] ?? 'Not recorded' }}</dd>
            </div>
            @if(!empty($draftDetails['date_calculation_basis']))
                <div>
                    <dt>Date calculation basis</dt>
                    <dd>{{ $draftDetails['date_calculation_basis'] }}</dd>
                </div>
            @endif
            @if(!empty($draftDetails['date_override']))
                <div>
                    <dt>Date override</dt>
                    <dd>
                        <strong>Overridden from calculated dates</strong>
                        @if(!empty($draftDetails['calculated_practical_end_date']) && !empty($draftDetails['calculated_apprenticeship_end_date']))
                            (calculated {{ $draftDetails['calculated_practical_end_date'] }} / {{ $draftDetails['calculated_apprenticeship_end_date'] }})
                        @endif
                        @if(!empty($draftDetails['date_override_reason']))
                            <br>{{ $draftDetails['date_override_reason'] }}
                        @endif
                        @if(!empty($draftDetails['date_override_below_capacity']))
                            <br><span class="muted">Note: practical end is earlier than the fallback delivery-pattern capacity check.</span>
                        @endif
                    </dd>
                </div>
            @endif
        </dl>
        <div class="toolbar">
            <a class="button" href="{{ route('plans.show', $apprentice) }}">RPL and source preparation</a>
            <a class="button" href="{{ $releaseInfo['source_url'] }}">Open {{ $releaseInfo['source_label'] }}</a>
            <a class="button" href="{{ route('apprentices.edit', $apprentice) }}">Edit apprentice details</a>
        </div>
    </section>

    @include('plans.curriculum')

    <section class="panel" id="confirm-delivery-plan" aria-labelledby="confirm-plan-heading">
        <h2 id="confirm-plan-heading">Confirm delivery plan</h2>
        <p>Review this complete draft summary and confirm it in one action. Saving amendments keeps any previous approved snapshot in use until the new version is confirmed; optional quality checks can be sampled separately after confirmation.</p>
        <dl class="details-grid">
            <div>
                <dt>Apprentice</dt>
                <dd>{{ $apprentice->first_name }} {{ $apprentice->last_name }} ({{ $apprentice->reference }})</dd>
            </div>
            <div>
                <dt>Programme</dt>
                <dd>{{ $apprentice->programmeLabel() ?? 'Not recorded' }}</dd>
            </div>
            <div>
                <dt>First day in learning</dt>
                <dd>{{ $apprentice->start_date?->format('j M Y') ?? 'Not recorded' }}</dd>
            </div>
            <div>
                <dt>Current employer</dt>
                <dd>{{ $apprentice->employerLabel() ?? 'Not recorded' }}</dd>
            </div>
            <div>
                <dt>Planned occupational hours</dt>
                <dd>{{ isset($draftDetails['target_hours']) ? number_format((float) $draftDetails['target_hours'], 2).' hours' : 'Not recorded' }}</dd>
            </div>
            <div>
                <dt>Planned practical end date</dt>
                <dd>{{ $draftDetails['practical_end_date'] ?? 'Not recorded' }}</dd>
            </div>
            <div>
                <dt>Planned apprenticeship end date</dt>
                <dd>{{ $draftDetails['apprenticeship_end_date'] ?? 'Not recorded' }}</dd>
            </div>
            @if(!empty($draftDetails['date_override']))
                <div>
                    <dt>Date override</dt>
                    <dd>
                        {{ $draftDetails['date_override_reason'] ?? 'Overridden from calculated dates' }}
                        @if(!empty($draftDetails['calculated_practical_end_date']) && !empty($draftDetails['calculated_apprenticeship_end_date']))
                            <br><span class="muted">Calculated: {{ $draftDetails['calculated_practical_end_date'] }} / {{ $draftDetails['calculated_apprenticeship_end_date'] }}</span>
                        @endif
                        @if(!empty($draftDetails['date_override_below_capacity']))
                            <br><span class="muted">Earlier than fallback delivery-pattern capacity check.</span>
                        @endif
                    </dd>
                </div>
            @endif
            <div>
                <dt>Draft prepared by</dt>
                <dd>
                    @if(!empty($approvalStatus['preparers']))
                        @foreach($approvalStatus['preparers'] as $preparer)
                            {{ $preparer['name'] }}@if($preparer['date_label']) ({{ $preparer['date_label'] }})@endif
                            @unless($loop->last), @endunless
                        @endforeach
                    @else
                        Not yet saved
                    @endif
                </dd>
            </div>
        </dl>

        @if($approvalStatus['can_approve'] ?? false)
            <form method="post" action="{{ route('delivery.approve', $apprentice) }}">
                @csrf
                <input type="hidden" name="version" value="{{ $row?->version ?? 0 }}">
                <input type="hidden" name="draft_hash" value="{{ $approvalStatus['draft_hash'] ?? '' }}">
                <button class="primary">Confirm delivery plan</button>
            </form>
        @else
            <p class="{{ ($approvalStatus['already_approved'] ?? false) ? 'status achieved' : 'notice' }}" role="status">
                {{ $approvalStatus['blocker'] ?? 'This draft cannot be confirmed yet.' }}
            </p>
            @if($approvalStatus['missing_release'] ?? false)
                <p><a class="button" href="{{ $releaseInfo['source_url'] }}">Complete employer release arrangements in {{ $releaseInfo['source_label'] }}</a></p>
            @endif
        @endif

        @if($row?->active && $approved)
            <details id="delivery-quality-sampling">
                <summary>Optional quality check sample ({{ ($planStatus['samples'] ?? collect())->count() }})</summary>
                <p class="muted">Recording a quality check sample leaves the confirmed delivery plan, dates and allocated tasks intact.</p>
                <form method="post" action="{{ route('delivery.sample', $apprentice) }}">
                    @csrf
                    <label for="sample-finding">Sample finding</label>
                    <select id="sample-finding" name="finding" required>
                        @foreach(\App\Models\DeliveryPlanQualitySample::FINDINGS as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    <label for="sample-notes">Sample notes</label>
                    <textarea id="sample-notes" name="notes" maxlength="2000"></textarea>
                    <label for="sample-followup">Follow-up action (optional)</label>
                    <input id="sample-followup" name="follow_up_action" maxlength="2000">
                    <button>Record quality sample</button>
                </form>
                @forelse(($planStatus['samples'] ?? collect()) as $sample)
                    <p>{{ $sample->sampled_at->timezone(config('app.timezone'))->format('j M Y H:i') }} · {{ \App\Models\DeliveryPlanQualitySample::FINDINGS[$sample->finding] ?? $sample->finding }} · {{ $sample->sampler?->name ?? 'Staff '.$sample->sampled_by }}@if($sample->notes) — {{ $sample->notes }}@endif</p>
                @empty
                    <p class="muted">No quality samples recorded for this plan yet.</p>
                @endforelse
            </details>
        @endif

        @if($row?->active)
            <details>
                <summary>Withdraw approval</summary>
                <form method="post" action="{{ route('delivery.withdraw', $apprentice) }}">
                    @csrf
                    <input type="hidden" name="version" value="{{ $row->version }}">
                    <label for="delivery-withdraw">Reason</label>
                    <textarea id="delivery-withdraw" name="reason" required></textarea>
                    <button>Withdraw current approval</button>
                </form>
            </details>
        @endif
    </section>

    @if($approved)
        <section class="panel" id="task-deadlines">
            <h2>Preview unset task deadlines</h2>
            <p>{{ count($preview) }} eligible draft/referred tasks have no deadline. Task 1 and reflection use block end; Tasks 2–4 are spread through the block. Review the proposed dates before applying. Existing dates and submitted/approved tasks are preserved.</p>
            @if($preview)
                <details>
                    <summary>Proposed deadlines</summary>
                    @foreach($preview as $p)
                        <p>{{ $p['reference'] }} · {{ $p['title'] }} · {{ $p['due'] }}</p>
                    @endforeach
                </details>
                <form method="post" action="{{ route('delivery.apply', $apprentice) }}">
                    @csrf
                    <input type="hidden" name="version" value="{{ $row->version }}">
                    <input type="hidden" name="approval_hash" value="{{ $approved['hash'] }}">
                    <input type="hidden" name="task_binding" value="{{ $taskBinding }}">
                    <label class="check"><input type="checkbox" name="confirmed" value="1" required> I checked this preview and confirm these unset deadlines.</label>
                    <button>Apply previewed deadlines</button>
                </form>
            @endif
        </section>
    @endif

    <details class="panel">
        <summary>Plan change and approval history</summary>
        @forelse(array_reverse($row?->history ?? []) as $h)
            <p>{{ $h['event'] }} · {{ ($historyUsers[$h['by']] ?? null) ? $historyUsers[$h['by']].' (User '.$h['by'].')' : 'User '.$h['by'] }} · {{ $h['at'] }}</p>
        @empty
            <p>No saved changes.</p>
        @endforelse
    </details>
@endif
@endsection
