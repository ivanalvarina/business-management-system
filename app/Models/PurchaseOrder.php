<?php

namespace App\Models;

use App\Models\Concerns\HasApprovals;
use Database\Factories\PurchaseOrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * @property int $id
 * @property string $po_no
 * @property int $company_id
 * @property int $vendor_id
 * @property Carbon $po_date
 * @property Carbon|null $expected_delivery
 * @property string $currency
 * @property string $status
 * @property string|null $notes
 * @property string|null $terms_conditions
 * @property string $subtotal
 * @property string $discount
 * @property string $tax_amount
 * @property string $total_amount
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['po_no', 'company_id', 'vendor_id', 'po_date', 'expected_delivery', 'currency', 'subtotal', 'discount', 'tax_amount', 'total_amount', 'status', 'notes', 'terms_conditions', 'created_by'])]
class PurchaseOrder extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_FOR_APPROVAL = 'for_approval';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_SENT = 'sent';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    use HasApprovals;

    /** @use HasFactory<PurchaseOrderFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Vendor, $this>
     */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<ReceivingReceipt, $this>
     */
    public function receivingReceipts(): HasMany
    {
        return $this->hasMany(ReceivingReceipt::class);
    }

    public function hasReceipts(): bool
    {
        return $this->receivingReceipts()->where('status', '!=', ReceivingReceipt::STATUS_CANCELLED)->exists();
    }

    /**
     * Quantity received so far per PO line (cancelled receipts left out), keyed by purchase_order_item_id.
     *
     * @return Collection<int, string>
     */
    public function receivedQuantities(?int $exceptReceiptId = null): Collection
    {
        return ReceivingReceiptItem::query()
            ->join('receiving_receipts', 'receiving_receipts.id', '=', 'receiving_receipt_items.receiving_receipt_id')
            ->where('receiving_receipts.purchase_order_id', $this->id)
            ->where('receiving_receipts.status', '!=', ReceivingReceipt::STATUS_CANCELLED)
            ->when($exceptReceiptId !== null, fn ($query) => $query->where('receiving_receipts.id', '!=', $exceptReceiptId))
            ->whereNotNull('receiving_receipt_items.purchase_order_item_id')
            ->groupBy('receiving_receipt_items.purchase_order_item_id')
            ->selectRaw('receiving_receipt_items.purchase_order_item_id as item_id, sum(receiving_receipt_items.quantity) as received')
            ->pluck('received', 'item_id');
    }

    public function isFullyReceived(): bool
    {
        $received = $this->receivedQuantities();

        return $this->items()->get(['id', 'quantity'])->every(
            fn (PurchaseOrderItem $item): bool => round((float) ($received[$item->id] ?? 0), 4) >= round((float) $item->quantity, 4),
        );
    }

    /**
     * @return HasMany<PurchaseOrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class)->orderBy('sort_order');
    }

    /**
     * @return BelongsToMany<PurchaseRequest, $this>
     */
    public function purchaseRequests(): BelongsToMany
    {
        return $this->belongsToMany(PurchaseRequest::class)->withTimestamps();
    }

    /**
     * @return MorphMany<Document, $this>
     */
    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable')->latest();
    }

    public function isEditable(): bool
    {
        return in_array($this->status, [self::STATUS_DRAFT, self::STATUS_REJECTED], true);
    }

    public function canTransitionTo(string $status): bool
    {
        return in_array($status, self::transitions()[$this->status] ?? [], true);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function transitions(): array
    {
        return [
            self::STATUS_DRAFT => [self::STATUS_FOR_APPROVAL, self::STATUS_CANCELLED],
            self::STATUS_FOR_APPROVAL => [self::STATUS_APPROVED, self::STATUS_REJECTED, self::STATUS_CANCELLED],
            self::STATUS_REJECTED => [self::STATUS_DRAFT, self::STATUS_CANCELLED],
            self::STATUS_APPROVED => [self::STATUS_SENT, self::STATUS_CANCELLED],
            self::STATUS_SENT => [self::STATUS_COMPLETED, self::STATUS_CANCELLED],
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function statuses(): array
    {
        return [
            self::STATUS_DRAFT,
            self::STATUS_FOR_APPROVAL,
            self::STATUS_APPROVED,
            self::STATUS_REJECTED,
            self::STATUS_SENT,
            self::STATUS_COMPLETED,
            self::STATUS_CANCELLED,
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'po_date' => 'date',
            'expected_delivery' => 'date',
            'subtotal' => 'decimal:2',
            'discount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
        ];
    }
}
