<?php

namespace App\Support;

use App\Models\ClientPurchaseOrder;
use App\Models\Payroll;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\ReceivingReceipt;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Income vs expenses for the given companies and date range, by month.
 *
 * Income: fulfilled / completed Client POs, in the month they were fulfilled.
 * Expenses: received goods (RR quantity x PO line price), finalized payroll gross pay and 13th month pay.
 * Amounts include VAT, like the documents. Only PHP documents count; others are only counted as excluded.
 *
 * shortcut: rows are summed in PHP, which is fine for a team-sized year of documents; move the sums into SQL if a year gets slow.
 */
class FinancialReport
{
    public const CURRENCY = 'PHP';

    /**
     * @param  array<int, int>  $companyIds
     */
    public function __construct(
        private array $companyIds,
        private CarbonImmutable $from,
        private CarbonImmutable $to,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $income = $this->incomeRows();
        $purchases = $this->purchaseRows();
        $payroll = $this->payrollRows();
        $thirteenthMonth = $this->thirteenthMonthRows();

        $months = $this->months()->map(function (CarbonImmutable $month) use ($income, $purchases, $payroll, $thirteenthMonth): array {
            $key = $month->format('Y-m');
            $row = [
                'month' => $key,
                'label' => $month->format('M Y'),
                'income' => $this->sumForMonth($income, $key),
                'purchases' => $this->sumForMonth($purchases, $key),
                'payroll' => $this->sumForMonth($payroll, $key),
                'thirteenth_month' => $this->sumForMonth($thirteenthMonth, $key),
            ];
            $row['expenses'] = round($row['purchases'] + $row['payroll'] + $row['thirteenth_month'], 2);
            $row['net'] = round($row['income'] - $row['expenses'], 2);

            return $row;
        })->values();

        $totalIncome = round($months->sum('income'), 2);
        $totalExpenses = round($months->sum('expenses'), 2);

        return [
            'totals' => [
                'income' => $totalIncome,
                'purchases' => round($months->sum('purchases'), 2),
                'payroll' => round($months->sum('payroll'), 2),
                'thirteenth_month' => round($months->sum('thirteenth_month'), 2),
                'expenses' => $totalExpenses,
                'net' => round($totalIncome - $totalExpenses, 2),
                'margin' => $totalIncome > 0 ? round(($totalIncome - $totalExpenses) / $totalIncome * 100, 1) : null,
            ],
            'months' => $months->all(),
            'breakdowns' => [
                'vendor_categories' => $this->ranked($purchases, 'category'),
                'vendors' => $this->ranked($purchases, 'vendor', 10),
                'departments' => $this->ranked($purchases, 'department'),
                'clients' => $this->ranked($income, 'client', 10),
            ],
            'pipeline' => [
                'expected_income' => $this->expectedIncome(),
                'committed_spending' => $this->committedSpending(),
            ],
            'excluded_other_currency' => $this->otherCurrencyCount(),
        ];
    }

    /**
     * @return Collection<int, array{date: string, amount: float, client: string}>
     */
    private function incomeRows(): Collection
    {
        return $this->fulfilledClientPurchaseOrders()
            ->where('client_purchase_orders.currency', self::CURRENCY)
            ->join('clients', 'clients.id', '=', 'client_purchase_orders.client_id')
            ->get(['client_purchase_orders.fulfilled_at as date', 'client_purchase_orders.amount', 'clients.client_name'])
            ->map(fn (object $row): array => [
                'date' => (string) $row->date,
                'amount' => (float) $row->amount,
                'client' => (string) $row->client_name,
            ]);
    }

