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
        $qualificationUrl = route('em.index', [
            'apprentice' => $apprentice,
            ...($subject ? ['subject' => $subject] : []),
        ]).($subject ? '#qualification-'.$criterion['record_id'] : '#em-qualification-results');

        [$owner, $label, $url] = match ($criterion['category']) {
            'tasks', 'evidence' => ['Assigned tutor', 'Open training tasks and evidence', route('learning.index', $apprentice)],
            'qualifications' => [match ($subject) {
                'maths' => 'Maths tutor',
                'english' => 'English tutor',
                default => 'Functional Skills team',
            }, 'Open qualification results', $qualificationUrl],
            'ksbs' => ['Assigned tutor', 'Open formal KSB assessments', route('reviews.ksb.index', $apprentice)],
            'otj' => ['Assigned tutor', 'Open the OTJ ledger', route('otj.show', $apprentice)],
            'approvals' => ['Provider staff', 'Open the approvals check', route('gateway.show', $apprentice).'#gateway-criterion-'.$criterion['key']],
        };

        return ['owner' => $owner, 'source_label' => $label, 'source_url' => $url];
    }
}
