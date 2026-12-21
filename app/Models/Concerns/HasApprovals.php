<?php

namespace App\Models\Concerns;

use App\Models\Approval;
use App\Models\ApprovalWorkflow;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Collection;

/**
 * For documents that go draft -> for_approval -> approved / rejected and can follow an approval workflow.
 */
trait HasApprovals
{
    /**
     * @return MorphMany<Approval, $this>
     */
    public function approvals(): MorphMany
    {
        return $this->morphMany(Approval::class, 'approvable');
    }

    /**
     * The steps of the latest submission, in order.
     *
     * @return Collection<int, Approval>
     */
    public function currentApprovals(): Collection
    {
        $approvals = $this->approvals()->with('actor:id,name')->get();

        return $approvals
            ->where('cycle', $approvals->max('cycle'))
            ->sortBy('sequence')
            ->values();
    }

    public function pendingApproval(): ?Approval
    {
        return $this->approvals()
            ->where('status', Approval::STATUS_PENDING)
            ->orderByDesc('cycle')
            ->orderBy('sequence')
            ->first();
    }

    /**
     * Whether the user may approve or reject this document now.
     * With a workflow running, the user needs the role of the current step.
     * Without one, the user needs the module's approve / reject permission.
     * The creator can never decide on their own document.
     */
    public function canBeDecidedBy(User $user, string $ability): bool
    {
        if ((int) $this->created_by === (int) $user->id || ! $user->canAccessCompany($this->company)) {
            return false;
        }

        $pending = $this->pendingApproval();

        if ($pending === null) {
            $module = ApprovalWorkflow::documentTypes()[ApprovalWorkflow::documentTypeFor($this)]['permission'];

            return $user->can("{$module}.{$ability}");
        }

        return $user->roles->contains('id', $pending->role_id);
    }
}
