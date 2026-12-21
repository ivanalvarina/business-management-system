<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    ArrowLeft,
    Download,
    FileText,
    LockKeyhole,
    Save,
    UnlockKeyhole,
} from '@lucide/vue';
import { computed } from 'vue';
import PageHeader from '@/components/app/PageHeader.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { finalize, index, reopen, update } from '@/routes/thirteenth-months';
import {
    excel as reportExcel,
    pdf as reportPdf,
} from '@/routes/thirteenth-months/report';

type Item = {
    id: number;
    employee_number: string;
    employee_name: string;
    department: string | null;
    job_title: string;
    amount: string;
    remarks: string | null;
};

const props = defineProps<{
    run: {
        id: number;
        year: number;
        employee_group: 'regular' | 'contractual';
        pay_date: string;
        status: 'draft' | 'finalized';
        company: { company_name: string };
        items: Item[];
    };
    can: { edit: boolean; finalize: boolean; reopen: boolean; export: boolean };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: '13th Month', href: index() }] },
});

const form = useForm({
    pay_date: props.run.pay_date.slice(0, 10),
    items: props.run.items.map((item) => ({
        id: item.id,
        amount: item.amount,
        remarks: item.remarks ?? '',
    })),
});

const groupLabel = computed(() =>
    props.run.employee_group === 'contractual' ? 'Contractual' : 'Regular',
);
const total = computed(() =>
    form.items.reduce((sum, item) => sum + Number(item.amount || 0), 0),
);
const money = (value: number) =>
    value.toLocaleString('en-PH', { style: 'currency', currency: 'PHP' });
const date = (value: string) =>
    new Date(`${value.slice(0, 10)}T00:00:00`).toLocaleDateString('en-PH', {
        dateStyle: 'medium',
    });

const save = () =>
    form.put(update.url(props.run.id), {
        preserveScroll: true,
        onSuccess: () => form.defaults(),
    });
const finalizeRun = () => {
    if (window.confirm('Finalize and lock this 13th month run?')) {
        router.patch(finalize.url(props.run.id));
    }
};
const reopenRun = () => {
    if (window.confirm('Reopen this 13th month run for editing?')) {
        router.patch(reopen.url(props.run.id));
    }
};
</script>

<template>
    <Head :title="`13th Month ${run.year}`" />
    <div class="flex flex-1 flex-col gap-6 p-4 md:p-6">
        <PageHeader
            :title="`${run.company.company_name} ${groupLabel} 13th month ${run.year}`"
            :description="`Pay date ${date(run.pay_date)}`"
        >
            <template #actions>
                <StatusBadge
                    :tone="run.status === 'finalized' ? 'success' : 'warning'"
                    >{{ run.status }}</StatusBadge
                >
                <Button variant="outline" @click="router.visit(index.url())">
                    <ArrowLeft /> Back
                </Button>
                <template v-if="can.export && run.items.length">
                    <span
                        v-if="form.isDirty"
                        class="text-xs font-medium text-amber-600 dark:text-amber-400"
                    >
                        Save changes first
                    </span>
                    <Button v-if="form.isDirty" variant="outline" disabled>
                        <FileText /> Report PDF
                    </Button>
                    <Button v-else variant="outline" as-child>
                        <a
                            :href="reportPdf.url(run.id)"
                            target="_blank"
                            rel="noopener"
                        >
                            <FileText /> Report PDF
                        </a>
                    </Button>
                    <Button v-if="form.isDirty" variant="outline" disabled>
                        <Download /> Export Excel
                    </Button>
                    <Button v-else variant="outline" as-child>
                        <a :href="reportExcel.url(run.id)">
                            <Download /> Export Excel
                        </a>
                    </Button>
                </template>
                <Button v-if="can.reopen" variant="outline" @click="reopenRun">
                    <UnlockKeyhole /> Reopen
                </Button>
                <Button
                    v-if="can.finalize"
                    :disabled="form.isDirty"
                    @click="finalizeRun"
                >
                    <LockKeyhole /> Finalize
                </Button>
            </template>
        </PageHeader>

        <div class="grid gap-3 sm:grid-cols-3">
            <div class="rounded-xl border bg-card p-4">
                <p class="text-xs text-muted-foreground">Employees</p>
                <p class="mt-1 text-xl font-semibold tabular-nums">
                    {{ run.items.length }}
                </p>
            </div>
            <div class="rounded-xl border bg-card p-4">
                <p class="text-xs text-muted-foreground">Total 13th month</p>
                <p class="mt-1 text-xl font-semibold tabular-nums">
                    {{ money(total) }}
                </p>
            </div>
            <div class="space-y-1 rounded-xl border bg-card p-4">
                <label for="pay-date" class="text-xs text-muted-foreground">
                    Pay date
                </label>
                <Input
                    id="pay-date"
                    v-model="form.pay_date"
                    type="date"
                    :disabled="!can.edit"
                />
                <InputError :message="form.errors.pay_date" />
            </div>
        </div>

        <form
            class="overflow-hidden rounded-xl border bg-card"
            @submit.prevent="save"
        >
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead
                        class="border-b bg-muted/40 text-left text-muted-foreground"
                    >
                        <tr>
                            <th class="px-4 py-3 font-medium">Employee</th>
                            <th class="px-4 py-3 font-medium">Department</th>
                            <th class="px-4 py-3 font-medium">Position</th>
                            <th class="w-44 px-4 py-3 text-right font-medium">
                                13th month pay
                            </th>
                            <th class="px-4 py-3 font-medium">Remarks</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr
                            v-for="(item, rowIndex) in run.items"
                            :key="item.id"
                        >
                            <td class="px-4 py-2">
                                <p class="font-medium">
                                    {{ item.employee_name }}
                                </p>
                                <p class="text-xs text-muted-foreground">
                                    {{ item.employee_number }}
                                </p>
                            </td>
                            <td class="px-4 py-2">
                                {{ item.department ?? '—' }}
                            </td>
                            <td class="px-4 py-2">{{ item.job_title }}</td>
                            <td class="px-4 py-2">
                                <Input
                                    v-model="form.items[rowIndex].amount"
                                    type="number"
                                    min="0"
                                    step="0.01"
                                    class="h-8 text-right tabular-nums"
                                    :aria-label="`13th month pay for ${item.employee_name}`"
                                    :disabled="!can.edit"
                                />
                                <InputError
                                    :message="
                                        (form.errors as Record<string, string>)[
                                            `items.${rowIndex}.amount`
                                        ]
                                    "
                                />
                            </td>
                            <td class="px-4 py-2">
                                <Input
                                    v-model="form.items[rowIndex].remarks"
                                    class="h-8"
                                    maxlength="255"
                                    :aria-label="`Remarks for ${item.employee_name}`"
                                    :disabled="!can.edit"
                                />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div v-if="can.edit" class="flex justify-end border-t p-4">
                <Button
                    type="submit"
                    :disabled="form.processing || !form.isDirty"
                >
                    <Save /> Save amounts
                </Button>
            </div>
        </form>
    </div>
</template>
