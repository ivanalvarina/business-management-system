<script setup lang="ts">
import StatusBadge from '@/components/app/StatusBadge.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';

export type ApprovalStep = {
    id: number;
    sequence: number;
    step_name: string;
    role_name: string;
    approver_name: string | null;
    status: 'pending' | 'approved' | 'rejected' | 'skipped';
    acted_by: string | null;
    acted_at: string | null;
    remarks: string | null;
};

const props = defineProps<{
    approvals: ApprovalStep[];
    documentStatus: string;
}>();

const tone = (status: ApprovalStep['status']) =>
    ({
        approved: 'success',
        rejected: 'warning',
        pending: 'info',
        skipped: 'neutral',
    })[status] as 'success' | 'warning' | 'info' | 'neutral';

const currentStepId = () =>
    props.documentStatus === 'for_approval'
        ? props.approvals.find((step) => step.status === 'pending')?.id
        : undefined;

const label = (step: ApprovalStep) => {
    if (step.status !== 'pending') {
        return step.status;
    }

    return step.id === currentStepId() ? 'waiting' : 'not yet';
};
</script>

<template>
    <Card v-if="approvals.length">
        <CardHeader><CardTitle>Approval</CardTitle></CardHeader>
        <CardContent>
            <ol class="space-y-3">
                <li
                    v-for="step in approvals"
                    :key="step.id"
                    class="flex flex-col gap-1 rounded-lg border p-3 sm:flex-row sm:items-start sm:justify-between"
                    :class="{
                        'border-sky-300 dark:border-sky-800':
                            step.id === currentStepId(),
                    }"
                >
                    <div>
                        <p class="font-medium">
                            {{ step.sequence }}. {{ step.step_name }}
                        </p>
                        <p class="text-sm text-muted-foreground">
                            Role: {{ step.role_name }}
                            <template v-if="step.approver_name">
                                · Approver: {{ step.approver_name }}
                            </template>
                        </p>
                        <p
                            v-if="step.remarks"
                            class="mt-1 text-sm whitespace-pre-line"
                        >
                            “{{ step.remarks }}”
                        </p>
                    </div>
                    <div class="text-sm sm:text-right">
                        <StatusBadge :tone="tone(step.status)">{{
                            label(step)
                        }}</StatusBadge>
                        <p
                            v-if="step.acted_by"
                            class="mt-1 text-muted-foreground"
                        >
                            {{ step.acted_by }} · {{ step.acted_at }}
                        </p>
                    </div>
                </li>
            </ol>
        </CardContent>
    </Card>
</template>
