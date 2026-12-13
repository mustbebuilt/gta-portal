<?php

namespace App\Support;

use App\Models\RolReviewAction;
use App\Models\RolScore;
use App\Models\SupportConcern;
use App\Models\SupportMarkerSchedule71;
use Illuminate\Validation\ValidationException;

final class SupportReviewLimits
{
    public const IMPACT_RATINGS = [
        'effective' => 'Effective',
        'improving' => 'Improving',
        'limited_impact' => 'Limited impact',
        'no_improvement' => 'No improvement',
        'too_early' => 'Too early to assess',
    ];

    public const INTERVAL_ORDER = [
        'weekly',
        'fortnightly',
        'monthly',
        'three_monthly',
        'six_monthly',
    ];

    public static function maxReviewDate(string $anchorDate): string
    {
        return SupportRegister71::addInterval($anchorDate, 'six_monthly');
    }

    public static function assertWithinSixMonths(
        string $anchorDate,
        string $proposedNextDate,
        string $field = 'next_review'
    ): void {
        if ($proposedNextDate < $anchorDate) {
            throw ValidationException::withMessages([
                $field => 'Next review date cannot precede the recorded review date ('.$anchorDate.').',
            ]);
        }

        $maxDate = self::maxReviewDate($anchorDate);
        if ($proposedNextDate > $maxDate) {
            throw ValidationException::withMessages([
                $field => 'Follow-up reviews cannot be scheduled more than six months after '.$anchorDate.' (maximum '.$maxDate.').',
            ]);
        }
    }

    /**
     * @return array<string, string>
     */
    public static function suggestedDates(string $anchorDate): array
    {
        $out = [];
        foreach (array_keys(SupportRegister71::INTERVALS) as $key) {
            $out[$key] = SupportRegister71::addInterval($anchorDate, $key);
        }

        return $out;
    }

    public static function nextLessFrequentInterval(?string $current): string
    {
        $current ??= 'monthly';
        $idx = array_search($current, self::INTERVAL_ORDER, true);
        if ($idx === false) {
            return 'three_monthly';
        }

        return self::INTERVAL_ORDER[min(count(self::INTERVAL_ORDER) - 1, $idx + 1)];
    }

    /**
     * Derive non-automatic escalation flags and improvement/step-down prompts from open case state.
     *
     * @param  iterable<int, mixed>  $concerns
     * @param  \Illuminate\Support\Collection<int, SupportMarkerSchedule71>  $schedules
     * @param  iterable<int, mixed>  $actions
     * @param  iterable<int, mixed>  $meetingEntries
     * @return array{escalated:bool, escalation_reason:?string, improvement_prompt:?array<string,string>, latest_impact:?string}
     */
    public static function caseGuidance(
        iterable $concerns,
        $schedules,
        iterable $actions,
        ?RolScore $latestRol,
        ?RolReviewAction $openRolAction,
        string $today,
        iterable $meetingEntries = []
    ): array {
        $openConcerns = collect($concerns)->filter(fn ($c) => $c->status !== 'Closed')->values();
        $overdueReasons = [];
        $currentIntervals = [];
        $escalatedEvent = false;

        foreach ($openConcerns as $concern) {
            $sched = $schedules->get($concern->id);
            if ($sched?->interval_key) {
                $currentIntervals[] = $sched->interval_key;
            }
            $due = $sched?->next_due_date?->toDateString() ?? $concern->next_review?->toDateString();
            if ($due !== null && $due < $today) {
                $overdueReasons[] = ($concern->code ?? 'Concern #'.$concern->id).' review overdue since '.$due;
            }
            if (collect($concern->history ?? [])->contains(fn ($h) => ($h['event'] ?? null) === 'escalated')) {
                $escalatedEvent = true;
            }
        }

        $latestImpact = null;
        $latestImpactAt = '';
        $overdueActions = 0;

        foreach ($actions as $action) {
            $details = is_array($action->details ?? null) ? $action->details : [];
            $impact = $details['impact_rating'] ?? null;
            $impactAt = (string) ($details['impact_assessed_at'] ?? ($action->completed_at?->toIso8601String() ?? ''));
            if (is_string($impact) && isset(self::IMPACT_RATINGS[$impact]) && $impactAt >= $latestImpactAt) {
                $latestImpact = $impact;
                $latestImpactAt = $impactAt;
            }
            if (($action->state ?? 'Open') === 'Open' && $action->due_date && $action->due_date->toDateString() < $today) {
                $overdueActions++;
            }
        }

        foreach ($meetingEntries as $entry) {
            $impact = $entry->impact_rating ?? null;
            $at = $entry->meeting_date?->toDateString().'T'.str_pad((string) $entry->id, 10, '0', STR_PAD_LEFT);
            if (is_string($impact) && isset(self::IMPACT_RATINGS[$impact]) && $at >= $latestImpactAt) {
                $latestImpact = $impact;
                $latestImpactAt = $at;
            }
        }

        if ($overdueActions > 0) {
            $overdueReasons[] = $overdueActions.' open action(s) overdue';
        }
        if (in_array($latestImpact, ['limited_impact', 'no_improvement'], true) && ($openConcerns->isNotEmpty() || $openRolAction !== null)) {
            $overdueReasons[] = 'Latest impact rating is "'.self::IMPACT_RATINGS[$latestImpact].'" with case still open';
        }
        if ($escalatedEvent && $openConcerns->isNotEmpty()) {
            $overdueReasons[] = 'Case flagged for lead escalation review';
        }

        $escalated = $overdueReasons !== [];
        $escalationReason = $escalated ? implode('; ', $overdueReasons) : null;

        $improvementPrompt = null;
        $rolFellBelowThreshold = $openRolAction !== null
            && $latestRol !== null
            && $latestRol->assessed
            && $latestRol->score !== null
            && $latestRol->score < 30;

        if (! $escalated && ($openConcerns->isNotEmpty() || $openRolAction !== null)) {
            if (in_array($latestImpact, ['effective', 'improving'], true) || $rolFellBelowThreshold) {
                $currentInterval = $currentIntervals[0] ?? 'monthly';
                $suggested = self::nextLessFrequentInterval($currentInterval);
                $suggestedLabel = SupportRegister71::INTERVALS[$suggested] ?? ucfirst($suggested);
                $improvementPrompt = [
                    'suggested_interval' => $suggested,
                    'suggested_label' => $suggestedLabel,
                    'message' => $rolFellBelowThreshold
                        ? 'Observed Risk of Leaving score moved below 30%. Consider reducing review frequency (e.g. '.$suggestedLabel.'), recording a positive outcome, or closing with authorised approval.'
                        : 'Observed impact shows '.self::IMPACT_RATINGS[$latestImpact].'. Consider reducing review frequency (e.g. '.$suggestedLabel.'), recording a positive outcome, or closing with authorised approval.',
                ];
            }
        }

        return [
            'escalated' => $escalated,
            'escalation_reason' => $escalationReason,
            'improvement_prompt' => $improvementPrompt,
            'latest_impact' => $latestImpact,
        ];
    }
}
