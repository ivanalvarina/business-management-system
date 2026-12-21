<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreThirteenthMonthRunRequest;
use App\Http\Requests\UpdateThirteenthMonthRunRequest;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Payroll;
use App\Models\ThirteenthMonthRun;
use App\Models\User;
use App\Support\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ThirteenthMonthRunController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', ThirteenthMonthRun::class);
        $company = $this->selectedCompany($request, $request->user());

        return Inertia::render('thirteenth-months/Index', [
            'companies' => $this->companyOptions($request->user()),
            'filters' => ['company_id' => $company?->id],
            'runs' => ThirteenthMonthRun::query()
                ->select(['id', 'company_id', 'year', 'employee_group', 'pay_date', 'status'])
                ->withCount('items')
                ->withSum('items', 'amount')
                ->when($company !== null, fn (Builder $query) => $query->whereBelongsTo($company))
                ->when($company === null, fn (Builder $query) => $query->whereRaw('1 = 0'))
                ->orderByDesc('year')
                ->orderBy('employee_group')
                ->paginate(15)
                ->withQueryString(),
            'can' => [
                'create' => $request->user()->can('create', ThirteenthMonthRun::class),
                'delete' => $request->user()->can('thirteenth-months.delete'),
            ],
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('create', ThirteenthMonthRun::class);
        $selectedCompany = $this->selectedCompany($request, $request->user());
        $companies = $this->companyOptions($request->user());

        return Inertia::render('thirteenth-months/Create', [
            'companies' => $companies,
            'defaultCompanyId' => $selectedCompany !== null ? $selectedCompany->id : ($companies[0]['id'] ?? null),
            'defaultYear' => (int) now()->format('Y'),
            'defaultPayDate' => now()->format('Y').'-12-15',
        ]);
    }

    public function store(StoreThirteenthMonthRunRequest $request): RedirectResponse
    {
        $company = Company::findOrFail($request->integer('company_id'));
        $group = $request->string('employee_group')->toString();
        $year = $request->integer('year');

        if (ThirteenthMonthRun::whereBelongsTo($company)->where('year', $year)->where('employee_group', $group)->exists()) {
            throw ValidationException::withMessages(['year' => __('A 13th month run already exists for this employee group and year.')]);
        }

        $employees = Employee::query()
            ->whereBelongsTo($company)
            ->active()
            ->when(
                $group === Payroll::GROUP_CONTRACTUAL,
                fn (Builder $query) => $query->where('employment_type', Employee::EMPLOYMENT_CONTRACTUAL),
                fn (Builder $query) => $query->whereIn('employment_type', [Employee::EMPLOYMENT_REGULAR, Employee::EMPLOYMENT_PROBATIONARY]),
            )
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get();

        if ($employees->isEmpty()) {
            throw ValidationException::withMessages(['employee_group' => __('No active employees were found for the selected employee group.')]);
        }

        $run = DB::transaction(function () use ($company, $group, $year, $request, $employees): ThirteenthMonthRun {
            $run = ThirteenthMonthRun::create([
                'company_id' => $company->id,
                'year' => $year,
                'employee_group' => $group,
                'pay_date' => $request->date('pay_date'),
                'status' => Payroll::STATUS_DRAFT,
                'created_by' => $request->user()->id,
            ]);
            $run->items()->createMany($employees->map(fn (Employee $employee): array => [
                'employee_id' => $employee->id,
                'employee_number' => $employee->employee_number,
                'employee_name' => $employee->fullName(),
                'department' => $employee->department,
                'job_title' => $employee->job_title,
                'employment_type' => $employee->employment_type,
                'amount' => 0,
            ])->all());

            return $run;
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Draft 13th month run created.')]);

        return to_route('thirteenth-months.show', $run);
    }

    public function show(Request $request, ThirteenthMonthRun $thirteenthMonth): Response
    {
        Gate::authorize('view', $thirteenthMonth);
        $thirteenthMonth->load(['company:id,company_code,company_name', 'items']);

        return Inertia::render('thirteenth-months/Show', [
            'run' => $thirteenthMonth,
            'can' => [
                'edit' => $request->user()->can('update', $thirteenthMonth),
                'finalize' => $request->user()->can('finalize', $thirteenthMonth),
                'reopen' => $request->user()->can('reopen', $thirteenthMonth),
                'export' => $request->user()->can('export', $thirteenthMonth),
            ],
        ]);
    }

    public function update(UpdateThirteenthMonthRunRequest $request, ThirteenthMonthRun $thirteenthMonth): RedirectResponse
    {
        DB::transaction(function () use ($request, $thirteenthMonth): void {
            $run = ThirteenthMonthRun::query()->lockForUpdate()->findOrFail($thirteenthMonth->id);
            abort_unless($run->isDraft(), 409, __('Finalized 13th month runs cannot be changed.'));

            $run->update(['pay_date' => $request->date('pay_date')]);

            foreach ($request->array('items') as $submittedItem) {
                $run->items()->whereKey($submittedItem['id'])->firstOrFail()->update([
                    'amount' => $submittedItem['amount'],
                    'remarks' => $submittedItem['remarks'] ?? null,
                ]);
            }
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('13th month amounts saved.')]);

        return to_route('thirteenth-months.show', $thirteenthMonth);
    }

    public function finalize(Request $request, ThirteenthMonthRun $thirteenthMonth): RedirectResponse
    {
        DB::transaction(function () use ($request, $thirteenthMonth): void {
            $run = ThirteenthMonthRun::query()->lockForUpdate()->findOrFail($thirteenthMonth->id);
            abort_unless($run->isDraft(), 409);
            $run->update(['status' => Payroll::STATUS_FINALIZED, 'finalized_by' => $request->user()->id, 'finalized_at' => now()]);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('13th month run finalized and locked.')]);

        return to_route('thirteenth-months.show', $thirteenthMonth);
    }

    public function reopen(ThirteenthMonthRun $thirteenthMonth): RedirectResponse
    {
        DB::transaction(function () use ($thirteenthMonth): void {
            $run = ThirteenthMonthRun::query()->lockForUpdate()->findOrFail($thirteenthMonth->id);
            abort_if($run->isDraft(), 409);
            $run->update(['status' => Payroll::STATUS_DRAFT, 'finalized_by' => null, 'finalized_at' => null]);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('13th month run reopened for editing.')]);

        return to_route('thirteenth-months.show', $thirteenthMonth);
    }

    public function destroy(Request $request, ThirteenthMonthRun $thirteenthMonth, AuditLogger $audit): RedirectResponse
    {
        $companyId = $thirteenthMonth->company_id;
        $oldValues = [
            ...$thirteenthMonth->only(['company_id', 'year', 'employee_group', 'pay_date', 'status']),
            'items_count' => $thirteenthMonth->items()->count(),
        ];

        $thirteenthMonth->delete();
        $audit->record('thirteenth-months', 'deleted', $thirteenthMonth, oldValues: $oldValues, request: $request);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('13th month run deleted.')]);

        return to_route('thirteenth-months.index', ['company_id' => $companyId]);
    }

    /** @return array<int, array{id: int, company_code: string, company_name: string}> */
    private function companyOptions(User $user): array
    {
        return $this->companyQuery($user)->get()->map(fn (Company $company): array => $company->only(['id', 'company_code', 'company_name']))->all();
    }

    /** @return Builder<Company> */
    private function companyQuery(User $user): Builder
    {
        return Company::query()->select(['id', 'company_code', 'company_name'])->active()
            ->when(! $user->hasGlobalCompanyAccess(), fn (Builder $query) => $query->whereHas('users', fn (Builder $query) => $query->whereKey($user->id)))
            ->orderBy('company_name');
    }

    private function selectedCompany(Request $request, User $user): ?Company
    {
        $companies = $this->companyQuery($user)->get();
        $requestedCompanyId = $request->integer('company_id');
        $company = $requestedCompanyId > 0
            ? $companies->firstWhere('id', $requestedCompanyId)
            : ($companies->firstWhere('id', (int) $request->session()->get('current_company_id')) ?? $companies->first());
        abort_if($requestedCompanyId > 0 && $company === null, 403);

        if ($company !== null) {
            $request->session()->put('current_company_id', $company->id);
        }

        return $company;
    }
}
