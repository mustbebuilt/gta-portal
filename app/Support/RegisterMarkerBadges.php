<?php

namespace App\Support;

use App\Models\SupportConcern;
use App\Models\SupportMarkerSchedule71;

/**
 * REG-03: Counts active NON-safeguarding markers for apprentices on a tutor register.
 * Safeguarding markers are strictly excluded at query level so they never appear in
 * tutor lists, badge counts, or browser payloads.
 */
final class RegisterMarkerBadges
{
    /** Safeguarding / social-care / youth-justice IM codes excluded from tutor register badges. */
    public const SAFEGUARDING_CODES = ['IM20', 'IM21', 'IM22', 'IM24'];

    /**
     * @param  list<int>  $apprenticeIds
     * @return array<int, int> Map of apprentice_id => active non-safeguarding marker count (only entries > 0).
     */
    public static function countsForApprentices(array $apprenticeIds): array
    {
        if (! $apprenticeIds) {
            return [];
        }

        $counts = [];

        // 1. Active non-safeguarding profile markers from SupportMarkerSchedule71
        $profileSchedules = SupportMarkerSchedule71::query()
            ->whereIn('apprentice_id', $apprenticeIds)
            ->whereNotNull('profile_marker_code')
            ->whereNotIn('profile_marker_code', self::SAFEGUARDING_CODES)
            ->get(['apprentice_id', 'profile_marker_code']);

        foreach ($profileSchedules as $row) {
            $id = (int) $row->apprentice_id;
            $counts[$id] = ($counts[$id] ?? 0) + 1;
        }

        // 2. Open non-safeguarding SupportConcern markers (excluding safeguarding/child-protection concerns)
        $openConcerns = SupportConcern::query()
            ->whereIn('apprentice_id', $apprenticeIds)
            ->whereNull('closed_at')
            ->where('status', '!=', 'Closed')
            ->get(['id', 'apprentice_id', 'code', 'other_code']);

        foreach ($openConcerns as $concern) {
            if (self::isSafeguardingConcern($concern)) {
                continue;
            }
            $id = (int) $concern->apprentice_id;
            $counts[$id] = ($counts[$id] ?? 0) + 1;
        }

        return array_filter($counts, fn (int $count) => $count > 0);
    }

    public static function isSafeguardingConcern(SupportConcern $concern): bool
    {
        $code = strtoupper(trim((string) ($concern->code ?? '')));
        if ($code !== '' && in_array($code, self::SAFEGUARDING_CODES, true)) {
            return true;
        }

        $haystack = strtolower(trim((string) ($concern->other_code ?? '')));

        return str_contains($haystack, 'safeguarding')
            || str_contains($haystack, 'child protection')
            || str_contains($haystack, 'cp plan')
            || str_contains($haystack, 'prevent');
    }
}
