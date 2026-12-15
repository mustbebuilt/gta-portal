<?php

namespace App\Http\Controllers;

use App\Models\Apprentice;
use App\Models\ApprenticeBreak;
use App\Support\BreakInLearningService;
use App\Support\LearningAccess;
use App\Support\LifecycleCommunicationEvents;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class BreakInLearningController extends Controller
{
    private const PRIVATE_CACHE = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'same-origin'];

    public function show(Request $request, Apprentice $apprentice): Response
    {
        $user = $request->user();
        $isAdmin = in_array($user->role, ['admin', 'ceo'], true);
        $isTutor = LearningAccess::tutor($user, $apprentice);
        $isLearner = $apprentice->user_id && (int) $apprentice->user_id === (int) $user->id;
        $isEmployer = collect(LifecycleCommunicationEvents::authorisedEmployerUsers($apprentice))
            ->contains(fn ($emp) => (int) $emp->id === (int) $user->id);

        abort_unless($isAdmin || $isTutor || $isLearner || $isEmployer, 403);

        $breaks = ApprenticeBreak::with(['owner:id,name', 'recorder:id,name', 'restarter:id,name'])
            ->where('apprentice_id', $apprentice->id)
            ->orderByDesc('id')
            ->get();

        $activeBreak = $breaks->firstWhere('status', 'active');

        return response()->view('breaks.show', [
            'apprentice' => $apprentice,
            'breaks' => $breaks,
            'activeBreak' => $activeBreak,
            'isAdmin' => $isAdmin,
            'isLearner' => $isLearner,
            'isEmployer' => $isEmployer,
            'canViewReason' => $isAdmin || $isTutor,
            'choices' => BreakInLearningService::REPLY_CHOICES,
        ], 200, self::PRIVATE_CACHE);
    }

    public function store(Request $request, Apprentice $apprentice): RedirectResponse
    {
        abort_unless(in_array($request->user()->role, ['admin', 'ceo'], true), 403);

        $data = $request->validate([
            'start_date' => ['required', 'date_format:Y-m-d'],
            'expected_return_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'next_contact_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'restricted_reason' => ['required', 'string', 'max:3000'],
        ]);

        BreakInLearningService::recordBreak($apprentice, $request->user(), $data);

        return back()->with('status', 'Break in learning recorded. Separate learner and employer notices sent without disclosing private reasons.');
    }

    public function updatePlan(Request $request, ApprenticeBreak $break): RedirectResponse
    {
        abort_unless(in_array($request->user()->role, ['admin', 'ceo'], true), 403);

        $data = $request->validate([
            'expected_return_date' => ['nullable', 'date_format:Y-m-d'],
            'next_contact_date' => ['nullable', 'date_format:Y-m-d'],
            'resolve_conflict' => ['nullable', 'boolean'],
        ]);

        BreakInLearningService::updateReturnPlan($break, $request->user(), $data);

        return back()->with('status', 'Return schedule updated and any superseded reminders cancelled.');
    }

    public function reply(Request $request, ApprenticeBreak $break): RedirectResponse
    {
        $data = $request->validate([
            'choice' => ['required', Rule::in(array_keys(BreakInLearningService::REPLY_CHOICES))],
            'proposed_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        BreakInLearningService::recordReply($break, $request->user(), $data['choice'], $data['proposed_date'] ?? null);

        return back()->with('status', 'Return confirmation choice recorded. Only Administration confirming actual return restarts training.');
    }

    public function confirmReturn(Request $request, ApprenticeBreak $break): RedirectResponse
    {
        abort_unless(in_array($request->user()->role, ['admin', 'ceo'], true), 403);

        $data = $request->validate([
            'actual_return_date' => ['required', 'date_format:Y-m-d'],
        ]);

        BreakInLearningService::confirmActualReturn($break, $request->user(), $data['actual_return_date']);

        return back()->with('status', 'Actual return to training confirmed. Tutor notified with missed learning and suggested dates.');
    }
}
