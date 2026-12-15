<!doctype html>
<html lang="en-GB">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="referrer" content="no-referrer">
<title>GTA · What are you doing now?</title>
<style>
*{box-sizing:border-box}
body{margin:0;background:#eef3f6;font:16px/1.45 system-ui,-apple-system,sans-serif;color:#13334b;padding:16px 12px}
main{max-width:560px;margin:0 auto 40px;border-radius:18px;background:#fff;overflow:hidden;box-shadow:0 5px 22px rgba(25,56,83,.08)}
header{background:#12344d;color:#fff;display:flex;align-items:center;gap:16px;padding:15px 22px}
header strong{font-size:26px;font-style:italic}
header svg{margin-left:auto;width:58px;flex:none}
form,section.content{padding:20px}
h1{font-size:1.55rem;line-height:1.2;margin:0 0 8px}
p{margin:8px 0 15px;color:#415e70}
fieldset{padding:0;margin:0 0 16px;border:0;min-width:0}
legend{font-weight:700;margin-bottom:8px;padding:0;color:#13334b}
label.choice{cursor:pointer;display:flex;align-items:center;gap:12px;min-height:48px;border:1px solid #cedbe2;border-radius:9px;margin:6px 0;padding:10px 12px;font-size:max(1rem,1em)}
label.choice:has(:checked){background:#e5f7f1;border-color:#007064}
input[type="radio"],input[type="checkbox"]{accent-color:#006c62;width:20px;height:20px;flex:none;margin:0}
button{font:inherit;font-size:max(1rem,1em);min-height:48px;border-radius:10px;padding:12px 16px;font-weight:700;cursor:pointer}
button.primary{background:#00675d;border:none;color:#fff;width:100%}
button.secondary{background:#fff;border:1px solid #8ea3b0;color:#13334b;width:100%;margin-top:8px}
summary{cursor:pointer;font-weight:600;padding:10px 0;min-height:44px}
details{margin-bottom:14px}
small.privacy-note{display:block;color:#415e70;margin:14px 0 4px}
.optout-wrap{padding:0 20px 20px}
button:focus-visible,label.choice:focus-within,summary:focus-visible{outline:3px solid #db8c1c;outline-offset:2px}
</style>
</head>
<body>
<main id="main-content" tabindex="-1">
<header>
    <strong>GTA</strong> Your next steps
    <svg viewBox="0 0 64 34" aria-hidden="true" fill="none" stroke="#9fe3cd" stroke-width="2.4" stroke-linejoin="round">
        <path d="M2 25V15l11-2 9-9h18l11 10 10 3v8h-7m-10 0H20m-10 0H2M14 13h36M31 4v9"/>
        <circle cx="15" cy="25" r="5"/>
        <circle cx="49" cy="25" r="5"/>
    </svg>
</header>

@if($state === 'invalid')
    <section class="content" aria-labelledby="dest-invalid-title">
        <h1 id="dest-invalid-title">This link is no longer active</h1>
        <p>This update link has expired or been replaced by a newer reminder. No login or account reactivation is needed — please check your latest GTA email or call <strong>{{ config('communications.help_phone', '01302 832831') }}</strong> if you would like careers advice or to opt out.</p>
    </section>
@elseif($state === 'already_responded' || $state === 'thank_you')
    <section class="content" aria-labelledby="dest-thanks-title">
        <h1 id="dest-thanks-title" tabindex="-1">Thank you for your update</h1>
        <p role="status">Your {{ \App\Support\DestinationSurveyService::STAGES[$stage?->stage ?? ''] ?? 'destination' }} update has been recorded securely. For your privacy, previously submitted answers are never shown again from this link.</p>
        @if($stage && ($stage->main_activity === 'seeking' || $stage->wants_careers_advice || $stage->wants_further_training))
            <p>Your request for support has been passed to GTA’s Careers Adviser team so they can contact you.</p>
        @endif
        <p>If you need further help, call GTA on <strong>{{ config('communications.help_phone', '01302 832831') }}</strong>.</p>
    </section>
@elseif($state === 'opted_out')
    <section class="content" aria-labelledby="dest-optout-title">
        <h1 id="dest-optout-title" tabindex="-1">You have been opted out</h1>
        <p role="status">You will not receive any further destination survey reminders or future-stage updates from GTA. You can still call GTA Careers support anytime on <strong>{{ config('communications.help_phone', '01302 832831') }}</strong>.</p>
    </section>
@else
    <form id="destination-survey-form" method="post" action="{{ route('destination-update.submit', $token) }}">
        @csrf
        <h1>What are you doing now?</h1>
        <p>
            @if($stage->outcome_group === \App\Support\DestinationSurveyService::OUTCOME_COMPLETER)
                Congratulations on completing your apprenticeship. We would love to hear what you have done since finishing at GTA ({{ \App\Support\DestinationSurveyService::STAGES[$stage->stage] ?? 'destination update' }}).
            @else
                We would like to hear how things are going since you left GTA ({{ \App\Support\DestinationSurveyService::STAGES[$stage->stage] ?? 'destination update' }}). You can also ask us for help with your next step.
            @endif
        </p>

        @if($errors->any())
            <p role="alert" style="color:#9a1c1c;font-weight:700">{{ $errors->first() }}</p>
        @endif

        <fieldset>
            <legend>Choose your main activity (required)</legend>
            @foreach($activities as $val => $label)
                <label class="choice" for="now-{{ $val }}">
                    <input id="now-{{ $val }}" type="radio" name="now" value="{{ $val }}" required @checked(old('now') === $val)>
                    <span>{{ $label }}</span>
                </label>
            @endforeach
        </fieldset>

        <div id="work-fields" hidden>
            <fieldset>
                <legend>Are you working in the motor vehicle industry? (optional)</legend>
                <label class="choice" for="industry-yes"><input id="industry-yes" type="radio" name="industry" value="yes"><span>Yes</span></label>
                <label class="choice" for="industry-no"><input id="industry-no" type="radio" name="industry" value="no"><span>No</span></label>
            </fieldset>
            <label class="choice" for="promoted-check">
                <input id="promoted-check" type="checkbox" name="promoted" value="1">
                <span>I have been promoted or taken on more responsibility (optional)</span>
            </label>
        </div>

        <details id="help-details">
            <summary>Would you like help from GTA? (optional)</summary>
            <label class="choice" for="wants-advice">
                <input id="wants-advice" type="checkbox" name="wants_careers_advice" value="1">
                <span>I would like careers advice</span>
            </label>
            <label class="choice" for="wants-training">
                <input id="wants-training" type="checkbox" name="wants_further_training" value="1">
                <span>I would like information on further training</span>
            </label>
        </details>

        <p id="seeking-referral-note" hidden role="status">Choosing “Looking for work” shares your response with GTA’s Careers Adviser so they can offer support.</p>

        <button class="primary" type="submit">Send my update</button>

        <small class="privacy-note">GTA uses your reply to measure how former apprentices progress and to offer Careers Adviser support when asked. “Prefer not to say” is recorded separately and never counts against you. No login required.</small>
    </form>

    <div class="optout-wrap">
        <form method="post" action="{{ route('destination-update.opt-out', $token) }}">
            @csrf
            <button class="secondary" type="submit">Stop destination emails (opt out of all future stages)</button>
        </form>
    </div>

    <script>
    (function () {
        const form = document.getElementById('destination-survey-form');
        const workBox = document.getElementById('work-fields');
        const seekingNote = document.getElementById('seeking-referral-note');
        const workChoices = ['same', 'new', 'self', 'higher'];
        function syncVisibility() {
            const checked = form.querySelector('input[name="now"]:checked');
            const choice = checked ? checked.value : '';
            const showWork = workChoices.includes(choice);
            workBox.hidden = !showWork;
            workBox.querySelectorAll('input').forEach(function (inp) {
                inp.disabled = !showWork;
                if (!showWork) {
                    inp.checked = false;
                }
            });
            seekingNote.hidden = choice !== 'seeking';
        }
        form.addEventListener('change', syncVisibility);
        syncVisibility();
    })();
    </script>
@endif
</main>
</body>
</html>
