<?php

namespace App\Models;

use Database\Factories\ApprovalWorkflowFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property string $document_type
 * @property int|null $company_id
 * @property bool $is_active
 * @property int|null $created_by
 */
#[Fillable(['name', 'document_type', 'company_id', 'is_active', 'created_by'])]
class ApprovalWorkflow extends Model
{
    /** @use HasFactory<ApprovalWorkflowFactory> */
    use HasFactory;

    /**
     * Documents that can go through an approval workflow.
     *
     * @return array<string, array{label: string, model: class-string<Model>, permission: string, number: string, route: string}>
     */
    public static function documentTypes(): array
    {
        return [
            'purchase_request' => ['label' => 'Purchase Request', 'model' => PurchaseRequest::class, 'permission' => 'purchase-requests', 'number' => 'pr_no', 'route' => 'purchase-requests.show'],
            'purchase_order' => ['label' => 'Purchase Order', 'model' => PurchaseOrder::class, 'permission' => 'purchase-orders', 'number' => 'po_no', 'route' => 'purchase-orders.show'],
            'quotation' => ['label' => 'Quotation', 'model' => Quotation::class, 'permission' => 'quotations', 'number' => 'quotation_no', 'route' => 'quotations.show'],
        ];
    }

    public static function documentTypeFor(Model $document): string
    {
        foreach (self::documentTypes() as $type => $definition) {
            if ($document instanceof $definition['model']) {
                return $type;
            }
        }

        throw new \InvalidArgumentException('Unsupported approval document: '.$document::class);
    }

    /**
     * The active workflow for the document: a company-specific workflow wins over an all-companies one.
     */
    public static function activeFor(Model $document): ?self
    {
        return self::query()
            ->with('steps')
            ->where('document_type', self::documentTypeFor($document))
            ->where('is_active', true)
            ->where(fn (Builder $query) => $query
                ->where('company_id', $document->getAttribute('company_id'))
                ->orWhereNull('company_id'))
            ->orderByRaw('company_id is null')
            ->first();
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return HasMany<ApprovalWorkflowStep, $this>
     */
    public function steps(): HasMany
    {
        return $this->hasMany(ApprovalWorkflowStep::class)->orderBy('sequence');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }
}
