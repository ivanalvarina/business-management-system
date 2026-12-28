<?php

use App\Models\Client;
use App\Models\ClientPurchaseOrder;
use App\Models\Company;
use App\Models\Payroll;
use App\Models\PayrollItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestItem;
use App\Models\ReceivingReceipt;
use App\Models\ReceivingReceiptItem;
use App\Models\ThirteenthMonthItem;
use App\Models\ThirteenthMonthRun;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorCategory;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * One company with a known year of documents, so every total can be worked out by hand:
 * income 10,000 · purchases 560 + 500 · payroll 2,500 · 13th month 3,000.
 */
function financialReportScenario(User $user): Company
{
    $company = Company::factory()->create();
    $company->users()->attach($user);
    $otherCompany = Company::factory()->create();
    $client = Client::factory()->create(['client_name' => 'Acme Corp']);
    $utilities = VendorCategory::factory()->create(['name' => 'Utilities']);
    $vendor = Vendor::factory()->create(['vendor_name' => 'Meralco', 'vendor_category_id' => $utilities->id]);

    // Income: fulfilled in March counts; processing is only expected; cancelled and other companies never count.
    ClientPurchaseOrder::factory()->create(['company_id' => $company->id, 'client_id' => $client->id, 'amount' => '10000.00', 'status' => ClientPurchaseOrder::STATUS_FULFILLED, 'fulfilled_at' => '2026-03-10 10:00:00']);
    ClientPurchaseOrder::factory()->create(['company_id' => $company->id, 'client_id' => $client->id, 'amount' => '5000.00', 'status' => ClientPurchaseOrder::STATUS_PROCESSING]);
    ClientPurchaseOrder::factory()->create(['company_id' => $company->id, 'client_id' => $client->id, 'amount' => '7777.00', 'status' => ClientPurchaseOrder::STATUS_CANCELLED, 'fulfilled_at' => '2026-03-11 10:00:00']);
    ClientPurchaseOrder::factory()->create(['company_id' => $otherCompany->id, 'client_id' => $client->id, 'amount' => '9999.00', 'status' => ClientPurchaseOrder::STATUS_FULFILLED, 'fulfilled_at' => '2026-03-12 10:00:00']);

    // PO 1 (still open): 10 units for 1,120. Half received in March = 560; a cancelled receipt never counts.
    $itRequest = PurchaseRequest::factory()->create(['company_id' => $company->id, 'request_type' => PurchaseRequest::TYPE_INTERNAL, 'department' => 'IT']);
    $openOrder = PurchaseOrder::factory()->create(['company_id' => $company->id, 'vendor_id' => $vendor->id, 'status' => PurchaseOrder::STATUS_APPROVED]);
    $openLine = PurchaseOrderItem::factory()->create([
        'purchase_order_id' => $openOrder->id,
        'purchase_request_item_id' => PurchaseRequestItem::factory()->create(['purchase_request_id' => $itRequest->id])->id,
        'quantity' => '10.0000',
        'line_total' => '1120.00',
    ]);
    $received = ReceivingReceipt::factory()->create(['company_id' => $company->id, 'purchase_order_id' => $openOrder->id, 'vendor_id' => $vendor->id, 'received_date' => '2026-03-20', 'status' => ReceivingReceipt::STATUS_RECEIVED]);
    ReceivingReceiptItem::factory()->create(['receiving_receipt_id' => $received->id, 'purchase_order_item_id' => $openLine->id, 'quantity' => '5.0000']);
    $cancelled = ReceivingReceipt::factory()->create(['company_id' => $company->id, 'purchase_order_id' => $openOrder->id, 'vendor_id' => $vendor->id, 'received_date' => '2026-03-21', 'status' => ReceivingReceipt::STATUS_CANCELLED]);
    ReceivingReceiptItem::factory()->create(['receiving_receipt_id' => $cancelled->id, 'purchase_order_item_id' => $openLine->id, 'quantity' => '5.0000']);

    // PO 2 (completed) built from 2 PRs, fully received in April: 300 to a client project, 200 to Admin.
    $projectRequest = PurchaseRequest::factory()->create(['company_id' => $company->id, 'request_type' => PurchaseRequest::TYPE_CLIENT, 'client_project' => 'Mariam Rose']);
    $adminRequest = PurchaseRequest::factory()->create(['company_id' => $company->id, 'request_type' => PurchaseRequest::TYPE_INTERNAL, 'department' => 'Admin']);
    $closedOrder = PurchaseOrder::factory()->create(['company_id' => $company->id, 'vendor_id' => $vendor->id, 'status' => PurchaseOrder::STATUS_COMPLETED]);
    $closedReceipt = ReceivingReceipt::factory()->create(['company_id' => $company->id, 'purchase_order_id' => $closedOrder->id, 'vendor_id' => $vendor->id, 'received_date' => '2026-04-05', 'status' => ReceivingReceipt::STATUS_RECEIVED]);

    foreach ([[$projectRequest, '1.0000', '300.00'], [$adminRequest, '2.0000', '200.00']] as [$request, $quantity, $total]) {
        $line = PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $closedOrder->id,
            'purchase_request_item_id' => PurchaseRequestItem::factory()->create(['purchase_request_id' => $request->id])->id,
            'quantity' => $quantity,
            'line_total' => $total,
        ]);
        ReceivingReceiptItem::factory()->create(['receiving_receipt_id' => $closedReceipt->id, 'purchase_order_item_id' => $line->id, 'quantity' => $quantity]);
    }

    // Payroll: only finalized runs count, by pay date.
    $payroll = Payroll::factory()->create(['company_id' => $company->id, 'pay_date' => '2026-03-25', 'status' => Payroll::STATUS_FINALIZED]);
    PayrollItem::factory()->create(['payroll_id' => $payroll->id, 'gross_pay' => '1000.00']);
    PayrollItem::factory()->create(['payroll_id' => $payroll->id, 'gross_pay' => '1500.00']);
    $draftPayroll = Payroll::factory()->create(['company_id' => $company->id, 'period_start' => '2026-02-16', 'period_end' => '2026-02-28', 'pay_date' => '2026-03-10', 'status' => Payroll::STATUS_DRAFT]);
    PayrollItem::factory()->create(['payroll_id' => $draftPayroll->id, 'gross_pay' => '999.00']);

    $thirteenthMonth = ThirteenthMonthRun::factory()->create(['company_id' => $company->id, 'pay_date' => '2026-12-15', 'status' => Payroll::STATUS_FINALIZED]);
    ThirteenthMonthItem::factory()->create(['thirteenth_month_run_id' => $thirteenthMonth->id, 'amount' => '3000.00']);

    return $company;
}

