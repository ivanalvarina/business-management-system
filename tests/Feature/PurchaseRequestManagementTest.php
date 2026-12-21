<?php

use App\Models\Company;
use App\Models\ProductService;
use App\Models\PurchaseRequest;
use App\Models\User;
use App\Models\Vendor;

function purchaseRequestCompanyVendor(User $user): array
{
    $company = Company::factory()->create();
    $vendor = Vendor::factory()->create();
    $company->users()->attach($user);
    $vendor->companies()->attach($company, ['status' => Company::STATUS_ACTIVE]);

    return [$company, $vendor];
}

function purchaseRequestPayload(Company $company, ?Vendor $vendor = null, ?ProductService $product = null): array
{
    return [
        'company_id' => $company->id,
        'vendor_id' => $vendor?->id,
        'request_type' => PurchaseRequest::TYPE_CLIENT,
        'request_date' => '2026-09-29',
        'date_required' => '2026-10-05',
        'client_project' => 'Mariam Rose',
        'requested_by_name' => 'Harold Asuncion',
        'checked_by_name' => 'Checker User',
        'noted_by_name' => 'Rose Paguia',
        'currency' => 'PHP',
        'notes' => 'Urgent request',
        'items' => [
            [
                'product_service_id' => $product?->id,
                'description' => 'UPS unit',
                'quantity' => '2.0000',
                'unit' => 'Unit',
                'unit_price' => '100.00',
                'tax' => '12.00',
            ],
        ],
    ];
}

test('users without permission cannot access purchase request management', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('purchase-requests.index'))
        ->assertForbidden();
});

test('authorized users can create purchase requests with calculated totals and system numbers', function () {
    $user = userWithPermissions(['purchase-requests.create', 'purchase-requests.view']);
    [$company, $vendor] = purchaseRequestCompanyVendor($user);
    $product = ProductService::factory()->create(['status' => ProductService::STATUS_ACTIVE]);

    $this->actingAs($user)
        ->post(route('purchase-requests.store'), purchaseRequestPayload($company, $vendor, $product))
        ->assertRedirect();

    $purchaseRequest = PurchaseRequest::with('items')->firstOrFail();

    expect($purchaseRequest->pr_no)->toBe('PR-2026-000001')
        ->and($purchaseRequest->subtotal)->toBe('200.00')
        ->and($purchaseRequest->tax_amount)->toBe('12.00')
        ->and($purchaseRequest->total_amount)->toBe('212.00')
        ->and($purchaseRequest->items)->toHaveCount(1);
});

test('purchase request company access and vendor relationship are enforced', function () {
    $user = userWithPermissions('purchase-requests.create');
    [$company, $vendor] = purchaseRequestCompanyVendor($user);
    $otherCompany = Company::factory()->create();
    $otherVendor = Vendor::factory()->create();

    $this->actingAs($user)
        ->post(route('purchase-requests.store'), purchaseRequestPayload($otherCompany, $vendor))
        ->assertSessionHasErrors('company_id');

    $this->actingAs($user)
        ->post(route('purchase-requests.store'), purchaseRequestPayload($company, $otherVendor))
        ->assertSessionHasErrors('vendor_id');
});

test('internal purchase requests need a department and purpose instead of a client project', function () {
    $user = userWithPermissions(['purchase-requests.create', 'purchase-requests.view']);
    [$company] = purchaseRequestCompanyVendor($user);
    $payload = [...purchaseRequestPayload($company), 'request_type' => PurchaseRequest::TYPE_INTERNAL];

    $this->actingAs($user)
        ->post(route('purchase-requests.store'), $payload)
        ->assertSessionHasErrors(['department', 'purpose']);

    $this->actingAs($user)
        ->post(route('purchase-requests.store'), [...$payload, 'department' => 'IT', 'purpose' => 'Laptop for new hire'])
        ->assertRedirect();

    expect(PurchaseRequest::firstOrFail()->only(['request_type', 'client_project', 'department', 'purpose']))->toBe([
        'request_type' => PurchaseRequest::TYPE_INTERNAL,
        'client_project' => null,
        'department' => 'IT',
        'purpose' => 'Laptop for new hire',
    ]);
});

test('a vendor that is not in the vendor list can be typed by hand', function () {
    $user = userWithPermissions(['purchase-requests.create', 'purchase-requests.view']);
    [$company, $vendor] = purchaseRequestCompanyVendor($user);

    $this->actingAs($user)
        ->post(route('purchase-requests.store'), [...purchaseRequestPayload($company), 'vendor_name' => 'Octagon Computer Store'])
        ->assertRedirect();

    $purchaseRequest = PurchaseRequest::firstOrFail();

    expect($purchaseRequest->vendor_id)->toBeNull()
        ->and($purchaseRequest->vendor_name)->toBe('Octagon Computer Store');

    $this->actingAs($user)
        ->get(route('purchase-requests.show', $purchaseRequest))
        ->assertInertia(fn ($page) => $page->where('purchaseRequest.vendor.vendor_name', 'Octagon Computer Store'));

    $this->actingAs($user)
        ->post(route('purchase-requests.store'), [...purchaseRequestPayload($company, $vendor), 'vendor_name' => 'Ignored'])
        ->assertRedirect();

    expect(PurchaseRequest::latest('id')->firstOrFail()->vendor_name)->toBeNull();
});

test('client purchase requests need a client or project', function () {
    $user = userWithPermissions('purchase-requests.create');
    [$company] = purchaseRequestCompanyVendor($user);

    $this->actingAs($user)
        ->post(route('purchase-requests.store'), [...purchaseRequestPayload($company), 'client_project' => ''])
        ->assertSessionHasErrors('client_project');
});

test('purchase request status transitions are controlled', function () {
    $user = userWithPermissions([
        'purchase-requests.view',
        'purchase-requests.submit',
        'purchase-requests.approve',
        'purchase-requests.edit',
    ]);
    [$company, $vendor] = purchaseRequestCompanyVendor($user);
    $purchaseRequest = PurchaseRequest::factory()->create([
        'company_id' => $company->id,
        'vendor_id' => $vendor->id,
        'status' => PurchaseRequest::STATUS_DRAFT,
    ]);

    $this->actingAs($user)
        ->patch(route('purchase-requests.approve', $purchaseRequest))
        ->assertStatus(422);

    $this->actingAs($user)
        ->patch(route('purchase-requests.submit', $purchaseRequest))
        ->assertRedirect();

    expect($purchaseRequest->fresh()->status)->toBe(PurchaseRequest::STATUS_FOR_APPROVAL);

    $this->actingAs($user)
        ->patch(route('purchase-requests.approve', $purchaseRequest))
        ->assertRedirect();

    expect($purchaseRequest->fresh()->status)->toBe(PurchaseRequest::STATUS_APPROVED);
});
