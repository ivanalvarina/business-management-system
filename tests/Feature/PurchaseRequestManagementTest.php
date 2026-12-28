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
        'vendor_name' => $vendor === null ? 'Walk-in Supplier' : null,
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
                'quantity' => '2.00',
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

test('a typed vendor is added to the vendor list with an automatic code and reused by name', function () {
    $user = userWithPermissions(['purchase-requests.create', 'purchase-requests.view']);
    [$company] = purchaseRequestCompanyVendor($user);

    $this->actingAs($user)
        ->post(route('purchase-requests.store'), [...purchaseRequestPayload($company), 'vendor_name' => '  Octagon Computer Store '])
        ->assertRedirect();

    $purchaseRequest = PurchaseRequest::with('vendor.companies')->firstOrFail();

    expect($purchaseRequest->vendor_name)->toBeNull()
        ->and($purchaseRequest->vendor->vendor_name)->toBe('Octagon Computer Store')
        ->and($purchaseRequest->vendor->vendor_code)->toBe('VEN-000001')
        ->and($purchaseRequest->vendor->status)->toBe(Vendor::STATUS_ACTIVE)
        ->and($purchaseRequest->vendor->companies->pluck('id')->all())->toBe([$company->id]);

    $this->actingAs($user)
        ->post(route('purchase-requests.store'), [...purchaseRequestPayload($company), 'vendor_name' => 'octagon computer store'])
        ->assertRedirect();

    expect(PurchaseRequest::latest('id')->firstOrFail()->vendor_id)->toBe($purchaseRequest->vendor_id)
        ->and(Vendor::query()->named('Octagon Computer Store')->count())->toBe(1);
});

test('purchase requests need a vendor, and a typed name cannot revive an inactive vendor', function () {
    $user = userWithPermissions('purchase-requests.create');
    [$company, $vendor] = purchaseRequestCompanyVendor($user);
    $vendor->update(['status' => Vendor::STATUS_INACTIVE]);

    $this->actingAs($user)
        ->post(route('purchase-requests.store'), [...purchaseRequestPayload($company), 'vendor_name' => ''])
        ->assertSessionHasErrors(['vendor_id' => 'Select a vendor or type a new vendor name.']);

    $this->actingAs($user)
        ->post(route('purchase-requests.store'), [...purchaseRequestPayload($company), 'vendor_name' => $vendor->vendor_name])
        ->assertSessionHasErrors('vendor_name');

    expect(PurchaseRequest::count())->toBe(0);
});

test('purchase request quantities allow at most 2 decimals', function () {
    $user = userWithPermissions('purchase-requests.create');
    [$company, $vendor] = purchaseRequestCompanyVendor($user);
    $payload = purchaseRequestPayload($company, $vendor);
    $payload['items'][0]['quantity'] = '1.255';

    $this->actingAs($user)
        ->post(route('purchase-requests.store'), $payload)
        ->assertSessionHasErrors('items.0.quantity');
});

test('purchase request validation messages use readable field names', function () {
    $user = userWithPermissions('purchase-requests.create');
    [$company] = purchaseRequestCompanyVendor($user);
    $payload = purchaseRequestPayload($company);
    $payload['items'][] = [...$payload['items'][0], 'unit' => ''];

    $this->actingAs($user)
        ->post(route('purchase-requests.store'), [...$payload, 'request_date' => ''])
        ->assertSessionHasErrors([
            'request_date' => 'The request date field is required.',
            'items.1.unit' => 'The item #2 unit field is required.',
        ]);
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