test('the income vs expenses report needs the financial reports permission', function () {
    $this->actingAs(userWithPermissions('reports.view'))
        ->get(route('reports.financial'))
        ->assertForbidden();
});

test('income and expenses are totalled per month from the right documents', function () {
    $user = userWithPermissions('reports.financial');
    financialReportScenario($user);

    $this->actingAs($user)
        ->get(route('reports.financial', ['year' => 2026]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('reports/Financial')
            ->where('report.totals.income', 10000)
            ->where('report.totals.purchases', 1060)
            ->where('report.totals.payroll', 2500)
            ->where('report.totals.thirteenth_month', 3000)
            ->where('report.totals.expenses', 6560)
            ->where('report.totals.net', 3440)
            ->where('report.totals.margin', 34.4)
            ->where('report.months.2.income', 10000)
            ->where('report.months.2.purchases', 560)
            ->where('report.months.2.payroll', 2500)
            ->where('report.months.3.purchases', 500)
            ->where('report.pipeline.expected_income', 5000)
            ->where('report.pipeline.committed_spending', 560)
            ->where('report.breakdowns.vendor_categories.0', ['name' => 'Utilities', 'amount' => 1060])
            ->where('report.breakdowns.clients.0', ['name' => 'Acme Corp', 'amount' => 10000])
            ->where('report.breakdowns.departments', [
                ['name' => 'Department: IT', 'amount' => 560],
                ['name' => 'Project: Mariam Rose', 'amount' => 300],
                ['name' => 'Department: Admin', 'amount' => 200],
            ])
        );
});

test('the month range narrows the report', function () {
    $user = userWithPermissions('reports.financial');
    financialReportScenario($user);

    $this->actingAs($user)
        ->get(route('reports.financial', ['year' => 2026, 'month_from' => 4, 'month_to' => 4]))
        ->assertInertia(fn (Assert $page) => $page
            ->has('report.months', 1)
            ->where('report.totals.income', 0)
            ->where('report.totals.purchases', 500)
            ->where('report.totals.margin', null)
        );
});

test('users only see companies they can access', function () {
    $user = userWithPermissions('reports.financial');
    financialReportScenario($user);
    $otherCompany = Company::factory()->create();

    $this->actingAs($user)
        ->get(route('reports.financial', ['company_id' => $otherCompany->id]))
        ->assertForbidden();

    $this->actingAs($user)
        ->get(route('reports.financial', ['year' => 2026]))
        ->assertInertia(fn (Assert $page) => $page->has('companies', 1));
});

test('the monthly table can be exported as CSV', function () {
    $user = userWithPermissions('reports.financial');
    financialReportScenario($user);

    $csv = $this->actingAs($user)
        ->get(route('reports.financial.export', ['year' => 2026]))
        ->assertOk()
        ->streamedContent();

    expect($csv)->toContain('Month,Income,Purchases,Payroll,"13th month","Total expenses",Net')
        ->and($csv)->toContain('"Mar 2026",10000,560,2500,0,3060,6940')
        ->and($csv)->toContain('Total,10000,1060,2500,3000,6560,3440');
});
