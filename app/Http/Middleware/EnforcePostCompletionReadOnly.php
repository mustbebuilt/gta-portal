<?php

namespace App\Http\Middleware;

use App\Models\Apprentice;
use App\Models\PostCompletionAccess;
use App\Support\UkWorkingCalendar;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

/**
 * Patch 08.2 Decision 6 (CN-36, QA-10):
 * Enforces 12-month post-completion read-only access for confirmed successful completers
 * (blocks all portal writes within 12 months and hard-blocks portal/direct links after 12 months),
 * while allowing passwordless scoped destination survey tokens to work independently.
 */
class EnforcePostCompletionReadOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('destination-update.*', 'logout', 'login*', 'privacy.public', 'terms.public', 'accessibility.*')) {
            return $next($request);
        }

        $user = $request->user();
        if (! $user || $user->role !== 'apprentice' || ! Schema::hasTable('post_completion_access')) {
            return $next($request);
        }

        $access = PostCompletionAccess::where('user_id', $user->id)->first();
        if (! $access) {
            $apprenticeId = Apprentice::where('user_id', $user->id)->value('id');
            if ($apprenticeId) {
                $access = PostCompletionAccess::where('apprentice_id', $apprenticeId)->first();
            }
        }

        if (! $access) {
            return $next($request);
        }

        $todayUk = UkWorkingCalendar::toUk(now())->startOfDay();
        $expired = $access->outcome_group !== 'completer'
            || ! $access->read_only_until
            || $todayUk->gt(CarbonImmutable::parse($access->read_only_until->toDateString(), UkWorkingCalendar::TIMEZONE)->startOfDay());

        if ($expired) {
            abort(403, 'Your post-completion GTA Portal access window has ended. Destination survey links remain accessible separately.');
        }

        if (! in_array($request->method(), ['GET', 'HEAD'], true)) {
            abort(403, 'Your GTA Portal account is in 12-month post-completion read-only mode.');
        }

        return $next($request);
    }
}
