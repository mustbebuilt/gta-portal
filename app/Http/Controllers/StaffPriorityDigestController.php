<?php

namespace App\Http\Controllers;

use App\Models\DailyPriorityDigest;
use Illuminate\Http\Request;
use Illuminate\View\View;

class StaffPriorityDigestController extends Controller
{
    public function show(Request $request): View
    {
        $user = $request->user();
        abort_unless($user->active && $user->role !== 'apprentice' && $user->role !== 'employer', 403);

        $digest = DailyPriorityDigest::where('user_id', $user->id)
            ->orderByDesc('digest_date')
            ->orderByDesc('id')
            ->first();

        return view('staff-workflow.priorities-digest', [
            'digest' => $digest,
            'history' => DailyPriorityDigest::where('user_id', $user->id)
                ->orderByDesc('digest_date')
                ->limit(14)
                ->get(['id', 'digest_date', 'item_count', 'sent_at']),
        ]);
    }
}
