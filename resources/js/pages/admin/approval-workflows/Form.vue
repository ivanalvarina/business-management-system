<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, Plus, Trash2 } from '@lucide/vue';
import ApprovalWorkflowController from '@/actions/App/Http/Controllers/Admin/ApprovalWorkflowController';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { index } from '@/routes/admin/approval-workflows';

type Step = {
    name: string;
    role_id: number | null;
    approver_id: number | null;
};
type Workflow = {
    id: number;
    name: string;
    document_type: string;
    company_id: number | null;
    is_active: boolean;
    steps: Step[];
};

const props = defineProps<{
    workflow?: Workflow;
    documentTypes: { value: string; label: string }[];
    companies: { id: number; company_code: string; company_name: string }[];
    roles: { id: number; name: string }[];
    approvers: { id: number; name: string; role_ids: number[] }[];
}>();

const form = useForm({
    name: props.workflow?.name ?? '',
    document_type:
        props.workflow?.document_type ?? props.documentTypes[0]?.value ?? '',
    company_id: props.workflow?.company_id ?? null,
    is_active: props.workflow?.is_active ?? true,
    steps: props.workflow?.steps.map((step) => ({ ...step })) ?? [
        { name: '', role_id: null, approver_id: null } as Step,
    ],
});

const error = (key: string) => (form.errors as Record<string, string>)[key];

const addStep = () =>
    form.steps.push({ name: '', role_id: null, approver_id: null });

const approversFor = (step: Step) =>
    props.approvers.filter(
        (approver) =>
            step.role_id !== null && approver.role_ids.includes(step.role_id),
    );

// A picked approver must hold the step role, so clear it when the role changes.
const onRoleChange = (step: Step) => {
    if (
        !approversFor(step).some((approver) => approver.id === step.approver_id)
    ) {
        step.approver_id = null;
    }
};
const removeStep = (stepIndex: number) => form.steps.splice(stepIndex, 1);
const moveStep = (stepIndex: number, offset: -1 | 1) => {
    const [step] = form.steps.splice(stepIndex, 1);
    form.steps.splice(stepIndex + offset, 0, step);
};

const submit = () =>
    form.submit(
        props.workflow
            ? ApprovalWorkflowController.update(props.workflow.id)
            : ApprovalWorkflowController.store(),
    );
</script>

