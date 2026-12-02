<?php

namespace App\Http\Controllers;

use App\Models\AlsSupportRecord;
use App\Models\Apprentice;
use App\Models\SupportPlan;
use App\Support\AlsClaimReadiness;
use App\Support\ApprenticeExperience;
use App\Support\RoutineSupport;
use App\Support\SupportAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AlsSupportController extends Controller
{
    public const STEPS = [
        'assessment' => 'Assessment and planned support',
        'agreement' => 'Apprentice agreement',
        'evidence' => 'Monthly evidence and decision',
        'review' => 'Support review',
    ];

    public const SHARING_OPTIONS = [
        'none' => 'Keep my plan private',
        'adjustments' => 'Share only my workplace adjustments',
        'workplace' => 'Share workplace adjustments and updates on how they are working',
        'full' => 'Share my full plan, including my support needs',
    ];

    public function show(Request $request, SupportPlan $plan): Response
    {
        $this->checkAccess($request, $plan);
        $request->validate([
            'step' => ['nullable', Rule::in(array_keys(self::STEPS))],
            'month' => ['nullable', 'date_format:Y-m'],
        ]);
        $record = AlsSupportRecord::find($plan->id);
        $details = $record?->details ?? [];
        $month = $request->input('month') ?? now()->format('Y-m');
        $evidence = $details['months'][$month]['evidence'] ?? [];

        return response()->view('support.als', [
            'plan' => $plan,
            'apprentice' => $plan->apprentice,
            'record' => $details,
            'version' => $record?->version ?? 0,
            'step' => $request->input('step') ?? 'assessment',
            'steps' => self::STEPS,
            'month' => $month,
            'evidence' => $evidence,
            'decision' => $details['months'][$month]['decision'] ?? null,
            'missing' => AlsClaimReadiness::missing($details, $evidence),
            'nextReview' => AlsClaimReadiness::nextReview($details),
            'canDecide' => SupportAccess::lead($request->user(), $plan->apprentice),
        ], 200, ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'same-origin']);
    }

    public function save(Request $request, SupportPlan $plan, string $operation): RedirectResponse
    {
        $this->checkAccess($request, $plan, true);
        if ($operation === 'decision') {
            abort_unless(SupportAccess::lead($request->user(), $plan->apprentice), 403);
        }
        $data = $request->validate(['version' => ['required', 'integer', 'min:0'], ...$this->rules($operation)]);

        DB::transaction(function () use ($request, $plan, $operation, $data): void {
            $apprentice = Apprentice::whereKey($plan->apprentice_id)->lockForUpdate()->firstOrFail();
            $locked = SupportPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
            $locked->setRelation('apprentice', $apprentice);
            $this->checkAccess($request, $locked, true);
            if ($operation === 'decision') {
                abort_unless(SupportAccess::lead($request->user(), $apprentice), 403);
            }

            $stored = AlsSupportRecord::find($locked->id) ?? new AlsSupportRecord([
                'support_plan_id' => $locked->id, 'version' => 0,
            ]);
            if ($stored->version !== (int) $data['version']) {
                throw ValidationException::withMessages(['version' => 'This ALS record changed. Reopen it before saving.']);
            }

            $record = $stored->details ?? [];
            $entry = [...Arr::except($data, ['version', 'month']), 'by' => $request->user()->id, 'recorded_at' => now()->toIso8601String()];

            match ($operation) {
                'assessment' => $this->saveAssessment($record, $entry, $apprentice),
                'send' => $this->sendAgreement($record, $entry, $apprentice),
                'evidence' => $this->saveEvidence($record, $data['month'], $entry),
                'decision' => $this->saveDecision($record, $data['month'], $entry, $apprentice),
                'review' => $this->saveReview($record, $entry),
            };

            $stored->details = $record;
            $stored->version++;
            $stored->save();

            DB::table('learning_events')->insert([
                'user_id' => $request->user()->id, 'apprentice_id' => $apprentice->id,
                'kind' => 'support', 'record_id' => $locked->id, 'event' => 'als_'.$operation.'_recorded',
                'created_at' => now(),
            ]);
        });

        return to_route('support.plan.als', [
            'plan' => $plan, 'step' => match ($operation) {
                'decision' => 'evidence',
                'send' => 'agreement',
                default => $operation,
            },
            'month' => $data['month'] ?? null,
        ])->with('status', match ($operation) {
            'decision' => 'Internal funding decision recorded.',
            'send' => 'The plan is ready to sign in the apprentice’s portal.',
            default => 'ALS record saved.',
        });
    }

    private function checkAccess(Request $request, SupportPlan $plan, bool $write = false): void
    {
        abort_unless(SupportAccess::team($request->user(), $plan->apprentice), 403);
        abort_if(RoutineSupport::is($plan), 404);
        if ($write && $plan->status === 'Closed') {
            throw ValidationException::withMessages(['version' => 'This support plan is closed. Its ALS record is read only.']);
        }
    }

    private function rules(string $operation): array
    {
        $text = ['required', 'string', 'max:4000'];
        $reference = ['required', 'string', 'max:500'];
        $pastDate = ['required', 'date_format:Y-m-d', 'before_or_equal:today'];
        return match ($operation) {
            'assessment' => [
                'assessed_on' => $pastDate, 'assessor' => $reference, 'assessment_results_held' => ['required', 'accepted'],
                'need' => $text, 'impact' => $text, 'adjustments' => $text, 'intended_outcome' => $text,
                'delivery_arrangement' => $reference, 'starts_on' => ['required', 'date_format:Y-m-d'],
                'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            ],
            'send' => [],
            'evidence' => [
                'month' => ['required', 'date_format:Y-m'], 'delivered_on' => $pastDate,
                'delivered_by' => $reference, 'delivery_reference' => $reference,
                'delivery_note' => $text, 'cost' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:999999'],
                'cost_reference' => ['nullable', 'string', 'max:500'],
            ],
            'decision' => [
                'month' => ['required', 'date_format:Y-m'],
                'outcome' => ['required', Rule::in(['ready', 'hold', 'no_claim'])],
                'reason' => $text,
                'rules_checked' => ['required_if:outcome,ready', 'accepted'],
            ],
            'review' => [
                'reviewed_on' => $pastDate, 'outcome' => ['required', Rule::in(['continue', 'adjust', 'stop'])],
                'impact' => $text, 'review_reference' => $reference,
            ],
        };
    }

    private function saveAssessment(array &$record, array $entry, Apprentice $apprentice): void
    {
        if ($entry['starts_on'] < $entry['assessed_on'] || ($apprentice->start_date && $entry['starts_on'] < $apprentice->start_date->toDateString())) {
            throw ValidationException::withMessages(['starts_on' => 'Support start must be on or after the assessment and apprenticeship start.']);
        }
        $entry['ends_on'] ??= null;
        $current = $record['assessment'] ?? null;
        $metadata = ['by', 'recorded_at', 'version', 'assessment_reference'];
        if ($current) {
            $current['ends_on'] ??= null;
            if (Arr::except($current, $metadata) == Arr::except($entry, $metadata)) {
                throw ValidationException::withMessages(['version' => 'These details already match the current ALS plan.']);
            }
            $record['previous_plans'][] = ['assessment' => $current, 'agreement' => $record['agreement'] ?? null];
        }

        $record['assessment'] = [...$entry, 'version' => ($current['version'] ?? 0) + 1];
        unset($record['agreement'], $record['agreement_request']);
    }

    private function sendAgreement(array &$record, array $entry, Apprentice $apprentice): void
    {
        $this->requireAssessment($record);
        $account = $apprentice->user_id ? \App\Models\User::find($apprentice->user_id) : null;
        if (!$account || !$account->active || $account->role !== 'apprentice' || ApprenticeExperience::profile($account)?->id !== $apprentice->id) {
            throw ValidationException::withMessages(['agreement' => 'Link one active apprentice account before sending the plan.']);
        }
        if (isset($record['agreement']) || (($record['agreement_request']['apprentice_user_id'] ?? null) === $account->id)) {
            throw ValidationException::withMessages(['agreement' => 'This version has already been signed or sent to this apprentice.']);
        }

        $record['agreement_request'] = [
            ...$entry, 'apprentice_user_id' => $account->id, 'assessment_version' => $record['assessment']['version'],
        ];
    }

    public function apprenticeAgreement(Request $request, SupportPlan $plan): Response
    {
        $this->checkApprentice($request, $plan);
        $record = AlsSupportRecord::findOrFail($plan->id)->details;
        $agreement = $record['agreement'] ?? null;
        $this->checkInvitation($request, $record);

        return response()->view('support.als-agreement', [
            'plan' => $plan, 'assessment' => $record['assessment'], 'agreement' => $agreement,
            'sharingOptions' => self::SHARING_OPTIONS,
        ], 200, ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'same-origin']);
    }

    public function sign(Request $request, SupportPlan $plan): RedirectResponse
    {
        $this->checkApprentice($request, $plan);
        $data = $request->validate([
            'assessment_version' => ['required', 'integer', 'min:1'],
            'signature' => ['required', 'string', 'max:255'],
            'confirmed' => ['required', 'accepted'],
            'sharing_limit' => ['required', Rule::in(array_keys(self::SHARING_OPTIONS))],
        ]);
        if (mb_strtolower(trim($data['signature'])) !== mb_strtolower(trim($request->user()->name))) {
            throw ValidationException::withMessages(['signature' => 'Enter your name as it appears on your portal account.']);
        }

        DB::transaction(function () use ($request, $plan, $data): void {
            Apprentice::whereKey($plan->apprentice_id)->lockForUpdate()->firstOrFail();
            $locked = SupportPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
            $this->checkApprentice($request, $locked);
            $stored = AlsSupportRecord::findOrFail($locked->id);
            $record = $stored->details;
            $this->checkInvitation($request, $record);
            if (isset($record['agreement']) || $record['assessment']['version'] !== (int) $data['assessment_version']) {
                throw ValidationException::withMessages(['signature' => 'This plan was updated or already signed. Open the current plan.']);
            }

            $record['agreement'] = [
                'assessment_version' => $record['assessment']['version'],
                'agreed_on' => today()->toDateString(), 'recorded_at' => now()->toIso8601String(),
                'by' => $request->user()->id, 'signature' => $data['signature'],
                'sharing_limit' => $data['sharing_limit'],
                'sharing_label' => self::SHARING_OPTIONS[$data['sharing_limit']],
            ];
            $stored->details = $record;
            $stored->version++;
            $stored->save();

            DB::table('learning_events')->insert([
                'user_id' => $request->user()->id, 'apprentice_id' => $locked->apprentice_id,
                'kind' => 'support', 'record_id' => $locked->id, 'event' => 'als_agreement_signed',
                'created_at' => now(),
            ]);
        });

        return to_route('experience.als-agreement', $plan)->with('status', 'Your signed agreement has been returned to GTA.');
    }

    private function checkApprentice(Request $request, SupportPlan $plan): void
    {
        abort_unless(ApprenticeExperience::profile($request->user())?->id === $plan->apprentice_id, 403);
        abort_if($plan->status === 'Closed' || RoutineSupport::is($plan), 404);
    }

    private function checkInvitation(Request $request, array $record): void
    {
        $invitation = $record['agreement_request'] ?? null;
        abort_unless(
            $invitation && $invitation['apprentice_user_id'] === $request->user()->id
                && $invitation['assessment_version'] === ($record['assessment']['version'] ?? null),
            404,
        );
    }

    private function saveEvidence(array &$record, string $month, array $entry): void
    {
        $this->requireAssessment($record);
        if (substr($entry['delivered_on'], 0, 7) !== $month) {
            throw ValidationException::withMessages(['delivered_on' => 'Choose a delivery date in the selected month.']);
        }
        if ((float) $entry['cost'] > 0 && !filled($entry['cost_reference'] ?? null)) {
            throw ValidationException::withMessages(['cost_reference' => 'Enter the reference for the cost incurred.']);
        }
        if (($record['months'][$month]['decision']['outcome'] ?? null) === 'ready') {
            throw ValidationException::withMessages(['month' => 'Ask an authorised colleague to put the decision on hold before changing the evidence.']);
        }
        if (isset($record['months'][$month]['evidence'])) {
            $record['months'][$month]['previous_evidence'][] = $record['months'][$month]['evidence'];
        }

        $record['months'][$month]['evidence'] = [...$entry, 'assessment_version' => $record['assessment']['version']];
    }

    private function saveDecision(array &$record, string $month, array $entry, Apprentice $apprentice): void
    {
        if ($month > now()->format('Y-m')) {
            throw ValidationException::withMessages(['month' => 'Record a decision for the current month or an earlier month.']);
        }

        $evidence = $record['months'][$month]['evidence'] ?? [];
        if ($entry['outcome'] === 'ready') {
            $missing = AlsClaimReadiness::missing($record, $evidence);
            if (!$apprentice->start_date) {
                $missing[] = 'Record the apprenticeship start date to identify the applicable funding rules.';
            }
            if ($missing) {
                throw ValidationException::withMessages(['outcome' => implode(' ', $missing)]);
            }
        }
        if (isset($record['months'][$month]['decision'])) {
            $record['months'][$month]['previous_decisions'][] = $record['months'][$month]['decision'];
        }

        $record['months'][$month]['decision'] = [
            ...$entry, 'apprenticeship_start' => $apprentice->start_date?->toDateString(),
            'assessment_version' => $evidence['assessment_version'] ?? ($record['assessment']['version'] ?? null),
            'agreement' => $record['agreement'] ?? null, 'evidence' => $evidence,
        ];
    }

    private function saveReview(array &$record, array $entry): void
    {
        $this->requireAssessment($record);
        $last = collect($record['reviews'] ?? [])->last();
        if (($last['assessment_version'] ?? null) === $record['assessment']['version'] && $last['outcome'] === 'stop') {
            throw ValidationException::withMessages(['outcome' => 'Funded support ended on this plan version. Record a new plan if support restarts.']);
        }

        $earliest = max($record['assessment']['starts_on'], $last['reviewed_on'] ?? '');
        if ($entry['reviewed_on'] < $earliest) {
            throw ValidationException::withMessages(['reviewed_on' => 'The review cannot precede the support start or the last review.']);
        }

        $record['reviews'][] = [...$entry, 'assessment_version' => $record['assessment']['version']];
    }

    private function requireAssessment(array $record): void
    {
        if (empty($record['assessment'])) {
            throw ValidationException::withMessages(['version' => 'Save the assessment and planned adjustments first.']);
        }
    }
}
