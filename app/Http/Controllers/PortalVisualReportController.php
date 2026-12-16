<?php

namespace App\Http\Controllers;

use App\Models\TutorGroup;
use App\Support\PortalPdf;
use App\Support\PortalVisualReport;
use App\Support\SpreadsheetSafeExport;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

class PortalVisualReportController extends Controller
{
    public function index(Request $request)
    {
        return $this->respond($request, 'html');
    }

    public function pdf(Request $request)
    {
        return $this->respond($request, 'pdf');
    }

    public function csv(Request $request): StreamedResponse
    {
        return $this->respond($request, 'csv');
    }

    private function respond(Request $request, string $format)
    {
        $exportAll = in_array($format, ['pdf', 'csv'], true);
        try {
            $report = PortalVisualReport::capture($request, exportAll: $exportAll);
        } catch (ValidationException|HttpException $error) {
            if ($request->expectsJson() || ($error instanceof HttpException && $error->getStatusCode() !== 422)) {
                throw $error;
            }

            return $this->recover($request, $error instanceof ValidationException ? $error->validator->errors()->first() : $error->getMessage());
        }

        if ($format === 'pdf') {
            return PortalPdf::response('pdf.visual-report', compact('report'), 'GTA-Portal-Report-'.today()->toDateString());
        }

        if ($format === 'csv') {
            $filename = 'GTA-Attendance-Visual-Report-'.today()->toDateString().'.csv';

            return response()->streamDownload(function () use ($report): void {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                $overallAtt = $report['overall_totals']['attendance'] ?? null;
                fputcsv($out, SpreadsheetSafeExport::row(['Report', $report['title'], 'Period', $report['attendance_from'].' to '.$report['attendance_to'], 'Overall apprentices', $report['overall_totals']['apprentices'], 'Overall attendance %', $overallAtt['percent'] ?? 'Unknown', 'Attended', $overallAtt ? ($overallAtt['attended'] ?? 0) : 'Unavailable', 'Expected', $overallAtt ? ($overallAtt['expected'] ?? 0) : 'Unavailable', 'Unmarked', $overallAtt ? ($overallAtt['unmarked'] ?? 0) : 'Unavailable']), ',', '"', '');
                fputcsv($out, [], ',', '"', '');
                fputcsv($out, SpreadsheetSafeExport::row(['Reference', 'Apprentice', 'Programme', 'Tasks approved', 'Tasks allocated', 'Attendance %', 'Attended', 'Expected', 'Unmarked', 'Recorded OTJ hours', 'Target OTJ hours', 'Next review due']), ',', '"', '');
                foreach ($report['details'] as $row) {
                    $att = $row['attendance'] ?? null;
                    fputcsv($out, SpreadsheetSafeExport::row([
                        $row['reference'],
                        $row['name'],
                        $row['programme'],
                        $row['approved'],
                        $row['tasks'],
                        isset($att['percent']) ? round($att['percent'], 1) : 'Unknown',
                        $att === null ? 'Unavailable' : ($att['attended'] ?? 0),
                        $att === null ? 'Unavailable' : ($att['expected'] ?? 0),
                        $att === null ? 'Unavailable' : ($att['unmarked'] ?? 0),
                        $row['recorded_hours'] ?? 'Unavailable',
                        $row['target_hours'] ?? 'Unknown',
                        $row['review_due'] ?? 'Needs confirming',
                    ]), ',', '"', '');
                }
                fclose($out);
            }, $filename, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Cache-Control' => 'private, no-store',
                'Referrer-Policy' => 'no-referrer',
            ]);
        }

        if ($request->expectsJson()) {
            return response()->json($report)
                ->header('Cache-Control', 'private, no-store')
                ->header('Referrer-Policy', 'no-referrer');
        }

        return response()->view('visual-reports.index', compact('report'))
            ->header('Cache-Control', 'private, no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    private function recover(Request $request, string $message)
    {
        $people = PortalVisualReport::scopedQuery($request->user());
        $groups = $request->user()->role === 'apprentice'
            ? collect()
            : TutorGroup::whereIn('id', (clone $people)->whereNotNull('tutor_group_id')->select('tutor_group_id'))
                ->orderBy('name')->get(['id', 'name']);
        $selectedApprentice = filter_var($request->query('apprentice'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($selectedApprentice && ! (clone $people)->whereKey($selectedApprentice)->exists()) {
            $selectedApprentice = false;
        }

        return response()->view('visual-reports.recover', compact('message', 'groups', 'selectedApprentice'), 422)
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
