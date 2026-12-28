<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import PageHeader from '@/components/app/PageHeader.vue';
import { index } from '@/routes/admin/approval-workflows';
import Form from './Form.vue';

defineProps<{
    workflow: {
        id: number;
        name: string;
        document_type: string;
        company_id: number | null;
        is_active: boolean;
        steps: {
            name: string;
            role_id: number | null;
            approver_id: number | null;
        }[];
    };
    documentTypes: { value: string; label: string }[];
    companies: { id: number; company_code: string; company_name: string }[];
    roles: { id: number; name: string }[];
    approvers: { id: number; name: string; role_ids: number[] }[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Approval Workflows', href: index() },
            { title: 'Edit', href: '#' },
        ],
    },
});
</script>

<template>
    <Head :title="`Edit ${workflow.name}`" />

    <div class="flex flex-1 flex-col gap-6 p-4 md:p-6">
        <PageHeader
            :title="`Edit ${workflow.name}`"
            description="Changes apply to documents submitted from now on. Documents already waiting for approval keep their steps."
        />
        <Form
            :workflow="workflow"
            :document-types="documentTypes"
            :companies="companies"
            :roles="roles"
            :approvers="approvers"
        />
    </div>
</template>
