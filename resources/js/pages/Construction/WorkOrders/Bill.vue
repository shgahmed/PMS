<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can: canPermission } = usePermission();
import FormField from '@/components/FormField.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    project: { id: number; code: string; name: string };
    workOrder: { id: number; wo_no: string; title: string; advance_percent: number; retention_percent: number; tax_percent: number };
    bill: {
        id: number; bill_no: string; seq: number; status: string; bill_date: string; gross_to_date: string; previous_gross: string; gross_this: string; advance_recovery: string; retention: string; tax: string;
        material_deduction: string; other_deduction: string; other_note: string | null; net: string; notes: string | null; by: string | null; decided_by: string | null; decided_at: string | null;
        decision_note: string | null; vendor_bill_id: number | null;
    };
    lines: { id: number; item: string | null; unit: string | null; cum_qty: number; prev_qty: number; this_qty: number; rate: number; amount: string }[];
    materialAvailable: number;
    can: { manage: boolean; approve_bill: boolean };
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('wo.title'), href: route('construction.workorders.index', { project: props.project.id }) },
    { title: props.workOrder.wo_no, href: route('construction.projects.workorders.show', [props.project.id, props.workOrder.id]) },
    { title: props.bill.bill_no, href: '#' },
]);
const money = (v: number | string | null) => Number(v ?? 0).toLocaleString(undefined, { maximumFractionDigits: 2 });
const qty = (v: number) => Number(v).toLocaleString(undefined, { maximumFractionDigits: 3 });
const tone = (s: string) => (s === 'approved' ? 'text-green-700' : ['rejected', 'cancelled'].includes(s) ? 'text-red-600' : ['submitted', 'draft'].includes(s) ? 'text-amber-600' : 'text-muted-foreground');
const url = (name: string) => route(`construction.projects.workorders.bills.${name}`, { project: props.project.id, workOrder: props.workOrder.id, bill: props.bill.id });
const editable = computed(() => props.bill.status === 'draft' && canPermission('construction.workorders.edit_bill'));

const form = useForm({
    bill_date: props.bill.bill_date,
    material_deduction: props.bill.material_deduction,
    other_deduction: props.bill.other_deduction,
    other_note: props.bill.other_note ?? '',
    notes: props.bill.notes ?? '',
});
const save = () => form.put(url('update'), { preserveScroll: true });
const post = (name: string, data: Record<string, unknown> = {}, ask?: string) => (!ask || confirm(ask)) && router.post(url(name), data as never, { preserveScroll: true });

const rejecting = ref(false);
const note = ref('');
const decide = (decision: 'approve' | 'reject') => router.post(url('decide'), { decision, note: note.value }, { preserveScroll: true, onSuccess: () => (rejecting.value = false) });
</script>

