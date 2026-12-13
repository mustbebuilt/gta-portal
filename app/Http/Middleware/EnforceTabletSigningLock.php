<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Locks staff navigation to the supervised tablet signing view until staff re-authenticates.
 */
class EnforceTabletSigningLock
{
    public function handle(Request $request, Closure $next): Response
    {
        $lock = $request->session()->get('tablet_signing_lock');
        if (! is_array($lock) || empty($lock['packet_id']) || ! $request->user()) {
            return $next($request);
        }

        if ($request->routeIs(
            'electronic-reviews.tablet',
            'electronic-reviews.tablet.sign',
            'electronic-reviews.tablet.exit',
        )) {
            return $next($request);
        }

        return redirect()
            ->route('electronic-reviews.tablet', $lock['packet_id'])
            ->with('status', 'Staff menu is locked during tablet signing. Re-enter your staff password to return.');
    }
}
