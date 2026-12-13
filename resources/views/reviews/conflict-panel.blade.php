@if(!empty($conflict) && $review->exists)
<section class="panel" id="review-conflict" role="alert" aria-labelledby="review-conflict-title">
    <h2 id="review-conflict-title">Draft changed in another session or tab</h2>
    <p>You tried to save against version {{ $conflict['submitted_version'] }}, but the latest saved draft is version {{ $conflict['latest_version'] }}. Your unsaved text has not overwritten the newer draft.</p>

    <details open>
        <summary>Compare edits</summary>
        @if(!empty($conflict['diffs']))
            <div class="table-scroll">
                <table>
                    <thead>
                        <tr>
                            <th scope="col">Field</th>
                            <th scope="col">Latest saved (version {{ $conflict['latest_version'] }})</th>
                            <th scope="col">Your unsaved edit (version {{ $conflict['submitted_version'] }})</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($conflict['diffs'] as $diff)
                            <tr>
                                <th scope="row">{{ $diff['label'] }}</th>
                                <td>{{ $diff['saved'] }}</td>
                                <td>{{ $diff['unsaved'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p>The saved version number changed since you opened this page, though the visible text matches.</p>
        @endif
    </details>

    <div class="toolbar">
        <a class="button primary" href="{{ route('reviews.edit', [$apprentice, $review, ...\App\Support\Workday83::returnParameters(request())]) }}">Reopen latest draft</a>
    </div>

    @if($review->state === 'Draft')
        <details>
            <summary>Reconcile and save my edits on top of version {{ $conflict['latest_version'] }}</summary>
            <p>Only use this after checking the latest saved edits above. Saving will keep version {{ $conflict['latest_version'] }} in history and record your text as a new version.</p>
            <form method="post" action="{{ route('reviews.update', [$apprentice, $review, ...\App\Support\Workday83::returnParameters(request())]) }}">
                @csrf
                <input type="hidden" name="version" value="{{ $review->version }}">
                <input type="hidden" name="reconcile_conflict" value="1">
                @foreach(($conflict['unsaved_fields'] ?? []) as $fieldKey => $fieldVal)
                    @if(!is_array($fieldVal) && $fieldVal !== null)
                        <input type="hidden" name="fields[{{ $fieldKey }}]" value="{{ is_bool($fieldVal) ? ($fieldVal ? '1' : '0') : $fieldVal }}">
                    @endif
                @endforeach
                <label class="check">
                    <input type="checkbox" name="confirm_overwrite_conflict" value="1" required>
                    I have checked the comparison above and want to save my edits over version {{ $conflict['latest_version'] }}.
                </label>
                <button class="primary">Save reconciled edits as a new version</button>
            </form>
        </details>
    @endif
</section>
@endif
