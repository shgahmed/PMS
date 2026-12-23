<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can: canPermission } = usePermission();
import ApprovalSignatures, { type SignatureRow } from '@/components/ApprovalSignatures.vue';
import FormField from '@/components/FormField.vue';
import InventoryTabs from '@/components/inventory/InventoryTabs.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

interface Line {
    id: number;
    item: string | null;
    code: string | null;
    unit: string | null;
    qty: number;
    unit_cost: number;
    received: number;
    remaining: number;
    value: number;
}

const props = defineProps<{
    order: {
        id: number;
        po_no: string;
        status: string;
        approval_level: string | null;
        order_date: string;
        expected_on: string | null;
        vendor: string | null;
        vendor_phone: string | null;
        store: string | null;
        terms: string | null;
        notes: string | null;
        total: number;
        by: string | null;
        lines: Line[];
        receipts: { id: number; doc_no: string; date: string; total: number }[];
    };
    approval: { status: string; level: string | null; step: number; auto: boolean; requester: string | null; decider: string | null; decided_at: string | null; note: string | null } | null;
    approval_chain: { id: number; level: string | null; step: number; status: string; auto: boolean; decider: string | null; decided_at: string | null; note: string | null }[];
    approval_levels: string[];
    approval_signatures: SignatureRow[];
    can: { edit: boolean; submit: boolean; cancel: boolean; delete: boolean; receive: boolean; close: boolean };
    today: string;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('po.title'), href: '/purchasing' },
    { title: props.order.po_no, href: '#' },
]);

const money = (v: number) => v.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const qty = (v: number) => v.toLocaleString(undefined, { maximumFractionDigits: 3 });
const badge = (s: string) =>
    ({
        draft: 'bg-muted text-muted-foreground',
        pending: 'bg-amber-100 text-amber-800',
        approved: 'bg-blue-100 text-blue-800',
        partial: 'bg-indigo-100 text-indigo-800',
        received: 'bg-green-100 text-green-800',
        rejected: 'bg-red-100 text-red-800',
        cancelled: 'bg-muted text-muted-foreground',
        closed: 'bg-muted text-muted-foreground',
    })[s] ?? 'bg-muted';

const post = (name: string, confirmText?: string) => {
    if (confirmText && !confirm(confirmText)) return;
    router.post(route(name, props.order.id), {}, { preserveScroll: true });
};
const remove = () => confirm(t('common.confirm_delete')) && router.delete(route('core.purchasing.destroy', props.order.id));

// ---- receiving ----
const showReceive = ref(false);
const rForm = useForm({
    date: props.today,
    reference: '',
    notes: '',
    lines: props.order.lines.map((l) => ({ line_id: l.id, qty: l.remaining > 0 ? l.remaining : 0, unit_cost: l.unit_cost as number | string })),
});
const lineError = (i: number, k: string) => (rForm.errors as Record<string, string>)[`lines.${i}.${k}`];
const receive = () => rForm.post(route('core.purchasing.receive', props.order.id), { preserveScroll: true, onSuccess: () => (showReceive.value = false) });
const printPage = () => window.print();

const levelBadge = (lvl: string) => {
    const row = props.approval_chain.filter((a) => a.level === lvl).pop();
    if (row?.status === 'approved') return 'bg-green-100 text-green-800';
    if (row?.status === 'rejected') return 'bg-red-100 text-red-800';
    if (row?.status === 'pending' || props.order.approval_level === lvl) return 'bg-amber-100 text-amber-800';
    return 'bg-muted text-muted-foreground';
};
</script>

