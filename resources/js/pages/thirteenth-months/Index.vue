<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Eye, Gift, Plus, Trash2 } from '@lucide/vue';
import EmptyState from '@/components/app/EmptyState.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { create, destroy, index, show } from '@/routes/thirteenth-months';

type Company = { id: number; company_code: string; company_name: string };
type Run = {
    id: number;
    year: number;
    employee_group: 'regular' | 'contractual';
    pay_date: string;
    status: 'draft' | 'finalized';
    items_count: number;
    items_sum_amount: string | null;
};

defineProps<{
    companies: Company[];
    filters: { company_id: number | null };
    runs: { data: Run[]; total: number };
    can: { create: boolean; delete: boolean };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: '13th Month', href: index() }] },
});

const changeCompany = (event: Event) => {
    router.get(
        index.url(),
        { company_id: Number((event.target as HTMLSelectElement).value) },
        { preserveState: true, replace: true },
    );
};
const date = (value: string) =>
    new Date(`${value.slice(0, 10)}T00:00:00`).toLocaleDateString('en-PH', {
        dateStyle: 'medium',
    });
const money = (value: string | null) =>
    Number(value ?? 0).toLocaleString('en-PH', {
        style: 'currency',
        currency: 'PHP',
    });
const groupLabel = (value: Run['employee_group']) =>
    value === 'contractual' ? 'Contractual' : 'Regular';

const deleteRun = (run: Run) => {
    if (
        !window.confirm(
            `Delete the ${run.year} ${groupLabel(run.employee_group)} 13th month run? All amounts in this run will be permanently deleted.`,
        )
    ) {
        return;
    }

    router.visit(destroy(run.id), { preserveScroll: true });
};
</script>

<template>
    <Head title="13th Month" />
    <div class="flex flex-1 flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="13th month pay"
            description="Encode the yearly 13th month pay per employee."
        >
            <template #actions>
                <Button v-if="can.create" as-child>
                    <Link :href="create()"><Plus /> New 13th month run</Link>
                </Button>
            </template>
        </PageHeader>

        <select
            class="h-9 w-full rounded-md border border-input bg-background px-3 text-sm md:w-72"
            aria-label="Company"
            :value="filters.company_id ?? ''"
            @change="changeCompany"
        >
            <option
                v-for="company in companies"
                :key="company.id"
                :value="company.id"
            >
                {{ company.company_code }} — {{ company.company_name }}
            </option>
        </select>

        <div
            v-if="runs.data.length"
            class="overflow-hidden rounded-xl border bg-card"
        >
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead
                        class="border-b bg-muted/40 text-left text-muted-foreground"
                    >
                        <tr>
                            <th class="px-4 py-3 font-medium">Year</th>
                            <th class="px-4 py-3 font-medium">
                                Employee group
                            </th>
                            <th class="px-4 py-3 font-medium">Pay date</th>
                            <th class="px-4 py-3 text-right font-medium">
                                Employees
                            </th>
                            <th class="px-4 py-3 text-right font-medium">
                                Total
                            </th>
                            <th class="px-4 py-3 font-medium">Status</th>
                            <th class="w-24 px-4 py-3"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr
                            v-for="run in runs.data"
                            :key="run.id"
                            class="hover:bg-muted/20"
                        >
                            <td class="px-4 py-3 font-medium">
                                {{ run.year }}
                            </td>
                            <td class="px-4 py-3">
                                {{ groupLabel(run.employee_group) }}
                            </td>
                            <td class="px-4 py-3">{{ date(run.pay_date) }}</td>
                            <td class="px-4 py-3 text-right tabular-nums">
                                {{ run.items_count }}
                            </td>
                            <td
                                class="px-4 py-3 text-right font-medium tabular-nums"
                            >
                                {{ money(run.items_sum_amount) }}
                            </td>
                            <td class="px-4 py-3">
                                <StatusBadge
                                    :tone="
                                        run.status === 'finalized'
                                            ? 'success'
                                            : 'warning'
                                    "
                                    >{{ run.status }}</StatusBadge
                                >
                            </td>
                            <td class="px-4 py-3">
                                <div class="flex justify-end gap-1">
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        as-child
                                    >
                                        <Link
                                            :href="show(run.id)"
                                            aria-label="Open 13th month run"
                                        >
                                            <Eye />
                                        </Link>
                                    </Button>
                                    <Button
                                        v-if="
                                            can.delete && run.status === 'draft'
                                        "
                                        variant="ghost"
                                        size="icon"
                                        class="text-destructive hover:bg-destructive/10 hover:text-destructive"
                                        aria-label="Delete 13th month run"
                                        @click="deleteRun(run)"
                                    >
                                        <Trash2 />
                                    </Button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
        <EmptyState
            v-else
            title="No 13th month runs"
            description="Create the 13th month run for this company."
            :icon="Gift"
        >
            <Button v-if="can.create" size="sm" as-child>
                <Link :href="create()"><Plus /> New 13th month run</Link>
            </Button>
        </EmptyState>
    </div>
</template>
