<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can: canPermission } = usePermission();
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    project: { id: number; code: string; name: string; open: boolean };
    workOrder: {
        id: number; wo_no: string; title: string; type: string; status: string; vendor: string | null; phase: string | null; phase_bn: string | null; start_date: string | null; end_date: string | null;
        total: string; advance_percent: number; retention_percent: number; tax_percent: number; terms: string | null; by: string | null; decided_by: string | null; decided_at: string | null;
        decision_note: string | null; editable: boolean; running: boolean;
    };
    summary: Record<string, number>;
    items: { id: number; description: string; unit: string; qty: number; rate: number; amount: number; certified: number; waiting: number; billed: number }[];
    measurements: { id: number; date: string; item: string | null; unit: string | null; floor: string | null; qty: number; note: string | null; status: string; photo: boolean; by: string | null; certified_by: string | null; certify_note: string | null; billed: boolean }[];
    bills: { id: number; bill_no: string; seq: number; bill_date: string; status: string; gross_this: string; net: string; pay_state: string | null }[];
    vendorBills: { id: number; kind: string; bill_no: string | null; amount: string | null; state: string | null }[];
    canBill: boolean;
    advanceOutstanding: number;
    can: { manage: boolean; decide: boolean; approve_bill: boolean; record: boolean; certify: boolean };
    today: string;
}>();

const { t, locale } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('wo.title'), href: route('construction.workorders.index', { project: props.project.id }) },
    { title: props.workOrder.wo_no, href: '#' },
]);
const money = (v: number | string | null) => Number(v ?? 0).toLocaleString(undefined, { maximumFractionDigits: 2 });
const qty = (v: number) => Number(v).toLocaleString(undefined, { maximumFractionDigits: 3 });
const tone = (s: string) => (['approved', 'completed', 'certified', 'paid'].includes(s) ? 'text-green-700' : ['rejected', 'cancelled', 'overdue'].includes(s) ? 'text-red-600' : ['submitted', 'recorded', 'partial', 'open', 'draft'].includes(s) ? 'text-amber-600' : 'text-muted-foreground');
const phase = computed(() => (locale.value === 'bn' && props.workOrder.phase_bn ? props.workOrder.phase_bn : props.workOrder.phase) ?? t('wo.no_phase'));
const url = (name: string, extra: Record<string, number> = {}) => route(`construction.projects.workorders.${name}`, { project: props.project.id, workOrder: props.workOrder.id, ...extra });
const post = (name: string, data: Record<string, unknown> = {}, ask?: string, extra: Record<string, number> = {}) => (!ask || confirm(ask)) && router.post(url(name, extra), data as never, { preserveScroll: true });

const rejecting = ref(false);
const note = ref('');
const decide = (decision: 'approve' | 'reject') => router.post(url('decide'), { decision, note: note.value }, { preserveScroll: true, onSuccess: () => (rejecting.value = false) });

const measuring = ref(false);
const m = useForm({ wo_item_id: '', date: props.today, floor: '', qty: '' as string | number, note: '', photo: null as File | null });
const saveM = () => m.post(url('measurements.store'), { forceFormData: true, preserveScroll: true, onSuccess: () => { measuring.value = false; m.reset('qty', 'note', 'photo'); } });
const rejectNote = ref<Record<number, string>>({});
const certify = (id: number, decision: 'certify' | 'reject') => router.post(url('measurements.certify', { measurement: id }), { decision, note: rejectNote.value[id] ?? '' }, { preserveScroll: true });
const delM = (id: number) => confirm(t('common.confirm_delete')) && router.delete(url('measurements.destroy', { measurement: id }), { preserveScroll: true });

const releaseAmount = ref('');
const s = computed(() => props.summary);
const stat = (k: string) => money(s.value[k]);
</script>

