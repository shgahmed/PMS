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
    requisition: {
        id: number; req_no: string; status: string; order_state: string | null; phase: string | null; phase_bn: string | null; needed_by: string | null; purpose: string | null;
        by: string | null; decided_by: string | null; decided_at: string | null; decision_note: string | null; editable: boolean; has_orders: boolean;
    };
    lines: { id: number; item: string; code: string | null; unit: string; qty: number; note: string | null; boq: string | null; ordered: number }[];
    quotations: {
        id: number; vendor: string; vendor_id: number; quoted_on: string; valid_until: string | null; delivery_days: number | null; terms: string | null; selected: boolean;
        total: number; priced: number; lines_count: number; prices: Record<number, number>; ordered: boolean;
    }[];
    cheapest: number | null;
    orders: { id: number; po_no: string; vendor: string; status: string; total: string; receivable: boolean }[];
    vendors: { id: number; name: string }[];
    today: string;
    can: { manage: boolean; decide: boolean; purchase: boolean };
}>();

const { t, locale } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('mat.title'), href: '/construction/materials' },
    { title: props.project.name, href: route('construction.projects.materials', props.project.id) },
    { title: props.requisition.req_no, href: '#' },
]);
const money = (v: number | string) => Number(v).toLocaleString(undefined, { maximumFractionDigits: 2 });
const qty = (v: number) => Number(v).toLocaleString(undefined, { maximumFractionDigits: 3 });
const tone = (s: string) => (['approved', 'received'].includes(s) ? 'text-green-700' : ['rejected', 'cancelled'].includes(s) ? 'text-red-600' : ['submitted', 'pending', 'partial'].includes(s) ? 'text-amber-600' : 'text-muted-foreground');
const phase = computed(() => (locale.value === 'bn' && props.requisition.phase_bn ? props.requisition.phase_bn : props.requisition.phase) ?? t('mat.no_phase'));
const base = (name: string, extra: Record<string, number> = {}) => route(`construction.projects.materials.${name}`, { project: props.project.id, requisition: props.requisition.id, ...extra });
const post = (url: string, data: Record<string, unknown> = {}, ask?: string) => (!ask || confirm(ask)) && router.post(url, data as never, { preserveScroll: true });

const rejecting = ref(false);
const note = ref('');
const decide = (decision: 'approve' | 'reject') => router.post(base('requisitions.decide'), { decision, note: note.value }, { preserveScroll: true, onSuccess: () => (rejecting.value = false) });

const adding = ref(false);
const quote = useForm({
    vendor_id: '',
    quoted_on: props.today,
    valid_until: '',
    delivery_days: '' as string | number,
    terms: '',
    prices: props.lines.map((l) => ({ requisition_line_id: l.id, unit_price: '' as string | number })),
});
const saveQuote = () => quote.post(base('quotations.store'), { preserveScroll: true, onSuccess: () => { adding.value = false; quote.reset(); } });
const removeQuote = (id: number) => confirm(t('common.confirm_delete')) && router.delete(base('quotations.destroy', { quotation: id }), { preserveScroll: true });
</script>

