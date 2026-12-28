<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\User;
use App\Support\FinancialReport;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Income vs expenses for the boss. Needs reports.financial (payroll totals are sensitive).
 */
class FinancialReportController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $this->filters($request);

        return Inertia::render('reports/Financial', [
            'filters' => $filters,
            'companies' => $this->companies($request->user())
                ->map(fn (Company $company): array => [
                    'id' => (int) $company->id,
                    'company_code' => $company->company_code,
                    'company_name' => $company->company_name,
                ])
                ->values(),
            'report' => $this->report($request->user(), $filters)->toArray(),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $filters = $this->filters($request);
        $report = $this->report($request->user(), $filters)->toArray();
        $filename = sprintf('income-vs-expenses-%d-%02d-%02d.csv', $filters['year'], $filters['month_from'], $filters['month_to']);

        return response()->streamDownload(function () use ($report): void {
            $handle = fopen('php://output', 'w');

            if ($handle === false) {
                throw new \RuntimeException('Unable to open CSV output stream.');
            }

            fputcsv($handle, ['Month', 'Income', 'Purchases', 'Payroll', '13th month', 'Total expenses', 'Net']);

            foreach ([...$report['months'], ['label' => 'Total', ...$report['totals']]] as $row) {
                fputcsv($handle, [$row['label'], $row['income'], $row['purchases'], $row['payroll'], $row['thirteenth_month'], $row['expenses'], $row['net']]);
            }

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /**
     * @return array{company_id: int|null, year: int, month_from: int, month_to: int}
     */
    private function filters(Request $request): array
    {
        $monthFrom = min(12, max(1, $request->integer('month_from', 1)));
        $monthTo = min(12, max(1, $request->integer('month_to', 12)));

        return [
            'company_id' => $request->integer('company_id') ?: null,
            'year' => min(2100, max(2000, $request->integer('year', now()->year))),
            'month_from' => min($monthFrom, $monthTo),
            'month_to' => max($monthFrom, $monthTo),
        ];
    }

    /**
     * @param  array{company_id: int|null, year: int, month_from: int, month_to: int}  $filters
     */
    private function report(User $user, array $filters): FinancialReport
    {
        $companyIds = $this->companies($user)->pluck('id')->map(fn ($id): int => (int) $id);

        if ($filters['company_id'] !== null) {
            abort_unless($companyIds->contains($filters['company_id']), 403);
            $companyIds = collect([$filters['company_id']]);
        }

        $from = CarbonImmutable::create($filters['year'], $filters['month_from'], 1)->startOfDay();
        $to = CarbonImmutable::create($filters['year'], $filters['month_to'], 1)->endOfMonth();

        return new FinancialReport($companyIds->all(), $from, $to);
    }

    /**
     * @return Collection<int, Company>
     */
    private function companies(User $user): Collection
    {
        return Company::query()
            ->select(['id', 'company_code', 'company_name'])
            ->when(! $user->hasGlobalCompanyAccess(), fn (Builder $query) => $query->whereHas('users', fn (Builder $query) => $query->whereKey($user->id)))
            ->orderBy('company_name')
            ->get()
            ->toBase();
    }
}
