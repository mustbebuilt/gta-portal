@php
    $labels = \App\Support\ReviewPreparation::SIMPLE_SECTIONS;
    $changes = $forParticipant ? ($f['planChange'] ?? '') : old('fields.planChange', $f['planChange'] ?? '');
    $contribution = $forParticipant ? ($f['attendance'] ?? '') : old('fields.attendance', $f['attendance'] ?? '');
    $fieldValue = fn ($key, $default = '') => $forParticipant ? ($f[$key] ?? $default) : old('fields.'.$key, (! empty($conflict) && array_key_exists($key, $conflict['unsaved_fields'] ?? [])) ? ($conflict['unsaved_fields'][$key] ?? $default) : ($f[$key] ?? $default));
@endphp
<div id="review-1">
    @include('reviews.pack121-summary', ['withReviewFigures' => true])
</div>
@include('reviews.block-reflections')
<section class="panel" aria-label="Monthly tutor check-ins">
    @include('reviews.monthly-development')
</section>
@if(!$forParticipant && \App\Support\LearningAccess::training(auth()->user(), $apprentice))
<section class="panel" aria-label="BRAG recognition and optional stretch">
    @php($simpleBrag = \App\Support\BragAssessmentService::forApprentice($apprentice))
    <p>@include('shared.brag-badge', ['brag' => $simpleBrag]) <a class="button" href="{{ route('recognition-stretch.show', $apprentice) }}">Recognition &amp; stretch</a></p>
    @include('reviews.blue-reconsider', ['reviewBrag' => $simpleBrag])
</section>
@endif
@if(!$forParticipant && $preparation && !$preparation['ready'])<details class="panel"><summary>{{count($preparation['pending'])}} saved items to finish</summary><ul>@foreach(collect($preparation['pending'])->groupBy('section') as $section=>$items)<li><a href="#{{$section}}">{{$labels[$section]}}</a>: {{implode('; ',$items->pluck('label')->all())}}</li>@endforeach</ul><p>Typed changes are checked when saved.</p></details>@endif
<nav class="section-nav" aria-label="Review sections">@foreach($labels as $id=>$label)<a href="#{{$id}}">{{$label}}</a>@endforeach</nav>
@unless($forParticipant)
@php($workContext = \App\Support\Workday83::returnParameters(request()))
<form method="post" action="{{ $review->exists ? route('reviews.update', [$apprentice, $review, ...$workContext]) : route('reviews.store', [$apprentice, ...$workContext]) }}">@csrf
@if($editable)<button type="submit" name="after_save" value="stay" hidden>Save draft</button>@endif
@if($review->exists)<input type="hidden" name="version" value="{{ !empty($conflict) ? $conflict['submitted_version'] : $review->version }}">@elseif(!empty($draftToken))<input type="hidden" name="draft_token" value="{{ $draftToken }}">@endif
<input type="hidden" name="fields[format83]" value="simple83">
@if(!$review->exists)<input type="hidden" name="use_recorded_facts" value="1">@endif
@if($editable)<input type="hidden" name="review_facts_hash" value="{{ $factsHash }}">@endif
<input type="hidden" name="prepare_plan_hash" value="{{$snapshot['delivery_plan']['hash']??''}}">
@endunless
<fieldset class="r121-review-fields" @disabled(!$editable)>
<section class="panel" id="review-2"><h2>Review meeting</h2>
@include('reviews.meeting-details')

<details @if(!$forParticipant && (!$review->exists || $errors->hasAny(['fields.learning', 'fields.progressDiscussion']))) open @endif>
<summary>{{ $forParticipant ? 'Recorded facts for this review' : 'Recorded facts for the draft' }}</summary>
@unless($forParticipant)<p>Check the suggested facts and record your discussion below. When you save a new draft, blank factual notes are filled from the saved records for the selected review period where available.</p>@endunless
@foreach(['learning' => 'Recorded learning', 'progressDiscussion' => 'Recorded progress'] as $key => $label)
    @if(filled($f[$key] ?? $recordedFacts[$key] ?? null))
        <h3>{{ $label }}</h3><p class="recorded-answer">{{ $f[$key] ?? $recordedFacts[$key] ?? '' }}</p>
    @endif