<template>
    <form class="grid gap-6" @submit.prevent="submit">
        <Card>
            <CardHeader><CardTitle>Workflow</CardTitle></CardHeader>
            <CardContent class="grid gap-4 md:grid-cols-2">
                <div class="grid gap-2">
                    <Label for="name">Name</Label>
                    <Input
                        id="name"
                        v-model="form.name"
                        placeholder="e.g. Standard PR approval"
                    />
                    <InputError :message="form.errors.name" />
                </div>
                <div class="grid gap-2">
                    <Label for="document_type">Document</Label>
                    <select
                        id="document_type"
                        v-model="form.document_type"
                        class="h-9 rounded-md border border-input bg-background px-3 text-sm"
                    >
                        <option
                            v-for="type in documentTypes"
                            :key="type.value"
                            :value="type.value"
                        >
                            {{ type.label }}
                        </option>
                    </select>
                    <InputError :message="form.errors.document_type" />
                </div>
                <div class="grid gap-2">
                    <Label for="company_id">Company</Label>
                    <select
                        id="company_id"
                        v-model="form.company_id"
                        class="h-9 rounded-md border border-input bg-background px-3 text-sm"
                    >
                        <option :value="null">All companies</option>
                        <option
                            v-for="company in companies"
                            :key="company.id"
                            :value="company.id"
                        >
                            {{ company.company_name }}
                        </option>
                    </select>
                    <p class="text-xs text-muted-foreground">
                        A workflow for one company is used before an
                        all-companies workflow.
                    </p>
                    <InputError :message="form.errors.company_id" />
                </div>
                <div class="grid gap-2">
                    <Label for="is_active">Status</Label>
                    <label class="flex h-9 items-center gap-2 text-sm">
                        <input
                            id="is_active"
                            v-model="form.is_active"
                            type="checkbox"
                            class="size-4"
                        />
                        Active
                    </label>
                    <InputError :message="form.errors.is_active" />
                </div>
            </CardContent>
        </Card>

        <Card>
            <CardHeader
                class="flex flex-row items-center justify-between gap-3"
            >
                <div>
                    <CardTitle>Approval steps</CardTitle>
                    <p class="mt-1 text-sm text-muted-foreground">
                        Steps run from top to bottom. Anyone with the step's
                        role can approve it, unless you pick a specific
                        approver. If that person is deactivated or loses the
                        role, anyone with the role can approve again. The person
                        who created the document can never approve it.
                    </p>
                </div>
                <Button type="button" variant="outline" @click="addStep">
                    <Plus />
                    Add step
                </Button>
            </CardHeader>
            <CardContent class="space-y-3">
                <div
                    v-for="(step, stepIndex) in form.steps"
                    :key="stepIndex"
                    class="grid gap-3 rounded-lg border p-3 md:grid-cols-[2rem_1fr_1fr_1fr_auto] md:items-start"
                >
                    <span class="pt-2 font-semibold text-muted-foreground"
                        >{{ stepIndex + 1 }}.</span
                    >
                    <div class="grid gap-1">
                        <Input
                            v-model="step.name"
                            placeholder="Step name, e.g. Department Head"
                        />
                        <InputError
                            :message="error(`steps.${stepIndex}.name`)"
                        />
                    </div>
                    <div class="grid gap-1">
                        <select
                            v-model="step.role_id"
                            :aria-label="`Step ${stepIndex + 1} approver role`"
                            class="h-9 rounded-md border border-input bg-background px-3 text-sm"
                            @change="onRoleChange(step)"
                        >
                            <option :value="null">Select approver role</option>
                            <option
                                v-for="role in roles"
                                :key="role.id"
                                :value="role.id"
                            >
                                {{ role.name }}
                            </option>
                        </select>
                        <InputError
                            :message="error(`steps.${stepIndex}.role_id`)"
                        />
                    </div>
                    <div class="grid gap-1">
                        <select
                            v-model="step.approver_id"
                            :aria-label="`Step ${stepIndex + 1} specific approver`"
                            :disabled="step.role_id === null"
                            class="h-9 rounded-md border border-input bg-background px-3 text-sm disabled:opacity-60"
                        >
                            <option :value="null">Anyone with this role</option>
                            <option
                                v-for="approver in approversFor(step)"
                                :key="approver.id"
                                :value="approver.id"
                            >
                                {{ approver.name }}
                            </option>
                        </select>
                        <InputError
                            :message="error(`steps.${stepIndex}.approver_id`)"
                        />
                    </div>
                    <div class="flex gap-1">
                        <Button
                            type="button"
                            variant="outline"
                            size="icon"
                            :disabled="stepIndex === 0"
                            aria-label="Move up"
                            @click="moveStep(stepIndex, -1)"
                        >
                            <ArrowUp />
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            size="icon"
                            :disabled="stepIndex === form.steps.length - 1"
                            aria-label="Move down"
                            @click="moveStep(stepIndex, 1)"
                        >
                            <ArrowDown />
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            size="icon"
                            :disabled="form.steps.length === 1"
                            aria-label="Remove step"
                            @click="removeStep(stepIndex)"
                        >
                            <Trash2 />
                        </Button>
                    </div>
                </div>
                <InputError :message="form.errors.steps" />
            </CardContent>
        </Card>

        <div class="flex justify-end gap-2">
            <Button variant="outline" as-child>
                <Link :href="index()">Cancel</Link>
            </Button>
            <Button :disabled="form.processing">
                {{ workflow ? 'Save workflow' : 'Create workflow' }}
            </Button>
        </div>
    </form>
</template>
