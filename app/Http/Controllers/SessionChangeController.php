<?php

namespace App\Http\Controllers;

use App\Models\SessionChangeReceipt;
use App\Models\SessionChangeRevision;
use App\Models\TrainingSession;
use App\Models\User;
use App\Support\CentreManagerAccess;
use App\Support\LearningAccess;
use App\Support\SaveAndNotifyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

class SessionChangeController extends Controller
{
    private const PRIVATE_CACHE = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'same-origin'];

    public function form(Request $request, TrainingSession $session): Response
    {
        $this->authoriseStaffForSession($request->user(), $session);

        $proposed = [
            'session_date' => $request->old('session_date', $session->session_date?->toDateString()),
            'start_time' => $request->old('start_time', $session->start_time ? substr((string) $session->start_time, 0, 5) : null),
            'end_time' => $request->old('end_time', $session->end_time ? substr((string) $session->end_time, 0, 5) : null),
            'centre_name' => $request->old('centre_name', $session->centre_name),
            'room_name' => $request->old('room_name', $session->room_name),
            'delivery_mode' => $request->old('delivery_mode', $session->delivery_mode),
            'cover_tutor_id' => $request->old('cover_tutor_id', $session->cover_tutor_id),
            'planned_learning' => $request->old('planned_learning', $session->planned_learning),
            'internal_note' => $request->old('internal_note'),
        ];

        $action = (string) $request->query('action', 'edit');
        $preview = SaveAndNotifyService::preview($session, $proposed, null, $action, (bool) $request->old('is_emergency', false));
        $revisions = SessionChangeRevision::where('training_session_id', $session->id)
            ->orderByDesc('revision_number')
            ->limit(10)
            ->get();
        $activeReplacements = TrainingSession::where('tutor_group_id', $session->tutor_group_id)
            ->where('id', '!=', $session->id)
            ->where('state', '!=', 'Cancelled')
            ->orderBy('session_date')
            ->limit(30)
            ->get(['id', 'name', 'session_date', 'start_time', 'end_time']);
        $tutors = User::where('active', true)->where('role', 'tutor')->orderBy('name')->get(['id', 'name']);

        return response()->view('communications.session-change-form', [
            'session' => $session->load('group'),
            'preview' => $preview,
            'action' => $action,
            'proposed' => $proposed,
            'revisions' => $revisions,
            'activeReplacements' => $activeReplacements,
            'tutors' => $tutors,
            'requestToken' => (string) Str::uuid(),
        ], 200, self::PRIVATE_CACHE);
    }

    public function preview(Request $request, TrainingSession $session): Response
    {
        $this->authoriseStaffForSession($request->user(), $session);

        $data = $this->validatedProposal($request);
        $action = (string) ($data['action'] ?? 'edit');
        $isEmergency = (bool) ($data['is_emergency'] ?? false);
        $affectsAttendance = (bool) ($data['affects_attendance_arrangements'] ?? false);

        $preview = SaveAndNotifyService::preview($session, $data, null, $action, $isEmergency, $affectsAttendance);
        $revisions = SessionChangeRevision::where('training_session_id', $session->id)
            ->orderByDesc('revision_number')
            ->limit(10)
            ->get();
        $activeReplacements = TrainingSession::where('tutor_group_id', $session->tutor_group_id)
            ->where('id', '!=', $session->id)
            ->where('state', '!=', 'Cancelled')
            ->orderBy('session_date')
            ->limit(30)
            ->get(['id', 'name', 'session_date', 'start_time', 'end_time']);
        $tutors = User::where('active', true)->where('role', 'tutor')->orderBy('name')->get(['id', 'name']);

        return response()->view('communications.session-change-form', [
            'session' => $session->load('group'),
            'preview' => $preview,
            'action' => $action,
            'proposed' => $data,
            'revisions' => $revisions,
            'activeReplacements' => $activeReplacements,
            'tutors' => $tutors,
            'requestToken' => (string) ($request->input('request_token') ?: Str::uuid()),
        ], 200, self::PRIVATE_CACHE);
    }

    public function commit(Request $request, TrainingSession $session): RedirectResponse
    {
        $this->authoriseStaffForSession($request->user(), $session);

        $data = $this->validatedProposal($request);
        $result = SaveAndNotifyService::commit($session, $request->user(), $data, [
            'save_mode' => $data['save_mode'] ?? 'submit',
            'action' => $data['action'] ?? 'edit',
            'is_emergency' => (bool) ($data['is_emergency'] ?? false),
            'affects_attendance_arrangements' => (bool) ($data['affects_attendance_arrangements'] ?? false),
            'preview_recipient_count' => $request->has('preview_recipient_count') ? $request->integer('preview_recipient_count') : null,
            'request_token' => $data['request_token'] ?? null,
        ]);

        if ($result['draft'] ?? false) {
            return back()->with('status', 'Draft session note checked. No notifications were sent.');
        }

        if ($result['unchanged'] ?? false) {
            return back()->with('status', 'No changes detected. No notifications were queued.');
        }

        $revision = $result['revision'] ?? null;
        if ($revision instanceof SessionChangeRevision) {
            $status = ($result['notified'] ?? false)
                ? 'Session updated. Notifications prepared for '.$revision->recipient_count.' recipient(s).'
                : 'Internal note saved without sending external notifications.';

            return to_route('session-notify.show', $revision->id)->with('status', $status);
        }

        return back()->with('status', 'Session saved.');
    }

    public function linkReplacement(Request $request, TrainingSession $session): RedirectResponse
    {
        $this->authoriseStaffForSession($request->user(), $session);

        $data = $request->validate([
            'replacement_session_id' => ['required', 'integer', 'exists:training_sessions,id'],
        ]);

        $replacement = TrainingSession::findOrFail((int) $data['replacement_session_id']);
        $revision = SaveAndNotifyService::linkReplacementSession($session, $replacement, $request->user());

        return to_route('session-notify.show', $revision->id)
            ->with('status', 'Replacement session #'.$replacement->id.' linked without false absence, RoL penalty, or auto OTJ credit.');
    }

    public function show(Request $request, SessionChangeRevision $revision): Response
    {
        $session = $revision->session()->with('group')->firstOrFail();
        $user = $request->user();
        $isStaff = $this->staffAllowedForSession($user, $session);
        $myReceipt = SessionChangeReceipt::where('revision_id', $revision->id)
            ->where('recipient_user_id', $user->id)
            ->first();

        abort_unless($isStaff || $myReceipt !== null, 403);

        $receipts = $isStaff
            ? $revision->receipts()->with('recipient:id,name,role')->orderBy('id')->get()
            : collect($myReceipt ? [$myReceipt] : []);

        $canCallFollowup = LearningAccess::manager($user)
            || CentreManagerAccess::workspace($user)
            || ($session->cover_tutor_id && (int) $session->cover_tutor_id === (int) $user->id);

        return response()->view('communications.session-change-show', [
            'revision' => $revision->load(['actor:id,name', 'replacementSession:id,name,session_date,start_time,end_time']),
            'session' => $session,
            'isStaff' => $isStaff,
            'canCallFollowup' => $canCallFollowup,
            'myReceipt' => $myReceipt,
            'receipts' => $receipts,
            'counts' => SaveAndNotifyService::receiptCounts($revision),
        ], 200, self::PRIVATE_CACHE);
    }

    public function undo(Request $request, SessionChangeRevision $revision): RedirectResponse
    {
        $session = $revision->session()->with('group')->firstOrFail();
        $this->authoriseStaffForSession($request->user(), $session);

        $outcome = SaveAndNotifyService::undo($revision, $request->user());

        return back()->with('status', $outcome['message']);
    }

    public function acknowledge(Request $request, SessionChangeRevision $revision): RedirectResponse
    {
        $exists = SessionChangeReceipt::where('revision_id', $revision->id)
            ->where('recipient_user_id', $request->user()->id)
            ->exists();
        abort_unless($exists, 403);

        SaveAndNotifyService::acknowledgeReceipt($revision, $request->user());

        return back()->with('status', 'Thank you — your explicit receipt of this session change has been recorded.');
    }

    public function callFollowup(Request $request, SessionChangeRevision $revision, SessionChangeReceipt $receipt): RedirectResponse
    {
        $session = $revision->session()->with('group')->firstOrFail();
        $user = $request->user();
        $allowed = LearningAccess::manager($user)
            || CentreManagerAccess::workspace($user)
            || ($session->cover_tutor_id && (int) $session->cover_tutor_id === (int) $user->id);
        abort_unless($allowed, 403);

        $data = $request->validate([
            'call_outcome' => ['required', 'string', 'max:255'],
            'confirmed' => ['nullable', 'boolean'],
            'escalate' => ['nullable', 'boolean'],
        ]);

        SaveAndNotifyService::recordCallFollowup(
            $revision,
            $receipt,
            $user,
            $data['call_outcome'],
            (bool) ($data['confirmed'] ?? false),
            (bool) ($data['escalate'] ?? false)
        );

        return back()->with('status', 'Call follow-up recorded.');
    }

    /** @return array<string, mixed> */
    private function validatedProposal(Request $request): array
    {
        return $request->validate([
            'save_mode' => ['nullable', 'in:submit,draft'],
            'action' => ['nullable', 'in:edit,cancel,weather_disruption,additional'],
            'session_date' => ['nullable', 'date_format:Y-m-d'],
            'start_time' => ['nullable', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i'],
            'centre_name' => ['nullable', 'string', 'max:120'],
            'room_name' => ['nullable', 'string', 'max:120'],
            'delivery_mode' => ['nullable', 'in:in_person,online,hybrid'],
            'cover_tutor_id' => ['nullable', 'integer', 'exists:users,id'],
            'planned_learning' => ['nullable', 'string', 'max:3000'],
            'internal_note' => ['nullable', 'string', 'max:2000'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'is_emergency' => ['nullable', 'boolean'],
            'affects_attendance_arrangements' => ['nullable', 'boolean'],
            'request_token' => ['nullable', 'string', 'max:64'],
        ]);
    }

    private function staffAllowedForSession(User $user, TrainingSession $session): bool
    {
        if (LearningAccess::manager($user)) {
            return true;
        }
        if ($user->role === 'manager' && CentreManagerAccess::workspace($user)) {
            $policy = CentreManagerAccess::policy($user);
            if ($policy && ($policy['administrator'] || in_array((int) $session->tutor_group_id, $policy['groups'] ?? [], true))) {
                return true;
            }
        }
        $session->loadMissing('group');

        return ((int) ($session->group?->tutor_id ?? 0) === (int) $user->id)
            || ((int) ($session->cover_tutor_id ?? 0) === (int) $user->id);
    }

    private function authoriseStaffForSession(User $user, TrainingSession $session): void
    {
        abort_unless($this->staffAllowedForSession($user, $session), 403);
    }
}
