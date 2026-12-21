<?php

namespace App\Support;

use App\Models\ThirteenthMonthRun;

class ThirteenthMonthReportPdfRenderer
{
    private const LEFT = 8.0;

    private const ROW_HEIGHT = 6.5;

    private const BOTTOM_LIMIT = 203.0;

    /** @var array<int, array{label: string, width: float, align: string}> */
    private const COLUMNS = [
        ['label' => '#', 'width' => 12, 'align' => 'R'],
        ['label' => 'EMP. NO.', 'width' => 36, 'align' => 'L'],
        ['label' => 'EMPLOYEE', 'width' => 110, 'align' => 'L'],
        ['label' => 'DEPARTMENT', 'width' => 65, 'align' => 'L'],
        ['label' => 'POSITION', 'width' => 72, 'align' => 'L'],
        ['label' => 'AMOUNT', 'width' => 45, 'align' => 'R'],
    ];

    public function render(ThirteenthMonthRun $run): string
    {
        $run->loadMissing(['company', 'items']);

        $pdf = new PdfCanvas('L', 'mm', 'Legal');
        $pdf->SetMargins(self::LEFT, 8, self::LEFT);
        $pdf->SetAutoPageBreak(false);
        $this->addPage($pdf, $run);

        foreach ($run->items as $index => $item) {
            if ($pdf->GetY() + self::ROW_HEIGHT > self::BOTTOM_LIMIT) {
                $this->addPage($pdf, $run);
            }

            if ($index % 2 === 1) {
                $pdf->SetFillColor(248, 248, 248);
                $pdf->Rect(self::LEFT, $pdf->GetY(), $this->tableWidth(), self::ROW_HEIGHT, 'F');
            }

            $pdf->SetFont('helvetica', '', 7.5);
            $values = [
                (string) ($index + 1),
                $item->employee_number,
                mb_strtoupper($item->employee_name),
                (string) $item->department,
                $item->job_title,
                number_format((float) $item->amount, 2),
            ];

            foreach (self::COLUMNS as $columnIndex => $column) {
                $pdf->Cell($column['width'], self::ROW_HEIGHT, $this->fit($pdf, $values[$columnIndex], $column['width'] - 2), 0, 0, $column['align']);
            }

            $pdf->Ln();
            $pdf->SetDrawColor(222, 222, 222);
            $pdf->Line(self::LEFT, $pdf->GetY(), self::LEFT + $this->tableWidth(), $pdf->GetY());
            $pdf->SetDrawColor(0, 0, 0);
        }

        if ($pdf->GetY() + 40 > self::BOTTOM_LIMIT) {
            $this->addPage($pdf, $run, false);
        }

        // Total row
        $labelWidth = $this->tableWidth() - self::COLUMNS[5]['width'];
        $y = $pdf->GetY();
        $pdf->SetFillColor(240, 240, 240);
        $pdf->SetFont('helvetica', 'B', 8);
        $pdf->Cell($labelWidth, 8, 'TOTAL ('.$run->items->count().' '.($run->items->count() === 1 ? 'employee' : 'employees').')', 0, 0, 'L', true);
        $pdf->Cell(self::COLUMNS[5]['width'], 8, number_format((float) $run->items->sum('amount'), 2), 0, 1, 'R', true);
        $pdf->SetLineWidth(0.4);
        $pdf->Line(self::LEFT, $y, self::LEFT + $this->tableWidth(), $y);
        $pdf->SetLineWidth(0.2);
        $pdf->Line(self::LEFT, $y + 8, self::LEFT + $this->tableWidth(), $y + 8);
        $pdf->Line(self::LEFT, $y + 8.7, self::LEFT + $this->tableWidth(), $y + 8.7);

        // Signatures
        $sigY = $pdf->GetY() + 22;
        $sigX = self::LEFT;

        foreach (['Prepared by', 'Checked by', 'Approved by'] as $label) {
            $pdf->SetDrawColor(80, 80, 80);
            $pdf->Line($sigX, $sigY, $sigX + 60, $sigY);
            $pdf->SetXY($sigX, $sigY + 1);
            $pdf->SetFont('helvetica', '', 6.5);
            $pdf->SetTextColor(110, 110, 110);
            $pdf->Cell(60, 4, $label.' / Date', 0, 0, 'C');
            $sigX += 75;
        }

        return $pdf->Output('13th-month-report.pdf', 'S');
    }

    private function addPage(PdfCanvas $pdf, ThirteenthMonthRun $run, bool $withTableHeader = true): void
    {
        $pdf->AddPage();
        $pdf->SetDrawColor(0, 0, 0);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetLineWidth(0.2);

        $pdf->SetXY(self::LEFT, 8);
        $pdf->SetFont('helvetica', 'B', 12);
        $pdf->Cell(120, 7, $this->text(mb_strtoupper($run->company->company_name)));
        $pdf->SetFont('helvetica', 'B', 11);
        $pdf->Cell($this->tableWidth() - 120, 7, '13TH MONTH PAY REPORT', 0, 1, 'R');

        $pdf->SetFont('helvetica', '', 7.5);
        $pdf->SetTextColor(90, 90, 90);
        $pdf->Cell(150, 5, $this->text('Year: '.$run->year.'   |   Group: '.$run->groupLabel().'   |   Pay date: '.$run->pay_date->format('F d, Y').($run->isDraft() ? '   |   DRAFT - FOR REVIEW' : '')));
        $pdf->Cell($this->tableWidth() - 150, 5, 'Page '.$pdf->PageNo(), 0, 1, 'R');
        $pdf->SetTextColor(0, 0, 0);

        $pdf->SetLineWidth(0.5);
        $pdf->Line(self::LEFT, $pdf->GetY() + 1, self::LEFT + $this->tableWidth(), $pdf->GetY() + 1);
        $pdf->SetLineWidth(0.2);
        $pdf->Ln(4);

        if (! $withTableHeader) {
            return;
        }

        $pdf->SetFillColor(240, 240, 240);
        $pdf->SetFont('helvetica', 'B', 7);

        foreach (self::COLUMNS as $column) {
            $pdf->Cell($column['width'], 7, $column['label'], 'TB', 0, $column['align'], true);
        }

        $pdf->Ln();
    }

    private function tableWidth(): float
    {
        return (float) array_sum(array_column(self::COLUMNS, 'width'));
    }

    private function fit(PdfCanvas $pdf, string $value, float $maxWidth): string
    {
        $display = $this->text($value);

        while ($pdf->GetStringWidth($display) > $maxWidth && mb_strlen($value) > 3) {
            $value = mb_substr($value, 0, -1);
            $display = $this->text(rtrim($value)).'...';
        }

        return $display;
    }

    private function text(string $value): string
    {
        $converted = @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $value);

        return $converted === false ? $value : $converted;
    }
}
