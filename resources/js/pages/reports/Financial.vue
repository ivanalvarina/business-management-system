<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { Download } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { index as reportsIndex } from '@/routes/reports';
import FinancialReportController from '@/actions/App/Http/Controllers/FinancialReportController';

type MonthRow = {
    month: string;
    label: string;
    income: number;
    purchases: number;
    payroll: number;
    thirteenth_month: number;
    expenses: number;
    net: number;
};
type Ranked = { name: string; amount: number };
type Filters = {
    company_id: number | null;
    year: number;
    month_from: number;
    month_to: number;
};

const props = defineProps<{
    filters: Filters;
    companies: { id: number; company_code: string; company_name: string }[];
    report: {
        totals: Omit<MonthRow, 'month' | 'label'> & { margin: number | null };
        months: MonthRow[];
        breakdowns: {
            vendor_categories: Ranked[];
            vendors: Ranked[];
            departments: Ranked[];
            clients: Ranked[];
        };
        pipeline: { expected_income: number; committed_spending: number };
        excluded_other_currency: number;
    };
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Reports', href: reportsIndex() },
            { title: 'Income vs Expenses', href: '#' },
        ],
    },
});

const MONTHS = [
    'January',
    'February',
    'March',
    'April',
    'May',
    'June',
    'July',
    'August',
    'September',
    'October',
    'November',
    'December',
];

const companyId = ref<number | 'all'>(props.filters.company_id ?? 'all');
const year = ref(props.filters.year);
const monthFrom = ref(props.filters.month_from);
const monthTo = ref(props.filters.month_to);

const currentYear = new Date().getFullYear();
const years = computed(() =>
    [
        ...new Set([
            ...Array.from({ length: 6 }, (_, offset) => currentYear - offset),
            props.filters.year,
        ]),
    ].sort((a, b) => b - a),
);

const query = computed(() => ({
    company_id: companyId.value === 'all' ? undefined : companyId.value,
    year: year.value,
    month_from: monthFrom.value,
    month_to: monthTo.value,
}));

watch(query, () =>
    router.get(FinancialReportController.index.url(), query.value, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    }),
);

const exportUrl = computed(() =>
    FinancialReportController.export.url({ query: query.value }),
);

