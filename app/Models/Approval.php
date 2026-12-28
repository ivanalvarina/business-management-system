<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * One approval step of one document, copied from the workflow when the document is submitted.
 *
 * @property int $id
 * @property int $cycle
 * @property int $sequence
 * @property string $step_name
 * @property int|null $role_id
 * @property int|null $approver_id
 * @property string $role_name
 * @property string $status
 * @property int|null $acted_by
 * @property Carbon|null $acted_at
 * @property string|null $remarks
 */
#[Fillable(['cycle', 'sequence', 'step_name', 'role_id', 'approver_id', 'role_name', 'status', 'acted_by', 'acted_at', 'remarks'])]
class Approval extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_SKIPPED = 'skipped';

    /**
     * @return MorphTo<Model, $this>
     */
    public function approvable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acted_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_id');
    }

    /**
     * @return array{id: int, sequence: int, step_name: string, role_name: string, status: string, acted_by: string|null, acted_at: string|null, remarks: string|null}
     */
    public function toPayload(): array
    {
        return [
            'id' => $this->id,
            'sequence' => $this->sequence,
            'step_name' => $this->step_name,
            'role_name' => $this->role_name,
            'approver_name' => $this->approver?->name,
            'status' => $this->status,
            'acted_by' => $this->actor?->name,
            'acted_at' => $this->acted_at?->toDateTimeString(),
            'remarks' => $this->remarks,
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'acted_at' => 'datetime',
        ];
    }
}