<template>
    <Head :title="order.po_no" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <h1 class="text-2xl font-semibold">{{ order.po_no }} <span class="ml-1 rounded-full px-2 py-0.5 align-middle text-xs" :class="badge(order.status)">{{ t(`enums.po_status.${order.status}`) }}</span></h1>
                <div class="flex flex-wrap gap-2 print:hidden">
                    <Button v-if="canPermission('core.purchasing.print')" variant="outline" @click="printPage">{{ t('common.print') }}</Button>
                    <Button as-child variant="outline"><Link :href="route('core.purchasing.index')">{{ t('common.back') }}</Link></Button>
                    <Button v-if="can.edit && canPermission('core.purchasing.edit')" as-child variant="outline"><Link :href="route('core.purchasing.edit', order.id)">{{ t('common.edit') }}</Link></Button>
                    <Button v-if="can.submit && canPermission('core.purchasing.submit')" @click="post('core.purchasing.submit')">{{ t('po.send') }}</Button>
                    <Button v-if="can.receive && canPermission('core.purchasing.receive')" @click="showReceive = !showReceive">{{ t('po.receive') }}</Button>
                    <Button v-if="can.close && canPermission('core.purchasing.close')" variant="outline" @click="post('core.purchasing.close', t('po.confirm_close'))">{{ t('po.close') }}</Button>
                    <Button v-if="can.cancel && canPermission('core.purchasing.cancel')" variant="ghost" @click="post('core.purchasing.cancel', t('po.confirm_cancel'))">{{ t('po.cancel') }}</Button>
                    <Button v-if="can.delete && canPermission('core.purchasing.delete')" variant="ghost" class="text-red-600" @click="remove">{{ t('common.delete') }}</Button>
                </div>
            </div>
            <InventoryTabs active="purchasing" />

            <div v-if="approval_levels.length && (order.status === 'pending' || approval_chain.length)" class="rounded-md border px-4 py-3 text-sm">
                <div class="mb-2 font-medium">{{ t('po.approval_chain') }}</div>
                <ol class="flex flex-wrap gap-2">
                    <li
                        v-for="(lvl, i) in approval_levels"
                        :key="lvl"
                        class="rounded-full px-2.5 py-1 text-xs"
                        :class="levelBadge(lvl)"
                    >
                        {{ i + 1 }}. {{ t(`enums.approval_level.${lvl}`) }}
                    </li>
                </ol>
            </div>

            <div v-if="approval" class="rounded-md border px-4 py-3 text-sm" :class="approval.status === 'rejected' ? 'border-red-300 bg-red-50' : approval.status === 'pending' ? 'border-amber-300 bg-amber-50' : 'border-green-300 bg-green-50'">
                <template v-if="approval.status === 'pending'">
                    {{ t('po.waiting_level', { level: approval.level ? t(`enums.approval_level.${approval.level}`) : '', name: approval.requester ?? '' }) }}
                </template>
                <template v-else-if="approval.status === 'approved'">{{ approval.auto ? t('po.auto_approved') : t('po.approved_by', { name: approval.decider ?? '', at: approval.decided_at ?? '' }) }}</template>
                <template v-else-if="approval.status === 'rejected'">{{ t('po.rejected_by', { name: approval.decider ?? '', at: approval.decided_at ?? '' }) }}</template>
                <div v-if="approval.note" class="mt-1 text-muted-foreground">“{{ approval.note }}”</div>
            </div>

            <Card>
                <CardContent class="grid gap-3 pt-6 text-sm md:grid-cols-4">
                    <div><div class="text-xs text-muted-foreground">{{ t('contracts.vendor') }}</div>{{ order.vendor }}<div v-if="order.vendor_phone" class="text-xs text-muted-foreground">{{ order.vendor_phone }}</div></div>
                    <div><div class="text-xs text-muted-foreground">{{ t('po.deliver_to') }}</div>{{ order.store }}</div>
                    <div><div class="text-xs text-muted-foreground">{{ t('po.order_date') }}</div>{{ order.order_date }}</div>
                    <div v-if="order.expected_on"><div class="text-xs text-muted-foreground">{{ t('po.expected') }}</div>{{ order.expected_on }}</div>
                    <div v-if="order.terms" class="md:col-span-2"><div class="text-xs text-muted-foreground">{{ t('po.terms') }}</div>{{ order.terms }}</div>
                    <div v-if="order.notes" class="md:col-span-2"><div class="text-xs text-muted-foreground">{{ t('common.notes') }}</div>{{ order.notes }}</div>
                    <div><div class="text-xs text-muted-foreground">{{ t('po.created_by') }}</div>{{ order.by }}</div>
                </CardContent>
            </Card>

            <ApprovalSignatures v-if="approval_signatures?.length" :signatures="approval_signatures" />

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('inventory.item') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('po.qty') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('po.unit_cost') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('po.line_total') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('po.received') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('po.remaining') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="l in order.lines" :key="l.id" class="border-b last:border-0">
                                <td class="px-4 py-2">{{ l.item }}<div v-if="l.code" class="text-xs text-muted-foreground">{{ l.code }}</div></td>
                                <td class="px-4 py-2 text-right">{{ qty(l.qty) }} {{ l.unit }}</td>
                                <td class="px-4 py-2 text-right">{{ money(l.unit_cost) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(l.value) }}</td>
                                <td class="px-4 py-2 text-right">{{ qty(l.received) }}</td>
                                <td class="px-4 py-2 text-right" :class="l.remaining > 0 && order.status !== 'draft' ? 'font-medium' : 'text-muted-foreground'">{{ qty(l.remaining) }}</td>
                            </tr>
                        </tbody>
                        <tfoot>
                            <tr class="border-t font-semibold"><td class="px-4 py-2" colspan="3">{{ t('po.total') }}</td><td class="px-4 py-2 text-right">{{ money(order.total) }}</td><td colspan="2"></td></tr>
                        </tfoot>
                    </table>
                </CardContent>
            </Card>

            <Card v-if="can.receive && showReceive">
                <CardHeader><CardTitle>{{ t('po.receive') }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="flex flex-col gap-3" @submit.prevent="receive">
                        <div class="grid gap-3 md:grid-cols-3">
                            <FormField :label="t('po.received_on')" for="r_date" :error="rForm.errors.date"><Input id="r_date" type="date" :max="today" v-model="rForm.date" required /></FormField>
                            <FormField :label="t('po.challan')" for="r_ref" :error="rForm.errors.reference"><Input id="r_ref" v-model="rForm.reference" /></FormField>
                            <FormField :label="t('common.notes')" for="r_notes" :error="rForm.errors.notes"><Input id="r_notes" v-model="rForm.notes" /></FormField>
                        </div>
                        <table class="w-full text-sm">
                            <thead class="border-b text-left text-muted-foreground">
                                <tr><th class="py-2 pr-4">{{ t('inventory.item') }}</th><th class="py-2 pr-4 text-right">{{ t('po.remaining') }}</th><th class="w-36 py-2 pr-4">{{ t('po.arrived') }}</th><th class="w-36 py-2">{{ t('po.invoice_price') }}</th></tr>
                            </thead>
                            <tbody>
                                <tr v-for="(l, i) in order.lines" :key="l.id" class="border-b align-top last:border-0">
                                    <td class="py-2 pr-4">{{ l.item }}</td>
                                    <td class="py-2 pr-4 text-right">{{ qty(l.remaining) }} {{ l.unit }}</td>
                                    <td class="py-2 pr-4">
                                        <Input type="number" min="0" :max="l.remaining" step="0.001" v-model="rForm.lines[i].qty" :disabled="l.remaining <= 0" />
                                        <p v-if="lineError(i, 'qty')" class="mt-1 text-xs text-red-600">{{ lineError(i, 'qty') }}</p>
                                    </td>
                                    <td class="py-2"><Input type="number" min="0" step="0.0001" v-model="rForm.lines[i].unit_cost" :disabled="l.remaining <= 0" /></td>
                                </tr>
                            </tbody>
                        </table>
                        <p v-if="rForm.errors.lines" class="text-sm text-red-600">{{ rForm.errors.lines }}</p>
                        <p v-if="(rForm.errors as Record<string, string>).status" class="text-sm text-red-600">{{ (rForm.errors as Record<string, string>).status }}</p>
                        <div class="flex gap-2">
                            <Button type="submit" :disabled="rForm.processing">{{ t('common.save') }}</Button>
                            <Button type="button" variant="ghost" @click="showReceive = false">{{ t('common.cancel') }}</Button>
                        </div>
                    </form>
                </CardContent>
            </Card>

            <Card v-if="order.receipts.length">
                <CardHeader><CardTitle>{{ t('po.deliveries') }}</CardTitle></CardHeader>
                <CardContent class="p-0">
                    <table class="w-full text-sm">
                        <tbody>
                            <tr v-for="r in order.receipts" :key="r.id" class="border-b last:border-0">
                                <td class="px-4 py-2"><Link :href="route('core.inventory.documents.show', r.id)" class="font-medium hover:underline">{{ r.doc_no }}</Link></td>
                                <td class="px-4 py-2">{{ r.date }}</td>
                                <td class="px-4 py-2 text-right">{{ money(r.total) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
