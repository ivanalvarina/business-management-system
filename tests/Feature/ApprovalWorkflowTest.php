<?php

use App\Models\Approval;
use App\Models\ApprovalWorkflow;
use App\Models\ApprovalWorkflowStep;
use App\Models\Company;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\Quotation;
use App\Models\User;
use App\Notifications\DocumentApprovalNotification;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

function approverWithRole(Company $company, string $roleName): User
{
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate($roleName, 'web'));
    $company->users()->attach($user);

    return $user;
}

/**
 * @param  array<int, string>  $roleNames
 */
function workflowWithSteps(string $documentType, array $roleNames, ?Company $company = null): ApprovalWorkflow
{
    $workflow = ApprovalWorkflow::factory()->create([
        'document_type' => $documentType,
        'company_id' => $company?->id,
    ]);

    foreach (array_values($roleNames) as $index => $roleName) {
        ApprovalWorkflowStep::factory()->for($workflow, 'workflow')->create([
            'sequence' => $index + 1,
            'name' => $roleName,
            'role_id' => Role::findOrCreate($roleName, 'web')->id,
        ]);
    }

    return $workflow;
}

function submittedPurchaseRequest(Company $company, ?User $creator = null): PurchaseRequest
{
    $creator ??= userWithPermissions('purchase-requests.submit');
    $creator->givePermissionTo(Permission::findOrCreate('purchase-requests.submit', 'web'));
    $company->users()->syncWithoutDetaching($creator);

    $purchaseRequest = PurchaseRequest::factory()->create([
        'company_id' => $company->id,
        'created_by' => $creator->id,
        'status' => PurchaseRequest::STATUS_DRAFT,
    ]);

    test()->actingAs($creator)
        ->patch(route('purchase-requests.submit', $purchaseRequest))
        ->assertRedirect();

    return $purchaseRequest->fresh();
}

test('purchase requests go through the workflow steps in order', function () {
    $company = Company::factory()->create();
    workflowWithSteps('purchase_request', ['Department Head', 'Finance']);
    $purchaseRequest = submittedPurchaseRequest($company);
    $departmentHead = approverWithRole($company, 'Department Head');
    $finance = approverWithRole($company, 'Finance');

    expect($purchaseRequest->approvals()->where('status', Approval::STATUS_PENDING)->count())->toBe(2);

    $this->actingAs($finance)
        ->patch(route('purchase-requests.approve', $purchaseRequest))
        ->assertForbidden();

    $this->actingAs($departmentHead)
        ->patch(route('purchase-requests.approve', $purchaseRequest))
        ->assertRedirect();

    expect($purchaseRequest->fresh()->status)->toBe(PurchaseRequest::STATUS_FOR_APPROVAL)
        ->and($purchaseRequest->currentApprovals()->first()->acted_by)->toBe($departmentHead->id);

    $this->actingAs($finance)
        ->patch(route('purchase-requests.approve', $purchaseRequest))
        ->assertRedirect();

    expect($purchaseRequest->fresh()->status)->toBe(PurchaseRequest::STATUS_APPROVED);
});

test('a step with a specific approver only lets that user decide, until they can no longer act', function () {
    $company = Company::factory()->create();
    $namedApprover = approverWithRole($company, 'Finance');
    $otherFinance = approverWithRole($company, 'Finance');
    workflowWithSteps('purchase_request', ['Finance'])->steps()->update(['approver_id' => $namedApprover->id]);
    $purchaseRequest = submittedPurchaseRequest($company);

    expect($purchaseRequest->pendingApproval()->approver_id)->toBe($namedApprover->id);

    $this->actingAs($otherFinance)
        ->patch(route('purchase-requests.approve', $purchaseRequest))
        ->assertForbidden();

    $namedApprover->update(['is_active' => false]);

    $this->actingAs($otherFinance)
        ->patch(route('purchase-requests.approve', $purchaseRequest))
        ->assertRedirect();

    expect($purchaseRequest->fresh()->status)->toBe(PurchaseRequest::STATUS_APPROVED);
});

