<?php

namespace App\Http\Controllers;

use App\Models\Apprentice;
use App\Models\WeeklyApprenticeSummary;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MondaySummaryController extends Controller
{
    public function show(Request $request, ?WeeklyApprenticeSummary $summary = null): View
    {
        $user = $request->user();

        if ($summary) {
            abort_unless(
                ($user->role === 'apprentice' && (int) $summary->user_id === (int) $user->id)
                || in_array($user->role, ['admin', 'ceo'], true)
                || ($user->role === 'tutor' && Apprentice::whereKey($summary->apprentice_id)->where('tutor_id', $user->id)->exists()),
                403
            );
        } elseif ($user->role === 'apprentice') {
            $summary = WeeklyApprenticeSummary::where('user_id', $user->id)
                ->orderByDesc('week_commencing')
                ->first();
        } else {
            abort_unless(in_array($user->role, ['admin', 'ceo', 'tutor'], true), 403);
            $summary = WeeklyApprenticeSummary::orderByDesc('week_commencing')->first();
        }

        if ($summary && $user->role === 'apprentice' && (int) $summary->user_id === (int) $user->id && ! $summary->viewed_at) {
            $summary->update(['viewed_at' => now()]);
        }

        $history = $summary
            ? WeeklyApprenticeSummary::where('apprentice_id', $summary->apprentice_id)
                ->orderByDesc('week_commencing')
                ->limit(12)
                ->get(['id', 'week_commencing', 'send_date', 'subject', 'viewed_at'])
            : collect();

        return view('my-week.show', [
            'summary' => $summary,
            'history' => $history,
        ]);
    }
}