<template>
    <Head :title="`${bill.bill_no} - ${workOrder.wo_no}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('wo.bill_title') }} {{ bill.bill_no }}<span class="ml-3 text-base" :class="tone(bill.status)">{{ t(`wo.bill_status.${bill.status}`) }}</span></h1>
                    <p class="text-sm text-muted-foreground">RA {{ bill.seq }} · {{ workOrder.wo_no }} · {{ workOrder.title }} · {{ project.name }}</p>
                    <p v-if="bill.decided_by" class="text-sm text-muted-foreground">{{ t('wo.decided_by') }}: {{ bill.decided_by }} · {{ bill.decided_at }}<span v-if="bill.decision_note"> - {{ bill.decision_note }}</span></p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button v-if="canPermission('construction.workorders.submit_bill') && bill.status === 'draft'" @click="post('submit')">{{ t('wo.submit_bill') }}</Button>
                    <Button v-if="can.approve_bill && canPermission('construction.workorders.decide_bill') && bill.status === 'submitted'" @click="decide('approve')">{{ t('wo.approve') }}</Button>
                    <Button v-if="can.approve_bill && canPermission('construction.workorders.decide_bill') && bill.status === 'submitted'" variant="outline" @click="rejecting = !rejecting">{{ t('wo.reject') }}</Button>
                    <Button v-if="canPermission('construction.workorders.cancel_bill') && ['draft', 'submitted'].includes(bill.status)" variant="outline" @click="post('cancel', {}, t('wo.confirm_cancel_bill'))">{{ t('wo.cancel_bill') }}</Button>
                    <Button as-child variant="outline"><Link :href="route('construction.projects.workorders.show', [project.id, workOrder.id])">{{ t('wo.back') }}</Link></Button>
                </div>
            </div>

            <Card v-if="rejecting">
                <CardContent class="flex flex-wrap items-end gap-2 pt-6">
                    <FormField :label="t('wo.reject_reason')" for="br" class="min-w-64 flex-1"><Input id="br" v-model="note" maxlength="250" /></FormField>
                    <Button :disabled="!note.trim()" @click="decide('reject')">{{ t('wo.reject') }}</Button>
                </CardContent>
            </Card>
            <p v-if="bill.status === 'submitted'" class="text-sm text-muted-foreground">{{ t('wo.bill_approval_path_note') }}</p>
            <p v-if="bill.status === 'approved'" class="text-sm text-muted-foreground">{{ t('wo.payables_hint') }}</p>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left"><tr>
                            <th class="px-4 py-2">{{ t('wo.description') }}</th><th class="px-4 py-2 text-right">{{ t('wo.cum') }}</th><th class="px-4 py-2 text-right">{{ t('wo.prev') }}</th>
                            <th class="px-4 py-2 text-right">{{ t('wo.this') }}</th><th class="px-4 py-2 text-right">{{ t('wo.rate') }}</th><th class="px-4 py-2 text-right">{{ t('wo.amount') }}</th>
                        </tr></thead>
                        <tbody>
                            <tr v-for="l in lines" :key="l.id" class="border-b last:border-0">
                                <td class="px-4 py-2">{{ l.item }}</td><td class="px-4 py-2 text-right">{{ qty(l.cum_qty) }} {{ l.unit }}</td><td class="px-4 py-2 text-right">{{ qty(l.prev_qty) }}</td>
                                <td class="px-4 py-2 text-right font-medium">{{ qty(l.this_qty) }}</td><td class="px-4 py-2 text-right">{{ money(l.rate) }}</td><td class="px-4 py-2 text-right">{{ money(l.amount) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>

            <div class="grid gap-4 md:grid-cols-2">
                <Card>
                    <CardContent class="flex flex-col gap-1 pt-6 text-sm">
                        <div class="flex justify-between text-muted-foreground"><span>{{ t('wo.gross_to_date') }}</span><span>{{ money(bill.gross_to_date) }}</span></div>
                        <div class="flex justify-between text-muted-foreground"><span>{{ t('wo.previous') }}</span><span>{{ money(bill.previous_gross) }}</span></div>
                        <div class="flex justify-between border-t pt-1 font-medium"><span>{{ t('wo.gross_this') }}</span><span>{{ money(bill.gross_this) }}</span></div>
                        <div class="flex justify-between"><span>{{ t('wo.adv_recovery') }} <span class="text-xs text-muted-foreground">({{ workOrder.advance_percent }}%)</span></span><span>{{ money(bill.advance_recovery) }}</span></div>
                        <div class="flex justify-between"><span>{{ t('wo.ret') }} <span class="text-xs text-muted-foreground">({{ workOrder.retention_percent }}%)</span></span><span>{{ money(bill.retention) }}</span></div>
                        <div class="flex justify-between"><span>{{ t('wo.tax_less') }} <span class="text-xs text-muted-foreground">({{ workOrder.tax_percent }}%)</span></span><span>{{ money(bill.tax) }}</span></div>
                        <div class="flex justify-between"><span>{{ t('wo.mat_less') }}</span><span>{{ money(bill.material_deduction) }}</span></div>
                        <div class="flex justify-between"><span>{{ t('wo.other_less') }}<span v-if="bill.other_note" class="text-xs text-muted-foreground"> ({{ bill.other_note }})</span></span><span>{{ money(bill.other_deduction) }}</span></div>
                        <div class="mt-1 flex justify-between border-t pt-1 text-base font-semibold"><span>{{ t('wo.net_pay') }}</span><span>{{ money(bill.net) }}</span></div>
                    </CardContent>
                </Card>

                <Card v-if="editable">
                    <CardContent class="grid gap-4 pt-6">
                        <FormField :label="t('wo.bill_date')" for="b_date" :error="form.errors.bill_date"><Input id="b_date" type="date" v-model="form.bill_date" /></FormField>
                        <FormField :label="`${t('wo.mat_less')} (${t('wo.available')}: ${money(materialAvailable)})`" for="b_mat" :error="form.errors.material_deduction"><Input id="b_mat" type="number" min="0" step="0.01" v-model="form.material_deduction" /></FormField>
                        <FormField :label="t('wo.other_less')" for="b_other" :error="form.errors.other_deduction"><Input id="b_other" type="number" min="0" step="0.01" v-model="form.other_deduction" /></FormField>
                        <FormField :label="t('wo.other_note')" for="b_on" :error="form.errors.other_note"><Input id="b_on" v-model="form.other_note" maxlength="250" /></FormField>
                        <FormField :label="t('wo.bill_notes')" for="b_notes" :error="form.errors.notes"><Input id="b_notes" v-model="form.notes" maxlength="2000" /></FormField>
                        <div><Button v-if="canPermission('construction.workorders.edit_bill')" :disabled="form.processing" @click="save">{{ t('wo.save') }}</Button></div>
                    </CardContent>
                </Card>
                <Card v-else-if="bill.notes"><CardContent class="pt-6 text-sm">{{ bill.notes }}</CardContent></Card>
            </div>
        </div>
    </AppLayout>
</template>