test('the specific approver of a step must hold the step role', function () {
    $admin = userWithPermissions(['approval-workflows.view', 'approval-workflows.create']);
    $company = Company::factory()->create();
    $finance = approverWithRole($company, 'Finance');
    $departmentHead = approverWithRole($company, 'Department Head');
    $payload = [
        'name' => 'PR approval',
        'document_type' => 'purchase_request',
        'is_active' => true,
        'steps' => [['name' => 'Finance', 'role_id' => Role::findByName('Finance', 'web')->id, 'approver_id' => $departmentHead->id]],
    ];

    $this->actingAs($admin)
        ->post(route('admin.approval-workflows.store'), $payload)
        ->assertSessionHasErrors(['steps.0.approver_id' => 'The approver must be an active user with the step role.']);

    $payload['steps'][0]['approver_id'] = $finance->id;

    $this->actingAs($admin)
        ->post(route('admin.approval-workflows.store'), $payload)
        ->assertRedirect(route('admin.approval-workflows.index'));

    expect(ApprovalWorkflow::firstOrFail()->steps->first()->approver_id)->toBe($finance->id);
});

test('creators and users outside the company cannot approve even with the step role', function () {
    $company = Company::factory()->create();
    workflowWithSteps('purchase_request', ['Department Head']);
    $creator = approverWithRole($company, 'Department Head');
    $purchaseRequest = submittedPurchaseRequest($company, $creator);
    $otherCompanyApprover = approverWithRole(Company::factory()->create(), 'Department Head');

    $this->actingAs($creator)
        ->patch(route('purchase-requests.approve', $purchaseRequest))
        ->assertForbidden();

    $this->actingAs($otherCompanyApprover)
        ->patch(route('purchase-requests.approve', $purchaseRequest))
        ->assertForbidden();

    expect($purchaseRequest->fresh()->status)->toBe(PurchaseRequest::STATUS_FOR_APPROVAL);
});

test('rejecting needs remarks, skips later steps, and a resubmit starts again at step one', function () {
    $company = Company::factory()->create();
    workflowWithSteps('purchase_request', ['Department Head', 'Finance']);
    $purchaseRequest = submittedPurchaseRequest($company);
    $departmentHead = approverWithRole($company, 'Department Head');

    $this->actingAs($departmentHead)
        ->patch(route('purchase-requests.reject', $purchaseRequest))
        ->assertSessionHasErrors('remarks');

    $this->actingAs($departmentHead)
        ->patch(route('purchase-requests.reject', $purchaseRequest), ['remarks' => 'Over budget'])
        ->assertRedirect();

    expect($purchaseRequest->fresh()->status)->toBe(PurchaseRequest::STATUS_REJECTED)
        ->and($purchaseRequest->currentApprovals()->pluck('status')->all())->toBe([Approval::STATUS_REJECTED, Approval::STATUS_SKIPPED])
        ->and($purchaseRequest->currentApprovals()->first()->remarks)->toBe('Over budget');

    $purchaseRequest->update(['status' => PurchaseRequest::STATUS_DRAFT]);
    $this->actingAs(User::find($purchaseRequest->created_by))
        ->patch(route('purchase-requests.submit', $purchaseRequest))
        ->assertRedirect();

    expect($purchaseRequest->currentApprovals()->pluck('status')->all())->toBe([Approval::STATUS_PENDING, Approval::STATUS_PENDING]);

    $this->actingAs($departmentHead)
        ->patch(route('purchase-requests.approve', $purchaseRequest))
        ->assertRedirect();

    expect($purchaseRequest->currentApprovals()->first()->status)->toBe(Approval::STATUS_APPROVED);
});

test('a company workflow is used instead of the all-companies workflow', function () {
    $company = Company::factory()->create();
    workflowWithSteps('purchase_request', ['Finance']);
    workflowWithSteps('purchase_request', ['Department Head'], $company);

    $purchaseRequest = submittedPurchaseRequest($company);

    expect($purchaseRequest->currentApprovals()->pluck('role_name')->all())->toBe(['Department Head']);
});

test('without a workflow the module approve permission decides, but never for the creator', function () {
    $company = Company::factory()->create();
    $creator = userWithPermissions(['purchase-requests.submit', 'purchase-requests.approve']);
    $purchaseRequest = submittedPurchaseRequest($company, $creator);
    $approver = userWithPermissions('purchase-requests.approve');
    $company->users()->attach($approver);

    $this->actingAs($creator)
        ->patch(route('purchase-requests.approve', $purchaseRequest))
        ->assertForbidden();

    $this->actingAs($approver)
        ->patch(route('purchase-requests.approve', $purchaseRequest))
        ->assertRedirect();

    expect($purchaseRequest->fresh()->status)->toBe(PurchaseRequest::STATUS_APPROVED)
        ->and($purchaseRequest->approvals()->count())->toBe(0);
});

