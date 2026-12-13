<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class SpreadsheetSafeExport
{
    public static function cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        $text = (string) $value;
        if ($text === '') {
            return '';
        }

        // Preserve genuine negative numeric values while neutralising formula injection.
        if (preg_match('/^-[0-9]+(?:\.[0-9]+)?$/', $text)) {
            return $text;
        }

        if (str_starts_with($text, '=')
            || str_starts_with($text, '+')
            || str_starts_with($text, '-')
            || str_starts_with($text, '@')
            || str_starts_with($text, "\t")
            || str_starts_with($text, "\r")) {
            return "'".$text;
        }

        return $text;
    }

    public static function row(array $cells): array
    {
        return array_map([self::class, 'cell'], $cells);
    }

    /**
     * Stream a formula-safe UTF-8 CSV download with consistent security headers.
     */
    public static function csvDownload(string $filename, callable $writer): StreamedResponse
    {
        return response()->streamDownload(function () use ($writer): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            $writer($out);
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /**
     * Render Excel-compatible SpreadsheetML (.xls) XML with formula-safe cells.
     *
     * @param  array<int, string>  $metaLines
     * @param  array<int, array{name:string, headers:array<int,string>, rows:array<int,array<int,mixed>>}>  $sheets
     */
    public static function excelXml(string $title, array $metaLines, array $sheets): string
    {
        $esc = static fn (string $v): string => htmlspecialchars($v, ENT_XML1 | ENT_COMPAT, 'UTF-8');
        $generated = Carbon::now('Europe/London')->format('d M Y H:i').' UK time';

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n";
        $xml .= '<?mso-application progid="Excel.Sheet"?>'."\n";
        $xml .= '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" '
            .'xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">'."\n";

        foreach ($sheets as $idx => $sheet) {
            $rawName = preg_replace('/[\\\\\/\?\*\[\]:]/', '-', $sheet['name']);
            $sheetName = mb_substr(trim($rawName ?: 'Sheet '.($idx + 1)), 0, 31);
            $xml .= '  <Worksheet ss:Name="'.$esc($sheetName).'">'."\n".'    <Table>'."\n";

            if ($idx === 0) {
                $xml .= '      <Row><Cell><Data ss:Type="String">'.$esc(self::cell($title)).'</Data></Cell></Row>'."\n";
                $xml .= '      <Row><Cell><Data ss:Type="String">'.$esc('Generated: '.$generated).'</Data></Cell></Row>'."\n";
                foreach ($metaLines as $line) {
                    $xml .= '      <Row><Cell><Data ss:Type="String">'.$esc(self::cell($line)).'</Data></Cell></Row>'."\n";
                }
                $xml .= '      <Row><Cell><Data ss:Type="String"></Data></Cell></Row>'."\n";
            }

            $xml .= '      <Row>';
            foreach ($sheet['headers'] as $header) {
                $xml .= '<Cell><Data ss:Type="String">'.$esc(self::cell($header)).'</Data></Cell>';
            }
            $xml .= '</Row>'."\n";

            foreach ($sheet['rows'] as $rowCells) {
                $xml .= '      <Row>';
                foreach ($rowCells as $cellValue) {
                    if (is_int($cellValue) || is_float($cellValue)) {
                        $xml .= '<Cell><Data ss:Type="Number">'.$cellValue.'</Data></Cell>';
                    } else {
                        $xml .= '<Cell><Data ss:Type="String">'.$esc(self::cell($cellValue)).'</Data></Cell>';
                    }
                }
                $xml .= '</Row>'."\n";
            }

            $xml .= '    </Table>'."\n".'  </Worksheet>'."\n";
        }

        $xml .= '</Workbook>'."\n";

        return $xml;
    }
}
