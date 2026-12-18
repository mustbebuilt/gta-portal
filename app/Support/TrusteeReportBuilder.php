<?php

namespace App\Support;

use App\Models\ManagementPack;
use App\Models\ManagementReportCommentary;
use Illuminate\Support\Facades\Schema;

final class TrusteeReportBuilder
{
    public const SUPPRESSION_THRESHOLD = 5;

    /**
     * Build a strictly condensed, privacy-safe Trustee summary directly from a frozen ManagementPack.
     */
    public static function fromPack(ManagementPack $pack): array
    {
        abort_unless(ReviewedImports::hash($pack->snapshot) === $pack->snapshot_hash, 409);

        $snapshot = $pack->snapshot;
        $people = $snapshot['apprentices'] ?? [];
        $summary = $snapshot['summary'] ?? [];
        $total = count($people);

        $targets = $snapshot['c1_targets'] ?? ReportTargetsService::all();

        $outcomes = [
            'Active' => 0,
            'Break in learning' => 0,
            'Completed' => 0,
            'Withdrawn' => 0,
            'Transferred' => 0,
            'Unknown' => 0,
        ];
        $programmes = [];
        $attAttended = 0;
        $attExpected = 0;
        $attUnmarked = 0;
        $onTimeReviews = 0;
        $eligibleReviews = 0;
        $knownReviews = 0;
        $unknownReviews = 0;
        $excludedReviews = 0;
        $tasksAwaiting = 0;
        $tasksOverdue = 0;
        $otjBehindCount = 0;

        $otjFlagPct = (float) ($targets['otj_behind_plan_flag']['target'] ?? 10.0);

        foreach ($people as $row) {
            $status = $row['outcome']['status'] ?? 'Unknown';
            if (! array_key_exists($status, $outcomes)) {
                $status = 'Unknown';
            }
            $outcomes[$status]++;

            $prog = $row['programme'] ?? 'Programme not recorded';
            $programmes[$prog] = ($programmes[$prog] ?? 0) + 1;

            $att = $row['attendance'] ?? [];
            $attAttended += (int) ($att['attended'] ?? 0);
            $attExpected += (int) ($att['expected'] ?? 0);
            $attUnmarked += (int) ($att['unmarked'] ?? 0);

            $tc = $row['task_counts'] ?? [];
            $tasksAwaiting += (int) ($tc['awaiting'] ?? 0);
            $tasksOverdue += (int) ($tc['overdue_marking'] ?? 0);

            $cycleStatus = $row['reviews']['cycle']['status'] ?? '';
            if ($status === 'Active') {
                $eligibleReviews++;
                if (! empty($row['reviews']['cycle']['next_due'])) {
                    $knownReviews++;
                    if ($cycleStatus !== 'Overdue tracked reference') {
                        $onTimeReviews++;
                    }
                } else {
                    $unknownReviews++;
                }
            } else {
                $excludedReviews++;
            }

            $otj = $row['otj'] ?? [];
            $dueHours = $otj['progressive_expected_hours'] ?? ($otj['planned_due_hours'] ?? null);
            $recHours = isset($otj['recorded_minutes']) ? round((float) $otj['recorded_minutes'] / 60, 2) : null;
            if ($dueHours !== null && $dueHours > 0 && $recHours !== null) {
                $shortfallPct = max(0.0, ($dueHours - $recHours) / $dueHours * 100);
                if ($shortfallPct >= $otjFlagPct) {
                    $otjBehindCount++;
                }
            }
        }

        $attendancePct = $attExpected > 0 && $attUnmarked === 0
            ? round(100 * $attAttended / $attExpected, 1)
            : null;
        $reviewsOnTimePct = ($eligibleReviews > 0 && $unknownReviews === 0 && $knownReviews > 0)
            ? round(100 * $onTimeReviews / $knownReviews, 1)
            : null;
        $marking7dPct = $tasksAwaiting > 0
            ? round(100 * max(0, $tasksAwaiting - $tasksOverdue) / $tasksAwaiting, 1)
            : 100.0;

        $strengths = [];
        $concerns = [];

        if ($attendancePct !== null && $attendancePct >= (float) ($targets['attendance_rate']['target'] ?? 90.0)) {
            $strengths[] = 'Aggregate attendance is '.number_format($attendancePct, 1).'%, meeting the '.$targets['attendance_rate']['target'].'% target.';
        } elseif ($attendancePct !== null) {
            $concerns[] = 'Aggregate attendance is '.number_format($attendancePct, 1).'% against the '.$targets['attendance_rate']['target'].'% target.';
        } elseif ($attUnmarked > 0) {
            $concerns[] = $attUnmarked.' expected apprentice-session record(s) remain unmarked, preventing a final attendance percentage.';
        } else {
            $concerns[] = 'No scheduled attendance sessions were recorded in this snapshot.';
        }

        if ($tasksOverdue > 0) {
            $concerns[] = $tasksOverdue.' of '.$tasksAwaiting.' awaiting marking submission(s) are overdue beyond 7 calendar days.';
        } elseif ($tasksAwaiting === 0) {
            $strengths[] = 'Zero submitted tasks awaiting tutor marking.';
        } else {
            $strengths[] = 'All '.$tasksAwaiting.' submitted tasks awaiting marking are within 7 calendar days.';
        }

        if ($otjBehindCount > 0) {
            $concerns[] = $otjBehindCount.' apprentice record(s) show OTJ hours '.$otjFlagPct.'% or more behind the approved plan reference.';
        } elseif ($total > 0) {
            $strengths[] = 'No apprentices are flagged '.number_format($otjFlagPct, 0).'%+ behind their approved OTJ plan.';
        }

        $commentaries = [];
        if (Schema::hasTable('management_report_commentaries')) {
            $rows = ManagementReportCommentary::with('owner:id,name')
                ->where('management_pack_id', $pack->id)
                ->orderBy('area_key')
                ->get();
            foreach ($rows as $comment) {
                $commentaries[] = [
                    'area_key' => $comment->area_key,
                    'reason_for_change' => $comment->reason_for_change,
                    'action_text' => $comment->action_text,
                    'owner_name' => $comment->owner?->name ?? 'Assigned staff owner',
                    'expected_improvement_date' => $comment->expected_improvement_date?->toDateString(),
                ];
            }
        }

        return [
            'pack_id' => $pack->id,
            'title' => $pack->title,
            'captured_at' => $snapshot['captured_at'] ?? $pack->created_at?->toIso8601String(),
            'snapshot_hash' => $pack->snapshot_hash,
            'suppression_threshold' => self::SUPPRESSION_THRESHOLD,
            'privacy_notice' => 'Condensed Trustee report generated strictly from the immutable frozen Management Pack. Individual names, references, private support notes, and small groups (< '.self::SUPPRESSION_THRESHOLD.', including secondary suppression to prevent deduction) are excluded.',
            'headline' => [
                'apprentices_total' => $total,
                'attendance_percent' => $attendancePct,
                'attendance_display' => $attendancePct !== null
                    ? number_format($attendancePct, 1).'%'
                    : ($attUnmarked > 0 ? 'Withheld ('.$attUnmarked.' unmarked)' : 'No scheduled sessions'),
                'attendance_eval' => ReportTargetsService::evaluate('attendance_rate', $attendancePct, $targets),
                'awaiting_marking' => $tasksAwaiting,
                'overdue_marking' => $tasksOverdue,
                'marking_within_7d_percent' => $marking7dPct,
                'marking_eval' => ReportTargetsService::evaluate('marking_within_7_days', $marking7dPct, $targets),
                'reviews_on_time_percent' => $reviewsOnTimePct,
                'reviews_eligible' => $eligibleReviews,
                'reviews_known' => $knownReviews,
                'reviews_unknown' => $unknownReviews,
                'reviews_excluded' => $excludedReviews,
                'reviews_eval' => ReportTargetsService::evaluate('reviews_on_time', $reviewsOnTimePct, $targets),
                'otj_behind_count' => $otjBehindCount,
                'records_with_checks' => (int) ($summary['records_with_checks'] ?? 0),
                'counts_only_note' => 'Outcome counts are frozen point-in-time counts; no unverified historical achievement trend is inferred.',
            ],
            'targets' => $targets,
            'outcome_breakdown' => self::suppressBreakdown($outcomes, self::SUPPRESSION_THRESHOLD),
            'programme_breakdown' => self::suppressBreakdown($programmes, self::SUPPRESSION_THRESHOLD),
            'strengths' => $strengths,
            'concerns' => $concerns,
            'actions' => $commentaries,
        ];
    }

