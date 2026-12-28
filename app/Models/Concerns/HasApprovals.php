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
        $approvals = $this->approvals()->with(['actor:id,name', 'approver:id,name'])->get();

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
     * If the step names a specific approver, only that user may decide, unless
     * that user can no longer act on it; then anyone with the role may.
     * Without a workflow, the user needs the module's approve / reject permission.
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

        if (! $user->roles->contains('id', $pending->role_id)) {
            return false;
        }

        return $pending->approver_id === null
            || (int) $pending->approver_id === (int) $user->id
            || ! $this->assignedApproverCanAct($pending);
    }

    /**
     * Whether the step's named approver can still decide: active, still has the role,
     * can access the company and did not create the document.
     */
    public function assignedApproverCanAct(Approval $pending): bool
    {
        $approver = $pending->approver;

        return $approver !== null
            && $approver->is_active
            && (int) $approver->id !== (int) $this->created_by
            && $approver->roles->contains('id', $pending->role_id)
            && $approver->canAccessCompany($this->company);
    }
}
