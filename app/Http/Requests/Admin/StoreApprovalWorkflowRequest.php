<?php

namespace App\Http\Requests\Admin;

use App\Models\ApprovalWorkflow;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Spatie\Permission\Models\Role;

class StoreApprovalWorkflowRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('approval-workflows.create') ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'document_type' => ['required', Rule::in(array_keys(ApprovalWorkflow::documentTypes()))],
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'is_active' => ['required', 'boolean'],
            'steps' => ['required', 'array', 'min:1', 'max:10'],
            'steps.*.name' => ['required', 'string', 'max:255'],
            'steps.*.role_id' => ['required', 'integer', 'distinct', Rule::exists('roles', 'id')->where('guard_name', 'web')],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $roleIds = collect((array) $this->input('steps', []))->pluck('role_id')->filter()->map(fn (mixed $roleId): int => (int) $roleId);
                $rolesWithoutUsers = Role::query()->whereIn('id', $roleIds)->whereDoesntHave('users')->pluck('id');

                foreach ((array) $this->input('steps', []) as $index => $step) {
                    if ($rolesWithoutUsers->contains((int) ($step['role_id'] ?? 0)) && ! $validator->errors()->has("steps.{$index}.role_id")) {
                        $validator->errors()->add("steps.{$index}.role_id", __('No user has this role yet, so nobody could approve this step. Assign the role to a user first.'));
                    }
                }
            },
            function (Validator $validator): void {
                if (! $this->boolean('is_active') || $validator->errors()->hasAny(['document_type', 'company_id'])) {
                    return;
                }

                $ignoredWorkflow = $this->route('approval_workflow');

                $hasOtherActiveWorkflow = ApprovalWorkflow::query()
                    ->where('document_type', $this->input('document_type'))
                    ->where('company_id', $this->input('company_id'))
                    ->where('is_active', true)
                    ->when($ignoredWorkflow instanceof ApprovalWorkflow, fn ($query) => $query->whereKeyNot($ignoredWorkflow->id))
                    ->exists();

                if ($hasOtherActiveWorkflow) {
                    $validator->errors()->add('is_active', __('Another active workflow already covers this document type and company. Deactivate it first.'));
                }
            },
        ];
    }
}
