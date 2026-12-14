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
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class RecognitionStretchController extends Controller
{
    public function show(Request $request, Apprentice $apprentice): View
    {
        $user = $request->user();
        $canNominate = BragAssessmentService::canNominate($user, $apprentice);
        abort_unless(LearningAccess::training($user, $apprentice) || $canNominate, 403);

        $brag = BragAssessmentService::forApprentice($apprentice);
        $library = StretchChallengeService::libraryForApprentice($apprentice);
        $assignments = ApprenticeStretchAssignment::where('apprentice_id', $apprentice->id)
            ->with(['challenge', 'offeredBy:id,name', 'reviewedBy:id,name'])
            ->orderByDesc('id')
            ->get();

        $canManage = LearningAccess::manager($user) || LearningAccess::tutor($user, $apprentice);
        $isLearner = LearningAccess::learner($user, $apprentice);

        return view('learning.recognition-stretch', [
            'apprentice' => $apprentice->load(['programmeRecord', 'tutor', 'employerRecord', 'groupRecord']),
            'brag' => $brag,
            'library' => $library,
            'assignments' => $assignments,
            'canManage' => $canManage,
            'canConfirmBlue' => LearningAccess::tutor($user, $apprentice),
            'canNominate' => $canNominate,
            'nominations' => Schema::hasTable('brag_blue_nominations')
                ? \App\Models\BragBlueNomination::with(['nominator:id,name', 'decider:id,name'])->where('apprentice_id', $apprentice->id)->orderByDesc('id')->get()
                : collect(),
            'isLearner' => $isLearner,
            'practiceDisclaimer' => StretchChallengeService::PRACTICE_DISCLAIMER,
        ]);
    }

    public function confirmBlue(Request $request, Apprentice $apprentice): RedirectResponse
    {
        abort_unless(LearningAccess::tutor($request->user(), $apprentice), 403);

        $data = $request->validate([
            'evidence_refs' => ['required', 'array', 'min:2'],
            'evidence_refs.*' => ['required', 'string', 'max:64'],
            'reason' => ['required', 'string', 'max:2000'],
            'effective_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'date_confirmed' => ['accepted'],
            'nomination_id' => ['nullable', 'integer'],
        ]);

        BragAssessmentService::confirmBlue(
            $request->user(),
            $apprentice,
            $data['evidence_refs'],
            $data['reason'],
            $data['effective_date'],
            true,
            isset($data['nomination_id']) ? (int) $data['nomination_id'] : null
        );

        return to_route('recognition-stretch.show', $apprentice)
            ->with('status', 'Blue recognition confirmed. It will be reconsidered at the next progress review, and the Journey milestone is preserved even if future ratings change. Recognition does not predict an EPA grade.');
    }

    public function nominateBlue(Request $request, Apprentice $apprentice): RedirectResponse
    {
        abort_unless(BragAssessmentService::canNominate($request->user(), $apprentice), 403);
        $data = $request->validate([
            'evidence_refs' => ['required', 'array', 'min:1'],
            'evidence_refs.*' => ['required', 'string', 'max:64'],
            'note' => ['required', 'string', 'max:2000'],
        ]);
        BragAssessmentService::nominateBlue($request->user(), $apprentice, $data['evidence_refs'], $data['note']);

        return to_route('recognition-stretch.show', $apprentice)
            ->with('status', 'Nomination sent to the Tutor for review. The BRAG rating is unchanged until the Tutor confirms Blue.');
    }

    public function declineNomination(Request $request, Apprentice $apprentice, \App\Models\BragBlueNomination $nomination): RedirectResponse
    {
        abort_unless(LearningAccess::tutor($request->user(), $apprentice), 403);
        $data = $request->validate(['note' => ['required', 'string', 'max:2000']]);
        BragAssessmentService::declineNomination($request->user(), $apprentice, $nomination, $data['note']);

        return to_route('recognition-stretch.show', $apprentice)->with('status', 'Nomination declined with your reason. The rating is unchanged.');
    }

    public function reconsiderBlue(Request $request, Apprentice $apprentice): RedirectResponse
    {
        abort_unless(LearningAccess::tutor($request->user(), $apprentice), 403);
        $data = $request->validate([
            'decision' => ['required', Rule::in(['keep', 'step_down'])],
            'note' => ['required', 'string', 'max:2000'],
        ]);
        BragAssessmentService::reconsiderBlue($request->user(), $apprentice, $data['decision'], $data['note']);

        return to_route('recognition-stretch.show', $apprentice)->with('status', $data['decision'] === 'keep'
            ? 'Blue recognition reconsidered and kept. It will be reconsidered again at the next review.'
            : 'Blue recognition stepped down to the current core rating. The earlier Blue milestone is preserved.');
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
