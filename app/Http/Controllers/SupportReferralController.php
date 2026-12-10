<?php

namespace App\Http\Controllers;

use App\Models\Apprentice;
use App\Models\SupportConcern;
use App\Models\SupportMarkerSchedule71;
use App\Models\SupportPlan;
use App\Models\SupportReferral;
use App\Support\SupportAccess;
use App\Support\SupportRegister71;
use App\Support\SupportRegisterArea;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SupportReferralController extends Controller
{
    private const NON_PLAN_MARKERS = ['IM18', 'IM19', 'IM27', 'IM28', 'IM32', 'IM33'];

    public function store(Request $request, Apprentice $apprentice): RedirectResponse
    {
        abort_unless(SupportAccess::hasRetention($request->user(), $apprentice), 403);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
            'request_token' => ['required', 'string', 'max:64'],
        ]);

        $reason = trim($data['reason']);
        $token = trim($data['request_token']);

        $result = DB::transaction(function () use ($request, $apprentice, $reason, $token): string {
            $locked = Apprentice::whereKey($apprentice->id)->lockForUpdate()->firstOrFail();
            abort_unless(SupportAccess::hasRetention($request->user(), $locked), 403);

            $byToken = SupportReferral::where('request_token', $token)->first();
            if ($byToken) {
                return 'duplicate_token';
            }

            $existingPending = SupportReferral::where('apprentice_id', $locked->id)
                ->where('status', SupportReferral::STATUS_PENDING)
                ->first();
            if ($existingPending) {
                return 'already_pending';
            }

            $referral = SupportReferral::create([
                'apprentice_id' => $locked->id,
                'referred_by' => $request->user()->id,
                'reason' => $reason,
                'status' => SupportReferral::STATUS_PENDING,
                'request_token' => $token,
                'version' => 1,
                'history' => [[
                    'event' => 'referral_requested',
                    'by' => $request->user()->id,
                    'at' => now()->toIso8601String(),
                    'reason' => $reason,
                ]],
            ]);

            DB::table('learning_events')->insert([
                'user_id' => $request->user()->id,
                'apprentice_id' => $locked->id,
                'kind' => 'support',
                'record_id' => $referral->id,
                'event' => 'support_referral_requested',
                'created_at' => now(),
            ]);

            return 'created';
        });

        $message = match ($result) {
            'duplicate_token' => 'Support referral was already submitted.',
            'already_pending' => 'A support referral is already awaiting Support review for this apprentice.',
            default => 'Support referral sent to the Support Register referrals queue.',
        };

        return back()->with('status', $message);
    }

    public function review(Request $request, SupportReferral $referral): RedirectResponse
    {
        $apprentice = $referral->apprentice;
        abort_unless(SupportAccess::hasSupport($request->user(), $apprentice), 403);

        $allCodes = SupportRegister71::codes();
        $supportCodes = array_keys(SupportRegisterArea::codesForArea(SupportRegisterArea::SUPPORT, $allCodes));

        $data = $request->validate([
            'version' => ['required', 'integer'],
            'decision' => ['required', Rule::in(['link_existing', 'open_plan', 'decline'])],
            'outcome_note' => ['required', 'string', 'max:2000'],
            'support_plan_id' => ['nullable', 'integer'],
            'marker_code' => ['nullable', Rule::in($supportCodes)],
            'marker_note' => ['nullable', 'string', 'max:2000'],
            'marker_interval' => ['nullable', Rule::in(array_keys(SupportRegister71::INTERVALS))],
        ]);

        $redirectToNewPlan = false;
        $linkedPlanId = null;

        DB::transaction(function () use ($request, $referral, $apprentice, $data, &$redirectToNewPlan, &$linkedPlanId): void {
            $lockedApprentice = Apprentice::whereKey($apprentice->id)->lockForUpdate()->firstOrFail();
            abort_unless(SupportAccess::hasSupport($request->user(), $lockedApprentice), 403);

            $ref = SupportReferral::whereKey($referral->id)->lockForUpdate()->firstOrFail();
            if ($ref->version !== (int) $data['version']) {
                throw ValidationException::withMessages(['version' => 'This referral changed while you were reviewing it. Reload and try again.']);
            }
            if ($ref->status !== SupportReferral::STATUS_PENDING) {
                throw ValidationException::withMessages(['decision' => 'This referral has already been reviewed.']);
            }

            $decision = $data['decision'];
            $outcomeNote = trim($data['outcome_note']);
            $history = $ref->history ?? [];

            if ($decision === 'link_existing') {
                $planQuery = SupportPlan::where('apprentice_id', $lockedApprentice->id)
                    ->where('status', '!=', 'Closed');
                if (! empty($data['support_plan_id'])) {
                    $planQuery->whereKey((int) $data['support_plan_id']);
                }
                $plan = $planQuery->latest('id')->first();
                if (! $plan) {
                    throw ValidationException::withMessages([
                        'support_plan_id' => 'No existing open Support Plan was found for this apprentice.',
                    ]);
                }

                $ref->status = SupportReferral::STATUS_LINKED_EXISTING;
                $ref->support_plan_id = $plan->id;
                $linkedPlanId = $plan->id;
            } elseif ($decision === 'open_plan') {
                $markerCode = $data['marker_code'] ?? null;
                if ($markerCode) {
                    if (in_array($markerCode, self::NON_PLAN_MARKERS, true)) {
                        throw ValidationException::withMessages([
                            'marker_code' => $markerCode.' cannot be used to open a Support Plan. Choose an active Support marker.',
                        ]);
                    }
                    $alreadyOpen = SupportConcern::where('apprentice_id', $lockedApprentice->id)
                        ->where('code', $markerCode)
                        ->where('status', '!=', 'Closed')
                        ->first();
                    if (! $alreadyOpen) {
                        SupportRegister71::addMarker($request->user(), $lockedApprentice, [
                            'code' => $markerCode,
                            'interval_key' => $data['marker_interval'] ?? 'monthly',
                            'owner_id' => $request->user()->id,
                            'note' => trim((string) ($data['marker_note'] ?? '')) ?: $ref->reason,
                            'register_area' => SupportRegisterArea::SUPPORT,
                            'expected_area' => SupportRegisterArea::SUPPORT,
                        ]);
                    }
                }

                $activeSupportMarker = SupportConcern::where('apprentice_id', $lockedApprentice->id)
                    ->where('status', '!=', 'Closed')
                    ->whereNotNull('code')
                    ->whereNotIn('code', self::NON_PLAN_MARKERS)
                    ->get()
                    ->first(fn (SupportConcern $c) => SupportRegisterArea::forConcern($c) === SupportRegisterArea::SUPPORT);

                if (! $activeSupportMarker) {
                    $hasBulkSupportMarker = DB::table('apprentice_markers')
                        ->where('apprentice_id', $lockedApprentice->id)
                        ->whereNotIn('code', self::NON_PLAN_MARKERS)
                        ->get(['code', 'register_area'])
                        ->contains(fn ($m) => SupportRegisterArea::forCode($m->code, $m->register_area) === SupportRegisterArea::SUPPORT);
                    throw ValidationException::withMessages([
                        'marker_code' => $hasBulkSupportMarker
                            ? 'An active classified Support review record is required before opening a new Support Plan. Inclusion markers saved through bulk inclusion do not open a formal Support review record on their own — select a Support marker below to open one.'
                            : 'An active Support marker is required before opening a new Support Plan. Select a Support marker in this workflow.',
                    ]);
                }

                $ref->status = SupportReferral::STATUS_PLAN_OPENED;
                $ref->support_concern_id = $activeSupportMarker->id;
                $existingPlan = SupportPlan::where('apprentice_id', $lockedApprentice->id)
                    ->where('status', '!=', 'Closed')
                    ->latest('id')
                    ->first();
                if ($existingPlan) {
                    $ref->support_plan_id = $existingPlan->id;
                    $linkedPlanId = $existingPlan->id;
                } else {
                    $redirectToNewPlan = true;
                }
            } else {
                $ref->status = SupportReferral::STATUS_DECLINED;
            }

            $ref->outcome_note = $outcomeNote;
            $ref->reviewed_by = $request->user()->id;
            $ref->reviewed_at = now();
            $ref->version++;
            $history[] = [
                'event' => 'referral_reviewed',
                'decision' => $decision,
                'status' => $ref->status,
                'outcome_note' => $outcomeNote,
                'support_plan_id' => $ref->support_plan_id,
                'support_concern_id' => $ref->support_concern_id,
                'by' => $request->user()->id,
                'at' => now()->toIso8601String(),
            ];
            $ref->history = $history;
            $ref->save();

            DB::table('learning_events')->insert([
                'user_id' => $request->user()->id,
                'apprentice_id' => $lockedApprentice->id,
                'kind' => 'support',
                'record_id' => $ref->id,
                'event' => 'support_referral_reviewed_'.$ref->status,
                'created_at' => now(),
            ]);
        });

        if ($redirectToNewPlan) {
            return to_route('support.plan.new', [$apprentice, 'register' => SupportRegisterArea::SUPPORT])
                ->with('status', 'Referral accepted with an active Support marker. Complete and save the new Support Plan below.');
        }

        if ($linkedPlanId !== null) {
            return to_route('support.worklist', ['register' => SupportRegisterArea::SUPPORT, 'view' => 'needs-review'])
                ->with('status', 'Referral outcome saved and linked to Support Plan #'.$linkedPlanId.'.');
        }

        return to_route('support.worklist', ['register' => SupportRegisterArea::SUPPORT, 'view' => 'needs-review'])
            ->with('status', 'Referral outcome recorded.');
    }

    public function assignIm40Register(Request $request, SupportConcern $concern): RedirectResponse
    {
        abort_unless(SupportAccess::lead($request->user(), $concern->apprentice), 403);

        $data = $request->validate([
            'register_area' => ['required', Rule::in([SupportRegisterArea::SUPPORT, SupportRegisterArea::RETENTION])],
        ]);

        DB::transaction(function () use ($request, $concern, $data): void {
            $c = SupportConcern::whereKey($concern->id)->lockForUpdate()->firstOrFail();
            abort_unless(SupportAccess::lead($request->user(), $c->apprentice), 403);
            if ($c->code !== SupportRegisterArea::OTHER_CODE) {
                throw ValidationException::withMessages(['register_area' => 'Only IM40 (Other) records can be manually routed.']);
            }

            $area = $data['register_area'];
            $history = $c->history ?? [];
            $history[] = [
                'event' => 'im40_register_assigned',
                'before' => $c->register_area,
                'after' => $area,
                'by' => $request->user()->id,
                'at' => now()->toIso8601String(),
            ];
            $c->register_area = $area;
            $c->history = $history;
            $c->version++;
            $c->save();

            SupportMarkerSchedule71::where('support_concern_id', $c->id)
                ->update(['register_area' => $area]);

            DB::table('apprentice_markers')
                ->where('apprentice_id', $c->apprentice_id)
                ->where('code', SupportRegisterArea::OTHER_CODE)
                ->update(['register_area' => $area, 'updated_at' => now()]);

            DB::table('learning_events')->insert([
                'user_id' => $request->user()->id,
                'apprentice_id' => $c->apprentice_id,
                'kind' => 'support',
                'record_id' => $c->id,
                'event' => 'im40_register_assigned_'.$area,
                'created_at' => now(),
            ]);
        });

        return back()->with('status', 'IM40 (Other) assigned to '.SupportRegisterArea::label($data['register_area']).'.');
    }
}