    /**
     * Each received line is worth its share of the PO line total (VAT and discount included).
     *
     * @return Collection<int, array{date: string, amount: float, vendor: string, category: string, department: string}>
     */
    private function purchaseRows(): Collection
    {
        return $this->receivedLines()
            ->where('purchase_orders.currency', self::CURRENCY)
            ->leftJoin('vendors', 'vendors.id', '=', 'receiving_receipts.vendor_id')
            ->leftJoin('vendor_categories', 'vendor_categories.id', '=', 'vendors.vendor_category_id')
            ->leftJoin('purchase_request_items', 'purchase_request_items.id', '=', 'purchase_order_items.purchase_request_item_id')
            ->leftJoin('purchase_requests', 'purchase_requests.id', '=', 'purchase_request_items.purchase_request_id')
            ->get([
                'receiving_receipts.received_date as date',
                'receiving_receipt_items.quantity as received_quantity',
                'purchase_order_items.quantity as ordered_quantity',
                'purchase_order_items.line_total',
                'vendors.vendor_name',
                'vendor_categories.name as category_name',
                'purchase_requests.request_type',
                'purchase_requests.department',
                'purchase_requests.client_project',
            ])
            ->map(fn (object $row): array => [
                'date' => (string) $row->date,
                'amount' => (float) $row->ordered_quantity > 0
                    ? (float) $row->received_quantity * (float) $row->line_total / (float) $row->ordered_quantity
                    : 0.0,
                'vendor' => (string) ($row->vendor_name ?? __('Unknown vendor')),
                'category' => (string) ($row->category_name ?? __('Uncategorized')),
                'department' => $this->departmentLabel($row),
            ]);
    }

    /**
     * @return Collection<int, array{date: string, amount: float}>
     */
    private function payrollRows(): Collection
    {
        return DB::table('payroll_items')
            ->join('payrolls', 'payrolls.id', '=', 'payroll_items.payroll_id')
            ->whereIn('payrolls.company_id', $this->companyIds)
            ->where('payrolls.status', Payroll::STATUS_FINALIZED)
            ->whereBetween('payrolls.pay_date', [$this->from->toDateString(), $this->to->toDateString()])
            ->get(['payrolls.pay_date as date', 'payroll_items.gross_pay as amount'])
            ->map(fn (object $row): array => ['date' => (string) $row->date, 'amount' => (float) $row->amount]);
    }

    /**
     * @return Collection<int, array{date: string, amount: float}>
     */
    private function thirteenthMonthRows(): Collection
    {
        return DB::table('thirteenth_month_items')
            ->join('thirteenth_month_runs', 'thirteenth_month_runs.id', '=', 'thirteenth_month_items.thirteenth_month_run_id')
            ->whereIn('thirteenth_month_runs.company_id', $this->companyIds)
            ->where('thirteenth_month_runs.status', Payroll::STATUS_FINALIZED)
            ->whereBetween('thirteenth_month_runs.pay_date', [$this->from->toDateString(), $this->to->toDateString()])
            ->get(['thirteenth_month_runs.pay_date as date', 'thirteenth_month_items.amount'])
            ->map(fn (object $row): array => ['date' => (string) $row->date, 'amount' => (float) $row->amount]);
    }

    /**
     * Client POs that are received or processing: income that is expected but not yet earned. Not date-filtered.
     */
    private function expectedIncome(): float
    {
        return round((float) DB::table('client_purchase_orders')
            ->whereIn('company_id', $this->companyIds)
            ->whereIn('status', [ClientPurchaseOrder::STATUS_RECEIVED, ClientPurchaseOrder::STATUS_PROCESSING])
            ->where('currency', self::CURRENCY)
            ->sum('amount'), 2);
    }

