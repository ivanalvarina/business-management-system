<?php

use App\Models\Company;
use App\Models\Employee;
use App\Models\Payroll;
use App\Models\ThirteenthMonthItem;
use App\Models\ThirteenthMonthRun;
use App\Models\User;

test('users without permission cannot access 13th month runs', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('thirteenth-months.index'))
        ->assertForbidden();
});

test('creating a contractual run adds only active contractual employees with a zero amount', function () {
    $user = userWithPermissions(['thirteenth-months.create', 'thirteenth-months.view']);
    $company = Company::factory()->create();
    $user->companies()->attach($company);
    $contractual = Employee::factory()->for($company)->create(['employment_type' => Employee::EMPLOYMENT_CONTRACTUAL]);
    Employee::factory()->for($company)->create(['employment_type' => Employee::EMPLOYMENT_REGULAR]);
    Employee::factory()->for($company)->inactive()->create(['employment_type' => Employee::EMPLOYMENT_CONTRACTUAL]);

    $this->actingAs($user)
        ->post(route('thirteenth-months.store'), [
            'company_id' => $company->id,
            'year' => 2026,
            'employee_group' => Payroll::GROUP_CONTRACTUAL,
            'pay_date' => '2026-12-15',
        ])
        ->assertRedirect();

    $run = ThirteenthMonthRun::query()->sole();

    expect($run->status)->toBe(Payroll::STATUS_DRAFT)
        ->and($run->items()->pluck('employee_id')->all())->toBe([$contractual->id])
        ->and((float) $run->items()->sole()->amount)->toBe(0.0);
});

test('only one run per company, employee group and year is allowed', function () {
    $user = userWithPermissions('thirteenth-months.create');
    $run = ThirteenthMonthRun::factory()->create();
    $user->companies()->attach($run->company_id);
    Employee::factory()->for($run->company)->create(['employment_type' => Employee::EMPLOYMENT_REGULAR]);

    $this->actingAs($user)
        ->post(route('thirteenth-months.store'), [
            'company_id' => $run->company_id,
            'year' => $run->year,
            'employee_group' => $run->employee_group,
            'pay_date' => '2026-12-15',
        ])
        ->assertSessionHasErrors('year');

    expect(ThirteenthMonthRun::query()->count())->toBe(1);
});

test('draft amounts can be saved but finalized runs are locked', function () {
    $user = userWithPermissions(['thirteenth-months.edit', 'thirteenth-months.finalize']);
    $run = ThirteenthMonthRun::factory()->create();
    $user->companies()->attach($run->company_id);
    $item = ThirteenthMonthItem::factory()->for($run, 'run')->create();
    $payload = ['pay_date' => '2026-12-18', 'items' => [['id' => $item->id, 'amount' => '15000.50', 'remarks' => 'Full year']]];

    $this->actingAs($user)->put(route('thirteenth-months.update', $run), $payload)->assertRedirect();

    expect((float) $item->fresh()->amount)->toBe(15000.5)
        ->and($item->fresh()->remarks)->toBe('Full year')
        ->and($run->fresh()->pay_date->toDateString())->toBe('2026-12-18');

    $this->actingAs($user)->patch(route('thirteenth-months.finalize', $run))->assertRedirect();
    $this->actingAs($user)->put(route('thirteenth-months.update', $run), $payload)->assertForbidden();
});

test('items from another run cannot be updated', function () {
    $user = userWithPermissions('thirteenth-months.edit');
    $run = ThirteenthMonthRun::factory()->create();
    $user->companies()->attach($run->company_id);
    ThirteenthMonthItem::factory()->for($run, 'run')->create();
    $otherItem = ThirteenthMonthItem::factory()->create();

    $this->actingAs($user)
        ->put(route('thirteenth-months.update', $run), ['pay_date' => '2026-12-15', 'items' => [['id' => $otherItem->id, 'amount' => 999]]])
        ->assertNotFound();

    expect((float) $otherItem->fresh()->amount)->toBe(0.0);
});

test('authorized users can download the 13th month report as pdf and xlsx', function () {
    $user = userWithPermissions('thirteenth-months.export');
    $run = ThirteenthMonthRun::factory()->create();
    $user->companies()->attach($run->company_id);
    ThirteenthMonthItem::factory()->for($run, 'run')->create(['employee_name' => '=2+2', 'amount' => 15000]);

    $pdf = $this->actingAs($user)->get(route('thirteenth-months.report.pdf', $run));
    $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($pdf->getContent())->toStartWith('%PDF-');

    $excel = $this->actingAs($user)->get(route('thirteenth-months.report.excel', $run));
    $excel->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

    $path = tempnam(sys_get_temp_dir(), 'xlsx-test');
    file_put_contents($path, $excel->getContent());
    $zip = new ZipArchive;
    $zip->open($path);
    $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    unlink($path);

    expect($sheet)->toContain('t="inlineStr"><is><t xml:space="preserve">=2+2</t>')
        ->and($sheet)->toContain('<v>15000</v>');
});

test('users cannot open another company 13th month run', function () {
    $user = userWithPermissions(['thirteenth-months.view', 'thirteenth-months.export']);
    $run = ThirteenthMonthRun::factory()->create();

    $this->actingAs($user)->get(route('thirteenth-months.show', $run))->assertForbidden();
    $this->actingAs($user)->get(route('thirteenth-months.report.excel', $run))->assertForbidden();
});
