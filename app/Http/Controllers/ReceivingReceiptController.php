<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreReceivingReceiptRequest;
use App\Http\Requests\UpdateReceivingReceiptRequest;
use App\Models\Document;
use App\Models\DocumentSequence;
use App\Models\PurchaseOrder;
use App\Models\ReceivingReceipt;
use App\Models\ReceivingReceiptItem;
use App\Models\User;
use App\Support\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class ReceivingReceiptController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', ReceivingReceipt::class);

        $search = $request->string('search')->trim()->toString();
        $status = $request->string('status')->trim()->toString();
        $user = $request->user();

        return Inertia::render('receiving-receipts/Index', [
            'filters' => [
                'search' => $search,
                'status' => $status === '' ? 'all' : $status,
            ],
            'receivingReceipts' => ReceivingReceipt::query()
                ->select(['id', 'rr_no', 'company_id', 'purchase_order_id', 'vendor_id', 'invoice_no', 'received_date', 'status'])
                ->with(['company:id,company_code,company_name', 'vendor:id,vendor_code,vendor_name', 'purchaseOrder:id,po_no'])
                ->when(! $user->hasGlobalCompanyAccess(), fn (Builder $query) => $query->whereHas('company.users', fn (Builder $query) => $query->whereKey($user->id)))
                ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $query) use ($search): void {
                    $query->where('rr_no', 'like', "%{$search}%")
                        ->orWhere('invoice_no', 'like', "%{$search}%")
                        ->orWhereHas('purchaseOrder', fn (Builder $query) => $query->where('po_no', 'like', "%{$search}%"))
                        ->orWhereHas('vendor', fn (Builder $query) => $query
                            ->where('vendor_code', 'like', "%{$search}%")
                            ->orWhere('vendor_name', 'like', "%{$search}%"));
                }))
                ->when(in_array($status, ReceivingReceipt::statuses(), true), fn (Builder $query) => $query->where('status', $status))
                ->latest('received_date')
                ->latest('id')
                ->paginate(10)
                ->withQueryString()
                ->through(fn (ReceivingReceipt $receivingReceipt): array => $this->summaryPayload($receivingReceipt)),
            'statuses' => ReceivingReceipt::statuses(),
            'can' => [
                'create' => $request->user()->can('create', ReceivingReceipt::class),
                'edit' => $request->user()->can('receiving-receipts.edit'),
                'print' => $request->user()->can('receiving-receipts.print'),
            ],
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('create', ReceivingReceipt::class);

        return Inertia::render('receiving-receipts/Create', $this->formOptions($request->user()));
    }

    public function store(StoreReceivingReceiptRequest $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validated();
        $purchaseOrder = PurchaseOrder::findOrFail($validated['purchase_order_id']);
        $storedPaths = [];

        try {
            $receivingReceipt = $this->createReceipt($request, $validated, $purchaseOrder, $audit, $storedPaths);
        } catch (Throwable $exception) {
            // Nothing was saved, so do not leave the uploaded files behind.
            Storage::disk('local')->delete($storedPaths);

            throw $exception;
        }

        $audit->record('receiving-receipts', 'created', $receivingReceipt, newValues: $receivingReceipt->only($this->auditedAttributes()), request: $request);

        foreach ($receivingReceipt->documents as $document) {
            $audit->record('documents', 'uploaded', $document, newValues: $document->only(['document_type', 'original_filename', 'mime_type', 'file_size']), request: $request);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Receiving receipt recorded.')]);

        return to_route('receiving-receipts.show', $receivingReceipt);
    }

    /**
     * Saves the receipt, its lines and its attachments in one transaction.
     *
     * @param  array<string, mixed>  $validated
     * @param  array<int, string>  $storedPaths  filled with each stored file, so the caller can remove them on failure
     */
    private function createReceipt(StoreReceivingReceiptRequest $request, array $validated, PurchaseOrder $purchaseOrder, AuditLogger $audit, array &$storedPaths): ReceivingReceipt
    {
        return DB::transaction(function () use ($request, $validated, $purchaseOrder, $audit, &$storedPaths): ReceivingReceipt {
            $this->ensureNotOverReceived($purchaseOrder, $validated['items']);

            $receivingReceipt = ReceivingReceipt::create([
                'rr_no' => DocumentSequence::nextReceivingReceiptNumber($validated['received_date']),
                'company_id' => $purchaseOrder->company_id,
                'purchase_order_id' => $purchaseOrder->id,
                'vendor_id' => $purchaseOrder->vendor_id,
                'invoice_no' => $validated['invoice_no'] ?? null,
                'received_date' => $validated['received_date'],
                'received_by_name' => $validated['received_by_name'] ?? null,
                'checked_by_name' => $validated['checked_by_name'] ?? null,
                'status' => ReceivingReceipt::STATUS_RECEIVED,
                'notes' => $validated['notes'] ?? null,
                'created_by' => $request->user()->id,
            ]);

            $this->syncItems($receivingReceipt, $validated['items']);
            $this->syncPurchaseOrderCompletion($purchaseOrder, $request, $audit);

            foreach ($request->file('attachments', []) as $file) {
                $storedPaths[] = $storedPath = $file->store('documents', 'local');

                $receivingReceipt->documents()->create([
                    'document_type' => __('Delivery receipt / invoice'),
                    'original_filename' => Document::safeFilename($file->getClientOriginalName()),
                    'stored_path' => $storedPath,
                    'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                    'file_size' => $file->getSize(),
                    'uploaded_by' => $request->user()->id,
                ]);
            }

            return $receivingReceipt;
        });
    }

    public function show(Request $request, ReceivingReceipt $receivingReceipt): Response
    {
        Gate::authorize('view', $receivingReceipt);

        $receivingReceipt->load([...$this->detailRelations(), 'documents.uploader:id,name']);
        $isOpen = $receivingReceipt->status !== ReceivingReceipt::STATUS_CANCELLED;

        return Inertia::render('receiving-receipts/Show', [
            'receivingReceipt' => [
                ...$this->payload($receivingReceipt),
                'documents' => $receivingReceipt->documents->map->toPayload()->values(),
            ],
            'can' => [
                'edit' => $request->user()->can('update', $receivingReceipt),
                'cancel' => $request->user()->can('cancel', $receivingReceipt),
                'print' => $request->user()->can('print', $receivingReceipt),
                // A cancelled receipt keeps its proof as it was.
                'uploadDocuments' => $isOpen && $request->user()->can('documents.upload'),
                'downloadDocuments' => $request->user()->can('documents.download'),
                'deleteDocuments' => $isOpen && $request->user()->can('documents.delete'),
            ],
        ]);
    }

    public function edit(Request $request, ReceivingReceipt $receivingReceipt): Response
    {
        Gate::authorize('update', $receivingReceipt);

        $receivingReceipt->load(['items', 'purchaseOrder.items']);

        return Inertia::render('receiving-receipts/Edit', [
            'receivingReceipt' => $this->formPayload($receivingReceipt),
            ...$this->formOptions($request->user(), $receivingReceipt),
        ]);
    }

    public function update(UpdateReceivingReceiptRequest $request, ReceivingReceipt $receivingReceipt, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validated();
        $purchaseOrder = PurchaseOrder::findOrFail($validated['purchase_order_id']);
        $oldValues = $receivingReceipt->only($this->auditedAttributes());

        $previousPurchaseOrder = $receivingReceipt->purchaseOrder;

        DB::transaction(function () use ($receivingReceipt, $validated, $purchaseOrder, $previousPurchaseOrder, $request, $audit): void {
            $this->ensureNotOverReceived($purchaseOrder, $validated['items'], $receivingReceipt->id);

            $receivingReceipt->update([
                'company_id' => $purchaseOrder->company_id,
                'purchase_order_id' => $purchaseOrder->id,
                'vendor_id' => $purchaseOrder->vendor_id,
                'invoice_no' => $validated['invoice_no'] ?? null,
                'received_date' => $validated['received_date'],
                'received_by_name' => $validated['received_by_name'] ?? null,
                'checked_by_name' => $validated['checked_by_name'] ?? null,
                'notes' => $validated['notes'] ?? null,
            ]);

            $this->syncItems($receivingReceipt, $validated['items']);
            $this->syncPurchaseOrderCompletion($purchaseOrder, $request, $audit);

            if ($previousPurchaseOrder->isNot($purchaseOrder)) {
                $this->syncPurchaseOrderCompletion($previousPurchaseOrder, $request, $audit);
            }
        });

        $audit->recordChanges('receiving-receipts', 'updated', $receivingReceipt, $oldValues, $receivingReceipt->getChanges(), $request);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Receiving receipt updated.')]);

        return to_route('receiving-receipts.show', $receivingReceipt);
    }

    /**
     * Receipts are cancelled, never deleted, so the receiving history stays complete.
     */
    public function cancel(Request $request, ReceivingReceipt $receivingReceipt, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('cancel', $receivingReceipt);

        $remarks = $request->validate(['remarks' => ['required', 'string', 'max:1000']])['remarks'];

        DB::transaction(function () use ($receivingReceipt, $remarks, $request, $audit): void {
            PurchaseOrder::query()->whereKey($receivingReceipt->purchase_order_id)->lockForUpdate()->first();

            $receivingReceipt->update([
                'status' => ReceivingReceipt::STATUS_CANCELLED,
                'notes' => trim(($receivingReceipt->notes ?? '')."\nCancelled: {$remarks}"),
            ]);

            $this->syncPurchaseOrderCompletion($receivingReceipt->purchaseOrder, $request, $audit);
        });

        $audit->record('receiving-receipts', 'cancelled', $receivingReceipt, oldValues: ['status' => ReceivingReceipt::STATUS_RECEIVED], newValues: ['status' => ReceivingReceipt::STATUS_CANCELLED, 'remarks' => $remarks], request: $request);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Receiving receipt cancelled.')]);

        return back();
    }

    public function print(ReceivingReceipt $receivingReceipt): Response
    {
        Gate::authorize('print', $receivingReceipt);

        $receivingReceipt->load($this->detailRelations());

        return Inertia::render('receiving-receipts/Print', [
            'receivingReceipt' => $this->payload($receivingReceipt),
        ]);
    }

    /**
     * Stops a receipt that would bring any PO line above its ordered quantity.
     * Locks the purchase order row first, so two receipts saved at once are checked one after the other.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private function ensureNotOverReceived(PurchaseOrder $purchaseOrder, array $items, ?int $exceptReceiptId = null): void
    {
        PurchaseOrder::query()->whereKey($purchaseOrder->id)->lockForUpdate()->first();

        $orderedQuantities = $purchaseOrder->items()->pluck('quantity', 'id');
        $receivedQuantities = $purchaseOrder->receivedQuantities($exceptReceiptId);

        $errors = [];
        $receivingNow = [];

        foreach (array_values($items) as $index => $item) {
            $itemId = (int) ($item['purchase_order_item_id'] ?? 0);

            if ($itemId === 0 || ! $orderedQuantities->has($itemId)) {
                continue;
            }

            $receivingNow[$itemId] = ($receivingNow[$itemId] ?? 0) + (float) $item['quantity'];
            $ordered = (float) $orderedQuantities[$itemId];
            $alreadyReceived = (float) ($receivedQuantities[$itemId] ?? 0);

            if (round($alreadyReceived + $receivingNow[$itemId], 4) > round($ordered, 4)) {
                $errors["items.{$index}.quantity"] = __('Only :remaining left to receive for this item (ordered :ordered, already received :received).', [
                    'remaining' => (string) round(max(0, $ordered - $alreadyReceived), 4),
                    'ordered' => (string) round($ordered, 4),
                    'received' => (string) round($alreadyReceived, 4),
                ]);
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Keeps the PO status in line with what was received:
     * fully received -> completed; a completed PO that is short again (receipt cancelled) -> sent.
     */
    private function syncPurchaseOrderCompletion(PurchaseOrder $purchaseOrder, Request $request, AuditLogger $audit): void
    {
        $purchaseOrder->refresh();
        $oldStatus = $purchaseOrder->status;
        $isFullyReceived = $purchaseOrder->isFullyReceived();

        $newStatus = match (true) {
            $isFullyReceived && in_array($oldStatus, [PurchaseOrder::STATUS_APPROVED, PurchaseOrder::STATUS_SENT], true) => PurchaseOrder::STATUS_COMPLETED,
            ! $isFullyReceived && $oldStatus === PurchaseOrder::STATUS_COMPLETED => PurchaseOrder::STATUS_SENT,
            default => null,
        };

        if ($newStatus === null) {
            return;
        }

        $purchaseOrder->update(['status' => $newStatus]);
        $audit->record('purchase-orders', $newStatus === PurchaseOrder::STATUS_COMPLETED ? 'completed_by_receiving' : 'reopened_by_receiving', $purchaseOrder, oldValues: ['status' => $oldStatus], newValues: ['status' => $newStatus], request: $request);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    private function syncItems(ReceivingReceipt $receivingReceipt, array $items): void
    {
        $receivingReceipt->items()->delete();

        foreach (array_values($items) as $index => $item) {
            $receivingReceipt->items()->create([
                'purchase_order_item_id' => $item['purchase_order_item_id'] ?? null,
                'quantity' => $item['quantity'],
                'description' => $item['description'],
                'sort_order' => $index,
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(User $user, ?ReceivingReceipt $editedReceipt = null): array
    {
        return [
            'purchaseOrders' => PurchaseOrder::query()
                ->select(['id', 'po_no', 'company_id', 'vendor_id', 'po_date', 'status'])
                ->with(['company:id,company_code,company_name', 'vendor:id,vendor_code,vendor_name', 'items:id,purchase_order_id,description,quantity,unit,sort_order'])
                ->when(! $user->hasGlobalCompanyAccess(), fn (Builder $query) => $query->whereHas('company.users', fn (Builder $query) => $query->whereKey($user->id)))
                ->where(fn (Builder $query) => $query
                    ->whereIn('status', [PurchaseOrder::STATUS_APPROVED, PurchaseOrder::STATUS_SENT])
                    ->when($editedReceipt !== null, fn (Builder $query) => $query->orWhereKey($editedReceipt->purchase_order_id)))
                ->latest('po_date')
                ->get()
                ->map(function (PurchaseOrder $purchaseOrder) use ($editedReceipt): array {
                    // shortcut: one query per open PO; fine for a team-sized list, batch it if the dropdown gets slow.
                    $received = $purchaseOrder->receivedQuantities($editedReceipt?->id);

                    return [
                        'id' => (int) $purchaseOrder->id,
                        'po_no' => $purchaseOrder->po_no,
                        'company' => [
                            'company_code' => $purchaseOrder->company?->company_code,
                            'company_name' => $purchaseOrder->company?->company_name,
                        ],
                        'vendor' => [
                            'vendor_code' => $purchaseOrder->vendor?->vendor_code,
                            'vendor_name' => $purchaseOrder->vendor?->vendor_name,
                        ],
                        'items' => $purchaseOrder->items->map(fn ($item): array => [
                            'id' => (int) $item->id,
                            'description' => $item->description,
                            'quantity' => $item->quantity,
                            'remaining' => number_format(max(0, (float) $item->quantity - (float) ($received[$item->id] ?? 0)), 2, '.', ''),
                            'unit' => $item->unit,
                        ])->values(),
                    ];
                })
                ->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function summaryPayload(ReceivingReceipt $receivingReceipt): array
    {
        return [
            'id' => $receivingReceipt->id,
            'rr_no' => $receivingReceipt->rr_no,
            'invoice_no' => $receivingReceipt->invoice_no,
            'received_date' => $receivingReceipt->received_date->toDateString(),
            'status' => $receivingReceipt->status,
            'purchase_order' => [
                'id' => $receivingReceipt->purchaseOrder?->id,
                'po_no' => $receivingReceipt->purchaseOrder?->po_no,
            ],
            'company' => [
                'id' => $receivingReceipt->company?->id,
                'company_code' => $receivingReceipt->company?->company_code,
                'company_name' => $receivingReceipt->company?->company_name,
            ],
            'vendor' => [
                'id' => $receivingReceipt->vendor?->id,
                'vendor_code' => $receivingReceipt->vendor?->vendor_code,
                'vendor_name' => $receivingReceipt->vendor?->vendor_name,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(ReceivingReceipt $receivingReceipt): array
    {
        return [
            ...$this->summaryPayload($receivingReceipt),
            'received_by_name' => $receivingReceipt->received_by_name,
            'checked_by_name' => $receivingReceipt->checked_by_name,
            'notes' => $receivingReceipt->notes,
            'company' => [
                'id' => $receivingReceipt->company?->id,
                'company_code' => $receivingReceipt->company?->company_code,
                'company_name' => $receivingReceipt->company?->company_name,
                'logo_url' => $receivingReceipt->company?->logo === null ? null : Storage::disk('public')->url($receivingReceipt->company->logo),
            ],
            'vendor' => [
                'id' => $receivingReceipt->vendor?->id,
                'vendor_code' => $receivingReceipt->vendor?->vendor_code,
                'vendor_name' => $receivingReceipt->vendor?->vendor_name,
                'address' => $receivingReceipt->vendor?->address,
            ],
            'purchase_order' => [
                'id' => $receivingReceipt->purchaseOrder?->id,
                'po_no' => $receivingReceipt->purchaseOrder?->po_no,
            ],
            'items' => $receivingReceipt->relationLoaded('items')
                ? $receivingReceipt->items->map(fn (ReceivingReceiptItem $item): array => [
                    'id' => $item->id,
                    'purchase_order_item_id' => $item->purchase_order_item_id,
                    'quantity' => $item->quantity,
                    'description' => $item->description,
                ])->values()
                : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formPayload(ReceivingReceipt $receivingReceipt): array
    {
        return [
            'id' => $receivingReceipt->id,
            'rr_no' => $receivingReceipt->rr_no,
            'purchase_order_id' => $receivingReceipt->purchase_order_id,
            'invoice_no' => $receivingReceipt->invoice_no,
            'received_date' => $receivingReceipt->received_date->toDateString(),
            'received_by_name' => $receivingReceipt->received_by_name,
            'checked_by_name' => $receivingReceipt->checked_by_name,
            'notes' => $receivingReceipt->notes,
            'items' => $receivingReceipt->items->map(fn (ReceivingReceiptItem $item): array => [
                'purchase_order_item_id' => $item->purchase_order_item_id,
                'quantity' => $item->quantity,
                'description' => $item->description,
            ])->values(),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function detailRelations(): array
    {
        return [
            'company:id,company_code,company_name,logo',
            'purchaseOrder:id,po_no',
            'vendor:id,vendor_code,vendor_name,address',
            'items',
        ];
    }

    /**
     * @return array<int, string>
     */
    private function auditedAttributes(): array
    {
        return ['rr_no', 'company_id', 'purchase_order_id', 'vendor_id', 'invoice_no', 'received_date', 'status'];
    }
}
