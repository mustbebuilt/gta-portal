<?php

namespace App\Http\Controllers;

use App\Models\Apprentice;
use App\Support\DestinationSurveyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class DestinationSurveyController extends Controller
{
    private const PUBLIC_CACHE = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer'];

    public function storePostCompletion(Request $request, Apprentice $apprentice): RedirectResponse
    {
        abort_unless(in_array($request->user()->role, ['admin', 'ceo'], true), 403);

        $data = $request->validate([
            'outcome_group' => ['required', Rule::in([DestinationSurveyService::OUTCOME_COMPLETER, DestinationSurveyService::OUTCOME_EARLY_LEAVER])],
            'confirmed_exit_date' => ['required', 'date_format:Y-m-d'],
            'certificate_arrangements' => ['nullable', 'string', 'max:255'],
            'contact_agreed' => ['nullable', 'boolean'],
        ]);

        DestinationSurveyService::recordExitAndSchedule(
            $apprentice,
            $request->user(),
            $data['outcome_group'],
            $data['confirmed_exit_date'],
            [
                'certificate_arrangements' => $data['certificate_arrangements'] ?? null,
                'contact_agreed' => array_key_exists('contact_agreed', $data) ? (bool) $data['contact_agreed'] : true,
            ]
        );

        return back()->with('status', 'Post-programme completion/exit status recorded and 30d/6m/12m destination stages scheduled.');
    }

    public function show(Request $request, string $token): Response
    {
        $stage = DestinationSurveyService::findByValidToken($token);
        if (! $stage) {
            return response()->view('destinations.public-survey', [
                'state' => 'invalid',
                'stage' => null,
                'token' => $token,
                'activities' => DestinationSurveyService::MAIN_ACTIVITIES,
            ], 410, self::PUBLIC_CACHE);
        }

        if ($stage->status === 'responded') {
            return response()->view('destinations.public-survey', [
                'state' => 'already_responded',
                'stage' => $stage,
                'token' => $token,
                'activities' => DestinationSurveyService::MAIN_ACTIVITIES,
            ], 200, self::PUBLIC_CACHE);
        }

        return response()->view('destinations.public-survey', [
            'state' => 'open',
            'stage' => $stage,
            'token' => $token,
            'activities' => DestinationSurveyService::MAIN_ACTIVITIES,
        ], 200, self::PUBLIC_CACHE);
    }

    public function submit(Request $request, string $token): Response
    {
        $stage = DestinationSurveyService::findByValidToken($token);
        if (! $stage) {
            return response()->view('destinations.public-survey', [
                'state' => 'invalid',
                'stage' => null,
                'token' => $token,
                'activities' => DestinationSurveyService::MAIN_ACTIVITIES,
            ], 410, self::PUBLIC_CACHE);
        }

        $data = $request->validate([
            'now' => ['required', Rule::in(array_keys(DestinationSurveyService::MAIN_ACTIVITIES))],
            'industry' => ['nullable', Rule::in(['yes', 'no'])],
            'promoted' => ['nullable', 'boolean'],
            'wants_careers_advice' => ['nullable', 'boolean'],
            'wants_further_training' => ['nullable', 'boolean'],
        ]);

        DestinationSurveyService::submit($stage, $data);

        return response()->view('destinations.public-survey', [
            'state' => 'thank_you',
            'stage' => $stage->fresh(),
            'token' => $token,
            'activities' => DestinationSurveyService::MAIN_ACTIVITIES,
        ], 200, self::PUBLIC_CACHE);
    }

    public function optOut(Request $request, string $token): Response
    {
        $stage = DestinationSurveyService::findByValidToken($token);
        if (! $stage) {
            return response()->view('destinations.public-survey', [
                'state' => 'invalid',
                'stage' => null,
                'token' => $token,
                'activities' => DestinationSurveyService::MAIN_ACTIVITIES,
            ], 410, self::PUBLIC_CACHE);
        }

        DestinationSurveyService::optOut($stage);

        return response()->view('destinations.public-survey', [
            'state' => 'opted_out',
            'stage' => null,
            'token' => $token,
            'activities' => DestinationSurveyService::MAIN_ACTIVITIES,
        ], 200, self::PUBLIC_CACHE);
    }
}
