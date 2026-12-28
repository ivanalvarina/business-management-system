<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3';
import { Check, Trash2 } from '@lucide/vue';
import { computed } from 'vue';
import PurchaseOrderController from '@/actions/App/Http/Controllers/PurchaseOrderController';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { asNumber, detectVatMode, round2, vatAmount } from '@/lib/vat';
import type { VatMode } from '@/lib/vat';
import { index } from '@/routes/purchase-orders';

type CompanyOption = {
    id: number;
    company_code: string;
    company_name: string;
};

type VendorOption = {
    id: number;
    vendor_code: string;
    vendor_name: string;
    company_ids: number[];
};

type PurchaseRequestOption = {
    id: number;
    pr_no: string;
    company_id: number;
    vendor_id: number | null;
    currency: string;
    request_date: string;
    company: {
        company_code: string | null;
        company_name: string | null;
    };
    vendor: {
        vendor_code: string | null;
        vendor_name: string | null;
    } | null;
    items: {
        id: number;
        product_service_id: number | null;
        description: string;
        quantity: string;
        unit: string;
        unit_price: string;
        tax: string;
    }[];
};

type PurchaseOrderLine = {
    product_service_id: number | null;
    purchase_request_item_id: number | null;
    description: string;
    quantity: string;
    unit: string;
    unit_price: string;
    discount: string;
    tax: string;
    vat_mode: VatMode;
};

type SavedLine = Omit<PurchaseOrderLine, 'vat_mode'>;

type PurchaseOrderFormData = {
    company_id: number | null;
    vendor_id: number | null;
    purchase_request_ids: number[];
    po_date: string;
    expected_delivery: string;
    currency: string;
    notes: string;
    terms_conditions: string;
    items: PurchaseOrderLine[];
};

type ExistingPurchaseOrder = Omit<
    Partial<PurchaseOrderFormData>,
    'expected_delivery' | 'notes' | 'terms_conditions' | 'items'
> & {
    id: number;
    po_no: string;
    expected_delivery?: string | null;
    notes?: string | null;
    terms_conditions?: string | null;
    items: SavedLine[];
};

const props = defineProps<{
    mode: 'create' | 'edit';
    companies: CompanyOption[];
    vendors: VendorOption[];
    purchaseRequests: PurchaseRequestOption[];
    purchaseOrder?: ExistingPurchaseOrder;
}>();

const lineSubtotal = (line: SavedLine) =>
    round2(asNumber(line.quantity) * asNumber(line.unit_price));

// VAT applies to the line amount after discount.
const taxableBase = (line: SavedLine) =>
    lineSubtotal(line) - round2(asNumber(line.discount));

// Quantities are kept to 2 decimals, so lines loaded from a PR or a saved PO show 2.00, not 2.0000.
const withVatMode = (line: SavedLine): PurchaseOrderLine => ({
    ...line,
    quantity: asNumber(line.quantity).toFixed(2),
    vat_mode: detectVatMode(taxableBase(line), line.tax),
});

const today = new Date().toISOString().slice(0, 10);

const form = useForm<PurchaseOrderFormData>({
    company_id:
        props.purchaseOrder?.company_id ?? props.companies[0]?.id ?? null,
    vendor_id: props.purchaseOrder?.vendor_id ?? null,
    purchase_request_ids: props.purchaseOrder?.purchase_request_ids ?? [],
    po_date: props.purchaseOrder?.po_date ?? today,
    expected_delivery: props.purchaseOrder?.expected_delivery ?? '',
    currency: props.purchaseOrder?.currency ?? 'PHP',
    notes: props.purchaseOrder?.notes ?? '',
    terms_conditions: props.purchaseOrder?.terms_conditions ?? '',
    // Lines only come from purchase requests, so a new PO starts empty.
    items: (props.purchaseOrder?.items ?? []).map(withVatMode),
});

const filteredVendors = computed(() =>
    props.vendors.filter(
        (vendor) =>
            form.company_id !== null &&
            vendor.company_ids.includes(form.company_id),
    ),
);

const selectedPurchaseRequests = () =>
    props.purchaseRequests.filter((purchaseRequest) =>
        form.purchase_request_ids.includes(purchaseRequest.id),
    );

