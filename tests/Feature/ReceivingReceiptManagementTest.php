<?php

use App\Models\Company;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\ReceivingReceipt;
use App\Models\User;
use App\Models\Vendor;

function receivingReceiptPurchaseOrder(User $user): array
{
    $company = Company::factory()->create();
    $vendor = Vendor::factory()->create();
    $company->users()->attach($user);
    $vendor->companies()->attach($company, ['status' => Company::STATUS_ACTIVE]);
    $purchaseOrder = PurchaseOrder::factory()->create([
        'company_id' => $company->id,
        'vendor_id' => $vendor->id,
        'status' => PurchaseOrder::STATUS_APPROVED,
    ]);
    $item = PurchaseOrderItem::factory()->create([
        'purchase_order_id' => $purchaseOrder->id,
        'description' => 'UPS unit',
        'quantity' => '2.0000',
    ]);

    return [$company, $vendor, $purchaseOrder, $item];
}

function receivingReceiptPayload(PurchaseOrder $purchaseOrder, PurchaseOrderItem $item): array
{
    return [
        'purchase_order_id' => $purchaseOrder->id,
        'invoice_no' => 'DR-001',
        'received_date' => '2026-09-29',
        'received_by_name' => 'Receiver User',
        'checked_by_name' => 'Checker User',
        'notes' => 'Complete',
        'items' => [
            [
                'purchase_order_item_id' => $item->id,
                'quantity' => '2.0000',
                'description' => 'UPS unit',
            ],
        ],
    ];
}

test('users without permission cannot access receiving receipt management', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('receiving-receipts.index'))
        ->assertForbidden();
});

test('authorized users can record receiving receipts against approved purchase orders', function () {
    $user = userWithPermissions(['receiving-receipts.create', 'receiving-receipts.view']);
    [$company, $vendor, $purchaseOrder, $item] = receivingReceiptPurchaseOrder($user);

    $this->actingAs($user)
        ->post(route('receiving-receipts.store'), receivingReceiptPayload($purchaseOrder, $item))
        ->assertRedirect();

    $receipt = ReceivingReceipt::with('items')->firstOrFail();

    expect($receipt->rr_no)->toBe('RR-2026-000001')
        ->and($receipt->company_id)->toBe($company->id)
        ->and($receipt->vendor_id)->toBe($vendor->id)
        ->and($receipt->items)->toHaveCount(1);
});

test('receiving receipt rejects inaccessible purchase orders and unrelated items', function () {
    $user = userWithPermissions('receiving-receipts.create');
    [$company, $vendor, $purchaseOrder, $item] = receivingReceiptPurchaseOrder($user);
    $otherPurchaseOrder = PurchaseOrder::factory()->create([
        'status' => PurchaseOrder::STATUS_APPROVED,
    ]);
    $otherItem = PurchaseOrderItem::factory()->create([
        'purchase_order_id' => $otherPurchaseOrder->id,
    ]);

    $this->actingAs($user)
        ->post(route('receiving-receipts.store'), receivingReceiptPayload($otherPurchaseOrder, $otherItem))
        ->assertSessionHasErrors('purchase_order_id');

    $this->actingAs($user)
        ->post(route('receiving-receipts.store'), receivingReceiptPayload($purchaseOrder, $otherItem))
        ->assertSessionHasErrors('items.0.purchase_order_item_id');
});

test('receipts cannot bring a purchase order line above its ordered quantity', function () {
    $user = userWithPermissions(['receiving-receipts.create', 'receiving-receipts.edit']);
    [, , $purchaseOrder, $item] = receivingReceiptPurchaseOrder($user);
    $receiveQuantity = function (string $quantity) use ($purchaseOrder, $item): array {
        $payload = receivingReceiptPayload($purchaseOrder, $item);
        $payload['items'][0]['quantity'] = $quantity;

        return $payload;
    };

    $this->actingAs($user)->post(route('receiving-receipts.store'), $receiveQuantity('1'))->assertSessionHasNoErrors();

    $this->actingAs($user)
        ->post(route('receiving-receipts.store'), $receiveQuantity('2'))
        ->assertSessionHasErrors(['items.0.quantity' => 'Only 1 left to receive for this item (ordered 2, already received 1).']);

    $this->actingAs($user)->post(route('receiving-receipts.store'), $receiveQuantity('1'))->assertSessionHasNoErrors();

    $firstReceipt = ReceivingReceipt::orderBy('id')->firstOrFail();

    $this->actingAs($user)
        ->put(route('receiving-receipts.update', $firstReceipt), $receiveQuantity('2'))
        ->assertSessionHasErrors('items.0.quantity');

    $this->actingAs($user)
        ->put(route('receiving-receipts.update', $firstReceipt), $receiveQuantity('1'))
        ->assertSessionHasNoErrors();

    expect(ReceivingReceipt::count())->toBe(2);
});

test('a purchase order completes when everything is received and reopens when a receipt is cancelled', function () {
    $user = userWithPermissions(['receiving-receipts.create', 'receiving-receipts.edit', 'receiving-receipts.delete']);
    [, , $purchaseOrder, $item] = receivingReceiptPurchaseOrder($user);
    $payload = receivingReceiptPayload($purchaseOrder, $item);
    $payload['items'][0]['quantity'] = '1';

    $this->actingAs($user)->post(route('receiving-receipts.store'), $payload)->assertSessionHasNoErrors();

    expect($purchaseOrder->fresh()->status)->toBe(PurchaseOrder::STATUS_APPROVED);

    $this->actingAs($user)->post(route('receiving-receipts.store'), $payload)->assertSessionHasNoErrors();

    expect($purchaseOrder->fresh()->status)->toBe(PurchaseOrder::STATUS_COMPLETED);

    $receipt = ReceivingReceipt::latest('id')->firstOrFail();

    $this->actingAs($user)
        ->patch(route('receiving-receipts.cancel', $receipt))
        ->assertSessionHasErrors('remarks');

    $this->actingAs($user)
        ->patch(route('receiving-receipts.cancel', $receipt), ['remarks' => 'Wrong delivery'])
        ->assertRedirect();

    expect($receipt->fresh()->status)->toBe(ReceivingReceipt::STATUS_CANCELLED)
        ->and($purchaseOrder->fresh()->status)->toBe(PurchaseOrder::STATUS_SENT);

    $this->actingAs($user)
        ->get(route('receiving-receipts.edit', $receipt))
        ->assertForbidden();
});

test('completed purchase orders cannot get new receipts and are not offered in the form', function () {
    $user = userWithPermissions('receiving-receipts.create');
    [, , $purchaseOrder, $item] = receivingReceiptPurchaseOrder($user);
    $purchaseOrder->update(['status' => PurchaseOrder::STATUS_COMPLETED]);

    $this->actingAs($user)
        ->post(route('receiving-receipts.store'), receivingReceiptPayload($purchaseOrder, $item))
        ->assertSessionHasErrors('purchase_order_id');

    $this->actingAs($user)
        ->get(route('receiving-receipts.create'))
        ->assertInertia(fn ($page) => $page->has('purchaseOrders', 0));
});
