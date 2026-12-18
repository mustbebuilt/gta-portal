<?php

namespace App\Http\Controllers;

use App\Models\{Apprentice, Employer, EmployerApprenticeGrant, ProgrammeOutcome, ScheduledEmployerTransfer};
use App\Support\AssignmentHistory;
use App\Support\EmployerActions;
use App\Support\EmployerTransferService;
use App\Support\EntryContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use App\Support\EmployerWorkflow68;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class EmployerSetup68Controller extends Controller
{
    public function show(Request $request)
    {
        abort_unless($request->user()->can('create', Apprentice::class), 403);
        $input = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'link' => ['nullable', 'integer', 'min:1'],
            'apprentice' => ['nullable', 'integer', 'min:1', 'required_with:link_selection'],
        ]);
        $ineligibleIds = ProgrammeOutcome::get(['apprentice_id', 'context'])
            ->filter(fn (ProgrammeOutcome $o): bool => in_array($o->context['status'] ?? null, ['Completed', 'Withdrawn', 'Transferred'], true)
                || ! empty($o->context['epa_closure']['closed_at'])
                || ! empty($o->context['epa_closure']['archived_at']))
            ->pluck('apprentice_id')
            ->unique()
            ->values()
            ->all();
        $person = isset($input['apprentice'])
            ? Apprentice::visibleTo($request->user())->whereNotIn('id', $ineligibleIds)->findOrFail($input['apprentice'])
            : null;
        $search = trim($input['search'] ?? '');
        $matches = $search === '' ? collect() : Employer::where(fn ($query) => $query
            ->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)).'%'])
            ->orWhereRaw('UPPER(reference)=?', [strtoupper($search)]))->limit(20)->get();
        $employer = isset($input['link']) ? Employer::where('active', true)->findOrFail($input['link']) : null;
        $people = $employer ? Apprentice::visibleTo($request->user())
            ->whereNotIn('id', $ineligibleIds) : null;

        if ($employer && $person) {
            return to_route('apprentices.edit', ['apprentice'=>$person, 'link_employer'=>$employer->id]);
        }

        $choices = $person && ! $employer ? Employer::where('active', true)->where('id', '!=', $person->employer_id ?? 0)
            ->orderBy('name')->orderBy('reference')->get(['id', 'name', 'reference', 'record_version']) : collect();

        $scheduledTransfers = $person
            ? ScheduledEmployerTransfer::with('toEmployer:id,name,reference')
                ->where('apprentice_id', $person->id)
                ->where('status', 'scheduled')
                ->orderBy('effective_on')
                ->get()
            : collect();

        $impactSummary = null;
        if ($person) {
            $previewTarget = $employer ?? $choices->first() ?? new Employer(['name' => 'Selected target employer', 'reference' => 'TARGET']);
            $impactSummary = EmployerTransferService::preview($person, $previewTarget, today()->toDateString());
        }

        return response()->view('setup68.employer', [
            'choices' => $choices,
            'token' => old('token', (string) Str::uuid()),
            'matches' => $matches,
            'apprentice' => $person,
            'employer' => $employer,
            'impactSummary' => $impactSummary,
            'scheduledTransfers' => $scheduledTransfers,
            'people' => $people?->orderBy('last_name')->orderBy('first_name')->get(['id', 'first_name', 'last_name', 'reference']),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function change(Request $request, Apprentice $apprentice)
    {
        Gate::authorize('update', $apprentice);
        if ($request->has('employer_choice')) {
            $choice = $request->validate(['employer_choice' => ['required', 'string', 'regex:/^[1-9][0-9]{0,18}:[1-9][0-9]{0,18}$/D']]);
            [$id, $version] = explode(':', $choice['employer_choice']);
            $request->merge(['employer_id' => $id, 'employer_version' => $version]);
        }
        $rules = [
            'version' => ['required', 'integer', 'min:1'],
            'employer_id' => ['required', 'integer', 'min:1'],
            'employer_version' => ['required', 'integer', 'min:1'],
            'effective_on' => ['required', 'date_format:Y-m-d'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
        if ($request->boolean('require_confirmation')) {
            $rules['confirm_transfer'] = ['accepted'];
        }
        $input = $request->validate($rules, [
            'confirm_transfer.accepted' => 'Confirm that you have checked the employer transfer impact preview before saving.',
        ]);

        $employer = Employer::whereKey($input['employer_id'])->firstOrFail();
        $outcome = EmployerTransferService::scheduleOrApply(
            $request->user(),
            (int) $request->session()->get('auth_version'),
            $apprentice,
            $employer,
            (int) $input['version'],
            (int) $input['employer_version'],
            $input['effective_on'],
            $input['reason'] ?? null,
        );

        if ($outcome === 'scheduled') {
            return to_route('employer68.show', ['apprentice' => $apprentice->id])
                ->with('status', 'Employer transfer scheduled for '.$input['effective_on'].'. Former workplace access remains active until that date.');
        }

        return to_route('apprentices.edit', ['apprentice' => $apprentice, 'link_employer' => $input['employer_id']])
            ->with('status', 'Employer link saved.');
    }

    public function store(Request $r)
    {
        $v = $r->validate(['token'=>['required','uuid'],'data'=>['required','array'],'apprentice'=>['nullable','integer']]);
        $person = isset($v['apprentice']) ? Apprentice::visibleTo($r->user())
            ->whereNotIn('id', ProgrammeOutcome::closed()->select('apprentice_id'))->findOrFail($v['apprentice']) : null;
        $e = EmployerWorkflow68::create($r->user(), (int) $r->session()->get('auth_version'), $v['token'], $v['data']);

        if ($person) {
            return to_route('apprentices.edit', ['apprentice' => $person, 'link_employer' => $e->id])
                ->with('status', 'Employer created. Confirm the link below.');
        }

        return to_route('directories.show', ['employers', $e])->with('status', 'Employer created.');
    }
}