<template>
    <Head :title="`${workOrder.wo_no} - ${project.name}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ workOrder.wo_no }}<span class="ml-3 text-base" :class="tone(workOrder.status)">{{ t(`wo.status.${workOrder.status}`) }}</span></h1>
                    <p class="text-sm">{{ workOrder.title }} · {{ t(`wo.type.${workOrder.type}`) }}</p>
                    <p class="text-sm text-muted-foreground">{{ workOrder.vendor }} · {{ project.name }} · {{ phase }}<span v-if="workOrder.start_date"> · {{ workOrder.start_date }} → {{ workOrder.end_date ?? '?' }}</span></p>
                    <p class="text-sm text-muted-foreground">{{ t('wo.advance') }} {{ workOrder.advance_percent }} · {{ t('wo.retention') }} {{ workOrder.retention_percent }} · {{ t('wo.tax') }} {{ workOrder.tax_percent }}</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button v-if="canPermission('construction.workorders.edit') && workOrder.editable" as-child variant="outline"><Link :href="url('edit')">{{ t('common.edit') }}</Link></Button>
                    <Button v-if="canPermission('construction.workorders.submit') && workOrder.editable" @click="post('submit')">{{ t('wo.send') }}</Button>
                    <Button v-if="can.decide && canPermission('construction.workorders.decide') && workOrder.status === 'submitted'" @click="decide('approve')">{{ t('wo.approve') }}</Button>
                    <Button v-if="can.decide && canPermission('construction.workorders.decide') && workOrder.status === 'submitted'" variant="outline" @click="rejecting = !rejecting">{{ t('wo.reject') }}</Button>
                    <Button v-if="canPermission('construction.workorders.complete') && workOrder.running" variant="outline" @click="post('complete', {}, t('wo.confirm_complete'))">{{ t('wo.complete') }}</Button>
                    <Button v-if="canPermission('construction.workorders.cancel') && !['completed', 'cancelled'].includes(workOrder.status)" variant="outline" @click="post('cancel', {}, t('wo.confirm_cancel'))">{{ t('wo.cancel') }}</Button>
                    <Button v-if="canPermission('construction.workorders.open_ledger')" as-child variant="outline"><Link :href="route('construction.projects.contractors', project.id)">{{ t('wo.ledger') }}</Link></Button>
                </div>
            </div>

            <Card v-if="rejecting">
                <CardContent class="flex flex-wrap items-end gap-2 pt-6">
                    <FormField :label="t('wo.reject_reason')" for="wr" class="min-w-64 flex-1"><Input id="wr" v-model="note" maxlength="250" /></FormField>
                    <Button :disabled="!note.trim()" @click="decide('reject')">{{ t('wo.reject') }}</Button>
                </CardContent>
            </Card>
            <p v-if="workOrder.status === 'submitted'" class="text-sm text-muted-foreground">{{ t('wo.approval_path_note') }}</p>
            <p v-if="workOrder.decided_by" class="text-sm text-muted-foreground">{{ t('wo.decided_by') }}: {{ workOrder.decided_by }} · {{ workOrder.decided_at }}<span v-if="workOrder.decision_note"> - {{ workOrder.decision_note }}</span></p>
            <p v-if="workOrder.terms" class="text-sm">{{ workOrder.terms }}</p>

            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">{{ t('wo.total') }}</div><div class="text-xl font-semibold">{{ money(workOrder.total) }}</div></CardContent></Card>
                <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">{{ t('wo.certified_value') }}</div><div class="text-xl font-semibold">{{ stat('certified') }}</div><div class="text-xs text-muted-foreground">{{ s.percent }}%</div></CardContent></Card>
                <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">{{ t('wo.billed_value') }}</div><div class="text-xl font-semibold">{{ stat('billed') }}</div><div class="text-xs text-muted-foreground">{{ t('wo.net') }} {{ stat('net_billed') }}</div></CardContent></Card>
                <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">{{ t('wo.paid') }}</div><div class="text-xl font-semibold">{{ stat('paid') }}</div><div class="text-xs text-muted-foreground">{{ t('wo.unpaid') }} {{ stat('unpaid') }}</div></CardContent></Card>
            </div>
            <div class="grid gap-x-6 gap-y-1 rounded-md border p-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
                <div>{{ t('wo.advance_given') }}: {{ stat('advance') }}</div><div>{{ t('wo.advance_recovered') }}: {{ stat('advance_recovered') }}</div>
                <div>{{ t('wo.retention_held') }}: {{ stat('retention_held') }}</div><div>{{ t('wo.retention_released') }}: {{ stat('retention_released') }}</div>
                <div>{{ t('wo.material_issued') }}: {{ stat('material_issued') }}</div><div>{{ t('wo.material_deducted') }}: {{ stat('material_deducted') }}</div>
                <div>{{ t('wo.tax_deducted') }}: {{ stat('tax') }}</div><div class="font-medium">{{ t('wo.committed') }}: {{ stat('committed') }}</div>
            </div>
            <div v-if="workOrder.status === 'completed' && canPermission('construction.workorders.release_retention') && s.retention_held > 0" class="flex flex-wrap items-end gap-2">
                <FormField :label="t('wo.release_amount')" for="rel" class="w-56"><Input id="rel" type="number" min="0" step="0.01" v-model="releaseAmount" /></FormField>
                <Button variant="outline" @click="post('retention', releaseAmount ? { amount: releaseAmount } : {})">{{ t('wo.release') }} ({{ money(s.retention_held) }})</Button>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left"><tr>
                            <th class="px-4 py-2">{{ t('wo.description') }}</th><th class="px-4 py-2 text-right">{{ t('wo.qty') }}</th><th class="px-4 py-2 text-right">{{ t('wo.rate') }}</th><th class="px-4 py-2 text-right">{{ t('wo.amount') }}</th>
                            <th class="px-4 py-2 text-right">{{ t('wo.done') }}</th><th class="px-4 py-2 text-right">{{ t('wo.waiting') }}</th><th class="px-4 py-2 text-right">{{ t('wo.billed') }}</th><th class="min-w-24 px-4 py-2">{{ t('wo.progress') }}</th>
                        </tr></thead>
                        <tbody>
                            <tr v-for="i in items" :key="i.id" class="border-b last:border-0">
                                <td class="px-4 py-2">{{ i.description }}</td><td class="px-4 py-2 text-right">{{ qty(i.qty) }} {{ i.unit }}</td><td class="px-4 py-2 text-right">{{ money(i.rate) }}</td><td class="px-4 py-2 text-right">{{ money(i.amount) }}</td>
                                <td class="px-4 py-2 text-right">{{ qty(i.certified) }}</td><td class="px-4 py-2 text-right text-amber-600">{{ i.waiting ? qty(i.waiting) : '' }}</td><td class="px-4 py-2 text-right">{{ qty(i.billed) }}</td>
                                <td class="px-4 py-2"><div class="h-2 overflow-hidden rounded-full bg-muted"><div class="h-full rounded-full bg-primary" :style="{ width: Math.min(100, (i.certified / i.qty) * 100) + '%' }"></div></div></td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>

            <template v-if="workOrder.running || measurements.length">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-lg font-medium">{{ t('wo.measurements') }}</h2>
                    <Button v-if="canPermission('construction.workorders.measure') && workOrder.running" variant="outline" @click="measuring = !measuring">{{ t('wo.measure') }}</Button>
                </div>
                <Card v-if="measuring">
                    <CardContent class="grid gap-4 pt-6 md:grid-cols-6">
                        <FormField :label="t('wo.item')" for="m_item" :error="m.errors.wo_item_id" class="md:col-span-2">
                            <FormSelect id="m_item" v-model="m.wo_item_id" :placeholder="t('common.select')"><option v-for="i in items" :key="i.id" :value="String(i.id)">{{ i.description }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('wo.date')" for="m_date" :error="m.errors.date"><Input id="m_date" type="date" :max="today" v-model="m.date" /></FormField>
                        <FormField :label="t('wo.floor')" for="m_floor" :error="m.errors.floor"><Input id="m_floor" v-model="m.floor" maxlength="40" /></FormField>
                        <FormField :label="t('wo.qty')" for="m_qty" :error="m.errors.qty"><Input id="m_qty" type="number" min="0" step="0.001" v-model="m.qty" /></FormField>
                        <FormField :label="t('wo.photo')" for="m_photo" :error="m.errors.photo"><Input id="m_photo" type="file" accept="image/*,.pdf" @input="m.photo = ($event.target as HTMLInputElement).files?.[0] ?? null" /></FormField>
                        <FormField :label="t('wo.note')" for="m_note" :error="m.errors.note" class="md:col-span-5"><Input id="m_note" v-model="m.note" maxlength="250" /></FormField>
                        <div class="flex items-end"><Button :disabled="m.processing" @click="saveM">{{ t('wo.save') }}</Button></div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left"><tr>
                                <th class="px-4 py-2">{{ t('wo.date') }}</th><th class="px-4 py-2">{{ t('wo.item') }}</th><th class="px-4 py-2">{{ t('wo.floor') }}</th><th class="px-4 py-2 text-right">{{ t('wo.qty') }}</th>
                                <th class="px-4 py-2">{{ t('wo.status_label') }}</th><th class="px-4 py-2">{{ t('wo.by') }}</th><th class="px-4 py-2"></th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="r in measurements" :key="r.id" class="border-b align-top last:border-0">
                                    <td class="px-4 py-2">{{ r.date }}</td>
                                    <td class="px-4 py-2">{{ r.item }}<div v-if="r.note" class="text-xs text-muted-foreground">{{ r.note }}</div></td>
                                    <td class="px-4 py-2">{{ r.floor }}</td><td class="px-4 py-2 text-right">{{ qty(r.qty) }} {{ r.unit }}</td>
                                    <td class="px-4 py-2"><span :class="tone(r.status)">{{ t(`wo.m_status.${r.status}`) }}</span><span v-if="r.billed" class="ml-1 text-xs text-muted-foreground">({{ t('wo.in_bill') }})</span><div v-if="r.certify_note" class="text-xs text-muted-foreground">{{ r.certify_note }}</div></td>
                                    <td class="px-4 py-2">{{ r.by }}<div v-if="r.certified_by" class="text-xs text-muted-foreground">{{ r.certified_by }}</div></td>
                                    <td class="px-4 py-2 text-right">
                                        <div class="flex flex-wrap justify-end gap-1">
                                            <a v-if="r.photo" :href="url('measurements.photo', { measurement: r.id })" target="_blank" class="px-2 py-1 text-primary underline">{{ t('wo.view_photo') }}</a>
                                            <template v-if="r.status === 'recorded' && canPermission('construction.workorders.certify')">
                                                <Input v-model="rejectNote[r.id]" class="h-8 w-32" :placeholder="t('wo.note')" maxlength="250" />
                                                <Button size="sm" @click="certify(r.id, 'certify')">{{ t('wo.certify') }}</Button>
                                                <Button size="sm" variant="outline" :disabled="!(rejectNote[r.id] ?? '').trim()" @click="certify(r.id, 'reject')">{{ t('wo.reject') }}</Button>
                                            </template>
                                            <Button v-if="r.status !== 'certified' && canPermission('construction.workorders.delete_measurement')" size="sm" variant="outline" @click="delM(r.id)">×</Button>
                                        </div>
                                    </td>
                                </tr>
                                <tr v-if="measurements.length === 0"><td colspan="7" class="px-4 py-6 text-center text-muted-foreground">{{ t('wo.empty_m') }}</td></tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
            </template>

            <template v-if="workOrder.running || bills.length">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div><h2 class="text-lg font-medium">{{ t('wo.bills') }}</h2><p class="text-sm text-muted-foreground">{{ t('wo.no_bill_hint') }}</p></div>
                    <Button v-if="canPermission('construction.workorders.new_bill') && canBill" variant="outline" @click="post('bills.store')">{{ t('wo.new_bill') }}</Button>
                </div>
                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left"><tr>
                                <th class="px-4 py-2">{{ t('wo.bill_no') }}</th><th class="px-4 py-2">{{ t('wo.date') }}</th><th class="px-4 py-2 text-right">{{ t('wo.gross') }}</th><th class="px-4 py-2 text-right">{{ t('wo.net') }}</th>
                                <th class="px-4 py-2">{{ t('wo.status_label') }}</th><th class="px-4 py-2"></th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="b in bills" :key="b.id" class="border-b last:border-0">
                                    <td class="px-4 py-2 font-medium">{{ b.bill_no }} <span class="text-xs text-muted-foreground">(RA {{ b.seq }})</span></td><td class="px-4 py-2">{{ b.bill_date }}</td>
                                    <td class="px-4 py-2 text-right">{{ money(b.gross_this) }}</td><td class="px-4 py-2 text-right">{{ money(b.net) }}</td>
                                    <td class="px-4 py-2"><span :class="tone(b.status)">{{ t(`wo.bill_status.${b.status}`) }}</span><span v-if="b.pay_state" class="ml-1 text-xs" :class="tone(b.pay_state)">· {{ t(`wo.pay_state.${b.pay_state}`) }}</span></td>
                                    <td class="px-4 py-2 text-right"><Button as-child size="sm" variant="outline"><Link :href="url('bills.show', { bill: b.id })">{{ t('common.view') }}</Link></Button></td>
                                </tr>
                                <tr v-if="bills.length === 0"><td colspan="6" class="px-4 py-6 text-center text-muted-foreground">{{ t('wo.empty_b') }}</td></tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
            </template>

            <template v-if="vendorBills.length">
                <h2 class="text-lg font-medium">{{ t('wo.supplier_bills') }}</h2>
                <p class="text-sm text-muted-foreground">{{ t('wo.payables_hint') }}</p>
                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm"><tbody>
                            <tr v-for="v in vendorBills" :key="v.id" class="border-b last:border-0">
                                <td class="px-4 py-2">{{ t(`wo.bill_kind.${v.kind}`) }}</td><td class="px-4 py-2">{{ v.bill_no }}</td><td class="px-4 py-2 text-right">{{ money(v.amount) }}</td>
                                <td class="px-4 py-2" :class="v.state ? tone(v.state) : ''">{{ v.state ? t(`wo.pay_state.${v.state}`) : '' }}</td>
                            </tr>
                        </tbody></table>
                    </CardContent>
                </Card>
            </template>
        </div>
    </AppLayout>
</template>