<?php

namespace App\Http\Middleware;

use App\Support\PortalTerms;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireTermsAcceptance
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return $next($request);
        }

        if ($request->routeIs('terms.*', 'privacy.public', 'accessibility.*', 'logout')) {
            return $next($request);
        }

        if (PortalTerms::isLocked($user)) {
            if ($request->expectsJson() || $request->is('api/*')) {
                abort(403, 'Portal access is locked because the Terms of Use were declined.');
            }

            return to_route('terms.locked');
        }

        $current = PortalTerms::current();
        if ($current && ! PortalTerms::hasAccepted($user, $current)) {
            if ($request->expectsJson() || $request->is('api/*')) {
                abort(403, 'Accept the current GTA Portal Terms of Use before accessing portal data.');
            }
            if ($request->isMethod('GET') && ! $request->session()->has('url.intended')) {
                $request->session()->put('url.intended', $request->fullUrl());
            }

            return to_route('terms.gate');
        }

        return $next($request);
    }
}