<template>
    <Head :title="`${requisition.req_no} - ${project.name}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ requisition.req_no }}<span class="ml-3 text-base" :class="tone(requisition.status)">{{ t(`mat.status.${requisition.status}`) }}</span></h1>
                    <p class="text-sm text-muted-foreground">{{ project.name }} · {{ phase }}<span v-if="requisition.needed_by"> · {{ t('mat.needed_by') }} {{ requisition.needed_by }}</span><span v-if="requisition.order_state"> · {{ t(`mat.order_state.${requisition.order_state}`) }}</span></p>
                    <p v-if="requisition.purpose" class="text-sm">{{ requisition.purpose }}</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button v-if="canPermission('construction.materials.edit') && requisition.editable" as-child variant="outline"><Link :href="route('construction.projects.materials.requisitions.edit', [project.id, requisition.id])">{{ t('common.edit') }}</Link></Button>
                    <Button v-if="canPermission('construction.materials.submit') && requisition.editable" @click="post(base('requisitions.submit'))">{{ t('mat.send') }}</Button>
                    <Button v-if="can.decide && canPermission('construction.materials.decide') && requisition.status === 'submitted'" @click="decide('approve')">{{ t('mat.approve') }}</Button>
                    <Button v-if="can.decide && canPermission('construction.materials.decide') && requisition.status === 'submitted'" variant="outline" @click="rejecting = !rejecting">{{ t('mat.reject') }}</Button>
                    <Button v-if="can.decide && canPermission('construction.materials.close') && requisition.status === 'approved'" variant="outline" @click="post(base('requisitions.close'), {}, t('mat.confirm_close'))">{{ t('mat.close_req') }}</Button>
                    <Button v-if="canPermission('construction.materials.cancel') && !requisition.has_orders && ['draft', 'submitted', 'rejected', 'approved'].includes(requisition.status)" variant="outline" @click="post(base('requisitions.cancel'), {}, t('mat.confirm_cancel'))">{{ t('mat.cancel_req') }}</Button>
                </div>
            </div>

            <Card v-if="rejecting">
                <CardContent class="flex flex-wrap items-end gap-2 pt-6">
                    <FormField :label="t('mat.reject_reason')" for="rej" class="min-w-64 flex-1"><Input id="rej" v-model="note" maxlength="250" /></FormField>
                    <Button :disabled="!note.trim()" @click="decide('reject')">{{ t('mat.reject') }}</Button>
                </CardContent>
            </Card>
            <p v-if="requisition.decided_by" class="text-sm text-muted-foreground">{{ t('mat.decided_by') }}: {{ requisition.decided_by }} · {{ requisition.decided_at }}<span v-if="requisition.decision_note"> - {{ requisition.decision_note }}</span></p>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left"><tr>
                            <th class="px-4 py-2">{{ t('mat.item') }}</th><th class="px-4 py-2 text-right">{{ t('mat.qty') }}</th><th class="px-4 py-2 text-right">{{ t('mat.ordered') }}</th><th class="px-4 py-2 text-right">{{ t('mat.left') }}</th><th class="px-4 py-2">{{ t('mat.boq') }}</th><th class="px-4 py-2">{{ t('mat.note') }}</th>
                        </tr></thead>
                        <tbody>
                            <tr v-for="l in lines" :key="l.id" class="border-b last:border-0">
                                <td class="px-4 py-2"><div class="font-medium">{{ l.item }}</div><div class="text-xs text-muted-foreground">{{ l.code }}</div></td>
                                <td class="px-4 py-2 text-right">{{ qty(l.qty) }} {{ l.unit }}</td>
                                <td class="px-4 py-2 text-right">{{ qty(l.ordered) }}</td>
                                <td class="px-4 py-2 text-right" :class="l.qty - l.ordered > 0.0005 ? 'font-medium' : 'text-muted-foreground'">{{ qty(Math.max(0, l.qty - l.ordered)) }}</td>
                                <td class="px-4 py-2">{{ l.boq ?? '-' }}</td><td class="px-4 py-2">{{ l.note }}</td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>

            <template v-if="requisition.status === 'approved' || quotations.length || orders.length">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div><h2 class="text-lg font-medium">{{ t('mat.quotes') }}</h2><p class="text-sm text-muted-foreground">{{ t('mat.quotes_hint') }}</p></div>
                    <Button v-if="canPermission('construction.materials.add_quote') && requisition.status === 'approved'" variant="outline" @click="adding = !adding">{{ t('mat.add_quote') }}</Button>
                </div>

                <Card v-if="adding">
                    <CardContent class="flex flex-col gap-4 pt-6">
                        <div class="grid gap-4 md:grid-cols-4">
                            <FormField :label="t('mat.vendor')" for="q_vendor" :error="quote.errors.vendor_id">
                                <FormSelect id="q_vendor" v-model="quote.vendor_id" :placeholder="t('common.select')"><option v-for="v in vendors" :key="v.id" :value="String(v.id)">{{ v.name }}</option></FormSelect>
                            </FormField>
                            <FormField :label="t('mat.quoted_on')" for="q_on" :error="quote.errors.quoted_on"><Input id="q_on" type="date" v-model="quote.quoted_on" /></FormField>
                            <FormField :label="t('mat.valid_until')" for="q_valid" :error="quote.errors.valid_until"><Input id="q_valid" type="date" v-model="quote.valid_until" /></FormField>
                            <FormField :label="t('mat.delivery_days')" for="q_days" :error="quote.errors.delivery_days"><Input id="q_days" type="number" min="0" max="365" v-model="quote.delivery_days" /></FormField>
                        </div>
                        <div class="grid gap-3 md:grid-cols-3">
                            <FormField v-for="(p, i) in quote.prices" :key="p.requisition_line_id" :label="`${lines[i].item} (${qty(lines[i].qty)} ${lines[i].unit})`" :for="`q_p_${i}`">
                                <Input :id="`q_p_${i}`" type="number" min="0" step="0.0001" v-model="p.unit_price" :placeholder="t('mat.price')" />
                            </FormField>
                        </div>
                        <p class="text-xs text-muted-foreground">{{ t('mat.price_hint') }}</p>
                        <p v-if="quote.errors.prices" class="text-sm text-red-600">{{ quote.errors.prices }}</p>
                        <FormField :label="t('mat.terms')" for="q_terms" :error="quote.errors.terms"><Input id="q_terms" v-model="quote.terms" maxlength="250" /></FormField>
                        <div class="flex gap-2"><Button :disabled="quote.processing" @click="saveQuote">{{ t('common.save') }}</Button><Button variant="outline" @click="adding = false">{{ t('common.cancel') }}</Button></div>
                    </CardContent>
                </Card>

                <Card v-if="quotations.length">
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left"><tr>
                                <th class="px-4 py-2">{{ t('mat.vendor') }}</th>
                                <th v-for="l in lines" :key="l.id" class="px-4 py-2 text-right">{{ l.item }}</th>
                                <th class="px-4 py-2 text-right">{{ t('mat.total') }}</th><th class="px-4 py-2"></th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="q in quotations" :key="q.id" class="border-b align-top last:border-0" :class="q.selected ? 'bg-green-50 dark:bg-green-950/20' : ''">
                                    <td class="px-4 py-2">
                                        <div class="font-medium">{{ q.vendor }}</div>
                                        <div class="text-xs text-muted-foreground">{{ q.quoted_on }}<span v-if="q.delivery_days !== null"> · {{ q.delivery_days }} {{ t('mat.delivery_days') }}</span></div>
                                        <div v-if="q.terms" class="text-xs text-muted-foreground">{{ q.terms }}</div>
                                        <div v-if="q.priced < q.lines_count" class="text-xs text-amber-600">{{ t('mat.covers', { n: q.priced, m: q.lines_count }) }}</div>
                                    </td>
                                    <td v-for="l in lines" :key="l.id" class="px-4 py-2 text-right">{{ q.prices[l.id] !== undefined ? money(q.prices[l.id]) : '-' }}</td>
                                    <td class="px-4 py-2 text-right font-medium">{{ money(q.total) }}<div v-if="q.id === cheapest" class="text-xs text-green-700">{{ t('mat.cheapest') }}</div></td>
                                    <td class="px-4 py-2 text-right">
                                        <div class="flex flex-wrap justify-end gap-1">
                                            <Button v-if="canPermission('construction.materials.choose_quote') && !q.selected && requisition.status === 'approved'" size="sm" variant="outline" @click="post(base('quotations.select', { quotation: q.id }))">{{ t('mat.choose') }}</Button>
                                            <span v-else-if="q.selected" class="px-2 py-1 text-xs text-green-700">{{ t('mat.chosen') }}</span>
                                            <Button v-if="canPermission('construction.materials.make_order') && requisition.status === 'approved' && q.total > 0" size="sm" @click="post(base('quotations.order', { quotation: q.id }), {}, t('mat.confirm_order'))">{{ t('mat.make_order') }}</Button>
                                            <Button v-if="canPermission('construction.materials.remove_quote') && !q.ordered" size="sm" variant="outline" @click="removeQuote(q.id)">{{ t('mat.remove_quote') }}</Button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
                <p v-else class="text-sm text-muted-foreground">{{ t('mat.no_quotes') }}</p>

                <template v-if="orders.length">
                    <h2 class="text-lg font-medium">{{ t('mat.orders_of_req') }}</h2>
                    <Card>
                        <CardContent class="overflow-x-auto p-0">
                            <table class="w-full text-sm">
                                <tbody>
                                    <tr v-for="o in orders" :key="o.id" class="border-b last:border-0">
                                        <td class="px-4 py-2 font-medium">{{ o.po_no }}</td><td class="px-4 py-2">{{ o.vendor }}</td>
                                        <td class="px-4 py-2 text-right">{{ money(o.total) }}</td>
                                        <td class="px-4 py-2" :class="tone(o.status)">{{ t(`mat.po_status.${o.status}`) }}</td>
                                        <td class="px-4 py-2 text-right"><Button v-if="o.receivable && canPermission('construction.materials.receive')" as-child size="sm"><Link :href="route('construction.projects.materials.receive', [project.id, o.id])">{{ t('mat.receive') }}</Link></Button></td>
                                    </tr>
                                </tbody>
                            </table>
                        </CardContent>
                    </Card>
                </template>
            </template>
        </div>
    </AppLayout>
</template>