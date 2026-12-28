<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3';
import { Plus, Trash2 } from '@lucide/vue';
import { computed, ref } from 'vue';
import PurchaseRequestController from '@/actions/App/Http/Controllers/PurchaseRequestController';
import ItemPicker from '@/components/app/ItemPicker.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { asNumber, detectVatMode, round2, vatAmount } from '@/lib/vat';
import type { VatMode } from '@/lib/vat';
import { index } from '@/routes/purchase-requests';

type CompanyOption = { id: number; company_code: string; company_name: string };
type VendorOption = {
    id: number;
    vendor_code: string;
    vendor_name: string;
    company_ids: number[];
};
type ProductOption = {
    id: number;
    code: string;
    name: string;
    description: string | null;
    unit: string;
    default_price: string;
};
type Line = {
    product_service_id: number | null;
    description: string;
    quantity: string;
    unit: string;
    unit_price: string;
    tax: string;
    vat_mode: VatMode;
};
type FormData = {
    company_id: number | null;
    vendor_id: number | null;
    vendor_name: string;
    request_date: string;
    date_required: string;
    request_type: 'client' | 'internal';
    client_project: string;
    department: string;
    purpose: string;
    requested_by_name: string;
    checked_by_name: string;
    noted_by_name: string;
    currency: string;
    notes: string;
    items: Line[];
};
type Existing = Partial<Omit<FormData, 'items'>> & {
    id: number;
    pr_no: string;
    items: Omit<Line, 'vat_mode'>[];
};

const props = defineProps<{
    mode: 'create' | 'edit';
    companies: CompanyOption[];
    vendors: VendorOption[];
    products: ProductOption[];
    purchaseRequest?: Existing;
}>();

const blankLine = (): Line => ({
    product_service_id: null,
    description: '',
    quantity: '1',
    unit: '',
    unit_price: '0.00',
    tax: '0.00',
    vat_mode: 'vat12',
});

const lineSubtotal = (line: Omit<Line, 'vat_mode'>) =>
    round2(asNumber(line.quantity) * asNumber(line.unit_price));

const today = new Date().toISOString().slice(0, 10);

const form = useForm<FormData>({
    company_id:
        props.purchaseRequest?.company_id ?? props.companies[0]?.id ?? null,
    vendor_id: props.purchaseRequest?.vendor_id ?? null,
    vendor_name: props.purchaseRequest?.vendor_name ?? '',
    request_date: props.purchaseRequest?.request_date ?? today,
    date_required: props.purchaseRequest?.date_required ?? '',
    request_type: props.purchaseRequest?.request_type ?? 'client',
    client_project: props.purchaseRequest?.client_project ?? '',
    department: props.purchaseRequest?.department ?? '',
    purpose: props.purchaseRequest?.purpose ?? '',
    requested_by_name: props.purchaseRequest?.requested_by_name ?? '',
    checked_by_name: props.purchaseRequest?.checked_by_name ?? '',
    noted_by_name: props.purchaseRequest?.noted_by_name ?? '',
    currency: props.purchaseRequest?.currency ?? 'PHP',
    notes: props.purchaseRequest?.notes ?? '',
    items: props.purchaseRequest?.items?.length
        ? props.purchaseRequest.items.map((line) => ({
              ...line,
              quantity: asNumber(line.quantity).toFixed(2),
              vat_mode: detectVatMode(lineSubtotal(line), line.tax),
          }))
        : [blankLine()],
});

const filteredVendors = computed(() =>
    props.vendors.filter(
        (vendor) =>
            form.company_id !== null &&
            vendor.company_ids.includes(form.company_id),
    ),
);

const money = (value: number) =>
    value.toLocaleString(undefined, {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });

const lineTax = (line: Line) =>
    vatAmount(line.vat_mode, lineSubtotal(line), line.tax);
const lineTotal = (line: Line) => lineSubtotal(line) + lineTax(line);
const subtotal = computed(() =>
    form.items.reduce((total, line) => total + lineSubtotal(line), 0),
);
const taxAmount = computed(() =>
    form.items.reduce((total, line) => total + lineTax(line), 0),
);
const totalAmount = computed(() => subtotal.value + taxAmount.value);
const error = (key: string) => (form.errors as Record<string, string>)[key];

