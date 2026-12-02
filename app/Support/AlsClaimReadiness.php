<?php

namespace App\Support;

use Carbon\CarbonImmutable;

final class AlsClaimReadiness
{
    public static function missing(array $record, array $month): array
    {
        $plan = $record['assessment'] ?? [];
        $agreement = $record['agreement'] ?? [];
        $missing = [];

        if (!$plan) {
            $missing[] = 'Save the assessment and planned adjustments.';
        }
        if (!$agreement || ($agreement['assessment_version'] ?? null) !== ($plan['version'] ?? null)) {
            $missing[] = 'Record dated apprentice agreement to the current assessment and adjustments.';
        }
        if (!$month || ($month['assessment_version'] ?? null) !== ($plan['version'] ?? null)) {
            $missing[] = 'Record this month’s delivery and cost against the current plan.';
        } elseif ($month['delivered_on'] < $plan['starts_on'] || (($plan['ends_on'] ?? null) && $month['delivered_on'] > $plan['ends_on'])) {
            $missing[] = 'The recorded delivery date is outside the planned support dates.';
        }

        if ($month && (float) $month['cost'] <= 0) {
            $missing[] = 'Record a cost incurred for the adjustment delivered.';
        }

        if ($plan && $month && !self::coveredByReview($record, $month['delivered_on'])) {
            $missing[] = 'Check continuing need and the review dates for this delivery month.';
        }

        return $missing;
    }

    public static function nextReview(array $record): ?string
    {
        $plan = $record['assessment'] ?? null;
        if (!$plan) {
            return null;
        }

        $last = collect(self::currentReviews($record))->last();
        if (($last['outcome'] ?? null) === 'stop') {
            return null;
        }

        return CarbonImmutable::parse($last['reviewed_on'] ?? $plan['starts_on'])->addMonthsNoOverflow(3)->toDateString();
    }

    private static function coveredByReview(array $record, string $deliveredOn): bool
    {
        $due = CarbonImmutable::parse($record['assessment']['starts_on'])->addMonthsNoOverflow(3)->toDateString();
        $ongoing = true;

        foreach (self::currentReviews($record) as $review) {
            if ($review['reviewed_on'] > $deliveredOn) {
                break;
            }
            if ($review['reviewed_on'] > $due) {
                return false;
            }
            $ongoing = $review['outcome'] === 'continue';
            $due = CarbonImmutable::parse($review['reviewed_on'])->addMonthsNoOverflow(3)->toDateString();
        }

        return $ongoing && $deliveredOn <= $due;
    }

    private static function currentReviews(array $record): array
    {
        return array_values(array_filter($record['reviews'] ?? [], fn (array $review) =>
            $review['assessment_version'] === $record['assessment']['version']));
    }
}
