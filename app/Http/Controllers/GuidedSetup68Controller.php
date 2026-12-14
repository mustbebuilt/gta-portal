<?php

namespace App\Http\Controllers;

use App\Models\Apprentice;
use App\Models\ApprenticeSetupDraft68 as Draft;
use App\Models\Employer;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\DirectoryCatalog;
use App\Support\GuidedSetup68 as Setup;
use App\Support\Rpl68;
use App\Support\StaffDuties;
use Illuminate\Http\Request;

class GuidedSetup68Controller extends Controller
{
    private function allow(Request $r): void
    {
        abort_unless($r->user()?->can('create', Apprentice::class), 403);
    }

    public function index(Request $r)
    {
        $this->allow($r);
        $state = $r->validate([
            'state' => ['nullable', 'in:Draft,Ready,Complete'],
        ])['state'] ?? null;

        $counts = Draft::selectRaw('state, COUNT(*) as total')
            ->groupBy('state')
            ->pluck('total', 'state');

        $drafts = Draft::query()
            ->when($state !== null, fn ($q) => $q->where('state', $state))
            ->orderByRaw('CASE WHEN state IN (?, ?) THEN 0 ELSE 1 END', ['Draft', 'Ready'])
            ->orderByDesc('updated_at')
            ->paginate(20)
            ->withQueryString();

        return response()->view('setup68.index', [
            'drafts' => $drafts,
            'state' => $state,
            'stateCounts' => [
                'all' => (int) $counts->sum(),
                'Draft' => (int) ($counts['Draft'] ?? 0),
                'Ready' => (int) ($counts['Ready'] ?? 0),
                'Complete' => (int) ($counts['Complete'] ?? 0),
            ],
        ])->header('Cache-Control', 'no-store, private');
    }

    public function create(Request $r)
    {
        $this->allow($r);
        $d = Setup::start($r->user(), (int) $r->session()->get('auth_version'));

        return to_route('setup68.show', [$d, 1]);
    }

    public function show(Request $r, Draft $draft, ?int $step = null)
    {
        $this->allow($r);
        $step ??= Setup::nextStep($draft);
        abort_unless(isset(Setup::STEPS[$step]), 404);

        return $this->page($r, $draft, $step);
    }

    private const KSB_TYPES = ['K' => 'Knowledge', 'S' => 'Skills', 'B' => 'Behaviours'];

    private function ksbFilters(Request $request): array
    {
        $query = $request->query();
        $type = $query['ksb_type'] ?? null;
        $search = $query['search'] ?? '';
        $block = filter_var($query['block'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 11],
        ]);

