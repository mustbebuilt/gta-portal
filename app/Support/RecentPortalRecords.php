<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

class RecentPortalRecords
{
    public const MAX_RECENT = 5;

    public static function recordApprentice(Request $request, Apprentice $apprentice): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $existing = array_values(array_filter(
            array_map('intval', (array) $request->session()->get('recent_apprentice_ids', [])),
            fn (int $id): bool => $id > 0 && $id !== (int) $apprentice->id
        ));

        array_unshift($existing, (int) $apprentice->id);
        $request->session()->put('recent_apprentice_ids', array_slice($existing, 0, self::MAX_RECENT));
    }

    /**
     * Reauthorise every stored recent apprentice ID against the current user's live role and scope.
     * Unauthorised IDs are pruned immediately so role/employer/caseload changes never leak stale records.
     *
     * @return Collection<int, Apprentice>
     */
    public static function apprentices(User $user, Request $request): Collection
    {
        if (! $user->active || ! $request->hasSession() || ! Gate::forUser($user)->allows('viewAny', Apprentice::class)) {
            if ($request->hasSession()) {
                $request->session()->forget('recent_apprentice_ids');
            }

            return collect();
        }

        $rawIds = array_values(array_unique(array_filter(
            array_map('intval', (array) $request->session()->get('recent_apprentice_ids', [])),
            fn (int $id): bool => $id > 0
        )));

        if ($rawIds === []) {
            return collect();
        }

        $closedIds = \App\Models\ProgrammeOutcome::whereIn('apprentice_id', $rawIds)
            ->get(['apprentice_id', 'context'])
            ->filter(fn ($o): bool => in_array($o->context['status'] ?? null, ['Completed', 'Withdrawn', 'Transferred'], true))
            ->pluck('apprentice_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $visible = Apprentice::visibleTo($user)
            ->whereIn('id', $rawIds)
            ->get(['id', 'reference', 'first_name', 'last_name', 'tutor_id', 'employer_id', 'tutor_group_id', 'user_id'])
            ->reject(fn (Apprentice $apprentice): bool => in_array((int) $apprentice->id, $closedIds, true))
            ->filter(fn (Apprentice $apprentice): bool => Gate::forUser($user)->allows('view', $apprentice))
            ->keyBy('id');

        $ordered = collect($rawIds)
            ->map(fn (int $id): ?Apprentice => $visible->get($id))
            ->filter()
            ->values();

        $authorisedIds = $ordered->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if ($authorisedIds !== $rawIds) {
            $request->session()->put('recent_apprentice_ids', $authorisedIds);
        }

        return $ordered;
    }

    public static function sidebarCollapsed(Request $request): bool
    {
        if (! $request->hasSession()) {
            return false;
        }

        return (bool) $request->session()->get('nav_sidebar_collapsed', false);
    }

    /**
     * Track and reauthorise the current / last visited navigation area across role switches.
     *
     * @param  array<string, mixed>  $menu
     * @return array{collapsed: bool, last_area: array{label: string, href: string}|null}
     */
    public static function syncLayoutState(User $user, Request $request, array $menu): array
    {
        $collapsed = self::sidebarCollapsed($request);
        if (! $request->hasSession()) {
            return ['collapsed' => $collapsed, 'last_area' => null];
        }

        $authorisedLinks = collect($menu['daily'] ?? [])
            ->merge(collect($menu['sections'] ?? [])->pluck('links')->collapse());
        if (! empty($menu['help'])) {
            $authorisedLinks->push($menu['help']);
        }

        $allowedByHref = $authorisedLinks->keyBy('href');
        $currentHref = $menu['currentUrl'] ?? null;

        if ($currentHref && $allowedByHref->has($currentHref)) {
            $activeItem = $allowedByHref->get($currentHref);
            $area = [
                'label' => FriendlyTheme117::label((string) ($activeItem['label'] ?? 'Home')),
                'href' => (string) $currentHref,
            ];
            $request->session()->put('nav_last_area', $area);

            return ['collapsed' => $collapsed, 'last_area' => $area];
        }

        $stored = $request->session()->get('nav_last_area');
        if (is_array($stored) && isset($stored['href']) && $allowedByHref->has($stored['href'])) {
            $item = $allowedByHref->get($stored['href']);
            $area = [
                'label' => FriendlyTheme117::label((string) ($item['label'] ?? $stored['label'] ?? 'Home')),
                'href' => (string) $stored['href'],
            ];
            $request->session()->put('nav_last_area', $area);

            return ['collapsed' => $collapsed, 'last_area' => $area];
        }

        $request->session()->forget('nav_last_area');

        return ['collapsed' => $collapsed, 'last_area' => null];
    }

    public static function safeReturnUrl(?string $candidate, string $fallback): string
    {
        if (! is_string($candidate) || trim($candidate) === '') {
            return $fallback;
        }

        $candidate = trim($candidate);
        if (str_starts_with($candidate, '/') && ! str_starts_with($candidate, '//') && ! str_contains($candidate, '\\')) {
            return $candidate;
        }

        $appRoot = rtrim(url('/'), '/');
        if ($appRoot !== '' && (
            $candidate === $appRoot
            || str_starts_with($candidate, $appRoot.'/')
            || str_starts_with($candidate, $appRoot.'?')
            || str_starts_with($candidate, $appRoot.'#')
        )) {
            return $candidate;
        }

        return $fallback;
    }
}
