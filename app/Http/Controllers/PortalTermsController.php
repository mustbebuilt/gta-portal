<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\PortalTerms;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class PortalTermsController extends Controller
{
    public function showPublic(): View
    {
        $terms = PortalTerms::publicCurrent();

        return view('terms.public', compact('terms'));
    }

    public function locked(): View
    {
        $terms = PortalTerms::publicCurrent();

        return view('terms.locked', compact('terms'));
    }

    public function gate(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        if (PortalTerms::isLocked($user)) {
            return to_route('terms.locked');
        }

        $terms = PortalTerms::current();
        if (! $terms || PortalTerms::hasAccepted($user, $terms)) {
            return to_route('home.index');
        }

        return view('terms.gate', compact('terms'));
    }

    public function accept(Request $request): RedirectResponse
    {
        $rules = [
            'terms_version_id' => ['required', 'uuid'],
            'body_hash' => ['required', 'string', 'size:64'],
        ];
        if ($request->boolean('require_statements')) {
            $rules['terms_agreed'] = ['accepted'];
            $rules['privacy_acknowledged'] = ['accepted'];
        }
        $data = $request->validate($rules, [
            'terms_agreed.accepted' => 'Confirm that you have read and agree to the GTA Portal Terms of Use.',
            'privacy_acknowledged.accepted' => 'Confirm that you acknowledge the GTA Privacy Statement.',
        ]);

        PortalTerms::accept($request, $request->user(), $data['terms_version_id'], $data['body_hash']);

        if ($request->boolean('require_statements') && \App\Support\PortalPrivacy::enabled()) {
            $privacy = \App\Support\PortalPrivacy::current();
            $freshUser = $request->user()->fresh();
            if ($privacy && ! \App\Support\PortalPrivacy::acknowledged($freshUser, $privacy) && ! \App\Support\PortalPrivacy::open($freshUser)) {
                \App\Support\PortalPrivacy::acknowledge($freshUser, (int) $freshUser->auth_version, $privacy->id, $privacy->body_hash);
            }
        }

        $pulled = $request->session()->pull('url.intended');
        $intended = \App\Support\RecentPortalRecords::safeReturnUrl(is_string($pulled) ? $pulled : null, '');
        if ($intended !== '' && $intended !== route('terms.gate')) {
            return redirect()->to($intended)->with('status', 'Terms of Use accepted.');
        }

        return to_route('home.index')->with('status', 'Terms of Use accepted.');
    }

    public function declineConfirm(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        if (PortalTerms::isLocked($user)) {
            return to_route('terms.locked');
        }

        $terms = PortalTerms::current();
        if (! $terms) {
            return to_route('home.index');
        }

        return view('terms.decline', compact('terms'));
    }

    public function decline(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'terms_version_id' => ['required', 'uuid'],
            'body_hash' => ['required', 'string', 'size:64'],
        ]);

        PortalTerms::declineAndLock($request, $request->user(), $data['terms_version_id'], $data['body_hash']);

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return to_route('terms.locked');
    }

    public function reopen(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        PortalTerms::reopen($request, $request->user(), $user, $data['reason']);

        return back()->with('status', 'Terms of Use decision reopened. Portal access remains locked until the user personally accepts the current required version.');
    }

    public function reconsider(Request $request): RedirectResponse
    {
        $user = $request->user();
        if (! PortalTerms::isLocked($user)) {
            return to_route('terms.gate');
        }

        PortalTerms::reconsider($request, $user);

        return to_route('terms.gate')->with('status', 'You can now review and decide on the GTA Portal Terms of Use.');
    }
}