    /**
     * What is still to be delivered on approved / sent POs. Not date-filtered.
     */
    private function committedSpending(): float
    {
        $receivedPerLine = DB::table('receiving_receipt_items')
            ->join('receiving_receipts', 'receiving_receipts.id', '=', 'receiving_receipt_items.receiving_receipt_id')
            ->where('receiving_receipts.status', '!=', ReceivingReceipt::STATUS_CANCELLED)
            ->groupBy('receiving_receipt_items.purchase_order_item_id')
            ->selectRaw('receiving_receipt_items.purchase_order_item_id, SUM(receiving_receipt_items.quantity) as received_quantity');

        return round(DB::table('purchase_order_items')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->leftJoinSub($receivedPerLine, 'received', 'received.purchase_order_item_id', '=', 'purchase_order_items.id')
            ->whereIn('purchase_orders.company_id', $this->companyIds)
            ->whereIn('purchase_orders.status', [PurchaseOrder::STATUS_APPROVED, PurchaseOrder::STATUS_SENT])
            ->where('purchase_orders.currency', self::CURRENCY)
            ->get(['purchase_order_items.quantity', 'purchase_order_items.line_total', 'received.received_quantity'])
            ->sum(function (object $row): float {
                $ordered = (float) $row->quantity;
                $remainingShare = $ordered > 0 ? max(0, 1 - (float) $row->received_quantity / $ordered) : 0;

                return (float) $row->line_total * $remainingShare;
            }), 2);
    }

    private function otherCurrencyCount(): int
    {
        return $this->fulfilledClientPurchaseOrders()->where('client_purchase_orders.currency', '!=', self::CURRENCY)->count()
            + $this->receivedLines()->where('purchase_orders.currency', '!=', self::CURRENCY)->distinct()->count('receiving_receipts.id');
    }

    private function fulfilledClientPurchaseOrders(): Builder
    {
        return DB::table('client_purchase_orders')
            ->whereIn('client_purchase_orders.company_id', $this->companyIds)
            ->whereIn('client_purchase_orders.status', [ClientPurchaseOrder::STATUS_FULFILLED, ClientPurchaseOrder::STATUS_COMPLETED])
            ->whereBetween('client_purchase_orders.fulfilled_at', [$this->from->startOfDay(), $this->to->endOfDay()]);
    }

    private function receivedLines(): Builder
    {
        return DB::table('receiving_receipt_items')
            ->join('receiving_receipts', 'receiving_receipts.id', '=', 'receiving_receipt_items.receiving_receipt_id')
            ->join('purchase_order_items', 'purchase_order_items.id', '=', 'receiving_receipt_items.purchase_order_item_id')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->whereIn('receiving_receipts.company_id', $this->companyIds)
            ->where('receiving_receipts.status', '!=', ReceivingReceipt::STATUS_CANCELLED)
            ->whereBetween('receiving_receipts.received_date', [$this->from->toDateString(), $this->to->toDateString()]);
    }

    /**
     * Internal PRs are grouped by department, client PRs by client / project.
     */
    private function departmentLabel(object $row): string
    {
        return match (true) {
            $row->request_type === PurchaseRequest::TYPE_INTERNAL => __('Department: :name', ['name' => $row->department ?: __('Not set')]),
            $row->request_type === PurchaseRequest::TYPE_CLIENT => __('Project: :name', ['name' => $row->client_project ?: __('Not set')]),
            default => __('Not linked to a PR'),
        };
    }

    /**
     * @return Collection<int, CarbonImmutable>
     */
    private function months(): Collection
    {
        $months = collect();

        for ($month = $this->from->startOfMonth(); $month->lte($this->to); $month = $month->addMonth()) {
            $months->push($month);
        }

        return $months;
    }

    /**
     * @param  Collection<int, array{date: string, amount: float}>  $rows
     */
    private function sumForMonth(Collection $rows, string $month): float
    {
        return round($rows->filter(fn (array $row): bool => str_starts_with($row['date'], $month))->sum('amount'), 2);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<int, array{name: string, amount: float}>
     */
    private function ranked(Collection $rows, string $key, ?int $limit = null): array
    {
        $ranked = $rows
            ->groupBy($key)
            ->map(fn (Collection $group, string $name): array => ['name' => $name, 'amount' => round($group->sum('amount'), 2)])
            ->sortByDesc('amount')
            ->values();

        return ($limit === null ? $ranked : $ranked->take($limit))->all();
    }
}
