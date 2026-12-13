<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\SupportConcern;
use App\Models\SupportMarkerSchedule71;
use App\Models\SupportSharedAction71;
use App\Models\SupportWeeklyMeetingEntry;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

final class SupportCaseHistoryService
{
    /**
     * Build ordered referral-to-closure chronology filtered by viewer permissions,
     * never disclosing confidential Support narratives or safeguarding details across boundaries.
     *
     * @return list<array<string, mixed>>
     */
    public static function chronology(Apprentice $apprentice, User $viewer, ?string $registerArea = null): array
    {
        $canSupport = SupportAccess::hasSupport($viewer, $apprentice);
        $canRetention = SupportAccess::hasRetention($viewer, $apprentice);
        $isTeam = $registerArea === SupportRegisterArea::RETENTION ? $canRetention : ($canSupport || $canRetention);

        $events = [];

        $concerns = SupportConcern::where('apprentice_id', $apprentice->id)
            ->when(! $isTeam, fn ($q) => $q->where('raised_by', $viewer->id))
            ->orderBy('id')
            ->get();

        $schedules = $isTeam
            ? SupportMarkerSchedule71::where('apprentice_id', $apprentice->id)->get()->keyBy('support_concern_id')
            : collect();

        foreach ($concerns as $c) {
            $area = $c->code ? SupportRegisterArea::forConcern($c, $schedules->get($c->id)) : SupportRegisterArea::SUPPORT;
            if ($isTeam && $registerArea !== null && $area !== $registerArea) {
                continue;
            }
            if ($isTeam && $area === SupportRegisterArea::SUPPORT && ! $canSupport) {
                continue;
            }
            if ($isTeam && $area === SupportRegisterArea::RETENTION && ! $canRetention) {
                continue;
            }

            $events[] = [
                'at' => $c->created_at?->toIso8601String() ?? '',
                'kind' => 'Referral / concern raised',
                'actor_id' => $c->raised_by,
                'summary' => $isTeam
                    ? 'Concern #'.$c->id.($c->code ? ' ('.$c->code.')' : ' (awaiting classification)')
                    : 'Submitted referral #'.$c->id.' (status: '.$c->status.')',
            ];

            if (! $isTeam) {
                if ($c->acknowledged_at) {
                    $events[] = [
                        'at' => $c->acknowledged_at->toIso8601String(),
                        'kind' => 'Permitted status update',
                        'actor_id' => $c->acknowledged_by,
                        'summary' => $c->referrer_status_note ?: 'Accepted by Support & Retention team for review.',
                    ];
                }
                if ($c->closed_at) {
                    $events[] = [
                        'at' => $c->closed_at->toIso8601String(),
                        'kind' => 'Permitted outcome',
                        'actor_id' => null,
                        'summary' => $c->referrer_status_note ?: 'Closed — resolved by Support & Retention team.',
                    ];
                }

                continue;
            }

            foreach ($c->history ?? [] as $h) {
                $evName = (string) ($h['event'] ?? '');
                $label = match ($evName) {
                    'classified' => 'Concern classified ('.($c->code ?? 'Support').')',
                    'formal_marker_review' => 'Formal review recorded',
                    'marker_action_completed' => 'Marker action completed'.(! empty($h['impact_rating']) ? ' · Impact: '.(SupportReviewLimits::IMPACT_RATINGS[$h['impact_rating']] ?? $h['impact_rating']) : ''),
                    'escalated' => 'Case escalated for unresolved follow-up',
                    'closed_by_weekly_meeting' => 'Case closed by weekly meeting decision',
                    default => ucfirst(str_replace('_', ' ', $evName)),
                };
                $events[] = [
                    'at' => (string) ($h['at'] ?? ''),
                    'kind' => $label,
                    'actor_id' => $h['by'] ?? null,
                    'summary' => $label,
                ];
            }

            if ($c->closed_at) {
                $events[] = [
                    'at' => $c->closed_at->toIso8601String(),
                    'kind' => 'Concern closed',
                    'actor_id' => null,
                    'summary' => 'Concern #'.$c->id.' closed (authorised outcome recorded)',
                ];
            }
        }

        if ($isTeam) {
            $actions = SupportSharedAction71::where('apprentice_id', $apprentice->id)->orderBy('id')->get();
            foreach ($actions as $action) {
                $area = ($action->details['lead_team'] ?? null) === 'marketing' ? SupportRegisterArea::RETENTION : SupportRegisterArea::SUPPORT;
                if ($registerArea !== null && $area !== $registerArea) {
                    continue;
                }
                if ($area === SupportRegisterArea::SUPPORT && ! $canSupport) {
                    continue;
                }
                if ($area === SupportRegisterArea::RETENTION && ! $canRetention) {
                    continue;
                }
                foreach ($action->history ?? [] as $h) {
                    $evName = (string) ($h['event'] ?? '');
                    $events[] = [
                        'at' => (string) ($h['at'] ?? ''),
                        'kind' => ucfirst(str_replace('_', ' ', $evName)),
                        'actor_id' => $h['by'] ?? null,
                        'summary' => ! empty($h['impact_rating'])
                            ? 'Action #'.$action->id.' impact rated: '.(SupportReviewLimits::IMPACT_RATINGS[$h['impact_rating']] ?? $h['impact_rating'])
                            : 'Action #'.$action->id.' — '.$evName,
                    ];
                }
            }

            if (Schema::hasTable('support_weekly_meeting_entries')) {
                $entries = SupportWeeklyMeetingEntry::where('apprentice_id', $apprentice->id)->orderBy('id')->get();
                foreach ($entries as $entry) {
                    if ($registerArea !== null && $entry->register_scope !== $registerArea) {
                        continue;
                    }
                    if ($entry->register_scope === SupportRegisterArea::SUPPORT && ! $canSupport) {
                        continue;
                    }
                    if ($entry->register_scope === SupportRegisterArea::RETENTION && ! $canRetention) {
                        continue;
                    }
                    $events[] = [
                        'at' => $entry->created_at?->toIso8601String() ?? $entry->meeting_date->toDateString(),
                        'kind' => 'Weekly meeting entry ('.SupportRegisterArea::label($entry->register_scope).')',
                        'actor_id' => $entry->recorded_by,
                        'summary' => (SupportWeeklyMeetingService::OUTCOMES[$entry->outcome_code] ?? $entry->outcome_code)
                            .($entry->impact_rating ? ' · Impact: '.(SupportReviewLimits::IMPACT_RATINGS[$entry->impact_rating] ?? $entry->impact_rating) : ''),
                    ];
                }
            }
        }

        usort($events, fn ($a, $b) => strcmp((string) $a['at'], (string) $b['at']));

        return $events;
    }