// Before any PR is picked, show them all; after that, only ones that fit the same PO.
const approvedPurchaseRequests = computed(() =>
    form.purchase_request_ids.length === 0
        ? props.purchaseRequests
        : props.purchaseRequests.filter(
              (purchaseRequest) =>
                  purchaseRequest.company_id === form.company_id &&
                  (form.vendor_id === null ||
                      purchaseRequest.vendor_id === null ||
                      purchaseRequest.vendor_id === form.vendor_id),
          ),
);

const vendorFromPurchaseRequest = computed(() =>
    selectedPurchaseRequests().some(
        (purchaseRequest) => purchaseRequest.vendor_id !== null,
    ),
);

const money = (value: number) =>
    value.toLocaleString(undefined, {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });

const lineTax = (line: PurchaseOrderLine) =>
    vatAmount(line.vat_mode, taxableBase(line), line.tax);

const lineTotal = (line: PurchaseOrderLine) =>
    taxableBase(line) + lineTax(line);

const subtotal = computed(() =>
    form.items.reduce((total, line) => total + lineSubtotal(line), 0),
);

const discount = computed(() =>
    form.items.reduce(
        (total, line) => total + round2(asNumber(line.discount)),
        0,
    ),
);

const taxAmount = computed(() =>
    form.items.reduce((total, line) => total + lineTax(line), 0),
);

const totalAmount = computed(
    () => subtotal.value - discount.value + taxAmount.value,
);

const error = (key: string) => (form.errors as Record<string, string>)[key];

const removeLine = (index: number) => form.items.splice(index, 1);

// Shows which PR a copied line came from (display only).
const prNoForLine = (line: PurchaseOrderLine) => {
    if (line.purchase_request_item_id === null) {
        return null;
    }

    return (
        props.purchaseRequests.find((purchaseRequest) =>
            purchaseRequest.items.some(
                (item) => item.id === line.purchase_request_item_id,
            ),
        )?.pr_no ?? null
    );
};

const applyPurchaseRequests = () => {
    let purchaseRequests = selectedPurchaseRequests();
    // Older POs may still have lines that were added by hand; keep them on edit.
    const manualLines = form.items.filter(
        (line) => line.purchase_request_item_id === null,
    );

    if (!purchaseRequests.length) {
        form.items = manualLines;
        return;
    }

    const firstPurchaseRequest = purchaseRequests[0];
    form.company_id = firstPurchaseRequest.company_id;
    form.currency = firstPurchaseRequest.currency || form.currency;

    const linkedVendorId = purchaseRequests.find(
        (purchaseRequest) => purchaseRequest.vendor_id !== null,
    )?.vendor_id;

    if (linkedVendorId) {
        form.vendor_id = linkedVendorId;
    }

    purchaseRequests = purchaseRequests.filter(
        (purchaseRequest) =>
            purchaseRequest.company_id === form.company_id &&
            (form.vendor_id === null ||
                purchaseRequest.vendor_id === null ||
                purchaseRequest.vendor_id === form.vendor_id),
    );
    form.purchase_request_ids = purchaseRequests.map(
        (purchaseRequest) => purchaseRequest.id,
    );

    const purchaseRequestLines = purchaseRequests.flatMap((purchaseRequest) =>
        purchaseRequest.items.map((item) =>
            withVatMode({
                product_service_id: item.product_service_id,
                purchase_request_item_id: item.id,
                description: item.description,
                quantity: item.quantity,
                unit: item.unit,
                unit_price: item.unit_price,
                discount: '0.00',
                tax: item.tax ?? '0.00',
            }),
        ),
    );

    form.items = [...purchaseRequestLines, ...manualLines];
};

const onCompanyChange = () => {
    if (
        form.vendor_id !== null &&
        !filteredVendors.value.some((vendor) => vendor.id === form.vendor_id)
    ) {
        form.vendor_id = null;
    }

    form.purchase_request_ids = form.purchase_request_ids.filter(
        (purchaseRequestId) =>
            approvedPurchaseRequests.value.some(
                (purchaseRequest) => purchaseRequest.id === purchaseRequestId,
            ),
    );

    applyPurchaseRequests();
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
        form.post(PurchaseOrderController.store.url());

        return;
    }

    if (props.purchaseOrder) {
        form.put(PurchaseOrderController.update.url(props.purchaseOrder.id));
    }
};
</script>

