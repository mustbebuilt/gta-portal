<?php

namespace App\Http\Controllers;

use App\Models\Apprentice;
use App\Models\RolReviewAction;
use App\Models\RolRuleVersion;
use App\Support\LearningAccess;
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
        $apprentices = Apprentice::whereIn('id', $allowedIds)
            ->orderBy('last_name')->orderBy('first_name')
            ->get(['id', 'reference', 'first_name', 'last_name']);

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
            'weightLabels' => RiskOfLeaving::WEIGHT_LABELS,
        ], 200, ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'same-origin']);
    }

    public function run(Request $request): RedirectResponse
    {
        abort_unless(LearningAccess::manager($request->user()), 403);
        $data = $request->validate([
            'apprentice_id' => ['nullable', 'integer', 'exists:apprentices,id'],
            'run_key' => ['nullable', 'string', 'max:64'],
        ]);

        $ids = ! empty($data['apprentice_id']) ? [(int) $data['apprentice_id']] : null;
        $summary = RiskOfLeaving::runWeekly($request->user(), $data['run_key'] ?: null, null, $ids);

        return to_route('rol.index')->with(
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
        ]);

        $version = RiskOfLeaving::createVersion($request->user(), $data, (bool) ($data['activate'] ?? false));

        return to_route('rol.index', ['compare_version' => $version->id])
            ->with('status', 'RoL rule version '.$version->version_code.' saved ('.$version->status.').');
    }

    public function activateVersion(Request $request, RolRuleVersion $version): RedirectResponse
    {
        abort_unless(LearningAccess::manager($request->user()), 403);
        RiskOfLeaving::activateVersion($request->user(), $version);

        return to_route('rol.index')->with('status', 'RoL rule version '.$version->version_code.' is now active prospectively. Historical scores retain their original version.');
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
