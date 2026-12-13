<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\ProgrammeOutcome;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ProgrammeCloseDown
{
    public const GRADES = ['Pass', 'Merit', 'Distinction'];

    public static function usesSteps(Apprentice $person, array $context): bool
    {
        return isset($context['close_down']) || ($person->programme_id && empty($context['epa_attempts']) && empty($context['epa_closure']));
    }

    public static function mayOpen(User $user, Apprentice $person): bool
    {
        return ! AccountLifecycle::blocked($user)
            && (LearningAccess::manager($user) || ($person->programme_id && LearningAccess::tutor($user, $person)));
    }

    public static function stage(array $context): string
    {
        $flow = $context['close_down'] ?? [];
        return match (true) {
            ! empty($context['epa_closure']['archived_at']) => 'archived',
            isset($context['epa_closure']) => 'closed',
            isset($flow['achievement']) => 'close',
            isset($flow['completion']) => 'achievement',
            isset($flow['final_result']) => 'completion',
            isset($flow['booking']) => 'result',
            isset($flow['gateway']) => 'book',
            default => 'gateway',
        };
    }

    public static function gatewayReferences(Apprentice $person): array
    {
        $programme = $person->programmeRecord;
        return match ($programme ? $programme->standard_code.':'.$programme->version : null) {
            'ST0499:1.3' => [
                'portfolio' => 'Portfolio of evidence',
                'f_gas' => 'Level 3 F-Gas or recognised equivalent',
                'safe_isolation' => 'Level 2 safe isolation of electric and hybrid vehicles',
            ],
            'ST0068:1.5' => ['readiness_meeting' => 'Formal readiness meeting record'],
            'ST0403:1.3' => [
                'portfolio' => 'Portfolio of body repair evidence',
                'readiness_meeting' => 'Formal Gateway readiness declaration',
            ],
            'ST0448:1.2' => [
                'portfolio' => 'Portfolio of vehicle refinishing evidence',
                'readiness_meeting' => 'Formal Gateway readiness declaration',
            ],
            default => [],
        };
    }

    public static function funding(Apprentice $person): array
    {
        $start = $person->start_date?->toDateString();
        return match (true) {
            $start && $start >= '2026-08-01' && $start <= '2027-07-31' => ['2026 to 2027', 'https://www.gov.uk/government/publications/apprenticeship-funding-rules-and-assessment-plan-guidance-2026-to-2027'],
            $start && $start >= '2025-08-01' && $start <= '2026-07-31' => ['2025 to 2026', 'https://www.gov.uk/government/publications/apprenticeship-funding-rules-2025-to-2026'],
            default => ['Check the applicable rules for the recorded start date', 'https://www.gov.uk/guidance/apprenticeship-funding-rules'],
        };
    }

    public static function completionReferences(bool $achieved): array
    {
        return [
            'certificate' => $achieved ? 'EPAO evidence that the certificate was claimed' : 'EPAO evidence of the final outcome and that no further assessment is planned',
            'employment' => 'Employer and provider evidence covering employment through assessment',
            'agreement' => 'EPAO agreement and payment evidence, where applicable',
            'qualifications' => 'Mandatory qualification certificates, where applicable',
            'audit_index' => 'Evidence-pack index for all other applicable funding checks',
        ];
    }

    public static function apply(Request $request, Apprentice $person): string
    {
        $step = $request->validate(['step' => ['required', Rule::in(['gateway', 'book', 'result', 'completion', 'achievement', 'close', 'archive'])]])['step'];
        $adminOnly = in_array($step, ['completion', 'achievement', 'close', 'archive'], true);
        $stored = null;
        try {
            return DB::transaction(function () use ($request, $person, $step, $adminOnly, &$stored): string {
                $person = Apprentice::whereKey($person->id)->lockForUpdate()->firstOrFail();
                $user = $request->user();
                abort_unless(self::mayOpen($user, $person) && (! $adminOnly || LearningAccess::manager($user)), 403);
                $row = ProgrammeOutcome::where('apprentice_id', $person->id)->lockForUpdate()->first();
                $before = $row?->context ?? [];
                abort_unless(self::usesSteps($person, $before), 404);
                $context = $before;
                $flow = $context['close_down'] ?? [];
                $stage = self::stage($context);
                $version = $request->validate(['version' => ['required', 'integer', 'min:0']])['version'];
                self::require((int) $version === ($row?->version ?? 0), 'version', 'This record changed. Reload it before saving.');
                self::require(! in_array($context['status'] ?? null, ['Withdrawn', 'Transferred', 'Break in learning'], true)
                    && (($context['status'] ?? null) !== 'Completed' || $stage === 'closed'), 'step', 'This programme cannot use this close-down step.');
                $expected = $step === 'archive' ? 'closed' : $step;
                $reconfirm = $step === 'gateway' && $stage === 'book' && ! isset($flow['first_booking_at']);
                $reviewAgain = $step === 'completion' && in_array($stage, ['achievement', 'close'], true)
                    && $flow['completion']['start_date'] !== $person->start_date?->toDateString();
                self::require($stage === $expected || $reconfirm || $reviewAgain, 'step', 'This step is no longer available. Open the current action.');
                $stamp = ['by' => $user->id, 'at' => now()->toIso8601String()];
                $pass = in_array($flow['final_result']['result'] ?? null, self::GRADES, true);

                switch ($step) {
                    case 'gateway':
                        $position = GatewayReadiness::position($person);
                        self::require($position['current'] && $position['all_met'], 'gateway', 'Resolve the current approved Gateway preparation checks first.');
                        $labels = self::gatewayReferences($person);
                        $data = $request->validate([
                            'confirmed' => ['accepted'],
                            'reference' => ['required', 'string', 'max:500'],
                            ...self::referenceRules($labels),
                        ]);
                        $plan = $position['plan'];
                        $flow['gateway'] = $stamp + [
                            'confirmed_on' => today()->toDateString(),
                            'reference' => $data['reference'],
                            'evidence' => $data['evidence'] ?? [],
                            'plan_id' => $plan->id,
                            'plan_created_by' => $plan->created_by,
                            'plan_approved_by' => $plan->approved_by,
                            'plan_approved_at' => $plan->approved_at?->toIso8601String(),
                            'source' => $plan->source_reference,
                            'binding' => GatewayReadiness::binding($person, $plan),
                            'checks' => array_map(fn ($check) => [
                                'criterion' => $check['criterion'],
                                'evidence_reference' => $check['evidence_reference'],
                            ], $position['rows']),
                        ];
                        break;
                    case 'book':
                        $data = $request->validate([
                            'centre' => ['required', Rule::in(['Doncaster', 'Sheffield'])],
                            'assessment_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
                            'organisation' => ['required', 'string', 'max:180'],
                            'reference' => ['required', 'string', 'max:500'],
                            'confirmed' => ['accepted'],
                        ]);
                        if (! isset($flow['first_booking_at'])) {
                            $position = GatewayReadiness::position($person);
                            self::require($position['current'] && $position['all_met']
                                && hash_equals($flow['gateway']['binding'], GatewayReadiness::binding($person, $position['plan'])), 'gateway',
                                'The Gateway evidence changed after confirmation. Recheck the preparation evidence and confirm Gateway again.');
                        } else {
                            $previous = last($context['epa_attempts'] ?? []);
                            self::require($data['assessment_date'] >= ($previous['received_date'] ?? ''), 'assessment_date', 'Book the next assessment on or after receipt of the previous result.');
                        }
                        unset($data['confirmed']);
                        $flow['booking'] = $stamp + $data;
                        $flow['first_booking_at'] ??= $stamp['at'];
                        break;
                    case 'result':
                        $data = $request->validate([
                            'result' => ['required', Rule::in([...self::GRADES, 'Further assessment needed', 'Not achieved'])],
                            'assessment_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$flow['gateway']['confirmed_on'], 'before_or_equal:today'],
                            'received_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:assessment_date', 'before_or_equal:today'],
                            'reference' => ['required', 'string', 'max:500'],
                        ]);
                        $attempts = $context['epa_attempts'] ?? [];
                        $previous = last($attempts);
                        self::require($data['assessment_date'] >= ($previous['received_date'] ?? ''), 'assessment_date', 'The next assessment must be on or after receipt of the previous result.');
                        $result = $data + $stamp + ['number' => count($attempts) + 1, 'booking' => $flow['booking']];
                        $context['epa_attempts'] = [...$attempts, $result];
                        unset($flow['booking']);
                        if ($data['result'] !== 'Further assessment needed') {
                            $flow['final_result'] = $result;
                        }
                        break;
                    case 'completion':
                        $labels = self::completionReferences($pass);
                        $data = $request->validate([
                            'confirmed' => ['accepted'],
                            'rules_reference' => ['required', 'string', 'max:500'],
                            'completion_pack' => ['required', 'file', 'mimes:pdf', 'extensions:pdf', 'max:15360'],
                            ...self::referenceRules($labels),
                        ]);
                        self::require((bool) $person->start_date, 'rules_reference', 'Record the programme start date before checking the applicable funding rules.');
                        $file = $data['completion_pack'];
                        self::require((bool) preg_match('/^%PDF-[0-9]\.[0-9]/', file_get_contents($file->getRealPath(), false, null, 0, 8) ?: ''), 'completion_pack', 'Upload the completion evidence as a PDF.');
                        try {
                            $stored = PrivateEvidence::store($file, 'completion-packs', $user->id);
                        } catch (\RuntimeException $error) {
                            report($error);
                            throw ValidationException::withMessages(['completion_pack' => 'The completion pack could not be saved. Please try again.']);
                        }
                        $flow['completion'] = $stamp + [
                            'completion_pack' => $stored,
                            'rules_reference' => $data['rules_reference'],
                            'funding' => self::funding($person),
                            'start_date' => $person->start_date->toDateString(),
                            'evidence' => $data['evidence'],
                        ];
                        unset($flow['achievement']);
                        if (! $pass) {
                            $flow['achievement'] = $stamp + ['date' => null];
                        }
                        break;
                    case 'achievement':
                        $data = $request->validate([
                            'achievement_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$flow['final_result']['assessment_date'], 'before_or_equal:'.$flow['final_result']['received_date']],
                        ]);
                        $flow['achievement'] = $stamp + ['date' => $data['achievement_date']];
                        break;
                    case 'close':
                        $data = $request->validate([
                            'confirmed' => ['accepted'],
                            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.($person->start_date?->toDateString() ?? today()->toDateString()), 'before_or_equal:'.($flow['achievement']['date'] ?? $flow['final_result']['received_date'])],
                            'exit_employment' => ['required', Rule::in(RetentionAnalysis::EXIT_EMPLOYMENT)],
                        ]);
                        self::require($flow['completion']['start_date'] === $person->start_date?->toDateString(), 'end_date', 'The programme start date changed. Review the Completion evidence against the current rules.');
                        self::require(! filled($context['destinationDate'] ?? null) || $context['destinationDate'] >= $data['end_date'], 'end_date', 'Check the recorded destination date before closing.');
                        self::require(PrivateEvidence::matchesHash($flow['completion']['completion_pack']), 'completion_pack', 'The stored completion pack is unavailable or has changed.');
                        $context = array_replace($context, [
                            'status' => 'Completed',
                            'achievement' => $pass ? 'Achieved' : 'Not achieved',
                            'endDate' => $data['end_date'],
                            'achievementDate' => $flow['achievement']['date'],
                            'exitEmployment' => $data['exit_employment'],
                            'sourceRef' => 'Completion pack · '.$flow['completion']['completion_pack']['name'],
                            'reason' => 'Not established',
                            'reasonBasis' => 'Not confirmed',
                            'epa_closure' => [
                                'grade' => $flow['final_result']['result'],
                                'attempt' => $flow['final_result']['number'],
                                'closed_at' => $stamp['at'],
                                'closed_by' => $stamp['by'],
                                'completion_pack' => $flow['completion']['completion_pack'],
                            ],
                        ]);
                        break;
                    case 'archive':
                        $request->validate(['confirmed' => ['accepted']]);
                        self::require(PrivateEvidence::matchesHash($context['epa_closure']['completion_pack']), 'completion_pack', 'The stored completion pack is unavailable or has changed.');
                        $context['epa_closure']['archived_at'] = $stamp['at'];
                        $context['epa_closure']['archived_by'] = $stamp['by'];
                        break;
                }

                $context['close_down'] = $flow;
                $row ??= new ProgrammeOutcome(['apprentice_id' => $person->id]);
                $row->context = $context;
                $row->history = [...($row->history ?? []), ['before' => $before, ...$stamp]];
                if ($row->exists) {
                    $row->version++;
                }
                $row->save();
                DB::table('learning_events')->insert([
                    'user_id' => $user->id, 'apprentice_id' => $person->id, 'kind' => 'outcome_context',
                    'record_id' => $row->id, 'event' => 'close_down_'.$step, 'created_at' => now(),
                ]);
                if ($step === 'close') {
                    DestinationMilestones::sync($person);
                    CareersPrompts::recordCompletionPrompt($person, $user);
                }
                return match ($step) {
                    'gateway' => 'Final Gateway confirmed.',
                    'book' => 'EPA booking recorded.',
                    'result' => 'EPA result saved.',
                    'completion' => 'Completion evidence saved.',
                    'achievement' => 'Achievement date recorded.',
                    'close' => 'Closed – awaiting archive.',
                    'archive' => 'Programme archived.',
                };
            });
        } catch (\Throwable $error) {
            if ($stored !== null) {
                rescue(fn () => PrivateEvidence::delete($stored));
            }
            throw $error;
        }
    }

    private static function referenceRules(array $labels): array
    {
        return collect($labels)->mapWithKeys(fn ($label, $key) => ['evidence.'.$key => ['required', 'string', 'max:500']])->all();
    }

    private static function require(bool $condition, string $key, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages([$key => $message]);
        }
    }
}
