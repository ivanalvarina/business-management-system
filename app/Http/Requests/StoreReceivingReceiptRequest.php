<?php

namespace App\Http\Requests;

use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\ReceivingReceipt;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreReceivingReceiptRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', ReceivingReceipt::class) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'purchase_order_id' => ['required', 'integer', 'exists:purchase_orders,id'],
            'invoice_no' => ['required', 'string', 'max:255'],
            'received_date' => ['required', 'date'],
            'received_by_name' => ['nullable', 'string', 'max:255'],
            'checked_by_name' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.purchase_order_item_id' => ['required', 'integer', 'exists:purchase_order_items,id'],
            'items.*.quantity' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:999999999.99'],
            'items.*.description' => ['required', 'string'],
            // Proof of delivery saved together with the receipt; more can be added later on the receipt page.
            'attachments' => ['nullable', 'array', 'max:'.StoreDocumentRequest::RECEIVING_RECEIPT_MAX_FILES],
            'attachments.*' => ['file', 'max:'.StoreDocumentRequest::RECEIVING_RECEIPT_MAX_KILOBYTES, StoreDocumentRequest::ALLOWED_MIMES],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'purchase_order_id' => 'purchase order',
            'invoice_no' => 'invoice / DR number',
            'received_date' => 'received date',
            'items.*.purchase_order_item_id' => 'item #:position PO line',
            'items.*.quantity' => 'item #:position quantity',
            'items.*.description' => 'item #:position particulars',
            'attachments' => 'attachments',
            'attachments.*' => 'attachment #:position',
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $this->validatePurchaseOrderAccess($validator);
                $this->validatePurchaseOrderItems($validator);

                if ($this->hasFile('attachments') && ! $this->user()?->can('documents.upload')) {
                    $validator->errors()->add('attachments', __('You do not have permission to upload documents.'));
                }
            },
        ];
    }

    private function validatePurchaseOrderAccess(Validator $validator): void
    {
        if ($validator->errors()->has('purchase_order_id')) {
            return;
        }

        $purchaseOrder = PurchaseOrder::with('company')->find($this->integer('purchase_order_id'));

        if (! $purchaseOrder || ! $this->user()?->canAccessCompany($purchaseOrder->company)) {
            $validator->errors()->add('purchase_order_id', __('You may only receive purchase orders for companies you can access.'));

            return;
        }

        $editedReceipt = $this->route('receiving_receipt');
        $isOwnCompletedOrder = $editedReceipt instanceof ReceivingReceipt
            && $purchaseOrder->status === PurchaseOrder::STATUS_COMPLETED
            && (int) $editedReceipt->purchase_order_id === (int) $purchaseOrder->id;

        if (! $isOwnCompletedOrder && ! in_array($purchaseOrder->status, [PurchaseOrder::STATUS_APPROVED, PurchaseOrder::STATUS_SENT], true)) {
            $validator->errors()->add('purchase_order_id', __('Only approved or sent purchase orders can be received.'));
        }
    }

    private function validatePurchaseOrderItems(Validator $validator): void
    {
        if ($validator->errors()->has('purchase_order_id')) {
            return;
        }

        $itemIds = collect((array) $this->input('items', []))
            ->pluck('purchase_order_item_id')
            ->filter()
            ->map(fn (mixed $itemId): int => (int) $itemId)
            ->unique()
            ->values();

        if ($itemIds->isEmpty()) {
            return;
        }

        $validItemIds = PurchaseOrderItem::query()
            ->whereIn('id', $itemIds)
            ->where('purchase_order_id', $this->integer('purchase_order_id'))
            ->pluck('id')
            ->all();

        $invalidItemIds = $itemIds->diff($validItemIds);

        foreach ((array) $this->input('items', []) as $index => $item) {
            if ($invalidItemIds->contains((int) ($item['purchase_order_item_id'] ?? 0))) {
                $validator->errors()->add("items.{$index}.purchase_order_item_id", __('The selected item does not belong to the purchase order.'));
            }
        }
    }
}