const addLine = () => form.items.push(blankLine());
const removeLine = (index: number) => {
    form.items.splice(index, 1);

    if (form.items.length === 0) {
        addLine();
    }
};
const applyProduct = (line: Line) => {
    const product = props.products.find(
        (product) => product.id === Number(line.product_service_id),
    );

    if (!product) {
        return;
    }

    line.description = product.description || product.name;
    line.unit = product.unit;
    line.unit_price = product.default_price;
};
const isManualVendor = ref(Boolean(props.purchaseRequest?.vendor_name));
const toggleManualVendor = () => {
    isManualVendor.value = !isManualVendor.value;
    form.vendor_id = null;
    form.vendor_name = '';
};

const onCompanyChange = () => {
    if (
        form.vendor_id !== null &&
        !filteredVendors.value.some((vendor) => vendor.id === form.vendor_id)
    ) {
        form.vendor_id = null;
    }
};

const submit = () => {
    form.transform((data) => ({
        ...data,
        items: data.items.map((line) => ({
            ...line,
            tax: lineTax(line).toFixed(2),
        })),
    }));

    if (props.mode === 'create') {
        form.post(PurchaseRequestController.store.url());

        return;
    }

    if (props.purchaseRequest) {
        form.put(
            PurchaseRequestController.update.url(props.purchaseRequest.id),
        );
    }
};
</script>

