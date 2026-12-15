<?php

namespace App\Http\Controllers;

use App\Support\DestinationOutcomesReportService;
use App\Support\DestinationSurveyService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class DestinationOutcomesReportController extends Controller
{
    private const PRIVATE_CACHE = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'same-origin'];

    public function index(Request $request): Response
    {
        abort_unless(DestinationOutcomesReportService::canView($request->user()), 403);

        $filters = $request->validate([
            'programme_id' => ['nullable', 'integer', 'min:1'],
            'tutor_group_id' => ['nullable', 'integer', 'min:1'],
            'employer_id' => ['nullable', 'integer', 'min:1'],
            'exit_year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'stage' => ['nullable', Rule::in(['all', ...array_keys(DestinationSurveyService::STAGES)])],
        ]);

        $report = DestinationOutcomesReportService::build($request->user(), $filters);

        return response()->view('reports.destination-outcomes', [
            'report' => $report,
        ], 200, self::PRIVATE_CACHE);
    }
}
