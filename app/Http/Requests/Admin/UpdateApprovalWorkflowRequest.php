<?php

namespace App\Http\Requests\Admin;

class UpdateApprovalWorkflowRequest extends StoreApprovalWorkflowRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('approval-workflows.edit') ?? false;
    }
}