test('purchase orders and quotations follow their own workflow', function (string $documentType, string $module, Closure $makeDocument) {
    $company = Company::factory()->create();
    workflowWithSteps($documentType, ['Finance']);
    $creator = userWithPermissions("{$module}.submit");
    $company->users()->attach($creator);
    $document = $makeDocument($company, $creator);
    $permissionOnlyApprover = userWithPermissions("{$module}.approve");
    $company->users()->attach($permissionOnlyApprover);

    $this->actingAs($creator)->patch(route("{$module}.submit", $document))->assertRedirect();

    $this->actingAs($permissionOnlyApprover)
        ->patch(route("{$module}.approve", $document))
        ->assertForbidden();

    $this->actingAs(approverWithRole($company, 'Finance'))
        ->patch(route("{$module}.approve", $document))
        ->assertRedirect();

    expect($document->fresh()->status)->toBe('approved');
})->with([
    'purchase order' => ['purchase_order', 'purchase-orders', fn (Company $company, User $creator) => PurchaseOrder::factory()->create([
        'company_id' => $company->id,
        'created_by' => $creator->id,
        'status' => PurchaseOrder::STATUS_DRAFT,
    ])],
    'quotation' => ['quotation', 'quotations', fn (Company $company, User $creator) => Quotation::factory()->create([
        'company_id' => $company->id,
        'created_by' => $creator->id,
        'status' => Quotation::STATUS_DRAFT,
    ])],
]);

test('approval workflows need the approval workflow permissions', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('admin.approval-workflows.index'))
        ->assertForbidden();
});

test('admins can create a workflow with ordered steps', function () {
    $admin = userWithPermissions(['approval-workflows.view', 'approval-workflows.create']);
    $departmentHead = approverWithRole(Company::factory()->create(), 'Department Head')->roles->first();
    $finance = approverWithRole(Company::factory()->create(), 'Finance')->roles->first();

    $this->actingAs($admin)
        ->post(route('admin.approval-workflows.store'), [
            'name' => 'PR approval',
            'document_type' => 'purchase_request',
            'company_id' => null,
            'is_active' => true,
            'steps' => [
                ['name' => 'Department Head', 'role_id' => $departmentHead->id],
                ['name' => 'Finance', 'role_id' => $finance->id],
            ],
        ])
        ->assertRedirect(route('admin.approval-workflows.index'));

    expect(ApprovalWorkflow::firstOrFail()->steps->map->only(['sequence', 'role_id'])->all())->toBe([
        ['sequence' => 1, 'role_id' => $departmentHead->id],
        ['sequence' => 2, 'role_id' => $finance->id],
    ]);
});

test('only one active workflow can cover the same document type and company', function () {
    $admin = userWithPermissions('approval-workflows.create');
    workflowWithSteps('purchase_request', ['Finance']);

    $this->actingAs($admin)
        ->post(route('admin.approval-workflows.store'), [
            'name' => 'Second PR approval',
            'document_type' => 'purchase_request',
            'is_active' => true,
            'steps' => [['name' => 'Finance', 'role_id' => Role::findByName('Finance', 'web')->id]],
        ])
        ->assertSessionHasErrors('is_active');
});

test('a step cannot use a role that no user has', function () {
    $admin = userWithPermissions('approval-workflows.create');
    $emptyRole = Role::findOrCreate('Finance', 'web');

    $this->actingAs($admin)
        ->post(route('admin.approval-workflows.store'), [
            'name' => 'PR approval',
            'document_type' => 'purchase_request',
            'is_active' => true,
            'steps' => [['name' => 'Finance', 'role_id' => $emptyRole->id]],
        ])
        ->assertSessionHasErrors(['steps.0.role_id' => 'No user has this role yet, so nobody could approve this step. Assign the role to a user first.']);

    expect(ApprovalWorkflow::count())->toBe(0);
});

test('roles used in a workflow step cannot be deleted', function () {
    $admin = userWithPermissions('roles.delete');
    workflowWithSteps('purchase_request', ['Finance']);
    $finance = Role::findByName('Finance', 'web');

    $this->actingAs($admin)
        ->delete(route('admin.roles.destroy', $finance))
        ->assertRedirect();

    expect(Role::whereKey($finance->id)->exists())->toBeTrue();
});

