<?php

namespace App\Support;

use App\Models\PayrollItem;

class PayrollVoucherBreakdown
{
    /** @return array<int, array{label: string, amount: float}> */
    public function deductions(PayrollItem $item): array
    {
        $deductions = collect([
            ['label' => 'Absence', 'amount' => (float) $item->absence_deduction],
            ['label' => 'Late', 'amount' => (float) $item->late_deduction],
            ['label' => 'SSS', 'amount' => (float) $item->sss_contribution],
            ['label' => 'PhilHealth', 'amount' => (float) $item->philhealth_contribution],
            ['label' => 'Pag-IBIG', 'amount' => (float) $item->pagibig_contribution],
            ['label' => 'Withholding tax', 'amount' => (float) $item->withholding_tax],
        ]);

        return $deductions
            ->concat($this->itemized($item->itemizedOtherDeductions(), PayrollItem::OTHER_DEDUCTION_LABELS, 'Other deduction', (float) $item->other_deduction))
            ->filter(fn (array $deduction): bool => $deduction['amount'] > 0)
            ->values()
            ->all();
    }

    /** @return array<int, array{label: string, amount: float}> */
    public function incomes(PayrollItem $item): array
    {
        return collect($this->itemized($item->itemizedOtherIncomes(), PayrollItem::OTHER_INCOME_LABELS, 'Other income', (float) $item->other_income))
            ->filter(fn (array $income): bool => $income['amount'] > 0)
            ->values()
            ->all();
    }

    /**
     * Group itemized entries by type, falling back to the stored total when nothing is itemized.
     *
     * @param  array<int, array{type: string, amount: float}>  $entries
     * @param  array<string, string>  $labels
     * @return array<int, array{label: string, amount: float}>
     */
    private function itemized(array $entries, array $labels, string $fallbackLabel, float $total): array
    {
        $rows = collect($entries)
            ->groupBy('type')
            ->map(fn ($rows, string $type): array => [
                'label' => $labels[$type] ?? $type,
                'amount' => (float) collect($rows)->sum('amount'),
            ])
            ->values();

        if ($rows->isEmpty() && $total > 0) {
            $rows->push(['label' => $fallbackLabel, 'amount' => $total]);
        }

        return $rows->all();
    }
}
