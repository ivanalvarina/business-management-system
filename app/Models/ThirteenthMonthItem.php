<?php

namespace App\Models;

use Database\Factories\ThirteenthMonthItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['thirteenth_month_run_id', 'employee_id', 'employee_number', 'employee_name', 'department', 'job_title', 'employment_type', 'amount', 'remarks'])]
class ThirteenthMonthItem extends Model
{
    /** @use HasFactory<ThirteenthMonthItemFactory> */
    use HasFactory;

    /** @return BelongsTo<ThirteenthMonthRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(ThirteenthMonthRun::class, 'thirteenth_month_run_id');
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }
}