test('submitting notifies only the people who can approve the current step', function () {
    $company = Company::factory()->create();
    workflowWithSteps('purchase_request', ['Finance']);
    $finance = approverWithRole($company, 'Finance');
    $otherCompanyFinance = approverWithRole(Company::factory()->create(), 'Finance');
    $otherRole = approverWithRole($company, 'Department Head');

    $purchaseRequest = submittedPurchaseRequest($company);

    $notification = $finance->notifications()->sole();

    expect($notification->data)->toMatchArray([
        'kind' => DocumentApprovalNotification::KIND_APPROVAL_REQUESTED,
        'url' => route('purchase-requests.show', $purchaseRequest, absolute: false),
    ])
        ->and($notification->data['message'])->toContain($purchaseRequest->pr_no)
        ->and($otherCompanyFinance->notifications()->count())->toBe(0)
        ->and($otherRole->notifications()->count())->toBe(0)
        ->and(User::findOrFail($purchaseRequest->created_by)->notifications()->count())->toBe(0);
});

test('approving a step notifies the next approver, and the final decision notifies the creator', function () {
    $company = Company::factory()->create();
    workflowWithSteps('purchase_request', ['Department Head', 'Finance']);
    $departmentHead = approverWithRole($company, 'Department Head');
    $finance = approverWithRole($company, 'Finance');
    $purchaseRequest = submittedPurchaseRequest($company);
    $creator = User::findOrFail($purchaseRequest->created_by);

    expect($finance->notifications()->count())->toBe(0);

    $this->actingAs($departmentHead)->patch(route('purchase-requests.approve', $purchaseRequest))->assertRedirect();

    expect($finance->notifications()->count())->toBe(1)
        ->and($creator->notifications()->count())->toBe(0);

    $this->actingAs($finance)->patch(route('purchase-requests.approve', $purchaseRequest))->assertRedirect();

    expect($creator->notifications()->sole()->data['kind'])->toBe(DocumentApprovalNotification::KIND_APPROVED);

    $rejectedRequest = submittedPurchaseRequest($company, $creator);

    $this->actingAs($departmentHead)
        ->patch(route('purchase-requests.reject', $rejectedRequest), ['remarks' => 'Over budget'])
        ->assertRedirect();

    $rejection = $creator->notifications()->where('data->kind', DocumentApprovalNotification::KIND_REJECTED)->sole();

    expect($rejection->data['message'])->toContain('Over budget');
});

test('a step with a specific approver notifies only that approver', function () {
    $company = Company::factory()->create();
    $namedApprover = approverWithRole($company, 'Finance');
    $otherFinance = approverWithRole($company, 'Finance');
    workflowWithSteps('purchase_request', ['Finance'])->steps()->update(['approver_id' => $namedApprover->id]);

    submittedPurchaseRequest($company);

    expect($namedApprover->notifications()->count())->toBe(1)
        ->and($otherFinance->notifications()->count())->toBe(0);
});

test('opening a notification marks it read and goes to the document; users only reach their own', function () {
    $company = Company::factory()->create();
    workflowWithSteps('purchase_request', ['Finance']);
    $finance = approverWithRole($company, 'Finance');
    $otherUser = approverWithRole($company, 'Department Head');
    $purchaseRequest = submittedPurchaseRequest($company);
    $notification = $finance->notifications()->sole();

    $this->actingAs($otherUser)
        ->patch(route('notifications.read', $notification->id))
        ->assertNotFound();

    $this->actingAs($finance)
        ->patch(route('notifications.read', $notification->id))
        ->assertRedirect(route('purchase-requests.show', $purchaseRequest, absolute: false));

    expect($notification->fresh()->read_at)->not->toBeNull();

    submittedPurchaseRequest($company);

    $this->actingAs($finance)
        ->patch(route('notifications.read-all'))
        ->assertRedirect();

    expect($finance->unreadNotifications()->count())->toBe(0);
});

test('without a workflow, users with the module approve permission are notified', function () {
    $company = Company::factory()->create();
    $approver = userWithPermissions('purchase-requests.approve');
    $company->users()->attach($approver);
    $outsideApprover = userWithPermissions('purchase-requests.approve');
    $roleApprover = approverWithRole($company, 'Purchasing');
    Role::findByName('Purchasing', 'web')->givePermissionTo('purchase-requests.approve');

    submittedPurchaseRequest($company);

    expect($approver->notifications()->count())->toBe(1)
        ->and($roleApprover->notifications()->count())->toBe(1)
        ->and($outsideApprover->notifications()->count())->toBe(0);
});