    /**
     * Aggregate observed improvement counts and denominators across scoped apprentices
     * with strictly zero private narratives or safeguarding data.
     *
     * @param  Collection<int, Apprentice>  $people
     * @return array<string, mixed>
     */
    public static function improvementReport(Collection $people, ?string $registerArea = null): array
    {
        $ids = $people->pluck('id')->all();
        $impactCounts = array_fill_keys(array_keys(SupportReviewLimits::IMPACT_RATINGS), 0);

        $funnel = [
            'concerns_total' => 0,
            'pending_acknowledgement' => 0,
            'active_cases' => 0,
            'escalated_cases' => 0,
            'closed_cases' => 0,
        ];

        if ($ids !== []) {
            $concerns = SupportConcern::whereIn('apprentice_id', $ids)->get();
            foreach ($concerns as $c) {
                $area = $c->code ? SupportRegisterArea::forConcern($c) : SupportRegisterArea::SUPPORT;
                if ($registerArea !== null && $area !== $registerArea) {
                    continue;
                }
                $funnel['concerns_total']++;
                if ($c->status === 'Closed') {
                    $funnel['closed_cases']++;
                } else {
                    $funnel['active_cases']++;
                    if (! $c->acknowledged_at) {
                        $funnel['pending_acknowledgement']++;
                    }
                    if (collect($c->history ?? [])->contains(fn ($h) => ($h['event'] ?? null) === 'escalated')) {
                        $funnel['escalated_cases']++;
                    }
                }
                foreach ($c->history ?? [] as $h) {
                    $imp = $h['impact_rating'] ?? null;
                    if (is_string($imp) && isset($impactCounts[$imp])) {
                        $impactCounts[$imp]++;
                    }
                }
            }

            $actions = SupportSharedAction71::whereIn('apprentice_id', $ids)->get();
            foreach ($actions as $action) {
                $area = ($action->details['lead_team'] ?? null) === 'marketing' ? SupportRegisterArea::RETENTION : SupportRegisterArea::SUPPORT;
                if ($registerArea !== null && $area !== $registerArea) {
                    continue;
                }
                $imp = $action->details['impact_rating'] ?? null;
                if (is_string($imp) && isset($impactCounts[$imp])) {
                    $impactCounts[$imp]++;
                }
            }

            if (Schema::hasTable('support_weekly_meeting_entries')) {
                $entries = SupportWeeklyMeetingEntry::whereIn('apprentice_id', $ids)
                    ->when($registerArea !== null, fn ($q) => $q->where('register_scope', $registerArea))
                    ->get(['id', 'impact_rating', 'support_shared_action_id']);
                foreach ($entries as $entry) {
                    // Avoid double counting impact when an action was linked and rated on the same entry.
                    if ($entry->support_shared_action_id) {
                        continue;
                    }
                    if ($entry->impact_rating && isset($impactCounts[$entry->impact_rating])) {
                        $impactCounts[$entry->impact_rating]++;
                    }
                }
            }
        }

        $assessedDenominator = $impactCounts['effective']
            + $impactCounts['improving']
            + $impactCounts['limited_impact']
            + $impactCounts['no_improvement'];
        $improvedNumerator = $impactCounts['effective'] + $impactCounts['improving'];
        $improvementPercent = $assessedDenominator > 0
            ? round(100 * $improvedNumerator / $assessedDenominator, 1)
            : null;

        return [
            'impact_counts' => $impactCounts,
            'assessed_denominator' => $assessedDenominator,
            'improved_numerator' => $improvedNumerator,
            'too_early_count' => $impactCounts['too_early'],
            'improvement_percent' => $improvementPercent,
            'funnel' => $funnel,
        ];
    }
}
