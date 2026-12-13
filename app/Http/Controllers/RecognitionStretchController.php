<?php

namespace App\Http\Controllers;

use App\Models\Apprentice;
use App\Models\ApprenticeStretchAssignment;
use App\Models\ProgrammeStretchChallenge;
use App\Support\BragAssessmentService;
use App\Support\LearningAccess;
use App\Support\StretchChallengeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class RecognitionStretchController extends Controller
{
    public function show(Request $request, Apprentice $apprentice): View
    {
        abort_unless(LearningAccess::training($request->user(), $apprentice), 403);

        $brag = BragAssessmentService::forApprentice($apprentice);
        $library = StretchChallengeService::libraryForApprentice($apprentice);
        $assignments = ApprenticeStretchAssignment::where('apprentice_id', $apprentice->id)
            ->with(['challenge', 'offeredBy:id,name', 'reviewedBy:id,name'])
            ->orderByDesc('id')
            ->get();

        $user = $request->user();
        $canManage = LearningAccess::manager($user) || LearningAccess::tutor($user, $apprentice);
        $isLearner = LearningAccess::learner($user, $apprentice);

        return view('learning.recognition-stretch', [
            'apprentice' => $apprentice->load(['programmeRecord', 'tutor', 'employerRecord', 'groupRecord']),
            'brag' => $brag,
            'library' => $library,
            'assignments' => $assignments,
            'canManage' => $canManage,
            'isLearner' => $isLearner,
            'practiceDisclaimer' => StretchChallengeService::PRACTICE_DISCLAIMER,
        ]);
    }

    public function confirmBlue(Request $request, Apprentice $apprentice): RedirectResponse
    {
        abort_unless(LearningAccess::manager($request->user()) || LearningAccess::tutor($request->user(), $apprentice), 403);

        $data = $request->validate([
            'evidence_refs' => ['required', 'array', 'min:2'],
            'evidence_refs.*' => ['required', 'string', 'max:64'],
            'reason' => ['required', 'string', 'max:2000'],
            'effective_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'revisit_at_next_review' => ['nullable', 'boolean'],
        ]);

        BragAssessmentService::confirmBlue(
            $request->user(),
            $apprentice,
            $data['evidence_refs'],
            $data['reason'],
            $data['effective_date'],
            (bool) ($data['revisit_at_next_review'] ?? false)
        );

        return to_route('recognition-stretch.show', $apprentice)
            ->with('status', 'Blue recognition confirmed. The Journey milestone is preserved even if future ratings change. Recognition does not predict an EPA grade.');
    }

    public function deferBlue(Request $request, Apprentice $apprentice): RedirectResponse
    {
        abort_unless(LearningAccess::manager($request->user()) || LearningAccess::tutor($request->user(), $apprentice), 403);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        BragAssessmentService::deferBlueReview($request->user(), $apprentice, $data['reason']);

        return to_route('recognition-stretch.show', $apprentice)
            ->with('status', 'Blue decision deferred to the next formal progress review.');
    }

    public function changeRating(Request $request, Apprentice $apprentice): RedirectResponse
    {
        abort_unless(LearningAccess::manager($request->user()) || LearningAccess::tutor($request->user(), $apprentice), 403);

        $data = $request->validate([
            'rating' => ['required', Rule::in(['Green', 'Amber', 'Red', 'Grey'])],
            'reason' => ['required', 'string', 'max:2000'],
            'effective_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ]);

        BragAssessmentService::changeRating(
            $request->user(),
            $apprentice,
            $data['rating'],
            $data['reason'],
            $data['effective_date']
        );

        return to_route('recognition-stretch.show', $apprentice)
            ->with('status', 'BRAG status updated. Any earlier Blue recognition milestone remains preserved in the Journey.');
    }

    public function offer(Request $request, Apprentice $apprentice): RedirectResponse
    {
        abort_unless(LearningAccess::manager($request->user()) || LearningAccess::tutor($request->user(), $apprentice), 403);

        $data = $request->validate([
            'challenge_id' => ['required', 'integer', 'exists:programme_stretch_challenges,id'],
            'suggested_due_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
        ]);

        $challenge = ProgrammeStretchChallenge::findOrFail($data['challenge_id']);
        StretchChallengeService::offer($request->user(), $apprentice, $challenge, $data['suggested_due_date'] ?? null);

        return to_route('recognition-stretch.show', $apprentice)
            ->with('status', 'Optional stretch challenge offered. Participation is optional and does not alter Gateway or mandatory task counts.');
    }

    public function respond(Request $request, ApprenticeStretchAssignment $assignment): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['accept', 'decline'])],
            'agreed_due_date' => ['required_if:decision,accept', 'nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'decline_note' => ['nullable', 'string', 'max:1000'],
            'return_to' => ['nullable', 'string', 'max:20'],
        ]);

        StretchChallengeService::respond(
            $request->user(),
            $assignment,
            $data['decision'],
            $data['agreed_due_date'] ?? null,
            $data['decline_note'] ?? null
        );

        $message = $data['decision'] === 'accept'
            ? 'Optional stretch challenge accepted with agreed target date.'
            : 'Optional stretch challenge declined without penalty.';

        if (($data['return_to'] ?? null) === 'home' && LearningAccess::learner($request->user(), $assignment->apprentice()->firstOrFail())) {
            return to_route('experience.home')->with('status', $message);
        }

        return to_route('recognition-stretch.show', $assignment->apprentice_id)->with('status', $message);
    }

    public function submit(Request $request, ApprenticeStretchAssignment $assignment): RedirectResponse
    {
        $data = $request->validate([
            'submission_text' => ['required', 'string', 'max:10000'],
            'return_to' => ['nullable', 'string', 'max:20'],
        ]);

        StretchChallengeService::submit($request->user(), $assignment, $data['submission_text']);

        $message = 'Optional stretch challenge response submitted for tutor feedback.';
        if (($data['return_to'] ?? null) === 'home') {
            return to_route('experience.home')->with('status', $message);
        }

        return to_route('recognition-stretch.show', $assignment->apprentice_id)->with('status', $message);
    }

    public function complete(Request $request, ApprenticeStretchAssignment $assignment): RedirectResponse
    {
        $data = $request->validate([
            'tutor_feedback' => ['required', 'string', 'max:5000'],
        ]);

        StretchChallengeService::complete($request->user(), $assignment, $data['tutor_feedback']);

        return to_route('recognition-stretch.show', $assignment->apprentice_id)
            ->with('status', 'Optional stretch challenge marked completed with tutor feedback.');
    }
}
