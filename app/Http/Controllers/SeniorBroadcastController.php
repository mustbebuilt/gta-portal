<?php

namespace App\Http\Controllers;

use App\Models\SeniorBroadcast;
use App\Models\TutorGroup;
use App\Support\SeniorBroadcastService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class SeniorBroadcastController extends Controller
{
    private const PRIVATE_CACHE = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'same-origin'];

    public function index(Request $request): Response
    {
        abort_unless(SeniorBroadcastService::canBroadcast($request->user()), 403);

        return response()->view('communications.broadcasts', [
            'scopes' => SeniorBroadcastService::SCOPES,
            'groups' => TutorGroup::where('active', true)->orderBy('name')->get(['id', 'name', 'reference']),
            'recent' => SeniorBroadcast::with('actor:id,name')->orderByDesc('id')->limit(10)->get(),
            'preview' => null,
            'input' => [],
        ], 200, self::PRIVATE_CACHE);
    }

    public function preview(Request $request): Response
    {
        abort_unless(SeniorBroadcastService::canBroadcast($request->user()), 403);

        $data = $request->validate([
            'target_scope' => ['required', Rule::in(array_keys(SeniorBroadcastService::SCOPES))],
            'tutor_group_id' => ['nullable', 'integer', 'exists:tutor_groups,id'],
            'centre_name' => ['nullable', 'string', 'max:120'],
            'attendance_date' => ['nullable', 'date_format:Y-m-d'],
            'subject' => ['nullable', 'string', 'max:255'],
            'message' => ['nullable', 'string', 'max:5000'],
            'urgency' => ['nullable', 'in:routine,emergency'],
        ]);

        $preview = SeniorBroadcastService::preview($request->user(), $data['target_scope'], [
            'tutor_group_id' => $data['tutor_group_id'] ?? null,
            'centre_name' => $data['centre_name'] ?? null,
            'attendance_date' => $data['attendance_date'] ?? null,
        ]);

        return response()->view('communications.broadcasts', [
            'scopes' => SeniorBroadcastService::SCOPES,
            'groups' => TutorGroup::where('active', true)->orderBy('name')->get(['id', 'name', 'reference']),
            'recent' => SeniorBroadcast::with('actor:id,name')->orderByDesc('id')->limit(10)->get(),
            'preview' => $preview,
            'input' => $data,
        ], 200, self::PRIVATE_CACHE);
    }

    public function send(Request $request): RedirectResponse
    {
        abort_unless(SeniorBroadcastService::canBroadcast($request->user()), 403);

        $data = $request->validate([
            'target_scope' => ['required', Rule::in(array_keys(SeniorBroadcastService::SCOPES))],
            'tutor_group_id' => ['nullable', 'integer', 'exists:tutor_groups,id'],
            'centre_name' => ['nullable', 'string', 'max:120'],
            'attendance_date' => ['nullable', 'date_format:Y-m-d'],
            'subject' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string', 'max:5000'],
            'urgency' => ['nullable', 'in:routine,emergency'],
            'confirmed' => ['accepted'],
        ]);

        $broadcast = SeniorBroadcastService::send($request->user(), [
            'target_scope' => $data['target_scope'],
            'target_filter' => [
                'tutor_group_id' => $data['tutor_group_id'] ?? null,
                'centre_name' => $data['centre_name'] ?? null,
                'attendance_date' => $data['attendance_date'] ?? null,
            ],
            'subject' => $data['subject'],
            'message' => $data['message'],
            'urgency' => $data['urgency'] ?? 'routine',
            'confirmed' => true,
        ]);

        return to_route('broadcasts.index')->with('status', 'Senior broadcast recorded for '.$broadcast->recipient_count.' recipient(s).');
    }
}
