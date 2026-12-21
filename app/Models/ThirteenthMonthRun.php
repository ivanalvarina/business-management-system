<?php

namespace App\Models;

use Database\Factories\ThirteenthMonthRunFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $company_id
 * @property int $year
 * @property string $employee_group
 * @property Carbon $pay_date
 * @property string $status
 * @property int $created_by
 * @property int|null $finalized_by
 * @property Carbon|null $finalized_at
 */
#[Fillable(['company_id', 'year', 'employee_group', 'pay_date', 'status', 'created_by', 'finalized_by', 'finalized_at'])]
class ThirteenthMonthRun extends Model
{
    /** @use HasFactory<ThirteenthMonthRunFactory> */
    use HasFactory;

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** @return HasMany<ThirteenthMonthItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ThirteenthMonthItem::class)->orderBy('employee_name');
    }

    public function isDraft(): bool
    {
        return $this->status === Payroll::STATUS_DRAFT;
    }

    public function groupLabel(): string
    {
        return $this->employee_group === Payroll::GROUP_CONTRACTUAL ? 'Contractual' : 'Regular';
    }

    protected function casts(): array
    {
        return ['year' => 'integer', 'pay_date' => 'date', 'finalized_at' => 'datetime'];
    }
}
