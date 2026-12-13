<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\LearningTask;

/**
 * Resolves portal-wide block labels in the form "Block N – Approved Title" with a
 * "Title needs checking" fallback when a scheme/programme title is unavailable.
 */
final class BlockTitleResolver
{
    public static function titleFor(Apprentice $apprentice, int $blockNumber, ?array $plan = null): ?string
    {
        $plan ??= DeliveryPlan::approved($apprentice);
        foreach ($plan['blocks'] ?? [] as $block) {
            if ((int) ($block['number'] ?? 0) === $blockNumber && filled($block['title'] ?? null)) {
                return trim((string) $block['title']);
            }
        }

        $key = TaskCatalogue::keyFor($apprentice);
        if ($key !== null) {
            $release = CurriculumSources::release($key);
            foreach ($release['blocks'] ?? [] as $block) {
                if ((int) ($block['number'] ?? 0) === $blockNumber && filled($block['title'] ?? null)) {
                    return trim((string) $block['title']);
                }
            }
        }

        $taskTheme = LearningTask::where('apprentice_id', $apprentice->id)
            ->where('block', $blockNumber)
            ->whereNotNull('theme')
            ->value('theme');

        return filled($taskTheme) ? trim((string) $taskTheme) : null;
    }

    public static function format(Apprentice $apprentice, int $blockNumber, ?array $plan = null): string
    {
        $title = self::titleFor($apprentice, $blockNumber, $plan);

        return $title !== null
            ? 'Block '.$blockNumber.' – '.$title
            : 'Block '.$blockNumber.' – Title needs checking';
    }

    public static function needsChecking(Apprentice $apprentice, int $blockNumber, ?array $plan = null): bool
    {
        return self::titleFor($apprentice, $blockNumber, $plan) === null;
    }
}
