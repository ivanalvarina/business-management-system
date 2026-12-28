<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreApprovalWorkflowRequest;
use App\Http\Requests\Admin\UpdateApprovalWorkflowRequest;
use App\Models\ApprovalWorkflow;
use App\Models\ApprovalWorkflowStep;
use App\Models\Company;
use App\Models\User;
use App\Support\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Role;

class ApprovalWorkflowController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('admin/approval-workflows/Index', [
            'workflows' => ApprovalWorkflow::query()
                ->with(['company:id,company_code,company_name', 'steps.role:id,name', 'steps.approver:id,name'])
                ->orderBy('document_type')
                ->orderBy('name')
                ->get()
                ->map(fn (ApprovalWorkflow $workflow): array => [
                    'id' => $workflow->id,
                    'name' => $workflow->name,
                    'document_type' => $workflow->document_type,
                    'document_label' => ApprovalWorkflow::documentTypes()[$workflow->document_type]['label'] ?? $workflow->document_type,
                    'company_name' => $workflow->company?->company_name,
                    'is_active' => $workflow->is_active,
                    'steps' => $workflow->steps->map(fn (ApprovalWorkflowStep $step): array => [
                        'name' => $step->name,
                        'role_name' => $step->role?->name,
                        'approver_name' => $step->approver?->name,
                    ])->values(),
                ]),
            'can' => [
                'create' => $request->user()->can('approval-workflows.create'),
                'edit' => $request->user()->can('approval-workflows.edit'),
                'delete' => $request->user()->can('approval-workflows.delete'),
            ],
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('admin/approval-workflows/Create', $this->formOptions());
    }

    public function store(StoreApprovalWorkflowRequest $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validated();

        $workflow = DB::transaction(function () use ($request, $validated): ApprovalWorkflow {
            $workflow = ApprovalWorkflow::create([
                ...$this->attributes($validated),
                'created_by' => $request->user()->id,
            ]);

            $this->syncSteps($workflow, $validated['steps']);

            return $workflow;
        });

        $audit->record('approval-workflows', 'created', $workflow, newValues: $this->auditValues($workflow), request: $request);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Approval workflow created.')]);

        return to_route('admin.approval-workflows.index');
    }

    public function edit(ApprovalWorkflow $approvalWorkflow): Response
    {
        $approvalWorkflow->load('steps');

        return Inertia::render('admin/approval-workflows/Edit', [
            'workflow' => [
                'id' => $approvalWorkflow->id,
                'name' => $approvalWorkflow->name,
                'document_type' => $approvalWorkflow->document_type,
                'company_id' => $approvalWorkflow->company_id,
                'is_active' => $approvalWorkflow->is_active,
                'steps' => $approvalWorkflow->steps->map(fn (ApprovalWorkflowStep $step): array => [
                    'name' => $step->name,
                    'role_id' => $step->role_id,
                    'approver_id' => $step->approver_id,
                ])->values(),
            ],
            ...$this->formOptions(),
        ]);
    }

    public function update(UpdateApprovalWorkflowRequest $request, ApprovalWorkflow $approvalWorkflow, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validated();
        $oldValues = $this->auditValues($approvalWorkflow->load('steps'));

        DB::transaction(function () use ($approvalWorkflow, $validated): void {
            $approvalWorkflow->update($this->attributes($validated));
            $this->syncSteps($approvalWorkflow, $validated['steps']);
        });

        $audit->record('approval-workflows', 'updated', $approvalWorkflow, oldValues: $oldValues, newValues: $this->auditValues($approvalWorkflow->load('steps')), request: $request);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Approval workflow updated. Documents already submitted keep their original steps.')]);

        return to_route('admin.approval-workflows.index');
    }

    public function destroy(Request $request, ApprovalWorkflow $approvalWorkflow, AuditLogger $audit): RedirectResponse
    {
        $oldValues = $this->auditValues($approvalWorkflow->load('steps'));
        $approvalWorkflow->delete();

        $audit->record('approval-workflows', 'deleted', $approvalWorkflow, oldValues: $oldValues, request: $request);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Approval workflow deleted.')]);

        return to_route('admin.approval-workflows.index');
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function attributes(array $validated): array
    {
        return [
            'name' => $validated['name'],
            'document_type' => $validated['document_type'],
            'company_id' => $validated['company_id'] ?? null,
            'is_active' => $validated['is_active'],
        ];
    }

    /**
     * @param  array<int, array{name: string, role_id: int, approver_id?: int|null}>  $steps
     */
    private function syncSteps(ApprovalWorkflow $workflow, array $steps): void
    {
        $workflow->steps()->delete();

        foreach (array_values($steps) as $index => $step) {
            $workflow->steps()->create([
                'sequence' => $index + 1,
                'name' => $step['name'],
                'role_id' => $step['role_id'],
                'approver_id' => $step['approver_id'] ?? null,
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(): array
    {
        return [
            'documentTypes' => collect(ApprovalWorkflow::documentTypes())
                ->map(fn (array $definition, string $type): array => ['value' => $type, 'label' => $definition['label']])
                ->values(),
            'companies' => Company::query()
                ->select(['id', 'company_code', 'company_name'])
                ->active()
                ->orderBy('company_name')
                ->get(),
            'roles' => Role::query()
                ->select(['id', 'name'])
                ->where('guard_name', 'web')
                ->orderBy('name')
                ->get(),
            // Active users with a role, so each step can offer the people who hold its role.
            'approvers' => User::query()
                ->select(['id', 'name'])
                ->where('is_active', true)
                ->whereHas('roles')
                ->with('roles:id')
                ->orderBy('name')
                ->get()
                ->map(fn (User $user): array => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'role_ids' => $user->roles->pluck('id')->all(),
                ]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function auditValues(ApprovalWorkflow $workflow): array
    {
        return [
            ...$workflow->only(['name', 'document_type', 'company_id', 'is_active']),
            'steps' => $workflow->steps->map(fn (ApprovalWorkflowStep $step): string => "{$step->sequence}. {$step->name} (role #{$step->role_id}".($step->approver_id ? ", approver #{$step->approver_id}" : '').')')->all(),
        ];
    }
}
