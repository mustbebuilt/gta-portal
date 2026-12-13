<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\User;

final class GatewaySummary
{
    public static function for(User $user, Apprentice $apprentice, ?array $position = null, bool $includeSources = false): array
    {
        abort_unless(GatewayReadiness::allowed($user, $apprentice), 403);
        $position ??= GatewayReadiness::position($apprentice);
        $showSources = $includeSources && GatewayReadiness::staff($user, $apprentice);
        $counts = ['Met' => 0, 'Missing' => 0, 'Unknown' => 0];
        $outstanding = [];
        $url = route('gateway.show', $apprentice);
        if ($position['current']) {
            foreach ($position['rows'] as $row) {
                $state = isset($counts[$row['state']]) ? $row['state'] : 'Unknown';
                $counts[$state]++;
                if ($state === 'Met') {
                    continue;
                }
                $criterion = $row['criterion'];
                $outstanding[] = [
                    'label' => $criterion['label'],
                    'category' => GatewayReadiness::CATEGORIES[$criterion['category']],
                    'state' => $state,
                    'url' => $url.'#gateway-criterion-'.$criterion['key'],
                    ...($showSources ? self::staffSource($apprentice, $row) : []),
                ];
            }
        }
        usort($outstanding, fn ($a, $b) => ($a['state'] === 'Missing' ? 0 : 1) <=> ($b['state'] === 'Missing' ? 0 : 1));

        return [
            'current' => (bool) $position['current'],
            'counts' => $counts,
            'total' => array_sum($counts),
            'all_met' => (bool) ($position['current'] && $position['all_met']),
            'outstanding' => $outstanding,
            'preview' => array_slice($outstanding, 0, 3),
            'url' => $url,
        ];
    }

    public static function staffSource(Apprentice $apprentice, array $row): array
    {
        $criterion = $row['criterion'];
        $subject = $row['qualification_subject'] ?? null;
        $kind = $criterion['kind'] ?? 'manual';
        $recordSuffix = filled($criterion['record_id'] ?? null) ? '#qualification-'.$criterion['record_id'] : '#em-qualification-results';
        $qualificationUrl = route('em.index', [
            'apprentice' => $apprentice,
            ...($subject ? ['subject' => $subject] : []),
        ]).($subject && filled($criterion['record_id'] ?? null) ? $recordSuffix : '#em-qualification-results');

        [$owner, $label, $url] = match (true) {
            $kind === 'mandatory_actions' => ['Assigned tutor', 'Open SMART actions', route('actions.index', $apprentice)],
            $kind === 'readiness_approvals' => ['Provider staff & employer', 'Open employer and apprentice readiness', route('employer-actions.staff', $apprentice)],
            in_array($criterion['category'], ['tasks', 'evidence'], true) => ['Assigned tutor', 'Open training tasks and evidence', route('learning.index', $apprentice)],
            $criterion['category'] === 'qualifications' => [match ($subject) {
                'maths' => 'Maths tutor',
                'english' => 'English tutor',
                default => 'Functional Skills team',
            }, 'Open qualification results', $qualificationUrl],
            $criterion['category'] === 'ksbs' => ['Assigned tutor', 'Open formal KSB assessments', route('reviews.ksb.index', $apprentice)],
            $criterion['category'] === 'otj' => ['Assigned tutor', 'Open the OTJ ledger', route('otj.show', $apprentice)],
            default => ['Provider staff', 'Open the approvals check', route('employer-actions.staff', $apprentice)],
        };

        return ['owner' => $owner, 'source_label' => $label, 'source_url' => $url];
    }
}
