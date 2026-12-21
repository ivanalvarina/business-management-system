<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowLeft, Gift } from '@lucide/vue';
import PageHeader from '@/components/app/PageHeader.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { create, index, store } from '@/routes/thirteenth-months';

type Company = { id: number; company_code: string; company_name: string };

const props = defineProps<{
    companies: Company[];
    defaultCompanyId: number | null;
    defaultYear: number;
    defaultPayDate: string;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: '13th Month', href: index() },
            { title: 'Create', href: create() },
        ],
    },
});

const form = useForm<{
    company_id: number | null;
    year: number;
    employee_group: 'regular' | 'contractual';
    pay_date: string;
}>({
    company_id: props.defaultCompanyId,
    year: props.defaultYear,
    employee_group: 'regular',
    pay_date: props.defaultPayDate,
});

const submit = () => form.post(store.url());
</script>

<template>
    <Head title="New 13th month run" />
    <div class="flex flex-1 flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="New 13th month run"
            description="All active employees in the selected group are added with a zero amount. Encode each employee's total afterwards."
            :icon="Gift"
        />

        <form
            class="max-w-8xl space-y-6 rounded-xl border bg-card p-6"
            @submit.prevent="submit"
        >
            <div class="space-y-2">
                <label for="company" class="text-sm font-medium">Company</label>
                <select
                    id="company"
                    v-model="form.company_id"
                    class="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                >
                    <option
                        v-for="company in companies"
                        :key="company.id"
                        :value="company.id"
                    >
                        {{ company.company_code }} — {{ company.company_name }}
                    </option>
                </select>
                <InputError :message="form.errors.company_id" />
            </div>

            <div class="grid gap-5 md:grid-cols-3">
                <div class="space-y-2">
                    <label for="year" class="text-sm font-medium">Year</label>
                    <Input
                        id="year"
                        v-model.number="form.year"
                        type="number"
                        min="2000"
                        max="2100"
                    />
                    <InputError :message="form.errors.year" />
                </div>

                <div class="space-y-2">
                    <label for="employee-group" class="text-sm font-medium">
                        Employee group
                    </label>
                    <select
                        id="employee-group"
                        v-model="form.employee_group"
                        class="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                    >
                        <option value="regular">
                            Regular (includes probationary)
                        </option>
                        <option value="contractual">Contractual</option>
                    </select>
                    <InputError :message="form.errors.employee_group" />
                </div>

                <div class="space-y-2">
                    <label for="pay-date" class="text-sm font-medium">
                        Pay date
                    </label>
                    <Input id="pay-date" v-model="form.pay_date" type="date" />
                    <InputError :message="form.errors.pay_date" />
                </div>
            </div>

            <div class="flex justify-end gap-2">
                <Button variant="outline" as-child>
                    <Link :href="index()"><ArrowLeft /> Cancel</Link>
                </Button>
                <Button type="submit" :disabled="form.processing">
                    Create draft run
                </Button>
            </div>
        </form>
    </div>
</template>
