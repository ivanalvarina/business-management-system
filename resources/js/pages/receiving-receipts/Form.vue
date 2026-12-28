<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3';
import { Trash2 } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import ReceivingReceiptController from '@/actions/App/Http/Controllers/ReceivingReceiptController';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { index } from '@/routes/receiving-receipts';

type PoItem = {
    id: number;
    description: string;
    quantity: string;
    remaining: string;
    unit: string;
};
type PurchaseOrderOption = {
    id: number;
    po_no: string;
    company: { company_code: string; company_name: string };
    vendor: { vendor_code: string; vendor_name: string };
    items: PoItem[];
};
type Line = {
    purchase_order_item_id: number | null;
    quantity: string;
    description: string;
};
type FormData = {
    purchase_order_id: number | null;
    invoice_no: string;
    received_date: string;
    received_by_name: string;
    checked_by_name: string;
    notes: string;
    items: Line[];
    attachments: File[];
};
type Existing = Partial<Omit<FormData, 'attachments'>> & {
    id: number;
    rr_no: string;
    items: Line[];
};

const props = defineProps<{
    mode: 'create' | 'edit';
    purchaseOrders: PurchaseOrderOption[];
    receivingReceipt?: Existing;
}>();

const today = new Date().toISOString().slice(0, 10);

const form = useForm<FormData>({
    purchase_order_id: props.receivingReceipt?.purchase_order_id ?? null,
    invoice_no: props.receivingReceipt?.invoice_no ?? '',
    received_date: props.receivingReceipt?.received_date ?? today,
    received_by_name: props.receivingReceipt?.received_by_name ?? '',
    checked_by_name: props.receivingReceipt?.checked_by_name ?? '',
    notes: props.receivingReceipt?.notes ?? '',
    attachments: [],
    // Saved quantities come as 2.0000; the form keeps 2 decimals.
    items: (props.receivingReceipt?.items ?? []).map((item) => ({
        ...item,
        quantity: Number(item.quantity).toFixed(2),
    })),
});

const selectedPurchaseOrder = computed(() =>
    props.purchaseOrders.find((po) => po.id === Number(form.purchase_order_id)),
);
const error = (key: string) => (form.errors as Record<string, string>)[key];

watch(
    () => form.purchase_order_id,
    () => {
        if (props.mode === 'edit') {
            return;
        }

        // Lines come only from the PO, filled with what is still left to receive.
        expandedLines.value.clear();
        form.items = (selectedPurchaseOrder.value?.items ?? [])
            .filter((item) => Number(item.remaining) > 0)
            .map((item) => ({
                purchase_order_item_id: item.id,
                quantity: item.remaining,
                description: item.description,
            }));
    },
);

const poItemFor = (line: Line) =>
    selectedPurchaseOrder.value?.items.find(
        (item) => item.id === line.purchase_order_item_id,
    );

// Remove a line when that item did not arrive in this delivery.
// Long PO item text shows 2 lines until "Show more" is clicked. Keyed by line position.
const expandedLines = ref(new Set<number>());

const removeLine = (index: number) => {
    form.items.splice(index, 1);
    expandedLines.value.clear();
};

const poItemText = (line: Line) =>
    poItemFor(line)?.description ?? line.description;
const isLongText = (text: string) =>
    text.length > 80 || text.split('\n').length > 2;
const toggleLine = (index: number) => {
    if (!expandedLines.value.delete(index)) {
        expandedLines.value.add(index);
    }
};

const MAX_ATTACHMENTS = 2;
const MAX_ATTACHMENT_BYTES = 5 * 1024 * 1024;
const attachmentError = ref('');

// Quick check in the browser; the server checks the same limits.
const setAttachments = (event: Event) => {
    const input = event.target as HTMLInputElement;
    const files = Array.from(input.files ?? []);
    const tooBig = files.find((file) => file.size > MAX_ATTACHMENT_BYTES);

    attachmentError.value =
        files.length > MAX_ATTACHMENTS
            ? `Choose at most ${MAX_ATTACHMENTS} files.`
            : tooBig
              ? `${tooBig.name} is larger than 5 MB.`
              : '';

    form.attachments = attachmentError.value ? [] : files;

    if (attachmentError.value) {
        input.value = '';
    }
};

const submit = () => {
    if (props.mode === 'create') {
        form.post(ReceivingReceiptController.store.url(), {
            forceFormData: true,
        });

        return;
    }

    if (props.receivingReceipt) {
        form.put(
            ReceivingReceiptController.update.url(props.receivingReceipt.id),
        );
    }
};
</script>

