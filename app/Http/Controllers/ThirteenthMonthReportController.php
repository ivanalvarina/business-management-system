<?php

namespace App\Http\Controllers;

use App\Models\ThirteenthMonthRun;
use App\Support\ThirteenthMonthReportPdfRenderer;
use App\Support\XlsxWriter;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

class ThirteenthMonthReportController extends Controller
{
    public function pdf(ThirteenthMonthRun $thirteenthMonth, ThirteenthMonthReportPdfRenderer $renderer): Response
    {
        $thirteenthMonth->load('company');

        return response($renderer->render($thirteenthMonth), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$this->filename($thirteenthMonth, 'pdf').'"',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    public function excel(ThirteenthMonthRun $thirteenthMonth, XlsxWriter $writer): Response
    {
        $thirteenthMonth->load(['company', 'items']);
        $bold = XlsxWriter::STYLE_BOLD;

        $rows = [
            [['Company', $bold], $thirteenthMonth->company->company_name],
            [['Year', $bold], $thirteenthMonth->year],
            [['Employee group', $bold], $thirteenthMonth->groupLabel()],
            [['Pay date', $bold], $thirteenthMonth->pay_date->format('Y-m-d')],
            [['Status', $bold], ucfirst($thirteenthMonth->status)],
            [],
            array_map(fn (string $header): array => [$header, $bold], ['Employee No.', 'Employee Name', 'Department', 'Position', 'Employment Type', '13th Month Pay', 'Remarks']),
        ];

        foreach ($thirteenthMonth->items as $item) {
            $rows[] = [
                $item->employee_number,
                $item->employee_name,
                $item->department,
                $item->job_title,
                ucfirst($item->employment_type),
                [(float) $item->amount, XlsxWriter::STYLE_MONEY],
                $item->remarks,
            ];
        }

        $rows[] = [['TOTAL', $bold], null, null, null, null, [(float) $thirteenthMonth->items->sum('amount'), XlsxWriter::STYLE_BOLD_MONEY]];

        return response($writer->build('13th Month '.$thirteenthMonth->year, $rows, [16, 34, 22, 22, 18, 18, 30]), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$this->filename($thirteenthMonth, 'xlsx').'"',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    private function filename(ThirteenthMonthRun $run, string $extension): string
    {
        return Str::slug($run->company->company_code.'-'.$run->year.'-'.$run->employee_group).'-13th-month.'.$extension;
    }
}
