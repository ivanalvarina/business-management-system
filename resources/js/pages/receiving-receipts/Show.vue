<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import ReceivingReceiptController from '@/actions/App/Http/Controllers/ReceivingReceiptController';
import DocumentsPanel from '@/components/app/DocumentsPanel.vue';
import type { DocumentRecord } from '@/components/app/DocumentsPanel.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { askReason } from '@/lib/approvals';
import { edit, index, print as printRoute } from '@/routes/receiving-receipts';

type Item = { id: number; quantity: string; description: string };
type Receipt = {
    id: number;
    rr_no: string;
    invoice_no: string | null;
    received_date: string;
    received_by_name: string | null;
    checked_by_name: string | null;
    status: string;
    company: { company_code: string; company_name: string };
    vendor: {
        vendor_code: string;
        vendor_name: string;
        address: string | null;
    };
    purchase_order: { id: number; po_no: string };
    items: Item[];
    documents: DocumentRecord[];
};

const props = defineProps<{
    receivingReceipt: Receipt;
    can: {
        edit: boolean;
        cancel: boolean;
        print: boolean;
        uploadDocuments: boolean;
        downloadDocuments: boolean;
        deleteDocuments: boolean;
    };
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Receiving Receipts', href: index() },
            { title: 'View', href: '#' },
        ],
    },
});

const cancelReceipt = () => {
    const remarks = askReason('receiving receipt', 'cancelling');

    if (remarks !== null) {
        router.visit(
            ReceivingReceiptController.cancel(props.receivingReceipt.id),
            { data: { remarks }, preserveScroll: true },
        );
    }
};
</script>

<template>
    <Head :title="receivingReceipt.rr_no" />

    <div class="flex flex-1 flex-col gap-6 p-4 md:p-6">
        <PageHeader
            :title="receivingReceipt.rr_no"
            description="Receiving receipt details."
        >
            <template #actions>
                <Button variant="outline" as-child>
                    <Link :href="index()">Back</Link>
                </Button>
                <Button v-if="can.print" variant="outline" as-child>
                    <Link :href="printRoute(receivingReceipt.id)">Print</Link>
                </Button>
                <Button v-if="can.edit" variant="outline" as-child>
                    <Link :href="edit(receivingReceipt.id)">Edit</Link>
                </Button>
                <Button
                    v-if="can.cancel"
                    variant="destructive"
                    @click="cancelReceipt"
                    >Cancel receipt</Button
                >
            </template>
        </PageHeader>

        <Card>
            <CardHeader><CardTitle>Header</CardTitle></CardHeader>
            <CardContent class="grid gap-4 md:grid-cols-2">
                <div>
                    <p class="text-sm text-muted-foreground">Purchase order</p>
                    <p class="font-medium">
                        {{ receivingReceipt.purchase_order.po_no }}
                    </p>
                </div>
                <div>
                    <p class="text-sm text-muted-foreground">Invoice / DR</p>
                    <p class="font-medium">
                        {{ receivingReceipt.invoice_no ?? '-' }}
                    </p>
                </div>
                <div>
                    <p class="text-sm text-muted-foreground">Vendor</p>
                    <p class="font-medium">
                        {{ receivingReceipt.vendor.vendor_name }}
                    </p>
                </div>
                <div>
                    <p class="text-sm text-muted-foreground">Company</p>
                    <p class="font-medium">
                        {{ receivingReceipt.company.company_name }}
                    </p>
                </div>
                <div>
                    <p class="text-sm text-muted-foreground">Received date</p>
                    <p class="font-medium">
                        {{ receivingReceipt.received_date }}
                    </p>
                </div>
                <div>
                    <p class="text-sm text-muted-foreground">Status</p>
                    <StatusBadge>{{ receivingReceipt.status }}</StatusBadge>
                </div>
            </CardContent>
        </Card>

        <Card>
            <CardHeader><CardTitle>Items</CardTitle></CardHeader>
            <CardContent>
                <div class="overflow-x-auto rounded-lg border">
                    <table class="w-full min-w-[720px] text-sm">
                        <thead
                            class="bg-muted/50 text-left text-muted-foreground"
                        >
                            <tr>
                                <th class="px-3 py-3 text-right">Quantity</th>
                                <th class="px-3 py-3">Particulars</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <tr
                                v-for="item in receivingReceipt.items"
                                :key="item.id"
                            >
                                <td class="w-32 px-3 py-3 text-right">
                                    {{ Number(item.quantity) }}
                                </td>
                                <td class="px-3 py-3 whitespace-pre-line">
                                    {{ item.description }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </CardContent>
        </Card>

        <DocumentsPanel
            documentable-type="receiving_receipt"
            :documentable-id="receivingReceipt.id"
            :documents="receivingReceipt.documents"
            :can="{
                upload: can.uploadDocuments,
                download: can.downloadDocuments,
                delete: can.deleteDocuments,
            }"
            :max-files="2"
            hint="Proof of delivery, such as the delivery receipt or invoice. Up to 2 files, 5 MB each."
        />
    </div>
</template>