<template>
    <form class="flex flex-col gap-4" @submit.prevent="submit">
        <!-- Linked purchase requests: whole card is the checkbox -->
        <Card class="gap-4 py-4">
            <CardHeader
                class="flex flex-row items-center justify-between gap-3 px-4"
            >
                <CardTitle class="text-base">
                    Approved purchase requests
                    <span class="text-destructive">*</span>
                </CardTitle>
                <span class="text-sm text-muted-foreground">
                    {{
                        form.purchase_request_ids.length
                            ? `${form.purchase_request_ids.length} selected`
                            : 'None selected'
                    }}
                </span>
            </CardHeader>
            <CardContent class="space-y-2 px-4">
                <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                    <label
                        v-for="purchaseRequest in approvedPurchaseRequests"
                        :key="purchaseRequest.id"
                        class="flex cursor-pointer items-center gap-3 rounded-lg border p-3 text-sm transition-colors hover:border-foreground/30 has-[:checked]:border-foreground has-[:checked]:bg-muted/40 has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-ring/50"
                    >
                        <input
                            v-model="form.purchase_request_ids"
                            type="checkbox"
                            :value="purchaseRequest.id"
                            class="peer sr-only"
                            @change="applyPurchaseRequests"
                        />
                        <span
                            class="flex size-4 shrink-0 items-center justify-center rounded border border-input text-transparent peer-checked:border-foreground peer-checked:bg-foreground peer-checked:text-background"
                        >
                            <Check class="size-3" />
                        </span>
                        <span class="min-w-0">
                            <span class="block font-medium">
                                {{ purchaseRequest.pr_no }}
                            </span>
                            <span
                                class="block truncate text-xs text-muted-foreground"
                            >
                                {{
                                    purchaseRequest.vendor?.vendor_name ??
                                    'Vendor to select'
                                }}
                                &middot;
                                {{ purchaseRequest.request_date }} &middot;
                                {{ purchaseRequest.items.length }}
                                item(s)
                            </span>
                        </span>
                    </label>
                    <p
                        v-if="approvedPurchaseRequests.length === 0"
                        class="text-sm text-muted-foreground sm:col-span-2 lg:col-span-3"
                    >
                        No approved purchase requests are waiting for a purchase
                        order. Create and approve a purchase request first.
                    </p>
                </div>
                <p class="text-xs text-muted-foreground">
                    Pick one or more approved PRs. Their company, vendor and
                    lines are copied into this PO.
                </p>
                <InputError :message="form.errors.purchase_request_ids" />
            </CardContent>
        </Card>

        <!-- Details: compact 3-column grid -->
        <Card class="gap-4 py-4">
            <CardHeader class="px-4">
                <CardTitle class="text-base">Details</CardTitle>
            </CardHeader>
            <CardContent class="px-4">
                <div
                    class="grid items-start gap-3 sm:grid-cols-2 lg:grid-cols-3"
                >
                    <div class="grid gap-1.5">
                        <Label for="company_id"
                            >Company
                            <span class="text-destructive">*</span></Label
                        >
                        <select
                            id="company_id"
                            v-model="form.company_id"
                            :disabled="form.purchase_request_ids.length > 0"
                            class="h-9 rounded-md border border-input bg-background px-3 text-sm disabled:opacity-70"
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
                    <div class="grid gap-1.5">
                        <Label for="vendor_id"
                            >Vendor
                            <span class="text-destructive">*</span></Label
                        >
                        <select
                            id="vendor_id"
                            v-model="form.vendor_id"
                            :disabled="vendorFromPurchaseRequest"
                            class="h-9 rounded-md border border-input bg-background px-3 text-sm disabled:opacity-70"
                            @change="onCompanyChange"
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
                        <p
                            v-if="vendorFromPurchaseRequest"
                            class="text-xs text-muted-foreground"
                        >
                            Taken from the purchase request.
                        </p>
                        <InputError :message="form.errors.vendor_id" />
                    </div>
                    <div class="grid gap-1.5">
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
                    <div class="grid gap-1.5">
                        <Label for="po_date"
                            >PO date
                            <span class="text-destructive">*</span></Label
                        >
                        <Input
                            id="po_date"
                            v-model="form.po_date"
                            type="date"
                        />
                        <InputError :message="form.errors.po_date" />
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="expected_delivery">Expected delivery</Label>
                        <Input
                            id="expected_delivery"
                            v-model="form.expected_delivery"
                            type="date"
                        />
                        <InputError :message="form.errors.expected_delivery" />
                    </div>
                </div>
            </CardContent>
        </Card>

        <!-- Line items + inline totals -->
        <Card class="gap-4 py-4">
            <CardHeader
                class="flex flex-row items-center justify-between gap-3 px-4"
            >
                <CardTitle class="text-base">Line items</CardTitle>
                <span class="text-xs text-muted-foreground">
                    Lines come from the selected purchase requests.
                </span>
            </CardHeader>
            <CardContent class="space-y-4 px-4">
                <div class="overflow-x-auto rounded-lg border">
                    <table class="w-full min-w-[920px] text-sm">
                        <thead
                            class="bg-muted/50 text-left text-xs text-muted-foreground"
                        >
                            <tr>
                                <th class="px-2 py-2 font-medium">PR</th>
                                <th class="px-2 py-2 font-medium">
                                    Description
                                    <span class="text-destructive">*</span>
                                </th>
                                <th class="px-2 py-2 text-right font-medium">
                                    Qty <span class="text-destructive">*</span>
                                </th>
                                <th class="px-2 py-2 font-medium">
                                    Unit <span class="text-destructive">*</span>
                                </th>
                                <th class="px-2 py-2 text-right font-medium">
                                    Unit price
                                    <span class="text-destructive">*</span>
                                </th>
                                <th class="px-2 py-2 text-right font-medium">
                                    Discount
                                </th>
                                <th class="px-2 py-2 text-right font-medium">
                                    VAT/Tax
                                </th>
                                <th class="px-2 py-2 text-right font-medium">
                                    Total
                                </th>
                                <th class="px-2 py-2"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <tr v-if="form.items.length === 0">
                                <td
                                    colspan="9"
                                    class="px-2 py-6 text-center text-muted-foreground"
                                >
                                    Select an approved purchase request above to
                                    load its lines.
                                </td>
                            </tr>
                            <tr
                                v-for="(line, lineIndex) in form.items"
                                :key="lineIndex"
                                class="align-top"
                            >
                                <td class="w-36 px-2 py-2">
                                    <span
                                        v-if="prNoForLine(line)"
                                        class="mt-1.5 inline-block rounded-full whitespace-nowrap bg-blue-500/10 px-2 py-0.5 text-[11px] font-medium text-blue-700 dark:text-blue-400"
                                    >
                                        {{ prNoForLine(line) }}
                                    </span>
                                    <InputError
                                        :message="
                                            error(
                                                `items.${lineIndex}.product_service_id`,
                                            )
                                        "
                                    />
                                    <InputError
                                        :message="
                                            error(
                                                `items.${lineIndex}.purchase_request_item_id`,
                                            )
                                        "
                                    />
                                </td>
                                <td class="min-w-64 px-2 py-2">
                                    <textarea
                                        v-model="line.description"
                                        rows="1"
                                        placeholder="Item description, e.g. Dell Latitude 5450 laptop"
                                        class="field-sizing-content max-h-16 min-h-8 w-full resize-y overflow-y-auto rounded-md border border-input bg-background px-2 py-1.5 text-sm focus:max-h-80"
                                    />
                                    <InputError
                                        :message="
                                            error(
                                                `items.${lineIndex}.description`,
                                            )
                                        "
                                    />
                                </td>
                                <td class="w-20 px-2 py-2">
                                    <Input
                                        v-model="line.quantity"
                                        inputmode="decimal"
                                        class="h-8 px-2 text-right tabular-nums"
                                    />
                                    <InputError
                                        :message="
                                            error(`items.${lineIndex}.quantity`)
                                        "
                                    />
                                </td>
                                <td class="w-20 px-2 py-2">
                                    <Input
                                        v-model="line.unit"
                                        class="h-8 px-2"
                                    />
                                    <InputError
                                        :message="
                                            error(`items.${lineIndex}.unit`)
                                        "
                                    />
                                </td>
                                <td class="w-28 px-2 py-2">
                                    <Input
                                        v-model="line.unit_price"
                                        inputmode="decimal"
                                        class="h-8 px-2 text-right tabular-nums"
                                    />
                                    <InputError
                                        :message="
                                            error(
                                                `items.${lineIndex}.unit_price`,
                                            )
                                        "
                                    />
                                </td>
                                <td class="w-24 px-2 py-2">
                                    <Input
                                        v-model="line.discount"
                                        inputmode="decimal"
                                        class="h-8 px-2 text-right tabular-nums"
                                    />
                                    <InputError
                                        :message="
                                            error(`items.${lineIndex}.discount`)
                                        "
                                    />
                                </td>
                                <td class="w-28 space-y-1 px-2 py-2">
                                    <select
                                        v-model="line.vat_mode"
                                        :aria-label="`Item ${lineIndex + 1} VAT/Tax type`"
                                        class="h-8 w-full rounded-md border border-input bg-background px-1.5 text-sm"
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
                                        class="h-8 px-2 text-right tabular-nums"
                                    />
                                    <p
                                        v-else
                                        class="px-1 text-right text-xs text-muted-foreground tabular-nums"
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
                                    class="w-28 px-2 py-2 pt-3 text-right font-medium tabular-nums"
                                >
                                    {{ money(lineTotal(line)) }}
                                </td>
                                <td class="w-10 px-2 py-2 text-right">
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        class="size-8"
                                        aria-label="Remove line"
                                        @click="removeLine(lineIndex)"
                                    >
                                        <Trash2 class="size-4" />
                                    </Button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <InputError :message="form.errors.items" />

                <!-- Totals sit right under the lines -->
                <div class="flex justify-end">
                    <dl class="w-full max-w-xs space-y-1.5 text-sm">
                        <div class="flex justify-between">
                            <dt class="text-muted-foreground">Subtotal</dt>
                            <dd class="tabular-nums">
                                {{ form.currency }} {{ money(subtotal) }}
                            </dd>
                        </div>
                        <div class="flex justify-between">
                            <dt class="text-muted-foreground">Discount</dt>
                            <dd class="tabular-nums">
                                {{ form.currency }} {{ money(discount) }}
                            </dd>
                        </div>
                        <div class="flex justify-between">
                            <dt class="text-muted-foreground">VAT/Tax</dt>
                            <dd class="tabular-nums">
                                {{ form.currency }} {{ money(taxAmount) }}
                            </dd>
                        </div>
                        <div
                            class="flex justify-between border-t pt-2 text-base font-semibold"
                        >
                            <dt>Total</dt>
                            <dd class="tabular-nums">
                                {{ form.currency }} {{ money(totalAmount) }}
                            </dd>
                        </div>
                    </dl>
                </div>
            </CardContent>
        </Card>

        <!-- Notes & terms: side by side, short -->
        <Card class="gap-4 py-4">
            <CardHeader class="px-4">
                <CardTitle class="text-base">Notes &amp; terms</CardTitle>
            </CardHeader>
            <CardContent class="px-4">
                <div class="grid gap-3 md:grid-cols-2">
                    <div class="grid gap-1.5">
                        <Label for="notes">Notes</Label>
                        <textarea
                            id="notes"
                            v-model="form.notes"
                            class="min-h-16 rounded-md border border-input bg-background px-3 py-2 text-sm"
                        />
                        <InputError :message="form.errors.notes" />
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="terms_conditions">Terms & conditions</Label>
                        <textarea
                            id="terms_conditions"
                            v-model="form.terms_conditions"
                            class="min-h-16 rounded-md border border-input bg-background px-3 py-2 text-sm"
                        />
                        <InputError :message="form.errors.terms_conditions" />
                    </div>
                </div>
            </CardContent>
        </Card>

        <!-- Sticky action bar -->
        <div
            class="sticky bottom-0 z-10 -mx-4 flex flex-wrap items-center justify-between gap-3 border-t bg-background/95 px-4 py-3 backdrop-blur md:-mx-6 md:px-6"
        >
            <p class="text-sm text-muted-foreground">
                Total
                <span class="ml-1 text-base font-semibold text-foreground">
                    {{ form.currency }} {{ money(totalAmount) }}
                </span>
            </p>
            <div class="flex gap-2">
                <Button variant="outline" as-child>
                    <Link :href="index()">Cancel</Link>
                </Button>
                <Button type="submit" :disabled="form.processing">
                    {{
                        mode === 'create'
                            ? 'Create purchase order'
                            : 'Save purchase order'
                    }}
                </Button>
            </div>
        </div>
    </form>
</template>
