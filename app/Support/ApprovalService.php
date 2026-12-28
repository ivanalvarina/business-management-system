<?php

namespace App\Support;

use App\Models\Approval;
use App\Models\ApprovalWorkflow;
use App\Models\Concerns\HasApprovals;
use App\Models\User;
use App\Notifications\DocumentApprovalNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;

/**
 * Moves an approvable document (see HasApprovals) through submit, approve and reject.
 * Every change locks the document row first, so two people clicking at once cannot both win.
 */
class ApprovalService
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * @param  Model&HasApprovals  $document
     */
    public function submit(Model $document, Request $request): void
    {
        $oldStatus = $document->status;

        DB::transaction(function () use ($document): void {
            $this->lockAndCheck($document, 'for_approval');

            $document->update(['status' => 'for_approval']);

            $workflow = ApprovalWorkflow::activeFor($document);

            if ($workflow === null || $workflow->steps->isEmpty()) {
                return;
            }

            $cycle = (int) $document->approvals()->max('cycle') + 1;
            $roleNames = Role::query()->whereIn('id', $workflow->steps->pluck('role_id'))->pluck('name', 'id');

            foreach ($workflow->steps as $step) {
                $document->approvals()->create([
                    'cycle' => $cycle,
                    'sequence' => $step->sequence,
                    'step_name' => $step->name,
                    'role_id' => $step->role_id,
                    'approver_id' => $step->approver_id,
                    'role_name' => $roleNames[$step->role_id] ?? '',
                    'status' => Approval::STATUS_PENDING,
                ]);
            }
        });

        $this->record($document, 'submitted_for_approval', $oldStatus, null, null, $request);
        $this->notifyApprovers($document);
    }

    /**
     * Approves the current step. The document becomes approved when no step is left.
     *
     * @param  Model&HasApprovals  $document
     */
    public function approve(Model $document, Request $request): void
    {
        $remarks = $request->validate(['remarks' => ['nullable', 'string', 'max:1000']])['remarks'] ?? null;
        $oldStatus = $document->status;

        $step = DB::transaction(function () use ($document, $request, $remarks): ?Approval {
            $this->lockAndCheck($document, 'approved');
            abort_unless($document->canBeDecidedBy($request->user(), 'approve'), 403);

            $step = $document->pendingApproval();
            $step?->update([
                'status' => Approval::STATUS_APPROVED,
                'acted_by' => $request->user()->id,
                'acted_at' => now(),
                'remarks' => $remarks,
            ]);

            if ($document->pendingApproval() === null) {
                $document->update(['status' => 'approved']);
            }

            return $step;
        });

        $this->record($document, $document->status === 'approved' ? 'approved' : 'step_approved', $oldStatus, $step, $remarks, $request);

        if ($document->status === 'approved') {
            $this->notifyCreator($document, DocumentApprovalNotification::KIND_APPROVED, __('Approved'), __(':document was approved by :name.', [
                'document' => $this->documentName($document),
                'name' => $request->user()->name,
            ]));
        } else {
            $this->notifyApprovers($document);
        }
    }

    /**
     * Rejects the document at the current step. Later steps are skipped; a resubmit starts again at step 1.
     *
     * @param  Model&HasApprovals  $document
     */
    public function reject(Model $document, Request $request): void
    {
        $remarks = $request->validate(['remarks' => ['required', 'string', 'max:1000']])['remarks'];
        $oldStatus = $document->status;

        $step = DB::transaction(function () use ($document, $request, $remarks): ?Approval {
            $this->lockAndCheck($document, 'rejected');
            abort_unless($document->canBeDecidedBy($request->user(), 'reject'), 403);

            $step = $document->pendingApproval();
            $step?->update([
                'status' => Approval::STATUS_REJECTED,
                'acted_by' => $request->user()->id,
                'acted_at' => now(),
                'remarks' => $remarks,
            ]);

            $document->approvals()->where('status', Approval::STATUS_PENDING)->update(['status' => Approval::STATUS_SKIPPED]);
            $document->update(['status' => 'rejected']);

            return $step;
        });

        $this->record($document, 'rejected', $oldStatus, $step, $remarks, $request);
        $this->notifyCreator($document, DocumentApprovalNotification::KIND_REJECTED, __('Rejected'), __(':document was rejected by :name: :remarks', [
            'document' => $this->documentName($document),
            'name' => $request->user()->name,
            'remarks' => $remarks,
        ]));
    }

    /**
     * Tells everyone who may decide the current step that the document is waiting for them.
     * Uses the same rule as the Approve button, so the two never disagree.
     *
     * @param  Model&HasApprovals  $document
     */
    private function notifyApprovers(Model $document): void
    {
        $pending = $document->pendingApproval();
        $approvePermission = $this->definition($document)['permission'].'.approve';

        $approvers = User::query()
            ->where('is_active', true)
            ->whereKeyNot($document->created_by)
            ->when(
                $pending !== null,
                fn (Builder $query) => $query->whereHas('roles', fn (Builder $query) => $query->whereKey($pending->role_id)),
                fn (Builder $query) => $query->where(fn (Builder $query) => $query
                    ->whereHas('permissions', fn (Builder $query) => $query->where('name', $approvePermission))
                    ->orWhereHas('roles.permissions', fn (Builder $query) => $query->where('name', $approvePermission))),
            )
            ->get()
            ->filter(fn (User $user): bool => $document->canBeDecidedBy($user, 'approve'));

        Notification::send($approvers, new DocumentApprovalNotification(
            DocumentApprovalNotification::KIND_APPROVAL_REQUESTED,
            __('Approval needed'),
            $pending === null
                ? __(':document is waiting for your approval.', ['document' => $this->documentName($document)])
                : __(':document is waiting for your approval (step: :step).', ['document' => $this->documentName($document), 'step' => $pending->step_name]),
            $this->documentUrl($document),
        ));
    }

    private function notifyCreator(Model $document, string $kind, string $title, string $message): void
    {
        $creator = User::query()->whereKey($document->created_by)->where('is_active', true)->first();

        $creator?->notify(new DocumentApprovalNotification($kind, $title, $message, $this->documentUrl($document)));
    }

    /**
     * @return array{label: string, model: class-string<Model>, permission: string, number: string, route: string}
     */
    private function definition(Model $document): array
    {
        return ApprovalWorkflow::documentTypes()[ApprovalWorkflow::documentTypeFor($document)];
    }

    private function documentName(Model $document): string
    {
        $definition = $this->definition($document);

        return $definition['label'].' '.$document->getAttribute($definition['number']);
    }

    private function documentUrl(Model $document): string
    {
        return route($this->definition($document)['route'], $document, absolute: false);
    }

    /**
     * @param  Model&HasApprovals  $document
     */
    private function lockAndCheck(Model $document, string $status): void
    {
        $document->newQuery()->whereKey($document->getKey())->lockForUpdate()->first();
        $document->refresh();

        abort_unless($document->canTransitionTo($status), 422, __('This status transition is not allowed.'));
    }

    private function record(Model $document, string $action, string $oldStatus, ?Approval $step, ?string $remarks, Request $request): void
    {
        $module = ApprovalWorkflow::documentTypes()[ApprovalWorkflow::documentTypeFor($document)]['permission'];

        $this->audit->record($module, $action, $document, oldValues: ['status' => $oldStatus], newValues: array_filter([
            'status' => $document->status,
            'approval_step' => $step?->step_name,
            'remarks' => $remarks,
        ]), request: $request);
    }
}
