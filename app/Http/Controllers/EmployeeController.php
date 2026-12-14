<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreEmployeeRequest;
use App\Http\Requests\UpdateEmployeeRequest;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Models\PayrollSetting;
use App\Models\User;
use App\Support\AuditLogger;
use App\Support\PayrollCalculator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class EmployeeController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Employee::class);

        $search = $request->string('search')->trim()->toString();
        $status = $request->string('status')->trim()->toString();
        $company = $this->selectedCompany($request, $request->user());

        return Inertia::render('employees/Index', [
            'filters' => [
                'search' => $search,
                'status' => $status === '' ? 'all' : $status,
                'company_id' => $company?->id,
            ],
            'companies' => $this->companyOptions($request->user()),
            'employees' => Employee::query()
                ->select(['id', 'company_id', 'employee_number', 'first_name', 'middle_name', 'last_name', 'department', 'job_title', 'employment_type', 'pay_frequency', 'basic_salary', 'status'])
                ->with('company:id,company_code,company_name')
                ->when($company !== null, fn (Builder $query) => $query->whereBelongsTo($company))
                ->when($company === null, fn (Builder $query) => $query->whereRaw('1 = 0'))
                ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $query) use ($search): void {
                    $query->where('employee_number', 'like', "%{$search}%")
                        ->orWhere('first_name', 'like', "%{$search}%")
                        ->orWhere('middle_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%")
                        ->orWhere('department', 'like', "%{$search}%")
                        ->orWhere('job_title', 'like', "%{$search}%");
                }))
                ->when(in_array($status, Employee::statuses(), true), fn (Builder $query) => $query->where('status', $status))
                ->orderBy('last_name')
                ->orderBy('first_name')
                ->orderBy('id')
                ->paginate(15)
                ->withQueryString()
                ->through(fn (Employee $employee): array => $this->summaryPayload($employee)),
            'can' => [
                'create' => $request->user()->can('create', Employee::class),
                'edit' => $request->user()->can('employees.edit'),
                'delete' => $request->user()->can('employees.delete'),
            ],
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request): Response
    {
        Gate::authorize('create', Employee::class);

        $companies = $this->companyOptions($request->user());

        return Inertia::render('employees/Create', [
            'companies' => $companies,
            'defaultCompanyId' => $this->selectedCompany($request, $request->user())?->id ?? $companies[0]['id'] ?? null,
            'employmentTypes' => Employee::employmentTypes(),
            'payFrequencies' => Employee::payFrequencies(),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreEmployeeRequest $request, AuditLogger $audit, PayrollCalculator $calculator): RedirectResponse
    {
        $employee = DB::transaction(function () use ($request, $audit, $calculator): Employee {
            $employee = Employee::create($request->validated());
            $this->addToDraftPayrolls($employee, $calculator);

            $audit->record(
                module: 'employees',
                action: 'created',
                subject: $employee,
                newValues: $employee->only($this->auditedAttributes()),
                request: $request,
            );

            return $employee;
        });
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Employee created.')]);

        return to_route('employees.index', ['company_id' => $employee->company_id]);
    }

    /**
     * Display the specified resource.
     */
    public function edit(Request $request, Employee $employee): Response
    {
        Gate::authorize('update', $employee);

        return Inertia::render('employees/Edit', [
            'employee' => $this->formPayload($employee),
            'companies' => $this->companyOptions($request->user()),
            'employmentTypes' => Employee::employmentTypes(),
            'payFrequencies' => Employee::payFrequencies(),
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateEmployeeRequest $request, Employee $employee, AuditLogger $audit, PayrollCalculator $calculator): RedirectResponse
    {
        $oldValues = $employee->only($this->auditedAttributes());

        DB::transaction(function () use ($request, $employee, $audit, $calculator, $oldValues): void {
            $employee->update($request->validated());

            if ($employee->status === Employee::STATUS_INACTIVE) {
                $this->removeFromDraftPayrolls($employee);
            } else {
                if ($employee->wasChanged('basic_salary')) {
                    $this->synchronizeDraftPayrollSalary($employee, $calculator);
                }

                $this->addToDraftPayrolls($employee, $calculator);
            }

            $audit->recordChanges(
                module: 'employees',
                action: 'updated',
                subject: $employee,
                oldValues: $oldValues,
                newValues: $employee->only(array_intersect($this->auditedAttributes(), array_keys($employee->getChanges()))),
                request: $request,
            );
        });
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Employee updated.')]);

        return to_route('employees.index', ['company_id' => $employee->company_id]);
    }

    private function addToDraftPayrolls(Employee $employee, PayrollCalculator $calculator): void
    {
        if ($employee->status !== Employee::STATUS_ACTIVE || $employee->pay_frequency !== Employee::PAY_FREQUENCY_SEMI_MONTHLY) {
            return;
        }

        $group = $employee->employment_type === Employee::EMPLOYMENT_CONTRACTUAL ? Payroll::GROUP_CONTRACTUAL : Payroll::GROUP_REGULAR;
        $payrolls = Payroll::where('company_id', $employee->company_id)
            ->where('status', Payroll::STATUS_DRAFT)
            ->whereIn('payroll_group', [$group, Payroll::GROUP_MIXED])
            ->whereDoesntHave('items', fn (Builder $query): Builder => $query->where('employee_id', $employee->id))
            ->get();

        if ($payrolls->isEmpty()) {
            return;
        }

        $settings = PayrollSetting::firstOrCreate(['company_id' => $employee->company_id], PayrollSetting::defaults());
        $payrolls->each(fn (Payroll $payroll) => $payroll->addEmployee($employee, $settings, $calculator));
    }

    private function removeFromDraftPayrolls(Employee $employee): void
    {
        $employee->payrollItems()
            ->whereHas('payroll', fn (Builder $query): Builder => $query->where('status', Payroll::STATUS_DRAFT))
            ->delete();
    }

    private function synchronizeDraftPayrollSalary(Employee $employee, PayrollCalculator $calculator): void
    {
        $employee->payrollItems()
            ->whereHas('payroll', fn (Builder $query): Builder => $query->where('status', Payroll::STATUS_DRAFT))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->each(function (PayrollItem $item) use ($employee, $calculator): void {
                $values = [
                    ...$item->only([
                        'hours_per_day',
                        'payroll_days_basis',
                        'monthly_workdays_divisor',
                        'annual_workdays_divisor',
                        'regular_ot_multiplier',
                        'special_holiday_multiplier',
                        'special_holiday_ot_multiplier',
                        'regular_holiday_multiplier',
                        'regular_holiday_ot_multiplier',
                        ...array_values(array_diff(PayrollItem::INPUT_FIELDS, ['other_deductions', 'other_incomes'])),
                    ]),
                    'monthly_basic_salary' => $employee->basic_salary,
                ];

                $item->update([
                    'monthly_basic_salary' => $employee->basic_salary,
                    ...$calculator->calculate($values),
                ]);
            });
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, Employee $employee, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('delete', $employee);

        $companyId = $employee->company_id;
        $oldValues = $employee->only($this->auditedAttributes());

        $employee->delete();
        $audit->record('employees', 'deleted', $employee, oldValues: $oldValues, request: $request);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Employee deleted.')]);

        return to_route('employees.index', ['company_id' => $companyId]);
    }

    /**
     * @return array<int, array{id: int, company_code: string, company_name: string}>
     */
    private function companyOptions(User $user): array
    {
        return $this->companyQuery($user)
            ->get()
            ->map(fn (Company $company): array => [
                'id' => $company->id,
                'company_code' => $company->company_code,
                'company_name' => $company->company_name,
            ])
            ->all();
    }

    /**
     * @return Builder<Company>
     */
    private function companyQuery(User $user): Builder
    {
        return Company::query()
            ->select(['id', 'company_code', 'company_name'])
            ->active()
            ->when(! $user->hasGlobalCompanyAccess(), fn (Builder $query) => $query->whereHas(
                'users',
                fn (Builder $query) => $query->whereKey($user->id),
            ))
            ->orderBy('company_name')
            ->orderBy('id');
    }

    private function selectedCompany(Request $request, User $user): ?Company
    {
        $companies = $this->companyQuery($user)->get();
        $requestedCompanyId = $request->integer('company_id');

        if ($requestedCompanyId > 0) {
            $company = $companies->firstWhere('id', $requestedCompanyId);
            abort_unless($company !== null, 403);
        } else {
            $company = $companies->firstWhere('id', (int) $request->session()->get('current_company_id'))
                ?? $companies->first();
        }

        if ($company !== null) {
            $request->session()->put('current_company_id', $company->id);
        }

        return $company;
    }

    /**
     * @return array<string, mixed>
     */
    private function summaryPayload(Employee $employee): array
    {
        return [
            'id' => $employee->id,
            'company' => $employee->company,
            'employee_number' => $employee->employee_number,
            'full_name' => $employee->fullName(),
            'department' => $employee->department,
            'job_title' => $employee->job_title,
            'employment_type' => $employee->employment_type,
            'pay_frequency' => $employee->pay_frequency,
            'basic_salary' => $employee->basic_salary,
            'status' => $employee->status,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formPayload(Employee $employee): array
    {
        return [
            ...$employee->only([
                'id',
                'company_id',
                'employee_number',
                'first_name',
                'middle_name',
                'last_name',
                'email',
                'phone',
                'address',
                'department',
                'job_title',
                'employment_type',
                'pay_frequency',
                'basic_salary',
                'tin',
                'sss_number',
                'philhealth_number',
                'pagibig_number',
                'bank_name',
                'bank_account_name',
                'bank_account_number',
                'status',
            ]),
            'birth_date' => $employee->birth_date?->toDateString(),
            'hire_date' => $employee->hire_date->toDateString(),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function auditedAttributes(): array
    {
        return [
            'company_id',
            'employee_number',
            'first_name',
            'middle_name',
            'last_name',
            'email',
            'phone',
            'department',
            'job_title',
            'employment_type',
            'pay_frequency',
            'basic_salary',
            'status',
        ];
    }
}
