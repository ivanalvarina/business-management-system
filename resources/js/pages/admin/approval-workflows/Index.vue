<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Pencil, Plus, Trash2 } from '@lucide/vue';
import ApprovalWorkflowController from '@/actions/App/Http/Controllers/Admin/ApprovalWorkflowController';
import EmptyState from '@/components/app/EmptyState.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { create, edit, index } from '@/routes/admin/approval-workflows';

type Workflow = {
    id: number;
    name: string;
    document_type: string;
    document_label: string;
    company_name: string | null;
    is_active: boolean;
    steps: {
        name: string;
        role_name: string | null;
        approver_name: string | null;
    }[];
};

defineProps<{
    workflows: Workflow[];
    can: { create: boolean; edit: boolean; delete: boolean };
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Approval Workflows', href: index() }],
    },
});

const destroy = (workflow: Workflow) => {
    if (window.confirm(`Delete the workflow "${workflow.name}"?`)) {
        router.visit(ApprovalWorkflowController.destroy(workflow.id));
    }
};
</script>

<template>
    <Head title="Approval Workflows" />

    <div class="flex flex-1 flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Approval Workflows"
            description="Who approves purchase requests, purchase orders and quotations. Without an active workflow, anyone with the module's approve permission can approve."
        >
            <template #actions>
                <Button v-if="can.create" as-child>
                    <Link :href="create()">
                        <Plus />
                        New workflow
                    </Link>
                </Button>
            </template>
        </PageHeader>

        <div
            v-if="workflows.length"
            class="overflow-x-auto rounded-xl border bg-card"
        >
            <table class="w-full min-w-[720px] text-sm">
                <thead class="text-left text-xs text-muted-foreground">
                    <tr>
                        <th class="px-5 py-3 font-normal">Workflow</th>
                        <th class="px-5 py-3 font-normal">Document</th>
                        <th class="px-5 py-3 font-normal">Company</th>
                        <th class="px-5 py-3 font-normal">Steps</th>
                        <th class="px-5 py-3 font-normal">Status</th>
                        <th class="w-28 px-5 py-3">
                            <span class="sr-only">Actions</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="workflow in workflows"
                        :key="workflow.id"
                        class="border-t align-top transition-colors hover:bg-muted/40"
                    >
                        <td class="px-5 py-3.5 font-medium">
                            {{ workflow.name }}
                        </td>
                        <td class="px-5 py-3.5">
                            {{ workflow.document_label }}
                        </td>
                        <td class="px-5 py-3.5 text-muted-foreground">
                            {{ workflow.company_name ?? 'All companies' }}
                        </td>
                        <td class="px-5 py-3.5">
                            <ol class="space-y-0.5">
                                <li
                                    v-for="(step, stepIndex) in workflow.steps"
                                    :key="stepIndex"
                                >
                                    {{ stepIndex + 1 }}. {{ step.name }}
                                    <span class="text-muted-foreground"
                                        >({{ step.role_name
                                        }}{{
                                            step.approver_name
                                                ? ` · ${step.approver_name}`
                                                : ''
                                        }})</span
                                    >
                                </li>
                            </ol>
                        </td>
                        <td class="px-5 py-3.5">
                            <StatusBadge
                                :tone="
                                    workflow.is_active ? 'success' : 'neutral'
                                "
                                >{{
                                    workflow.is_active ? 'Active' : 'Inactive'
                                }}</StatusBadge
                            >
                        </td>
                        <td class="px-5 py-3.5">
                            <div class="flex justify-end gap-1">
                                <Button
                                    v-if="can.edit"
                                    variant="ghost"
                                    size="icon"
                                    as-child
                                >
                                    <Link
                                        :href="edit(workflow.id)"
                                        aria-label="Edit"
                                    >
                                        <Pencil />
                                    </Link>
                                </Button>
                                <Button
                                    v-if="can.delete"
                                    variant="ghost"
                                    size="icon"
                                    aria-label="Delete"
                                    @click="destroy(workflow)"
                                >
                                    <Trash2 />
                                </Button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <EmptyState
            v-else
            title="No approval workflows yet"
            description="Documents are approved in one step by anyone with the module's approve permission."
        />
    </div>
</template>
