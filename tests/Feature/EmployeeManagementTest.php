<?php

use App\Models\Company;
use App\Models\Employee;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Models\User;

test('users without permission cannot access employee management', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('employees.index'))
        ->assertForbidden();
});

test('authorized users can create payroll-ready employee master data', function () {
    $user = userWithPermissions(['employees.view', 'employees.create']);
    $company = Company::factory()->create();
    $user->companies()->attach($company);

    $this->actingAs($user)
        ->post(route('employees.store'), employeePayload($company, [
            'employee_number' => 'EMP-0001',
            'first_name' => 'Juan',
            'last_name' => 'Dela Cruz',
        ]))
        ->assertRedirect(route('employees.index', ['company_id' => $company->id]));

    $this->assertDatabaseHas('employees', [
        'company_id' => $company->id,
        'employee_number' => 'EMP-0001',
        'first_name' => 'Juan',
        'last_name' => 'Dela Cruz',
        'basic_salary' => 30000,
        'status' => Employee::STATUS_ACTIVE,
    ]);
});

test('employee numbers are unique within a company', function () {
    $user = userWithPermissions('employees.create');
    $company = Company::factory()->create();
    $otherCompany = Company::factory()->create();
    $user->companies()->attach([$company->id, $otherCompany->id]);
    Employee::factory()->for($company)->create(['employee_number' => 'EMP-0001']);

    $this->actingAs($user)
        ->post(route('employees.store'), employeePayload($company))
        ->assertSessionHasErrors('employee_number');

    $this->actingAs($user)
        ->post(route('employees.store'), employeePayload($otherCompany))
        ->assertRedirect();

    expect(Employee::where('employee_number', 'EMP-0001')->count())->toBe(2);
});

test('employees are restricted to companies the user can access', function () {
    $user = userWithPermissions(['employees.view', 'employees.edit']);
    $assignedCompany = Company::factory()->create();
    $otherCompany = Company::factory()->create();
    $user->companies()->attach($assignedCompany);
    $visibleEmployee = Employee::factory()->for($assignedCompany)->create([
        'first_name' => 'Visible',
        'middle_name' => null,
        'last_name' => 'Employee',
    ]);
    $hiddenEmployee = Employee::factory()->for($otherCompany)->create([
        'first_name' => 'Hidden',
        'middle_name' => null,
        'last_name' => 'Employee',
    ]);

    $this->actingAs($user)
        ->get(route('employees.index', ['company_id' => $assignedCompany->id]))
        ->assertOk()
        ->assertSee('Visible Employee')
        ->assertDontSee('Hidden Employee');

    $this->actingAs($user)
        ->get(route('employees.edit', $hiddenEmployee))
        ->assertForbidden();

    $this->actingAs($user)
        ->get(route('employees.index', ['company_id' => $otherCompany->id]))
        ->assertForbidden();

    expect($visibleEmployee->company_id)->toBe($assignedCompany->id);
});

test('authorized users can update employee pay and employment details', function () {
    $user = userWithPermissions(['employees.view', 'employees.edit']);
    $company = Company::factory()->create();
    $user->companies()->attach($company);
    $employee = Employee::factory()->for($company)->create();

    $this->actingAs($user)
        ->put(route('employees.update', $employee), employeePayload($company, [
            'employee_number' => $employee->employee_number,
            'job_title' => 'Senior Payroll Assistant',
            'basic_salary' => '45000.00',
            'status' => Employee::STATUS_INACTIVE,
        ]))
        ->assertRedirect(route('employees.index', ['company_id' => $company->id]));

    expect($employee->fresh()->job_title)->toBe('Senior Payroll Assistant')
        ->and($employee->fresh()->basic_salary)->toBe('45000.00')
        ->and($employee->fresh()->status)->toBe(Employee::STATUS_INACTIVE);
});

test('updating employee salary recalculates draft payrolls without changing finalized payrolls', function () {
    $user = userWithPermissions(['employees.view', 'employees.edit']);
    $company = Company::factory()->create();
    $user->companies()->attach($company);
    $employee = Employee::factory()->for($company)->create(['basic_salary' => 30000]);
    $draftPayroll = Payroll::factory()->for($company)->for($user, 'creator')->create();
    $finalizedPayroll = Payroll::factory()->for($company)->for($user, 'creator')->create([
        'period_start' => '2026-09-01',
        'period_end' => '2026-09-15',
        'pay_date' => '2026-09-25',
        'status' => Payroll::STATUS_FINALIZED,
        'finalized_by' => $user->id,
        'finalized_at' => now(),
    ]);
    $draftItem = PayrollItem::factory()->for($draftPayroll)->for($employee)->create([
        'monthly_basic_salary' => 30000,
        'period_basic_pay' => 15000,
        'gross_pay' => 15000,
        'net_pay' => 15000,
    ]);
    $finalizedItem = PayrollItem::factory()->for($finalizedPayroll)->for($employee)->create([
        'monthly_basic_salary' => 30000,
        'period_basic_pay' => 15000,
        'gross_pay' => 15000,
        'net_pay' => 15000,
    ]);

    $this->actingAs($user)
        ->put(route('employees.update', $employee), employeePayload($company, [
            'employee_number' => $employee->employee_number,
            'basic_salary' => '45000.00',
        ]))
        ->assertRedirect(route('employees.index', ['company_id' => $company->id]));

    expect($employee->fresh()->basic_salary)->toBe('45000.00');
    expect($draftItem->fresh())
        ->monthly_basic_salary->toEqual(45000)
        ->period_basic_pay->toEqual(22500)
        ->daily_rate->toEqual(1730.77)
        ->hourly_rate->toEqual(216.35)
        ->gross_pay->toEqual(22500)
        ->net_pay->toEqual(22500);
    expect($finalizedItem->fresh())
        ->monthly_basic_salary->toEqual(30000)
        ->period_basic_pay->toEqual(15000)
        ->gross_pay->toEqual(15000)
        ->net_pay->toEqual(15000);
});