        return array_filter([
            'ksb_type' => is_string($type) && isset(self::KSB_TYPES[$type]) ? $type : null,
            'search' => is_string($search) ? trim($search) : '',
            'block' => $block === false ? null : $block,
            'adjusted' => filter_var($query['adjusted'] ?? null, FILTER_VALIDATE_BOOLEAN) ? '1' : null,
        ], fn ($value) => $value !== null && $value !== '');
    }

    private function page(Request $r, Draft $draft, int $step, array $extra = [])
    {
        $p = $draft->payload;
        $review = Setup::review($draft);
        $t = $review['template'];
        $ksbFilters = $this->ksbFilters($r);
        $ksbTypes = self::KSB_TYPES;
        $search = mb_strtolower($ksbFilters['search'] ?? '');
        $type = $ksbFilters['ksb_type'] ?? null;
        $block = $ksbFilters['block'] ?? null;
        $adjusted = isset($ksbFilters['adjusted']);
        $ksbs = array_values(array_filter($t?->template['ksbs'] ?? [], fn ($ksb) => ($type === null || str_starts_with($ksb['code'], $type))
         && ($search === '' || str_contains(mb_strtolower($ksb['code'].' '.$ksb['description']), $search))
         && ($block === null || in_array($block, $ksb['blocks'], true))
         && (! $adjusted || ($p['rpl']['adjustments'][$ksb['code']] ?? 0) > 0)
        ));
        $searchValue = $step === 5 ? $r->query('employer_search', '') : '';
        $employerSearch = is_string($searchValue) ? trim(mb_substr($searchValue, 0, 100)) : '';
        $needle = mb_strtolower($employerSearch);
        $employers = $needle === '' ? collect() : Employer::where('active', true)
            ->where(fn ($query) => $query->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $needle).'%'])
                ->orWhereRaw('LOWER(reference) = ?', [$needle]))
            ->orderBy('name')->orderBy('id')->limit(30)->get();
        $employerMatchCount = $employers->count();
        $selectedEmployer = old('data.id', $p['employer']['id'] ?? null);
        if (is_scalar($selectedEmployer) && ctype_digit((string) $selectedEmployer)) {
            $employers = $employers->merge(Employer::whereKey((int) $selectedEmployer)->get())->unique('id');
        }

        $programmeChoices = $step === 3 && $draft->state === 'Draft' ? Setup::programmeChoices() : [];
        $finalCheck = $step === 7 ? [
            'group' => TutorGroup::find($p['programme']['tutor_group_id'] ?? 0),
            'tutor' => User::find($p['programme']['tutor_id'] ?? 0),
            'skills' => Setup::functionalSkills($draft),
        ] : [];

        $assignedTopics = $draft->apprentice_id
            ? \App\Support\FunctionalSkillsSetup82::assignedTopicsMap($draft->apprentice_id)
            : collect();
        $topicsBySubject = $draft->apprentice_id
            ? \App\Support\FunctionalSkillsSetup82::topicsBySubject($draft->apprentice_id)
            : ['maths' => collect(), 'english' => collect()];

        return response()->view('setup68.wizard', [...$programmeChoices, 'finalCheck' => $finalCheck, ...compact('draft', 'step', 'p', 'review', 'ksbs', 'employers', 'employerSearch', 'employerMatchCount', 'ksbTypes', 'ksbFilters', 'assignedTopics', 'topicsBySubject'), 'markers' => json_decode(file_get_contents(resource_path('data/inclusion-markers.json')), true), 'tutors' => User::where('role', 'tutor')->where('active', true)->get(), 'groups' => TutorGroup::where('active', true)->get(), 'staffOptions' => collect(['mentor_id' => 'mentor', 'careers_adviser_id' => 'careers_adviser', 'maths_tutor_id' => 'maths_tutor', 'english_tutor_id' => 'english_tutor'])->mapWithKeys(fn ($role, $field) => [$field => DirectoryCatalog::options(StaffDuties::query(User::query(), $role))])->all(), ...$extra])->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }

    public function save(Request $r, Draft $draft, int $step)
    {
        $this->allow($r);
        $r->validate(['version' => ['required', 'integer', 'min:1'], 'next' => ['nullable', 'integer', 'between:1,7']]);
        if ($step === 5 && $r->request->has('employer_search')) {
            $r->validate(['employer_search' => ['nullable', 'string', 'max:200']]);

            return to_route('setup68.show', [$draft, 5, 'employer_search' => $r->input('employer_search')]);
        }$input = $r->input('data', []);
        abort_unless(is_array($input), 422);
        if ($step === 4 && $r->input('action') === 'save_plan_dates') {
            \App\Support\SetupEvidence68::validateFromRequest($r, 4);
            $d = Setup::savePlanDates($r->user(), (int) $r->session()->get('auth_version'), $draft, $r->integer('version'), $input);
            \App\Support\SetupEvidence68::storeFromRequest($r, $d, 4, $r->user());

            return to_route('setup68.show', [$d, in_array($r->integer('next'), [6, 7], true) ? 7 : 4])->with('status', 'Training Plan dates saved for setup confirmation.');
        }
        if ($step === 4) {
            $current = $draft->payload['rpl'] ?? [];
            $action = $r->input('action', 'save');
            if ($action === 'none') {
                $input = ['mode' => 'none'];
            } elseif ($action === 'record_rpl') {
                $input = $this->rplEntry($r, $draft);
            } elseif (in_array($action, ['batch_preview', 'batch_apply'], true)) {
                $v = $r->validate(['codes' => ['required', 'array', 'min:1', 'max:300'], 'codes.*' => ['required', 'string'], 'percent' => ['required', 'integer', 'between:0,100']]);
                if ($v['percent'] % 10 !== 0) {
                    Rpl68::fail('Choose a 10-percentage-point reduction.');
                }abort_if($draft->version !== $r->integer('version'), 409, 'Draft changed. Reload the KSB list.');
                $t = Setup::template($draft->payload);
                if (! $t) {
                    Rpl68::fail('Select a programme first.');
                }$codes = array_values(array_unique($v['codes']));
                if (array_diff($codes, array_column($t->template['ksbs'], 'code'))) {
                    Rpl68::fail('Select KSBs from this programme only.');
                }$batch = ['codes' => $codes, 'percent' => (int) $v['percent'], 'binding' => Rpl68::hash([$draft->version, $codes, (int) $v['percent'], $t->source_hash])];
                if ($action === 'batch_preview') {
                    $proposed = $current;
                    foreach ($codes as $code) {
                        $proposed['adjustments'][$code] = (int) $v['percent'];
                    }

return $this->page($r, $draft, 4, ['batch' => $batch, 'batch_calculation' => Rpl68::calculate($t->template, $proposed)]);
                }if ($r->input('binding') !== $batch['binding']) {
                    Rpl68::fail('Preview these KSB changes again.');
                }$input = [...$current, 'mode' => 'applies', 'remaining_confirmed' => false];
                foreach ($codes as $code) {
                    if ($v['percent'] === 0 || $v['percent'] === '0') {
                        unset($input['adjustments'][$code]);
                    } else {
                        $input['adjustments'][$code] = (int) $v['percent'];
                    }
                }
            } else {
                $input = [...$current, ...$input, 'remaining_confirmed' => $r->boolean('data.remaining_confirmed')];
            }
        }
        \App\Support\SetupEvidence68::validateFromRequest($r, $step);
        $d = Setup::save($r->user(), (int) $r->session()->get('auth_version'), $draft, $r->integer('version'), $step, $input);
        \App\Support\SetupEvidence68::storeFromRequest($r, $d, $step, $r->user());
        $d->refresh();
        $next = $r->integer('next') ?: $step;
        if ($step === 1 && Setup::matches($d->payload['details'] ?? [], $d->apprentice_id)) {
            $next = 1;
        }
        if (in_array($step, [3, 5], true) && $next > $step
            && collect(Setup::review($d)['issues'])->contains(fn ($issue) => $issue['step'] === $step)) {
            $next = $step;
        }
        $returnFilters = $step === 4 && $next === 4 ? $this->ksbFilters($r) : [];
        if ($step === 5 && $next === 5 && is_string($r->query('employer_search')) && filled($r->query('employer_search'))) {
            $returnFilters['employer_search'] = mb_substr($r->query('employer_search'), 0, 100);
        }

        $status = $next === 1 && $step === 1 ? 'Draft saved. Review any possible existing record before continuing.' : 'Draft saved.';
        if ($step === 4) {
            $status = 'Prior learning saved to this draft.';
            $stepReview = Setup::review($d);
            $calculation = $stepReview['calculation'];
            if ($calculation) {
                $label = $calculation['unresolved'] ? 'Provisional OTJ' : 'Planned OTJ';
                $status .= ' '.$label.' '.number_format($calculation['revised_hours'], 2).' hours.';
            }
            $stillNeeded = collect($stepReview['issues'])->where('step', 4)->pluck('message')->first();
            if ($stillNeeded) {
                $status .= ' Still needed to finish this step: '.$stillNeeded;
            }
        }

        return to_route('setup68.show', [$d, $next, ...$returnFilters])->with('status', $status);
    }

    public function downloadEvidence(Request $r, Draft $draft, string $field, string $fileId)
    {
        $this->allow($r);
        $entry = \App\Support\SetupEvidence68::findEntry($draft, $field, $fileId);
        abort_unless($entry && \App\Support\PrivateEvidence::exists($entry), 404);

        return \App\Support\PrivateEvidence::download($entry);
    }

    private function rplEntry(Request $request, Draft $draft): array
    {
        $data = $request->validate([
            'data.mode' => ['required', 'in:none,applies'],
        ])['data'];

        $template = Setup::template($draft->payload);
        if (! $template || $template->source_hash !== ($draft->payload['programme']['template_hash'] ?? null)) {
            Rpl68::fail('Select the current programme template in Step 3 before recording prior learning.');
        }

        if ($data['mode'] === 'none') {
            return ['mode' => 'none'];
        }

        $continuing = $request->integer('next') !== 4;
        $values = $request->validate([
            'data.assessment_ref' => [$continuing ? 'required' : 'nullable', 'string', 'max:1000'],
            'data.zero_reduction_reason' => ['nullable', 'string', 'max:2000'],
            'reductions' => ['nullable', 'array'],
            'reductions.*' => ['required', 'integer', 'between:0,100', 'multiple_of:10'],
        ]);
        $entered = $values['reductions'] ?? [];
        if (array_diff(array_keys($entered), array_column($template->template['ksbs'], 'code'))) {
            Rpl68::fail('Select KSBs from this programme only.');
        }
        $adjustments = array_replace($draft->payload['rpl']['adjustments'] ?? [], array_map('intval', $entered));
        $adjustments = array_filter($adjustments, fn ($percent) => $percent > 0);
        ksort($adjustments, SORT_NATURAL);

        $zeroReason = isset($values['data']['zero_reduction_reason']) ? trim((string) $values['data']['zero_reduction_reason']) : null;
        if ($zeroReason === '') {
            $zeroReason = null;
        }

        if ($continuing && $adjustments === [] && $zeroReason === null) {
            Rpl68::fail('Record at least one approved reduction, enter a reason for Assessed — 0% reduction, or choose No relevant prior learning.');
        }

        $assessment = $values['data']['assessment_ref'] ?? null;
        // WS-04: one normal save. Any complete, valid decision is confirmed whichever button is used;
        // an incomplete decision still saves as a draft and Step 4 lists what is missing.
        $complete = filled($assessment) && ($adjustments !== [] || $zeroReason !== null);

        return [
            'mode' => 'applies',
            'assessment_ref' => $assessment,
            'adjustments' => $adjustments,
            'remaining_confirmed' => $complete,
            ...($zeroReason !== null ? ['zero_reduction_reason' => $zeroReason] : []),
        ];
    }

    public function submit(Request $r, Draft $draft)
    {
        $this->allow($r);
        $r->validate(['version' => ['required', 'integer'], 'confirmed' => ['accepted']]);
        $d = Setup::submit($r->user(), (int) $r->session()->get('auth_version'), $draft, $r->integer('version'));

        return to_route('setup68.show', [$d, 7])->with('status', 'Setup ready. Confirm it from Step 7.');
    }

    public function confirm(Request $r, Draft $draft)
    {
        $this->allow($r);
        $datesOnly = $r->input('intent') === 'save_dates';
        $v = $r->validate([
            'intent' => ['nullable', 'in:save_dates,confirm'],
            'version' => ['required', 'integer'],
            'confirmed' => ['accepted'],
            'practical_end' => [$datesOnly ? 'required' : 'nullable', 'date_format:Y-m-d'],
            'programme_end' => [$datesOnly ? 'required' : 'nullable', 'date_format:Y-m-d', 'after:practical_end'],
            'override_reason' => ['nullable', 'string', 'max:1000'],
            'override_decision' => ['nullable', 'in:use_calculated,keep_override'],
        ]);
        $d = Setup::confirm(
            $r->user(),
            (int) $r->session()->get('auth_version'),
            $draft,
            (int) $v['version'],
            $v['practical_end'] ?? null,
            $v['programme_end'] ?? null,
            $datesOnly,
            $v['override_reason'] ?? null,
            $v['override_decision'] ?? null
        );

        return to_route('setup68.show', [$d, 7])->with('status', $datesOnly
            ? 'Planned dates saved to this draft.'
            : self::completionSummary($r->user(), $d));
    }

    /**
     * GTA final instructions: one authorised confirmation. Tell the preparer exactly what their confirmation
     * produced, and name anything (plan approval or task allocation) that a missing source still holds back.
     */
    private static function completionSummary(\App\Models\User $u, Draft $d): string
    {
        $a = $d->apprentice_id ? Apprentice::find($d->apprentice_id) : null;
        if (! $a) {
            return 'Setup complete.';
        }
        $approved = \App\Support\DeliveryPlan::approved($a);
        $tasks = \App\Models\LearningTask::where('apprentice_id', $a->id)->count();
        $taskText = $tasks > 0
            ? $tasks.' programme tasks allocated.'
            : 'No tasks were allocated yet: the programme task catalogue or its technical source check is missing. Resolve it on Curriculum source checks, then allocate tasks from the training workspace.';
        if ($approved) {
            $blocks = count($approved['blocks'] ?? []);
            $hours = $approved['details']['target_hours'] ?? null;

            return 'Setup complete. You confirmed the delivery plan ('.$blocks.' blocks'.($hours !== null ? ', '.$hours.' planned training hours' : '').'). No second approval is needed; optional quality sampling may follow. '.$taskText;
        }
        $plan = \App\Models\IndividualDeliveryPlan::where('apprentice_id', $a->id)->first();
        $status = $plan ? \App\Support\DeliveryPlan::approvalStatus($u, $a, $plan) : null;
        $blocker = $status['blocker'] ?? 'the delivery plan needs checking';

        return 'Setup complete, but the delivery plan is still a draft and was not confirmed: '.rtrim($blocker, '.').'. Open the delivery plan to resolve this and confirm it. '.$taskText;
    }

    public function reopen(Request $r, Draft $draft)
    {
        $this->allow($r);
        $v = $r->validate(['version' => ['required', 'integer'], 'reason' => ['required', 'string', 'max:1000'], 'step' => ['nullable', 'integer', 'in:4,5']]);
        $d = Setup::reopen($r->user(), (int) $r->session()->get('auth_version'), $draft, $v['version'], $v['reason']);

        return to_route('setup68.show', [$d, (int) ($v['step'] ?? 4)])->with('status', 'Setup reopened. Any current approved delivery plan remains in place until a revised draft is confirmed.');
    }

    public function resumeExisting(Request $request, Apprentice $apprentice)
    {
        $this->allow($request);
        $draft = Setup::resumeExisting($request->user(),(int) $request->session()->get('auth_version'),$apprentice);

        return to_route('setup68.show',$draft)->with('status', 'Continue setup using the details already saved for this apprentice.');
    }
}
