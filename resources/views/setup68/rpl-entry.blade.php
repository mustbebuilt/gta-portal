@if(!$review['template'])
    <p class="warn">Choose an approved programme before recording prior learning.</p>
    <a class="button" href="{{ route('setup68.show', [$draft, 3]) }}#template">Choose programme</a>
@else
    <input type="hidden" name="action" value="record_rpl">
    @php
        $savedMode = $p['rpl']['mode'] ?? '';
        $mode = old('data.mode', $savedMode);
        $calculation = $review['calculation'];
        $dates69 = $review['dates69'] ?? null;
        $currentTemplate = $review['template']->source_hash === ($p['programme']['template_hash'] ?? null);
    @endphp
    @if(!$currentTemplate)
        <p class="warn">The programme template changed. <a href="{{ route('setup68.show', [$draft, 3]) }}#template">Save the updated programme</a> before checking prior learning.</p>
    @elseif($calculation)
        <div id="rpl-hours">
            @if($savedMode)
                <h2>Hours saved to this draft</h2>
                <p><strong>{{ number_format($calculation['revised_hours'], 2) }} hours</strong>
                    · {{ $calculation['unresolved'] ? 'Provisional OTJ' : 'Planned OTJ' }}</p>
                <p>{{ number_format($calculation['original_hours'], 2) }} starting hours · {{ number_format($calculation['removed_hours'], 2) }} hours removed · {{ ($savedMode === 'applies' && ($calculation['adjusted_count'] ?? 0) === 0) ? 'Assessed — 0% reduction' : ($calculation['adjusted_count'].' adjusted KSBs') }}</p>
                @if($dates69 && !empty($dates69['proposed']) && empty($calculation['unresolved']))
                    <div class="setup-dates-preview" id="rpl-calculated-dates">
                        <p><strong>Calculated planned end dates</strong> ({{ $dates69['policy_summary'] ?? 'Template schedule offsets' }})</p>
                        <p>Planned practical end date: <strong>{{ $dates69['proposed']['practical_end'] }}</strong> · Planned apprenticeship end date (including assessment): <strong>{{ $dates69['proposed']['programme_end'] }}</strong></p>
                        <p class="muted">You can review these dates or record a reasoned override in Step 7.</p>
                        @if(!empty($dates69['stale_override']))
                            <p class="warn">Your earlier date override ({{ $dates69['previous_override']['practical_end'] }} and {{ $dates69['previous_override']['programme_end'] }}) needs re-confirming in Step 7 following this change.</p>
                        @endif
                    </div>
                @elseif(!filled($p['programme']['start_date'] ?? null))
                    <p class="muted">Enter the first day in learning in Step 3 to calculate planned end dates.</p>
                @endif
                <p data-rpl-unsaved role="status" hidden>Changes on this screen have not been saved. Select a save button to update the hours and dates.</p>
            @else
                <p><strong>{{ number_format($calculation['original_hours'], 2) }} starting OTJ hours</strong> · Choose the prior learning outcome below.</p>
            @endif
        </div>
    @endif
    <label for="rpl-mode">Prior learning decision</label>
    <select id="rpl-mode" name="data[mode]" required>
        <option value="">Choose an option</option>
        <option value="none" @selected($mode === 'none')>No relevant prior learning</option>
        <option value="applies" @selected($mode === 'applies')>Apply assessed prior learning</option>
    </select>
    @if(!empty($p['rpl']['adjustments']))
        <p id="rpl-clear-note">Saving No relevant prior learning clears the current reductions.</p>
    @endif

    @if($currentTemplate && ($calculation['unresolved'] ?? []))
        <div class="warn" id="rpl-allocation">
            <p>These hours are provisional. Ask the programme team to check the affected blocks and then reopen this draft.</p>
            <ul>
                @foreach($calculation['unresolved'] as $block => $reasons)
                    <li>Block {{ $block }} · {{ implode(', ', $reasons) }}</li>
                @endforeach
            </ul>
        </div>
    @endif
    <details id="rpl-adjustments" @if($mode === 'applies') open @endif>
        <summary>Record assessed prior learning</summary>
        <label for="assessment">Completed assessment reference</label>
        <input id="assessment" name="data[assessment_ref]" value="{{ old('data.assessment_ref', $p['rpl']['assessment_ref'] ?? '') }}" maxlength="1000">
        <label for="zero-reduction-reason">Reason for 0% reduction (required when recorded as Assessed — 0% reduction)</label>
        <textarea id="zero-reduction-reason" name="data[zero_reduction_reason]" rows="2" maxlength="2000">{{ old('data.zero_reduction_reason', $p['rpl']['zero_reduction_reason'] ?? '') }}</textarea>
        <p class="muted">If the completed assessment resulted in no reduction, planned training hours stay the same and a supporting upload is optional.</p>
        @include('setup68.evidence-upload', ['field' => 'rpl_assessment'])
        @if($ksbs)
            <div data-rpl-tools hidden>
                <label for="rpl-ksb">Choose a KSB</label>
                <select id="rpl-ksb">
                    <option value="">Choose a Knowledge, Skill or Behaviour</option>
                    @foreach(collect($ksbs)->groupBy(fn ($ksb) => $ksb['code'][0]) as $type => $items)
                        <optgroup label="{{ $ksbTypes[$type] }}">
                            @foreach($items as $ksb)
                                <option value="{{ $ksb['code'] }}">{{ $ksb['code'] }} · {{ \Illuminate\Support\Str::limit($ksb['description'], 85) }}</option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </select>
                <p>Choose each KSB that has an approved reduction, then set its percentage.</p>
            </div>
            <noscript><p>Set the approved reduction for each affected KSB. Leave the rest at 0%.</p></noscript>
        @endif
        @if($ksbFilters)
            <p><a href="{{ route('setup68.show', [$draft, 4]) }}">Show all KSBs</a></p>
        @endif
        <div class="table-wrap" data-rpl-rows>
            <table>
                <thead><tr><th scope="col">KSB</th><th scope="col">Requirement</th><th scope="col">Reduction</th></tr></thead>
                <tbody>
                @forelse($ksbs as $ksb)
                    @php($code = $ksb['code'])
                    <tr data-rpl-code="{{ $code }}" @if($errors->has('reductions.'.$code)) data-rpl-error @endif>
                        <th scope="row">{{ $code }}</th><td>{{ $ksb['description'] }}</td>
                        <td><select name="reductions[{{ $code }}]" aria-label="Reduction for {{ $code }}" data-rpl-reduction>
                            @for($percent = 0; $percent <= 100; $percent += 10)
                                <option value="{{ $percent }}" @selected((string) old('reductions.'.$code, $p['rpl']['adjustments'][$code] ?? 0) === (string) $percent)>{{ $percent }}%</option>
                            @endfor
                        </select>
                        @error('reductions.'.$code)<p class="warn">{{ $message }}</p>@enderror
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="3">No KSBs match. Clear the filters or check the programme template.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <p data-rpl-summary data-other-adjusted="{{ count(array_diff_key($p['rpl']['adjustments'] ?? [], array_flip(array_column($ksbs, 'code')))) }}" aria-live="polite"></p>
    </details>
@endif