@endforeach
</details>
<label for="simple-summary83">Progress and discussion</label>@unless($forParticipant)<p>Record learning covered, progress against the plan, apprentice/employer views and any barriers.</p>@endunless<textarea id="simple-summary83" name="fields[summary]" rows="5" maxlength="20000">{{$fieldValue('summary')}}</textarea>
<div class="form-grid"><label>Progress judgement<select name="fields[judgement]"><option value="">Choose</option>@foreach(['On track','Behind plan','Unable to confirm'] as $value)<option @selected($fieldValue('judgement')===$value)>{{$value}}</option>@endforeach</select></label>
<label>Employer participation<select name="fields[attendance]" data-review-detail="employer-detail83" data-review-value="Absent — opportunity to contribute recorded"><option value="">Choose</option>@foreach(['Present','Absent — opportunity to contribute recorded'] as $value)<option @selected($contribution===$value)>{{$value}}</option>@endforeach</select></label>
<label>Training-plan change needed?<select name="fields[planChange]" data-review-detail="plan-detail83" data-review-value="Yes"><option value="">Choose</option>@foreach(['No','Yes'] as $value)<option @selected($changes===$value)>{{$value}}</option>@endforeach</select></label>
<label>Support follow-up needed?<select name="fields[newNeeds]"><option value="">Choose</option>@foreach(['No','Yes — follow up in restricted support record'] as $value)<option @selected($fieldValue('newNeeds')===$value)>{{$value}}</option>@endforeach</select></label></div>
<details id="employer-detail83" @if($contribution==='Absent — opportunity to contribute recorded') open @endif><summary>Employer contribution when absent</summary><label>How was the employer given an opportunity to contribute?<textarea name="fields[absence]" maxlength="20000">{{$fieldValue('absence')}}</textarea></label></details>
<details id="plan-detail83" @if($changes==='Yes') open @endif><summary>Training-plan change details</summary><label>What change or action was agreed?<textarea name="fields[planChangeNotes]" maxlength="20000">{{$fieldValue('planChangeNotes')}}</textarea></label></details>
@include('reviews.safety')
<p>Keep private support and incident details in their restricted records.</p>
</section>
<section class="panel" id="review-3"><span id="review-5"></span><h2>SMART targets</h2>
@if(!$forParticipant && !empty($snapshot['staff_attendance_followup']))
    <h3>Attendance follow-up (staff only)</h3>
    @foreach($snapshot['staff_attendance_followup'] as $followup)
        <p>Due {{ \Carbon\Carbon::parse($followup['due'])->format('j M Y') }} · {{ $followup['status'] }}</p>
    @endforeach
@endif
@if($editable)<p>Open targets carry forward from the Action Plan. Review their owners and dates before agreeing any changes.</p>@endif
@forelse(collect($targets)->where('status','!=','Completed') as $target)<article class="work-row"><div><h3>@if(!empty($target['action_number']))Action {{ $target['action_number'] }} · @endif{{$target['title']}}</h3>@if(($target['relevance']??null)===\App\Models\SmartAction::OTJ_CATCHUP)<span class="badge">OTJ catch-up</span>@endif<p>{{$target['owner']}} · Due {{$target['due_date']??'Not set'}} · {{$target['status']}}</p></div></article>@empty<p>No unfinished targets recorded.</p>@endforelse
@if($editable && \App\Support\LearningAccess::training(auth()->user(), $apprentice))
    <button name="after_save" value="targets">Save draft and open Action Plan</button>
