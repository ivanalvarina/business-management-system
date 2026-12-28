<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import PageHeader from '@/components/app/PageHeader.vue';
import { index } from '@/routes/admin/approval-workflows';
import Form from './Form.vue';

defineProps<{
    documentTypes: { value: string; label: string }[];
    companies: { id: number; company_code: string; company_name: string }[];
    roles: { id: number; name: string }[];
    approvers: { id: number; name: string; role_ids: number[] }[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Approval Workflows', href: index() },
            { title: 'Create', href: '#' },
        ],
    },
});
</script>

<template>
    <Head title="Create approval workflow" />

    <div class="flex flex-1 flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Create approval workflow"
            description="Set who approves a document, and in what order."
        />
        <Form
            :document-types="documentTypes"
            :companies="companies"
            :roles="roles"
            :approvers="approvers"
        />
    </div>
</template>
