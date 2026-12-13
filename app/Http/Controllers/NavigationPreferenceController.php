<?php

namespace App\Http\Controllers;

use App\Models\Apprentice;
use App\Support\RecentPortalRecords;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class NavigationPreferenceController extends Controller
{
    public function update(Request $request): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'collapsed' => ['required', 'boolean'],
        ]);

        $collapsed = (bool) $data['collapsed'];
        $request->session()->put('nav_sidebar_collapsed', $collapsed);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'collapsed' => $collapsed,
                'last_area' => $request->session()->get('nav_last_area'),
            ]);
        }

        return back();
    }

    public function quickSearch(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->active || ! Gate::forUser($user)->allows('viewAny', Apprentice::class)) {
            return response()->json(['results' => [], 'recent' => []], 403);
        }

        $term = trim((string) $request->query('q', ''));
        $recent = RecentPortalRecords::apprentices($user, $request)->map(fn (Apprentice $a): array => [
            'id' => $a->id,
            'reference' => $a->reference,
            'name' => trim($a->first_name.' '.$a->last_name),
            'url' => route('apprentices.show', $a),
        ])->values()->all();

        if ($term === '') {
            return response()->json(['results' => [], 'recent' => $recent]);
        }

        $query = Apprentice::visibleTo($user)
            ->whereNotIn('id', \App\Models\ProgrammeOutcome::closed()->select('apprentice_id'));

        foreach (preg_split('/\s+/u', $term, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            $query->where(fn ($q) => $q->where('reference', 'like', '%'.$part.'%')
                ->orWhere('first_name', 'like', '%'.$part.'%')
                ->orWhere('last_name', 'like', '%'.$part.'%'));
        }

        $results = $query->orderBy('last_name')->orderBy('first_name')->limit(8)
            ->get(['id', 'reference', 'first_name', 'last_name', 'tutor_id', 'employer_id', 'tutor_group_id', 'user_id'])
            ->filter(fn (Apprentice $a): bool => Gate::forUser($user)->allows('view', $a))
            ->map(fn (Apprentice $a): array => [
                'id' => $a->id,
                'reference' => $a->reference,
                'name' => trim($a->first_name.' '.$a->last_name),
                'url' => route('apprentices.show', $a),
            ])->values()->all();

        return response()->json(['results' => $results, 'recent' => $recent]);
    }
}
