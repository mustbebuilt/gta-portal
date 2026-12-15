<?php

namespace App\Http\Controllers;

use App\Models\Apprentice;
use App\Models\SupportConcern;
use App\Support\ConfidentialSupportMessaging;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ConfidentialSupportMessageController extends Controller
{
    private const PRIVATE_CACHE = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'same-origin'];

    public function staffIndex(Request $request, Apprentice $apprentice): Response
    {
        abort_unless(ConfidentialSupportMessaging::canStaffAccess($request->user(), $apprentice), 403);

        $messages = ConfidentialSupportMessaging::thread($request->user(), $apprentice);
        $concerns = SupportConcern::where('apprentice_id', $apprentice->id)
            ->orderByDesc('id')
            ->limit(25)
            ->get(['id', 'code', 'status', 'urgency']);

        return response()->view('support.private-messages', [
            'apprentice' => $apprentice,
            'messages' => $messages,
            'concerns' => $concerns,
        ], 200, self::PRIVATE_CACHE);
    }

    public function staffStore(Request $request, Apprentice $apprentice): RedirectResponse
    {
        abort_unless(ConfidentialSupportMessaging::canStaffAccess($request->user(), $apprentice), 403);

        $data = $request->validate([
            'body' => ['required', 'string', 'max:3000'],
            'support_concern_id' => ['nullable', 'integer', 'exists:support_concerns,id'],
            'is_urgent_safeguarding' => ['nullable', 'boolean'],
        ]);

        $concern = ! empty($data['support_concern_id'])
            ? SupportConcern::findOrFail((int) $data['support_concern_id'])
            : null;

        ConfidentialSupportMessaging::send(
            $request->user(),
            $apprentice,
            $data['body'],
            $concern,
            (bool) ($data['is_urgent_safeguarding'] ?? false)
        );

        return back()->with('status', 'Confidential message recorded. Only a non-sensitive sign-in prompt is sent externally.');
    }

    public function apprenticeIndex(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user->role === 'apprentice', 403);

        $apprentice = Apprentice::where('user_id', $user->id)->firstOrFail();
        $messages = ConfidentialSupportMessaging::thread($user, $apprentice);

        return response()->view('support.apprentice-private-messages', [
            'apprentice' => $apprentice,
            'messages' => $messages,
        ], 200, self::PRIVATE_CACHE);
    }

    public function apprenticeReply(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->role === 'apprentice', 403);

        $apprentice = Apprentice::where('user_id', $user->id)->firstOrFail();
        $data = $request->validate([
            'body' => ['required', 'string', 'max:3000'],
        ]);

        ConfidentialSupportMessaging::send($user, $apprentice, $data['body']);

        return back()->with('status', 'Private message sent to your GTA Support contact.');
    }
}