@endif
@if($editable && !empty($suggestedTaskTargets))
    <div class="r121-suggested-targets" aria-label="Suggested standard block task targets">
        <h3>Unfinished block tasks due within 10 weeks (no linked target yet)</h3>
        <p class="muted">Tasks already linked to a SMART target are excluded to prevent duplicates.</p>
        <ul class="r121-suggested-list">
            @foreach($suggestedTaskTargets as $st)
                <li class="r121-suggested-item">
                    <div>
                        <strong>Block {{ $st['block'] }} · {{ $st['title'] }}</strong>
                        <span class="muted">@if(!empty($st['block_label'])) · {{ $st['block_label'] }}@endif · Due {{ $st['due_date'] }} ({{ $st['status'] }})</span>
                        @if($st['overdue'])<span class="r121-pill r121-pill--missed">Overdue</span>@endif
                    </div>
                    @if(\App\Support\LearningAccess::manager(auth()->user()) || \App\Support\LearningAccess::tutor(auth()->user(), $apprentice))
                        @if($st['status'] === 'Referred')
                            <a class="button" href="{{ route('actions.create', ['apprentice' => $apprentice, 'source_task_id' => $st['id'], 'review' => $review->exists ? $review->id : null, ...$workContext]) }}">Add target</a>
                        @else
                            <a class="button" href="{{ route('actions.create', ['apprentice' => $apprentice, 'source_task_id' => $st['id'], 'review' => $review->exists ? $review->id : null, ...$workContext]) }}">Create SMART target</a>
                        @endif
                    @endif
                </li>
            @endforeach
        </ul>
    </div>
@endif
<details><summary>Completed targets</summary>@foreach(collect($targets)->where('status','Completed') as $target)<p>@if(!empty($target['action_number']))Action {{ $target['action_number'] }} · @endif{{$target['title']}} · {{$target['owner']}} · Completed {{$target['completion_date']??'Date not recorded'}}</p>@endforeach</details>

@if($editable && $review->exists && !empty($review->source_snapshot['action_plan']))
<details><summary>Action Plan position captured</summary>
<p>Targets as recorded at the last save.</p>
@foreach($review->source_snapshot['action_plan'] as $target)<p>{{ $target['title'] }} · {{ $target['status'] }} · Due {{ $target['due_date'] ?? 'Not set' }}</p>@endforeach
</details>
@endif
@unless($forParticipant)<p>Targets use the original Action Plan; saving this review does not create copies.</p>@endunless</section>
<section class="panel" id="review-4"><span id="review-6"></span><h2>4. Finish</h2>
@if(!$forParticipant && ($errors->has('prepare_plan_hash') || $errors->has('prepare_confirmed')))
<div class="panel errors" role="alert">
    @foreach($errors->get('prepare_plan_hash') as $msg)<p>{{ $msg }}</p>@endforeach
    @foreach($errors->get('prepare_confirmed') as $msg)<p>{{ $msg }}</p>@endforeach
    <p>
        @if($errors->has('prepare_plan_hash'))<a href="{{ route('delivery.show', $apprentice) }}">Open delivery plan</a>@endif
        @if($errors->has('prepare_plan_hash') && $errors->has('prepare_confirmed')) · @endif
        @if($errors->has('prepare_confirmed'))<a href="#review-declaration">Go to review declaration</a>@endif
    </p>
</div>
@endif
@unless($forParticipant)<input type="hidden" name="fields[checked83]" value="0">@endunless
<label id="review-declaration" class="check"><input id="prepare-confirmed" type="checkbox" name="fields[checked83]" value="1" @checked($fieldValue('checked83', false))>I checked the progress figures and current plan, agreed realistic targets with the responsible people, and checked the review content.</label>
<p>Next review reference: {{$f['nextReview']??'Calculated after saving the actual meeting date'}} · not a booked appointment.</p>
@if($editable)<div class="form-actions"><button class="primary" name="after_save" value="signoff">Save and continue to sign-off</button><button name="after_save" value="stay">Save draft</button></div><p>Preparing signatures freezes this checked version. Participants still need to sign.</p>@endif
</section></fieldset>
@unless($forParticipant)</form>@endunless