<template>
    <form class="space-y-6" @submit.prevent="submit">
        <Card>
            <CardHeader>
                <CardTitle>Receiving details</CardTitle>
            </CardHeader>
            <CardContent class="grid items-start gap-4 md:grid-cols-2">
                <div class="grid gap-2">
                    <Label for="purchase_order_id"
                        >Purchase order
                        <span class="text-destructive">*</span></Label
                    >
                    <select
                        id="purchase_order_id"
                        v-model="form.purchase_order_id"
                        class="h-9 rounded-md border border-input bg-background px-3 text-sm"
                    >
                        <option :value="null">Select purchase order</option>
                        <option
                            v-for="po in purchaseOrders"
                            :key="po.id"
                            :value="po.id"
                        >
                            {{ po.po_no }} - {{ po.vendor.vendor_name }}
                        </option>
                    </select>
                    <InputError :message="form.errors.purchase_order_id" />
                </div>
                <div class="grid gap-2">
                    <Label for="invoice_no"
                        >Invoice / DR
                        <span class="text-destructive">*</span></Label
                    >
                    <Input id="invoice_no" v-model="form.invoice_no" />
                    <InputError :message="form.errors.invoice_no" />
                </div>
                <div class="grid gap-2">
                    <Label for="received_date">Received date</Label>
                    <Input
                        id="received_date"
                        v-model="form.received_date"
                        type="date"
                    />
                    <InputError :message="form.errors.received_date" />
                </div>
                <div class="grid gap-2">
                    <Label for="received_by_name">Received by</Label>
                    <Input
                        id="received_by_name"
                        v-model="form.received_by_name"
                    />
                    <InputError :message="form.errors.received_by_name" />
                </div>
                <div class="grid gap-2">
                    <Label for="checked_by_name">Checked by</Label>
                    <Input
                        id="checked_by_name"
                        v-model="form.checked_by_name"
                    />
                    <InputError :message="form.errors.checked_by_name" />
                </div>
                <div class="grid gap-2 md:col-span-2">
                    <Label for="notes">Notes</Label>
                    <textarea
                        id="notes"
                        v-model="form.notes"
                        class="min-h-20 rounded-md border border-input bg-background px-3 py-2 text-sm"
                    />
                    <InputError :message="form.errors.notes" />
                </div>
                <div v-if="mode === 'create'" class="grid gap-2 md:col-span-2">
                    <Label for="attachments"
                        >Attachments (delivery receipt, invoice)</Label
                    >
                    <Input
                        id="attachments"
                        type="file"
                        multiple
                        accept=".pdf,.doc,.docx,.xls,.xlsx,.csv,.txt,.jpg,.jpeg,.png"
                        @change="setAttachments"
                    />
                    <p class="text-xs text-muted-foreground">
                        Up to 2 files, 5 MB each. Optional.
                    </p>
                    <InputError
                        :message="
                            attachmentError ||
                            form.errors.attachments ||
                            error('attachments.0') ||
                            error('attachments.1')
                        "
                    />
                </div>
            </CardContent>
        </Card>

        <Card>
            <CardHeader
                class="flex flex-row items-center justify-between gap-3"
            >
                <CardTitle>Received items</CardTitle>
                <span class="text-xs text-muted-foreground">
                    Lines come from the purchase order. Remove a line if that
                    item did not arrive.
                </span>
            </CardHeader>
            <CardContent>
                <div class="overflow-x-auto rounded-lg border">
                    <table class="w-full min-w-[820px] text-sm">
                        <thead
                            class="bg-muted/50 text-left text-muted-foreground"
                        >
                            <tr>
                                <th class="px-3 py-3 font-medium">PO item</th>
                                <th class="px-3 py-3 font-medium">Quantity</th>
                                <th class="px-3 py-3 font-medium">
                                    Particulars
                                </th>
                                <th class="px-3 py-3"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <tr v-if="form.items.length === 0">
                                <td
                                    colspan="4"
                                    class="px-3 py-6 text-center text-muted-foreground"
                                >
                                    {{
                                        form.purchase_order_id
                                            ? 'Everything on this purchase order is already received.'
                                            : 'Select a purchase order above to load its items.'
                                    }}
                                </td>
                            </tr>
                            <tr
                                v-for="(line, indexLine) in form.items"
                                :key="indexLine"
                                class="align-top"
                            >
                                <td class="w-64 px-3 py-3">
                                    <p
                                        class="pt-2 font-medium whitespace-pre-line"
                                        :class="{
                                            'line-clamp-2':
                                                !expandedLines.has(indexLine),
                                        }"
                                    >
                                        {{ poItemText(line) }}
                                    </p>
                                    <button
                                        v-if="isLongText(poItemText(line))"
                                        type="button"
                                        class="text-xs font-medium text-primary underline-offset-2 hover:underline"
                                        :aria-expanded="
                                            expandedLines.has(indexLine)
                                        "
                                        @click="toggleLine(indexLine)"
                                    >
                                        {{
                                            expandedLines.has(indexLine)
                                                ? 'Show less'
                                                : 'Show more'
                                        }}
                                    </button>
                                    <p
                                        v-if="poItemFor(line)"
                                        class="text-xs text-muted-foreground"
                                    >
                                        Ordered
                                        {{ Number(poItemFor(line)?.quantity) }}
                                        {{ poItemFor(line)?.unit }} · left
                                        {{ Number(poItemFor(line)?.remaining) }}
                                    </p>
                                    <InputError
                                        :message="
                                            error(
                                                `items.${indexLine}.purchase_order_item_id`,
                                            )
                                        "
                                    />
                                </td>
                                <td class="w-32 px-3 py-3">
                                    <Input
                                        v-model="line.quantity"
                                        inputmode="decimal"
                                    />
                                    <InputError
                                        :message="
                                            error(`items.${indexLine}.quantity`)
                                        "
                                    />
                                </td>
                                <td class="px-3 py-3">
                                    <textarea
                                        v-model="line.description"
                                        class="min-h-20 w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                                    />
                                    <InputError
                                        :message="
                                            error(
                                                `items.${indexLine}.description`,
                                            )
                                        "
                                    />
                                </td>
                                <td class="w-14 px-3 py-3 text-right">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="icon"
                                        @click="removeLine(indexLine)"
                                    >
                                        <Trash2 />
                                    </Button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <InputError :message="form.errors.items" />
            </CardContent>
        </Card>

        <div class="flex gap-2">
            <Button :disabled="form.processing">
                {{ mode === 'create' ? 'Record receipt' : 'Save receipt' }}
            </Button>
            <Button variant="outline" as-child>
                <Link :href="index()">Cancel</Link>
            </Button>
        </div>
    </form>
</template>