test('new active employees are added to matching draft payrolls only', function () {
    $user = userWithPermissions(['employees.view', 'employees.create']);
    $company = Company::factory()->create();
    $user->companies()->attach($company);
    $draftPayroll = Payroll::factory()->for($company)->for($user, 'creator')->create();
    $contractualPayroll = Payroll::factory()->for($company)->for($user, 'creator')->create(['payroll_group' => Payroll::GROUP_CONTRACTUAL]);
    $finalizedPayroll = Payroll::factory()->for($company)->for($user, 'creator')->create([
        'period_start' => '2026-09-01',
        'period_end' => '2026-09-15',
        'pay_date' => '2026-09-25',
        'status' => Payroll::STATUS_FINALIZED,
        'finalized_by' => $user->id,
        'finalized_at' => now(),
    ]);

    $this->actingAs($user)
        ->post(route('employees.store'), employeePayload($company))
        ->assertRedirect(route('employees.index', ['company_id' => $company->id]));

    $employee = Employee::firstWhere('employee_number', 'EMP-0001');
    expect($draftPayroll->items()->sole())
        ->employee_id->toBe($employee->id)
        ->monthly_basic_salary->toEqual(30000)
        ->period_basic_pay->toEqual(15000)
        ->and($contractualPayroll->items()->count())->toBe(0)
        ->and($finalizedPayroll->items()->count())->toBe(0);
});

test('saving an existing employee adds them to draft payrolls they are missing from without duplicates', function () {
    $user = userWithPermissions(['employees.view', 'employees.edit']);
    $company = Company::factory()->create();
    $user->companies()->attach($company);
    $employee = Employee::factory()->for($company)->create([
        'employment_type' => Employee::EMPLOYMENT_CONTRACTUAL,
        'pay_frequency' => Employee::PAY_FREQUENCY_SEMI_MONTHLY,
        'status' => Employee::STATUS_ACTIVE,
    ]);
    $draftPayroll = Payroll::factory()->for($company)->for($user, 'creator')->create(['payroll_group' => Payroll::GROUP_CONTRACTUAL]);
    $payload = employeePayload($company, [
        'employee_number' => $employee->employee_number,
        'employment_type' => Employee::EMPLOYMENT_CONTRACTUAL,
    ]);

    $this->actingAs($user)->put(route('employees.update', $employee), $payload)->assertRedirect();
    $this->actingAs($user)->put(route('employees.update', $employee), $payload)->assertRedirect();

    expect($draftPayroll->items()->sole()->employee_id)->toBe($employee->id);
});

test('authorized users can delete employees from an accessible company', function () {
    $user = userWithPermissions(['employees.view', 'employees.delete']);
    $company = Company::factory()->create();
    $user->companies()->attach($company);
    $employee = Employee::factory()->for($company)->create();
    $payrollItem = PayrollItem::factory()->for($employee)->create();

    $this->actingAs($user)
        ->delete(route('employees.destroy', $employee))
        ->assertRedirect(route('employees.index', ['company_id' => $company->id]));

    $this->assertModelMissing($employee);
    $this->assertModelExists($payrollItem);
    expect($payrollItem->fresh()->employee_id)->toBeNull();
});

test('users without delete permission cannot delete employees', function () {
    $user = userWithPermissions('employees.view');
    $company = Company::factory()->create();
    $user->companies()->attach($company);
    $employee = Employee::factory()->for($company)->create();

    $this->actingAs($user)
        ->delete(route('employees.destroy', $employee))
        ->assertForbidden();

    $this->assertModelExists($employee);
});

test('users cannot delete employees from an inaccessible company', function () {
    $user = userWithPermissions('employees.delete');
    $accessibleCompany = Company::factory()->create();
    $inaccessibleCompany = Company::factory()->create();
    $user->companies()->attach($accessibleCompany);
    $employee = Employee::factory()->for($inaccessibleCompany)->create();

    $this->actingAs($user)
        ->delete(route('employees.destroy', $employee))
        ->assertForbidden();

    $this->assertModelExists($employee);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function employeePayload(Company $company, array $overrides = []): array
{
    return [
        'company_id' => $company->id,
        'employee_number' => 'EMP-0001',
        'first_name' => 'Maria',
        'middle_name' => 'Santos',
        'last_name' => 'Reyes',
        'email' => 'maria.reyes@example.com',
        'phone' => '09171234567',
        'address' => 'Makati City',
        'birth_date' => '1990-05-15',
        'hire_date' => '2026-01-15',
        'department' => 'Finance',
        'job_title' => 'Payroll Assistant',
        'employment_type' => Employee::EMPLOYMENT_REGULAR,
        'pay_frequency' => Employee::PAY_FREQUENCY_SEMI_MONTHLY,
        'basic_salary' => '30000.00',
        'tin' => '123-456-789-000',
        'sss_number' => '12-3456789-0',
        'philhealth_number' => '12-345678901-2',
        'pagibig_number' => '1234-5678-9012',
        'bank_name' => 'MVP Bank',
        'bank_account_name' => 'Maria Santos Reyes',
        'bank_account_number' => '123456789012',
        'status' => Employee::STATUS_ACTIVE,
        ...$overrides,
    ];
}