const money = (value: number) =>
    `₱${value.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
const compactMoney = (value: number) =>
    `₱${new Intl.NumberFormat(undefined, { notation: 'compact', maximumFractionDigits: 1 }).format(value)}`;

/* ---------- Monthly chart: income vs expenses (one axis, two series) ---------- */
const CHART = {
    width: 800,
    height: 260,
    top: 12,
    right: 8,
    bottom: 28,
    left: 56,
};
const plotWidth = CHART.width - CHART.left - CHART.right;
const plotHeight = CHART.height - CHART.top - CHART.bottom;

const chartMax = computed(() => {
    const highest = Math.max(
        0,
        ...props.report.months.flatMap((row) => [row.income, row.expenses]),
    );

    if (highest === 0) {
        return 1;
    }

    const step = 10 ** Math.floor(Math.log10(highest));

    return Math.ceil(highest / step) * step;
});

const yTicks = computed(() =>
    [0, 0.25, 0.5, 0.75, 1].map((share) => ({
        value: chartMax.value * share,
        y: CHART.top + plotHeight * (1 - share),
    })),
);

const bars = computed(() => {
    const groupWidth = plotWidth / Math.max(1, props.report.months.length);
    const barWidth = Math.min(28, (groupWidth - 10) / 2);

    return props.report.months.map((row, position) => {
        const center = CHART.left + groupWidth * (position + 0.5);
        const heightOf = (value: number) =>
            Math.max(0, (value / chartMax.value) * plotHeight);

        return {
            row,
            center,
            groupX: CHART.left + groupWidth * position,
            groupWidth,
            income: { x: center - barWidth - 1, height: heightOf(row.income) },
            expenses: { x: center + 1, height: heightOf(row.expenses) },
            barWidth,
        };
    });
});

// Bar with 4px rounded top, square on the baseline.
const barPath = (x: number, width: number, height: number) => {
    if (height <= 0) {
        return '';
    }

    const baseline = CHART.top + plotHeight;
    const radius = Math.min(4, width / 2, height);
    const top = baseline - height;

    return `M${x},${baseline} V${top + radius} Q${x},${top} ${x + radius},${top} H${x + width - radius} Q${x + width},${top} ${x + width},${top + radius} V${baseline} Z`;
};

const hoveredMonth = ref<string | null>(null);

const maxOf = (rows: Ranked[]) => Math.max(1, ...rows.map((row) => row.amount));

const breakdowns = computed(() => [
    {
        title: 'Purchases by vendor category',
        rows: props.report.breakdowns.vendor_categories,
        tone: 'expense',
    },
    {
        title: 'Top 10 vendors',
        rows: props.report.breakdowns.vendors,
        tone: 'expense',
    },
    {
        title: 'Purchases by department / project',
        rows: props.report.breakdowns.departments,
        tone: 'expense',
    },
    {
        title: 'Top 10 clients (income)',
        rows: props.report.breakdowns.clients,
        tone: 'income',
    },
]);
</script>

<template>
    <Head title="Income vs Expenses" />

    <div class="flex flex-1 flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Income vs Expenses"
            description="What was earned (fulfilled client POs) against what was spent (received purchases, payroll and 13th month)."
        >
            <template #actions>
                <Button variant="outline" as-child>
                    <a :href="exportUrl">
                        <Download />
                        Export CSV
                    </a>
                </Button>
            </template>
        </PageHeader>

        <!-- Filters: one row above everything -->
        <div class="flex flex-wrap items-center gap-2">
            <select
                v-model="companyId"
                class="h-9 rounded-md border border-input bg-background px-3 text-sm md:w-56"
                aria-label="Company"
            >
                <option value="all">All my companies</option>
                <option
                    v-for="company in companies"
                    :key="company.id"
                    :value="company.id"
                >
                    {{ company.company_name }}
                </option>
            </select>
            <select
                v-model.number="year"
                class="h-9 rounded-md border border-input bg-background px-3 text-sm"
                aria-label="Year"
            >
                <option v-for="option in years" :key="option" :value="option">
                    {{ option }}
                </option>
            </select>
            <select
                v-model.number="monthFrom"
                class="h-9 rounded-md border border-input bg-background px-3 text-sm"
                aria-label="From month"
            >
                <option
                    v-for="(name, position) in MONTHS"
                    :key="name"
                    :value="position + 1"
                >
                    From {{ name }}
                </option>
            </select>
            <select
                v-model.number="monthTo"
                class="h-9 rounded-md border border-input bg-background px-3 text-sm"
                aria-label="To month"
            >
                <option
                    v-for="(name, position) in MONTHS"
                    :key="name"
                    :value="position + 1"
                >
                    To {{ name }}
                </option>
            </select>
        </div>

        <!-- Headline numbers -->
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <Card class="gap-2 py-4">
                <CardContent class="px-4">
                    <p class="text-sm text-muted-foreground">Income</p>
                    <p class="text-2xl font-semibold tabular-nums">
                        {{ money(report.totals.income) }}
                    </p>
                </CardContent>
            </Card>
            <Card class="gap-2 py-4">
                <CardContent class="px-4">
                    <p class="text-sm text-muted-foreground">Expenses</p>
                    <p class="text-2xl font-semibold tabular-nums">
                        {{ money(report.totals.expenses) }}
                    </p>
                </CardContent>
            </Card>
            <Card class="gap-2 py-4">
                <CardContent class="px-4">
                    <p class="text-sm text-muted-foreground">
                        Net ({{ report.totals.net >= 0 ? 'profit' : 'loss' }})
                    </p>
                    <p class="text-2xl font-semibold tabular-nums">
                        {{ money(report.totals.net) }}
                    </p>
                </CardContent>
            </Card>
            <Card class="gap-2 py-4">
                <CardContent class="px-4">
                    <p class="text-sm text-muted-foreground">Margin</p>
                    <p class="text-2xl font-semibold tabular-nums">
                        {{
                            report.totals.margin === null
                                ? '—'
                                : `${report.totals.margin}%`
                        }}
                    </p>
                </CardContent>
            </Card>
        </div>

        <!-- Monthly chart -->
        <Card>
            <CardHeader
                class="flex flex-row flex-wrap items-center justify-between gap-3"
            >
                <CardTitle>By month</CardTitle>
                <div
                    class="flex items-center gap-4 text-sm text-muted-foreground"
                >
                    <span class="flex items-center gap-1.5">
                        <span
                            class="size-2.5 rounded-sm bg-[var(--chart-2)]"
                            aria-hidden="true"
                        />
                        Income
                    </span>
                    <span class="flex items-center gap-1.5">
                        <span
                            class="size-2.5 rounded-sm bg-[var(--chart-1)]"
                            aria-hidden="true"
                        />
                        Expenses
                    </span>
                </div>
            </CardHeader>
            <CardContent>
                <svg
                    :viewBox="`0 0 ${CHART.width} ${CHART.height}`"
                    class="h-auto w-full"
                    role="img"
                    aria-label="Income and expenses by month. The same numbers are in the table below."
                >
                    <g v-for="tick in yTicks" :key="tick.value">
                        <line
                            :x1="CHART.left"
                            :x2="CHART.width - CHART.right"
                            :y1="tick.y"
                            :y2="tick.y"
                            class="stroke-border"
                            stroke-width="1"
                        />
                        <text
                            :x="CHART.left - 8"
                            :y="tick.y + 4"
                            text-anchor="end"
                            class="fill-muted-foreground text-[11px]"
                        >
                            {{ compactMoney(tick.value) }}
                        </text>
                    </g>

                    <g
                        v-for="bar in bars"
                        :key="bar.row.month"
                        @mouseenter="hoveredMonth = bar.row.month"
                        @mouseleave="hoveredMonth = null"
                    >
                        <title>
                            {{ bar.row.label }} — Income
                            {{ money(bar.row.income) }} · Expenses
                            {{ money(bar.row.expenses) }} · Net
                            {{ money(bar.row.net) }}
                        </title>
                        <!-- Hit area bigger than the bars -->
                        <rect
                            :x="bar.groupX"
                            :y="CHART.top"
                            :width="bar.groupWidth"
                            :height="plotHeight"
                            :class="
                                hoveredMonth === bar.row.month
                                    ? 'fill-muted/60'
                                    : 'fill-transparent'
                            "
                        />
                        <path
                            :d="
                                barPath(
                                    bar.income.x,
                                    bar.barWidth,
                                    bar.income.height,
                                )
                            "
                            fill="var(--chart-2)"
                        />
                        <path
                            :d="
                                barPath(
                                    bar.expenses.x,
                                    bar.barWidth,
                                    bar.expenses.height,
                                )
                            "
                            fill="var(--chart-1)"
                        />
                        <text
                            :x="bar.center"
                            :y="CHART.height - 8"
                            text-anchor="middle"
                            class="fill-muted-foreground text-[11px]"
                        >
                            {{ bar.row.label.slice(0, 3) }}
                        </text>
                    </g>
                </svg>
            </CardContent>
        </Card>

        <!-- Monthly table (also the accessible view of the chart) -->
        <Card>
            <CardHeader><CardTitle>Monthly table</CardTitle></CardHeader>
            <CardContent>
                <div class="overflow-x-auto rounded-lg border">
                    <table class="w-full min-w-[760px] text-sm">
                        <thead
                            class="bg-muted/50 text-left text-muted-foreground"
                        >
                            <tr>
                                <th class="px-3 py-2 font-medium">Month</th>
                                <th class="px-3 py-2 text-right font-medium">
                                    Income
                                </th>
                                <th class="px-3 py-2 text-right font-medium">
                                    Purchases
                                </th>
                                <th class="px-3 py-2 text-right font-medium">
                                    Payroll
                                </th>
                                <th class="px-3 py-2 text-right font-medium">
                                    13th month
                                </th>
                                <th class="px-3 py-2 text-right font-medium">
                                    Total expenses
                                </th>
                                <th class="px-3 py-2 text-right font-medium">
                                    Net
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y tabular-nums">
                            <tr v-for="row in report.months" :key="row.month">
                                <td class="px-3 py-2">{{ row.label }}</td>
                                <td class="px-3 py-2 text-right">
                                    {{ money(row.income) }}
                                </td>
                                <td class="px-3 py-2 text-right">
                                    {{ money(row.purchases) }}
                                </td>
                                <td class="px-3 py-2 text-right">
                                    {{ money(row.payroll) }}
                                </td>
                                <td class="px-3 py-2 text-right">
                                    {{ money(row.thirteenth_month) }}
                                </td>
                                <td class="px-3 py-2 text-right">
                                    {{ money(row.expenses) }}
                                </td>
                                <td class="px-3 py-2 text-right font-medium">
                                    {{ money(row.net) }}
                                </td>
                            </tr>
                        </tbody>
                        <tfoot class="border-t font-semibold tabular-nums">
                            <tr>
                                <td class="px-3 py-2">Total</td>
                                <td class="px-3 py-2 text-right">
                                    {{ money(report.totals.income) }}
                                </td>
                                <td class="px-3 py-2 text-right">
                                    {{ money(report.totals.purchases) }}
                                </td>
                                <td class="px-3 py-2 text-right">
                                    {{ money(report.totals.payroll) }}
                                </td>
                                <td class="px-3 py-2 text-right">
                                    {{ money(report.totals.thirteenth_month) }}
                                </td>
                                <td class="px-3 py-2 text-right">
                                    {{ money(report.totals.expenses) }}
                                </td>
                                <td class="px-3 py-2 text-right">
                                    {{ money(report.totals.net) }}
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </CardContent>
        </Card>

        <!-- Breakdowns -->
        <div class="grid gap-4 lg:grid-cols-2">
            <Card v-for="breakdown in breakdowns" :key="breakdown.title">
                <CardHeader>
                    <CardTitle class="text-base">{{
                        breakdown.title
                    }}</CardTitle>
                </CardHeader>
                <CardContent>
                    <p
                        v-if="breakdown.rows.length === 0"
                        class="text-sm text-muted-foreground"
                    >
                        Nothing in this period.
                    </p>
                    <ul v-else class="space-y-2.5">
                        <li
                            v-for="row in breakdown.rows"
                            :key="row.name"
                            class="text-sm"
                        >
                            <div class="flex justify-between gap-3">
                                <span class="truncate">{{ row.name }}</span>
                                <span class="shrink-0 tabular-nums">
                                    {{ money(row.amount) }}
                                </span>
                            </div>
                            <div
                                class="mt-1 h-1.5 rounded-full bg-muted"
                                aria-hidden="true"
                            >
                                <div
                                    class="h-full rounded-full"
                                    :class="
                                        breakdown.tone === 'income'
                                            ? 'bg-[var(--chart-2)]'
                                            : 'bg-[var(--chart-1)]'
                                    "
                                    :style="{
                                        width: `${(row.amount / maxOf(breakdown.rows)) * 100}%`,
                                    }"
                                />
                            </div>
                        </li>
                    </ul>
                </CardContent>
            </Card>
        </div>

        <!-- Pipeline: not in the totals -->
        <Card>
            <CardHeader>
                <CardTitle class="text-base"
                    >Coming up (not in the totals)</CardTitle
                >
            </CardHeader>
            <CardContent class="grid gap-4 sm:grid-cols-2">
                <div>
                    <p class="text-sm text-muted-foreground">
                        Expected income — client POs received or processing
                    </p>
                    <p class="text-xl font-semibold tabular-nums">
                        {{ money(report.pipeline.expected_income) }}
                    </p>
                </div>
                <div>
                    <p class="text-sm text-muted-foreground">
                        Committed spending — approved / sent POs not yet
                        received
                    </p>
                    <p class="text-xl font-semibold tabular-nums">
                        {{ money(report.pipeline.committed_spending) }}
                    </p>
                </div>
            </CardContent>
        </Card>

        <ul class="list-disc space-y-1 pl-5 text-xs text-muted-foreground">
            <li>
                Income counts in the month a client PO is fulfilled. Purchases
                count in the month goods are received. Payroll and 13th month
                count on their pay date, once finalized.
            </li>
            <li>
                Amounts include VAT, like the documents. Payroll is gross pay;
                employer SSS, PhilHealth and Pag-IBIG shares are not included.
            </li>
            <li>
                This is earned and received, not cash in and out: invoices,
                collections and payments are not tracked.
            </li>
            <li v-if="report.excluded_other_currency > 0">
                {{ report.excluded_other_currency }} document(s) in another
                currency than PHP are left out.
            </li>
        </ul>
    </div>
</template>