<template>
    <form class="grid gap-6" @submit.prevent="submit">
        <!-- Details -->
        <Card>
            <CardHeader>
                <CardTitle>Details</CardTitle>
            </CardHeader>
            <CardContent>
                <div class="grid items-start gap-4 md:grid-cols-3">
                    <!-- Row 1 -->
                    <div class="grid gap-2">
                        <Label for="company_id"
                            >Company
                            <span class="text-destructive">*</span></Label
                        >
                        <select
                            id="company_id"
                            v-model="form.company_id"
                            class="h-9 rounded-md border border-input bg-background px-3 text-sm"
                            @change="onCompanyChange"
                        >
                            <option :value="null">Select company</option>
                            <option
                                v-for="company in companies"
                                :key="company.id"
                                :value="company.id"
                            >
                                {{ company.company_name }}
                            </option>
                        </select>
                        <InputError :message="form.errors.company_id" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="vendor_id"
                            >Vendor
                            <span class="text-destructive">*</span></Label
                        >
                        <Input
                            v-if="isManualVendor"
                            id="vendor_name"
                            v-model="form.vendor_name"
                            placeholder="Type the store or supplier name"
                        />
                        <select
                            v-else
                            id="vendor_id"
                            v-model="form.vendor_id"
                            class="h-9 rounded-md border border-input bg-background px-3 text-sm"
                        >
                            <option :value="null">Select vendor</option>
                            <option
                                v-for="vendor in filteredVendors"
                                :key="vendor.id"
                                :value="vendor.id"
                            >
                                {{ vendor.vendor_name }}
                            </option>
                        </select>
                        <button
                            type="button"
                            class="w-fit text-xs text-muted-foreground underline-offset-2 hover:underline"
                            @click="toggleManualVendor"
                        >
                            {{
                                isManualVendor
                                    ? 'Choose from the vendor list'
                                    : 'Not in the list? Type the vendor'
                            }}
                        </button>
                        <InputError
                            :message="
                                form.errors.vendor_id ?? form.errors.vendor_name
                            "
                        />
                    </div>
                    <div class="grid gap-2">
                        <Label for="request_type"
                            >Request type
                            <span class="text-destructive">*</span></Label
                        >
                        <select
                            id="request_type"
                            v-model="form.request_type"
                            class="h-9 rounded-md border border-input bg-background px-3 text-sm"
                        >
                            <option value="client">Client / project</option>
                            <option value="internal">
                                Internal (company use)
                            </option>
                        </select>
                        <InputError :message="form.errors.request_type" />
                    </div>

                    <!-- Row 1b: depends on request type -->
                    <div
                        v-if="form.request_type === 'client'"
                        class="grid gap-2 md:col-span-3"
                    >
                        <Label for="client_project"
                            >Client / project
                            <span class="text-destructive">*</span></Label
                        >
                        <Input
                            id="client_project"
                            v-model="form.client_project"
                        />
                        <InputError :message="form.errors.client_project" />
                    </div>
                    <template v-else>
                        <div class="grid gap-2">
                            <Label for="department"
                                >Department
                                <span class="text-destructive">*</span></Label
                            >
                            <Input
                                id="department"
                                v-model="form.department"
                                placeholder="e.g. IT, Admin, Operations"
                            />
                            <InputError :message="form.errors.department" />
                        </div>
                        <div class="grid gap-2 md:col-span-2">
                            <Label for="purpose"
                                >Purpose
                                <span class="text-destructive">*</span></Label
                            >
                            <Input
                                id="purpose"
                                v-model="form.purpose"
                                placeholder="e.g. Laptop for new hire"
                            />
                            <InputError :message="form.errors.purpose" />
                        </div>
                    </template>

                    <!-- Row 2 -->
                    <div class="grid gap-2">
                        <Label for="request_date"
                            >Request date
                            <span class="text-destructive">*</span></Label
                        >
                        <Input
                            id="request_date"
                            v-model="form.request_date"
                            type="date"
                        />
                        <InputError :message="form.errors.request_date" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="date_required">Date required</Label>
                        <Input
                            id="date_required"
                            v-model="form.date_required"
                            type="date"
                        />
                        <InputError :message="form.errors.date_required" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="currency"
                            >Currency
                            <span class="text-destructive">*</span></Label
                        >
                        <Input
                            id="currency"
                            v-model="form.currency"
                            maxlength="3"
                        />
                        <InputError :message="form.errors.currency" />
                    </div>

                    <!-- Row 3 -->
                    <div class="grid gap-2">
                        <Label for="requested_by_name">Requested by</Label>
                        <Input
                            id="requested_by_name"
                            v-model="form.requested_by_name"
                        />
                        <InputError :message="form.errors.requested_by_name" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="checked_by_name">Checked by</Label>
                        <Input
                            id="checked_by_name"
                            v-model="form.checked_by_name"
                        />
                        <InputError :message="form.errors.checked_by_name" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="noted_by_name">Noted by</Label>
                        <Input
                            id="noted_by_name"
                            v-model="form.noted_by_name"
                        />
                        <InputError :message="form.errors.noted_by_name" />
                    </div>
                </div>
            </CardContent>
        </Card>

        <!-- Items + totals -->
        <Card>
            <CardHeader
                class="flex flex-row items-center justify-between gap-3"
            >
                <CardTitle>Items</CardTitle>
                <Button type="button" variant="outline" @click="addLine">
                    <Plus />
                    Add line
                </Button>
            </CardHeader>
            <CardContent class="space-y-4">
                <div class="overflow-x-auto rounded-lg border">
                    <table class="w-full min-w-[900px] text-sm">
                        <thead
                            class="bg-muted/50 text-left text-muted-foreground"
                        >
                            <tr>
                                <th class="px-3 py-3 font-medium">Item</th>
                                <th class="px-3 py-3 font-medium">
                                    Description
                                    <span class="text-destructive">*</span>
                                </th>
                                <th class="px-3 py-3 font-medium">
                                    Qty <span class="text-destructive">*</span>
                                </th>
                                <th class="px-3 py-3 font-medium">
                                    Unit <span class="text-destructive">*</span>
                                </th>
                                <th class="px-3 py-3 font-medium">
                                    Price
                                    <span class="text-destructive">*</span>
                                </th>
                                <th class="px-3 py-3 font-medium">VAT/Tax</th>
                                <th class="px-3 py-3 text-right font-medium">
                                    Total
                                </th>
                                <th class="px-3 py-3"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <tr
                                v-for="(line, lineIndex) in form.items"
                                :key="lineIndex"
                                class="align-top"
                            >
                                <td class="w-52 px-3 py-3">
                                    <ItemPicker
                                        v-model="line.product_service_id"
                                        v-model:description="line.description"
                                        :products="products"
                                        @change="applyProduct(line)"
                                    />
                                    <InputError
                                        :message="
                                            error(
                                                `items.${lineIndex}.product_service_id`,
                                            )
                                        "
                                    />
                                </td>
                                <td class="min-w-64 px-3 py-3">
                                    <!-- About 3 lines until clicked; grows while editing. -->
                                    <textarea
                                        v-model="line.description"
                                        rows="1"
                                        :aria-label="`Item ${lineIndex + 1} description`"
                                        placeholder="Item description, e.g. Dell Latitude 5450 laptop"
                                        class="field-sizing-content max-h-16 min-h-9 w-full resize-y overflow-y-auto rounded-md border border-input bg-background px-3 py-2 text-sm focus:max-h-80"
                                    />
                                    <InputError
                                        :message="
                                            error(
                                                `items.${lineIndex}.description`,
                                            )
                                        "
                                    />
                                </td>
                                <td class="w-24 px-3 py-3">
                                    <Input
                                        v-model="line.quantity"
                                        inputmode="decimal"
                                    />
                                    <InputError
                                        :message="
                                            error(`items.${lineIndex}.quantity`)
                                        "
                                    />
                                </td>
                                <td class="w-24 px-3 py-3">
                                    <Input v-model="line.unit" />
                                    <InputError
                                        :message="
                                            error(`items.${lineIndex}.unit`)
                                        "
                                    />
                                </td>
                                <td class="w-32 px-3 py-3">
                                    <Input
                                        v-model="line.unit_price"
                                        inputmode="decimal"
                                    />
                                    <InputError
                                        :message="
                                            error(
                                                `items.${lineIndex}.unit_price`,
                                            )
                                        "
                                    />
                                </td>
                                <td class="w-36 space-y-2 px-3 py-3">
                                    <select
                                        v-model="line.vat_mode"
                                        :aria-label="`Item ${lineIndex + 1} VAT/Tax type`"
                                        class="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    >
                                        <option value="vat12">VAT 12%</option>
                                        <option value="none">No VAT</option>
                                        <option value="manual">Manual</option>
                                    </select>
                                    <Input
                                        v-if="line.vat_mode === 'manual'"
                                        v-model="line.tax"
                                        :aria-label="`Item ${lineIndex + 1} VAT/Tax amount`"
                                        inputmode="decimal"
                                    />
                                    <p
                                        v-else
                                        class="px-1 text-xs text-muted-foreground"
                                    >
                                        {{ money(lineTax(line)) }}
                                    </p>
                                    <InputError
                                        :message="
                                            error(`items.${lineIndex}.tax`)
                                        "
                                    />
                                </td>
                                <td
                                    class="w-32 px-3 py-3 text-right font-medium"
                                >
                                    <span class="inline-block pt-2">
                                        {{ money(lineTotal(line)) }}
                                    </span>
                                </td>
                                <td class="w-14 px-3 py-3 text-right">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="icon"
                                        @click="removeLine(lineIndex)"
                                    >
                                        <Trash2 />
                                    </Button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <InputError :message="form.errors.items" />

                <!-- Totals: sa ilalim ng table, nasa kanan -->
                <div class="ml-auto w-full space-y-2 text-sm md:w-80">
                    <div class="flex justify-between">
                        <span class="text-muted-foreground">Subtotal</span>
                        <span>{{ form.currency }} {{ money(subtotal) }}</span>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-muted-foreground">VAT/Tax</span>
                        <span>{{ form.currency }} {{ money(taxAmount) }}</span>
                    </div>
                    <div
                        class="flex justify-between border-t pt-3 text-base font-semibold"
                    >
                        <span>Total</span>
                        <span
                            >{{ form.currency }} {{ money(totalAmount) }}</span
                        >
                    </div>
                </div>
            </CardContent>
        </Card>

        <!-- Notes -->
        <Card>
            <CardHeader>
                <CardTitle>Notes</CardTitle>
            </CardHeader>
            <CardContent class="grid gap-2">
                <textarea
                    id="notes"
                    v-model="form.notes"
                    class="min-h-20 w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                />
                <InputError :message="form.errors.notes" />
            </CardContent>
        </Card>

        <!-- Sticky action bar -->
        <div
            class="sticky bottom-0 z-10 -mb-4 flex items-center justify-between gap-3 border-t bg-background py-4"
        >
            <div class="text-sm text-muted-foreground">
                Purchase request total
                <span class="ml-1 text-lg font-semibold text-foreground">
                    {{ form.currency }} {{ money(totalAmount) }}
                </span>
            </div>
            <div class="flex gap-2">
                <Button variant="outline" as-child>
                    <Link :href="index()">Cancel</Link>
                </Button>
                <Button :disabled="form.processing">
                    {{ mode === 'create' ? 'Create request' : 'Save request' }}
                </Button>
            </div>
        </div>
    </form>
</template>
