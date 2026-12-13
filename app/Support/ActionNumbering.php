<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\SmartAction;

/**
 * Allocates strictly increasing, non-reused action numbers per apprenticeship (1, 2, 3...).
 */
final class ActionNumbering
{
    public static function allocate(Apprentice $apprentice): int
    {
        $fresh = Apprentice::whereKey($apprentice->id)->lockForUpdate()->firstOrFail();
        $maxExisting = (int) (SmartAction::where('apprentice_id', $fresh->id)->max('action_number') ?? 0);
        $next = max((int) ($fresh->next_action_number ?? 1), $maxExisting + 1, 1);

        $fresh->next_action_number = $next + 1;
        $fresh->save();

        return $next;
    }
}
