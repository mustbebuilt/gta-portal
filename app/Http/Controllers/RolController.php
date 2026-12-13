<?php

namespace App\Http\Controllers;

use App\Models\Apprentice;
use App\Models\RolReviewAction;
use App\Models\RolRuleVersion;
use App\Models\RolScore;
use App\Support\LearningAccess;
use App\Support\RecentPortalRecords;
use App\Support\RetentionFollowupSignals;
use App\Support\RiskOfLeaving;
use App\Support\SupportAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class RolController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless(SupportAccess::hasRetention($request->user()), 403);

        $activeRule = RiskOfLeaving::ensureActiveRuleVersion($request->user()->id);
        $versions = RolRuleVersion::orderByDesc('id')->get();
        $canManage = LearningAccess::manager($request->user());
        $allowedIds = SupportAccess::ids($request->user());
        $apprentices = Apprentice::with(['tutor', 'programmeRecord', 'groupRecord', 'employerRecord'])
            ->whereIn('id', $allowedIds)
            ->orderBy('last_name')->orderBy('first_name')
            ->get();

        $bandFilter = (string) $request->query('band', 'all');
        $searchFilter = trim((string) $request->query('search', ''));
        $returnUrl = RecentPortalRecords::safeReturnUrl(
            $request->query('return'),
            route('support.worklist', ['register' => 'retention'])
        );

        $scoresByApprentice = $apprentices->isEmpty()
            ? collect()
            : RolScore::whereIn('apprentice_id', $apprentices->pluck('id'))
                ->orderByDesc('calculated_at')
                ->orderByDesc('id')
                ->get()
                ->groupBy('apprentice_id');

        $openActionsByApprentice = $apprentices->isEmpty()
            ? collect()
            : RolReviewAction::whereIn('apprentice_id', $apprentices->pluck('id'))
                ->where('status', RolReviewAction::STATUS_OPEN)
                ->get()
                ->keyBy('apprentice_id');

        $caseloadRows = [];
        $bandCounts = ['all' => 0, 'priority' => 0, 'review' => 0, 'low' => 0, 'unassessed' => 0];
        foreach ($apprentices as $apprentice) {
            $history = $scoresByApprentice->get($apprentice->id, collect());
            $latest = $history->first();
            $movement = RetentionFollowupSignals::scoreMovement($history);
            $bandKey = (! $latest || ! $latest->assessed)
                ? 'unassessed'
                : match ($latest->band) {
                    RolScore::BAND_PRIORITY => 'priority',
                    RolScore::BAND_REVIEW => 'review',
                    default => 'low',
                };

            $bandCounts['all']++;
            $bandCounts[$bandKey] = ($bandCounts[$bandKey] ?? 0) + 1;

            if ($bandFilter !== 'all' && $bandFilter !== $bandKey) {
                continue;
            }
            if ($searchFilter !== '') {
                $haystack = strtolower($apprentice->reference.' '.$apprentice->first_name.' '.$apprentice->last_name.' '.($apprentice->employerLabel() ?? ''));
                $matched = true;
                foreach (preg_split('/\s+/u', strtolower($searchFilter), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $term) {
                    if (! str_contains($haystack, $term)) {
                        $matched = false;
                        break;
                    }
                }
                if (! $matched) {
                    continue;
                }
            }

            $caseloadRows[] = [
                'apprentice' => $apprentice,
                'latest' => $latest,
                'movement' => $movement,
                'band_key' => $bandKey,
                'open_action' => $openActionsByApprentice->get($apprentice->id),
            ];
        }

        usort($caseloadRows, fn (array $x, array $y): int => [
            $y['latest']?->assessed ? (int) $y['latest']->score : -1,
            (string) $x['apprentice']->last_name,
        ] <=> [
            $x['latest']?->assessed ? (int) $x['latest']->score : -1,
            (string) $y['apprentice']->last_name,
        ]);

        $compareId = $request->integer('compare_version');
        $proposed = $compareId
            ? $versions->firstWhere('id', $compareId)
            : $versions->first(fn ($v) => $v->id !== $activeRule->id);

        $comparison = $request->has('compare_version')
            ? RiskOfLeaving::compareVersions($activeRule, $proposed ?? $activeRule, $request->query('as_of') ?: null)
            : null;
        $attendanceComparison = $request->has('compare_version')
            ? RiskOfLeaving::compareMinAttendanceEvidence($activeRule, $request->query('as_of') ?: null, true)
            : null;

        return response()->view('support.rol', [
            'activeRule' => $activeRule,
            'versions' => $versions,
            'proposed' => $proposed,
            'comparison' => $comparison,
            'attendanceComparison' => $attendanceComparison,
            'productionEnabled' => (bool) config('rol.production_enabled', false),
            'canManage' => $canManage,
            'apprentices' => $apprentices,
            'caseloadRows' => $caseloadRows,
            'bandCounts' => $bandCounts,
            'bandFilter' => $bandFilter,
            'searchFilter' => $searchFilter,
            'returnUrl' => $returnUrl,
            'weightLabels' => RiskOfLeaving::WEIGHT_LABELS,
        ], 200, ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'same-origin']);
    }

    public function run(Request $request): RedirectResponse
    {
        abort_unless(LearningAccess::manager($request->user()), 403);
        $data = $request->validate([
            'apprentice_id' => ['nullable', 'integer', 'exists:apprentices,id'],
            'run_key' => ['nullable', 'string', 'max:64'],
            'band' => ['nullable', 'string', 'max:20'],
            'search' => ['nullable', 'string', 'max:100'],
            'return' => ['nullable', 'string', 'max:500'],
        ]);

        $ids = ! empty($data['apprentice_id']) ? [(int) $data['apprentice_id']] : null;
        $summary = RiskOfLeaving::runWeekly($request->user(), $data['run_key'] ?: null, null, $ids);

        return to_route('rol.index', array_filter([
            'band' => $data['band'] ?? null,
            'search' => $data['search'] ?? null,
            'return' => $data['return'] ?? null,
        ]))->with(
            'status',
            'RoL calculation completed ('.$summary['rule_version'].'): '.$summary['processed'].' checked, '
            .$summary['assessed'].' assessed, '.$summary['not_assessed'].' not yet assessed, '
            .$summary['flagged_for_review'].' flagged for Retention review.'
        );
    }

    public function storeVersion(Request $request): RedirectResponse
    {
        abort_unless(LearningAccess::manager($request->user()), 403);
        $data = $request->validate([
            'version_code' => ['required', 'string', 'max:40', 'unique:rol_rule_versions,version_code'],
            'name' => ['required', 'string', 'max:120'],
            'review_threshold' => ['required', 'integer', 'between:1,99'],
            'priority_threshold' => ['required', 'integer', 'between:1,99'],
            'lookback_months' => ['required', 'integer', 'between:1,36'],
            'min_attendance_sessions' => ['required', 'integer', 'between:1,50'],
            'change_notes' => ['nullable', 'string', 'max:2000'],
            'weights' => ['required', 'array'],
            'activate' => ['nullable', 'boolean'],
            'band' => ['nullable', 'string', 'max:20'],
            'search' => ['nullable', 'string', 'max:100'],
            'return' => ['nullable', 'string', 'max:500'],
        ]);

        $version = RiskOfLeaving::createVersion($request->user(), $data, (bool) ($data['activate'] ?? false));

        return to_route('rol.index', array_filter([
            'compare_version' => $version->id,
            'band' => $data['band'] ?? null,
            'search' => $data['search'] ?? null,
            'return' => $data['return'] ?? null,
        ]))->with('status', 'RoL rule version '.$version->version_code.' saved ('.$version->status.').');
    }

    public function activateVersion(Request $request, RolRuleVersion $version): RedirectResponse
    {
        abort_unless(LearningAccess::manager($request->user()), 403);
        RiskOfLeaving::activateVersion($request->user(), $version);

        return to_route('rol.index', array_filter($request->only(['band', 'search', 'return'])))
            ->with('status', 'RoL rule version '.$version->version_code.' is now active prospectively. Historical scores retain their original version.');
    }

    public function closeAction(Request $request, RolReviewAction $action): RedirectResponse
    {
        abort_unless(SupportAccess::hasRetention($request->user(), $action->apprentice), 403);
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'closure_note' => ['required', 'string', 'max:2000'],
        ]);
        RiskOfLeaving::closeAction($request->user(), $action, $data['closure_note'], (int) $data['version']);

        return back()->with('status', 'Automatic Retention review action closed.');
    }
}
