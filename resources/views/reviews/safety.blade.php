<section class="panel no-print" data-review-safety>
    <h3>Accidents, injuries and near misses</h3>
    @php($answer = ($forParticipant ?? false) ? ($f['safetyAnswer'] ?? '') : old('fields.safetyAnswer', $review->fields['safetyAnswer'] ?? ''))
    <fieldset>
        <legend>Since your last review, have you had any accidents or near misses? (Includes any injuries at work or in training.)</legend>
        <label class="check"><input type="radio" name="fields[safetyAnswer]" value="no" @checked($answer === 'no')> No</label>
        <label class="check"><input type="radio" name="fields[safetyAnswer]" value="yes" @checked($answer === 'yes')> Yes</label>
        <label class="check"><input type="radio" name="fields[safetyAnswer]" value="private" @checked($answer === 'private')> Discuss privately</label>
    </fieldset>
    @unless($forParticipant ?? false)
    <div data-safety-followup>
        <label for="safety-followup">If yes, safe follow-up or restricted incident reference</label>
        <input id="safety-followup" name="fields[safetyFollowup]" maxlength="250" value="{{ old('fields.safetyFollowup',$review->fields['safetyFollowup'] ?? '') }}">
        <p>Keep incident details in the restricted incident record.</p>
    </div>
    <p class="muted" data-safety-private-note hidden>Private discussion requested. Record any confidential details in the restricted incident or safeguarding record — not in this shared review.</p>
    @endunless
</section>
@unless($forParticipant ?? false)
<script src="{{ asset('assets/review-safety.js') }}" defer></script>
@endunless