    /**
     * Suppress counts 1..($threshold-1) AND apply secondary suppression so suppressed counts cannot be deduced by subtraction.
     *
     * @param  array<string, int>  $counts
     * @return array{total:int, suppressed_any:bool, secondary_applied:bool, rows:array<int, array<string, mixed>>}
     */
    public static function suppressBreakdown(array $counts, int $threshold = self::SUPPRESSION_THRESHOLD): array
    {
        $total = array_sum($counts);
        $rows = [];
        $primaryKeys = [];
        $nonZeroSafe = [];

        foreach ($counts as $label => $count) {
            if ($count > 0 && $count < $threshold) {
                $primaryKeys[] = (string) $label;
            } elseif ($count >= $threshold) {
                $nonZeroSafe[(string) $label] = $count;
            }
        }

        // If the overall table total is itself below threshold, suppress all non-zero breakdowns.
        $suppressAllNonZero = $total > 0 && $total < $threshold;

        // Complementary (secondary) suppression: if exactly ONE category was suppressed,
        // subtracting all remaining visible categories from the total would expose it!
        $secondaryKey = null;
        if (! $suppressAllNonZero && count($primaryKeys) === 1 && count($nonZeroSafe) > 0) {
            asort($nonZeroSafe);
            $secondaryKey = (string) array_key_first($nonZeroSafe);
        }

        foreach ($counts as $label => $count) {
            $key = (string) $label;
            $isPrimary = ($count > 0 && $count < $threshold) || ($suppressAllNonZero && $count > 0);
            $isSecondary = ($secondaryKey !== null && $key === $secondaryKey);
            $isSuppressed = $isPrimary || $isSecondary;

            $rows[] = [
                'label' => $key,
                'count' => $isSuppressed ? null : $count,
                'display' => $isPrimary
                    ? '< '.$threshold.' (suppressed)'
                    : ($isSecondary ? 'Suppressed (prevents small-group deduction)' : (string) $count),
                'percent_display' => ($isSuppressed || $suppressAllNonZero || $total === 0)
                    ? '—'
                    : number_format(100 * $count / $total, 1).'%',
                'suppressed' => $isSuppressed,
                'suppression_reason' => $isPrimary ? 'primary_small_group' : ($isSecondary ? 'secondary_complementary' : null),
            ];
        }

        return [
            'total' => $total,
            'total_display' => $suppressAllNonZero ? '< '.$threshold.' (suppressed)' : (string) $total,
            'suppressed_any' => count($primaryKeys) > 0 || $secondaryKey !== null || $suppressAllNonZero,
            'secondary_applied' => $secondaryKey !== null,
            'rows' => $rows,
        ];
    }
}
