<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { usePermission } from '@/composables/usePermission';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

type Tab = 'requisitions' | 'orders' | 'receipts' | 'issues' | 'stock';

const props = defineProps<{
    project: { id: number; code: string; name: string; status: string; open: boolean };
    tab: Tab;
    stock: { item_id: number; code: string | null; name: string; unit: string; qty: number; avg_cost: number; value: number; min_stock: number; low: boolean }[];
    consumption: { total: number; phases: { phase_id: number | null; name: string | null; value: number }[]; boq: { boq_item_id: number; code: string | null; description: string; amount: number; value: number }[] };
    requisitions: { id: number; req_no: string; status: string; order_state: string | null; phase: string | null; phase_bn: string | null; needed_by: string | null; purpose: string | null; lines: number; by: string | null; at: string }[];
    orders: { id: number; po_no: string; vendor: string | null; status: string; total: string; date: string | null; expected_on: string | null; receivable: boolean }[];
    receipts: { id: number; doc_no: string | null; date: string | null; po_no: string | null; vendor: string | null; challan_no: string | null; truck_no: string | null; quality: string; note: string | null; value: string | null; photo: boolean; by: string | null; bill_state: string | null }[];
    issues: { id: number; doc_no: string | null; date: string | null; phase: string | null; phase_bn: string | null; floor: string | null; issued_to: string | null; note: string | null; by: string | null; lines: { item: string | null; unit: string | null; qty: number; value: number }[] }[];
    can: { manage: boolean; decide: boolean; purchase: boolean };
}>();

const { t, locale } = useI18n();
const { can: allowed } = usePermission();
const tab = ref<Tab>(props.tab);
const tabs: Tab[] = ['requisitions', 'orders', 'receipts', 'issues', 'stock'];
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('mat.title'), href: '/construction/materials' },
    { title: props.project.name, href: '#' },
]);
const money = (v: number | string) => Number(v).toLocaleString(undefined, { maximumFractionDigits: 2 });
const qty = (v: number) => Number(v).toLocaleString(undefined, { maximumFractionDigits: 3 });
const phaseName = (en: string | null, bn: string | null) => (locale.value === 'bn' && bn ? bn : en) ?? t('mat.no_phase');
const tone = (s: string) => (['approved', 'received', 'paid'].includes(s) ? 'text-green-700' : ['rejected', 'cancelled', 'overdue'].includes(s) ? 'text-red-600' : ['submitted', 'pending', 'partial', 'open'].includes(s) ? 'text-amber-600' : 'text-muted-foreground');
const go = (name: Tab) => {
    tab.value = name;
    router.get(route('construction.projects.materials', props.project.id), { tab: name }, { preserveState: true, preserveScroll: true, replace: true, only: ['tab'] });
};
</script>

<template>
    <Head :title="`${t('mat.title')} - ${project.name}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ project.name }}</h1>
                    <p class="text-sm text-muted-foreground">{{ project.code }} · {{ t(`cons.status.${project.status}`) }}</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button v-if="allowed('construction.materials.add') && project.open" as-child><Link :href="route('construction.projects.materials.requisitions.create', project.id)">{{ t('mat.new_req') }}</Link></Button>
                    <Button v-if="allowed('construction.materials.issue')" as-child variant="outline"><Link :href="route('construction.projects.materials.issue', project.id)">{{ t('mat.new_issue') }}</Link></Button>
                    <Button v-if="allowed('construction.projects.view')" as-child variant="outline"><Link :href="route('construction.projects.show', project.id)">{{ t('cons.project') }}</Link></Button>
                </div>
            </div>

            <div class="flex flex-wrap gap-1 border-b">
                <button v-for="k in tabs" :key="k" type="button" class="-mb-px border-b-2 px-3 py-2 text-sm" :class="tab === k ? 'border-primary font-medium' : 'border-transparent text-muted-foreground hover:text-foreground'" @click="go(k)">{{ t(`mat.tab.${k}`) }}</button>
            </div>

            <Card v-if="tab === 'requisitions'">
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left"><tr>
                            <th class="px-4 py-2">{{ t('mat.req_no') }}</th><th class="px-4 py-2">{{ t('mat.phase') }}</th><th class="px-4 py-2">{{ t('mat.needed_by') }}</th>
                            <th class="px-4 py-2 text-right">{{ t('mat.lines') }}</th><th class="px-4 py-2">{{ t('common.status') }}</th><th class="px-4 py-2">{{ t('mat.requested_by') }}</th><th class="px-4 py-2"></th>
                        </tr></thead>
                        <tbody>
                            <tr v-for="r in requisitions" :key="r.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2"><div class="font-medium">{{ r.req_no }}</div><div class="text-xs text-muted-foreground">{{ r.purpose }}</div></td>
                                <td class="px-4 py-2">{{ phaseName(r.phase, r.phase_bn) }}</td>
                                <td class="px-4 py-2">{{ r.needed_by ?? '-' }}</td>
                                <td class="px-4 py-2 text-right">{{ r.lines }}</td>
                                <td class="px-4 py-2"><span :class="tone(r.status)">{{ t(`mat.status.${r.status}`) }}</span><div v-if="r.order_state" class="text-xs text-muted-foreground">{{ t(`mat.order_state.${r.order_state}`) }}</div></td>
                                <td class="px-4 py-2">{{ r.by }}<div class="text-xs text-muted-foreground">{{ r.at }}</div></td>
                                <td class="px-4 py-2 text-right"><Button as-child size="sm" variant="outline"><Link :href="route('construction.projects.materials.requisitions.show', [project.id, r.id])">{{ t('common.view') }}</Link></Button></td>
                            </tr>
                            <tr v-if="requisitions.length === 0"><td colspan="7" class="px-4 py-8 text-center text-muted-foreground">{{ t('mat.empty_req') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>

            <Card v-if="tab === 'orders'">
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left"><tr>
                            <th class="px-4 py-2">{{ t('mat.po_no') }}</th><th class="px-4 py-2">{{ t('mat.vendor') }}</th><th class="px-4 py-2">{{ t('mat.order_date') }}</th><th class="px-4 py-2">{{ t('mat.expected_on') }}</th>
                            <th class="px-4 py-2 text-right">{{ t('mat.total') }}</th><th class="px-4 py-2">{{ t('common.status') }}</th><th class="px-4 py-2"></th>
                        </tr></thead>
                        <tbody>
                            <tr v-for="o in orders" :key="o.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2 font-medium">{{ o.po_no }}</td><td class="px-4 py-2">{{ o.vendor }}</td><td class="px-4 py-2">{{ o.date }}</td><td class="px-4 py-2">{{ o.expected_on ?? '-' }}</td>
                                <td class="px-4 py-2 text-right">{{ money(o.total) }}</td>
                                <td class="px-4 py-2"><span :class="tone(o.status)">{{ t(`mat.po_status.${o.status}`) }}</span></td>
                                <td class="px-4 py-2 text-right"><Button v-if="o.receivable && allowed('construction.materials.receive')" as-child size="sm"><Link :href="route('construction.projects.materials.receive', [project.id, o.id])">{{ t('mat.receive') }}</Link></Button></td>
                            </tr>
                            <tr v-if="orders.length === 0"><td colspan="7" class="px-4 py-8 text-center text-muted-foreground">{{ t('mat.empty_orders') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>

            <Card v-if="tab === 'receipts'">
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left"><tr>
                            <th class="px-4 py-2">{{ t('mat.doc_no') }}</th><th class="px-4 py-2">{{ t('mat.date') }}</th><th class="px-4 py-2">{{ t('mat.po_no') }} / {{ t('mat.vendor') }}</th>
                            <th class="px-4 py-2">{{ t('mat.challan_no') }} / {{ t('mat.truck_no') }}</th><th class="px-4 py-2 text-right">{{ t('mat.value') }}</th><th class="px-4 py-2">{{ t('mat.quality') }}</th><th class="px-4 py-2">{{ t('mat.bill') }}</th><th class="px-4 py-2"></th>
                        </tr></thead>
                        <tbody>
                            <tr v-for="g in receipts" :key="g.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2 font-medium">{{ g.doc_no }}</td><td class="px-4 py-2">{{ g.date }}</td>
                                <td class="px-4 py-2">{{ g.po_no }}<div class="text-xs text-muted-foreground">{{ g.vendor }}</div></td>
                                <td class="px-4 py-2">{{ g.challan_no ?? '-' }}<div class="text-xs text-muted-foreground">{{ g.truck_no }}</div></td>
                                <td class="px-4 py-2 text-right">{{ money(g.value ?? 0) }}</td>
                                <td class="px-4 py-2"><span :class="g.quality === 'ok' ? 'text-green-700' : 'text-amber-600'">{{ g.quality === 'ok' ? t('mat.quality_ok') : t('mat.quality_issue').split(' (')[0] }}</span><div v-if="g.note" class="max-w-48 text-xs text-muted-foreground">{{ g.note }}</div></td>
                                <td class="px-4 py-2"><span v-if="g.bill_state" :class="tone(g.bill_state)">{{ t(`mat.bill_state.${g.bill_state}`) }}</span><span v-else class="text-muted-foreground">{{ t('mat.no_bill') }}</span></td>
                                <td class="px-4 py-2 text-right"><a v-if="g.photo" :href="route('construction.projects.materials.grn.photo', [project.id, g.id])" target="_blank" class="text-primary underline">{{ t('mat.view_photo') }}</a></td>
                            </tr>
                            <tr v-if="receipts.length === 0"><td colspan="8" class="px-4 py-8 text-center text-muted-foreground">{{ t('mat.empty_receipts') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>

            <div v-if="tab === 'issues'" class="flex flex-col gap-4">
                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left"><tr>
                                <th class="px-4 py-2">{{ t('mat.doc_no') }}</th><th class="px-4 py-2">{{ t('mat.date') }}</th><th class="px-4 py-2">{{ t('mat.phase') }} / {{ t('mat.floor') }}</th>
                                <th class="px-4 py-2">{{ t('mat.issued_to') }}</th><th class="px-4 py-2">{{ t('mat.lines') }}</th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="i in issues" :key="i.id" class="border-b align-top last:border-0">
                                    <td class="px-4 py-2 font-medium">{{ i.doc_no }}</td><td class="px-4 py-2">{{ i.date }}</td>
                                    <td class="px-4 py-2">{{ phaseName(i.phase, i.phase_bn) }}<div class="text-xs text-muted-foreground">{{ i.floor }}</div></td>
                                    <td class="px-4 py-2">{{ i.issued_to ?? '-' }}<div class="text-xs text-muted-foreground">{{ i.by }}</div></td>
                                    <td class="px-4 py-2"><div v-for="(l, n) in i.lines" :key="n">{{ l.item }} - {{ qty(l.qty) }} {{ l.unit }} <span class="text-xs text-muted-foreground">({{ money(l.value) }})</span></div></td>
                                </tr>
                                <tr v-if="issues.length === 0"><td colspan="5" class="px-4 py-8 text-center text-muted-foreground">{{ t('mat.empty_issues') }}</td></tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
                <div class="grid gap-4 md:grid-cols-2">
                    <Card><CardContent class="pt-6">
                        <h2 class="mb-2 font-medium">{{ t('mat.by_phase') }}</h2>
                        <div v-for="p in consumption.phases" :key="String(p.phase_id)" class="flex justify-between border-b py-1 text-sm last:border-0"><span>{{ p.name ?? t('mat.no_phase') }}</span><span>{{ money(p.value) }}</span></div>
                        <p v-if="consumption.phases.length === 0" class="text-sm text-muted-foreground">{{ t('mat.none_yet') }}</p>
                        <div v-else class="mt-2 flex justify-between text-sm font-medium"><span>{{ t('mat.used_value') }}</span><span>{{ money(consumption.total) }}</span></div>
                    </CardContent></Card>
                    <Card><CardContent class="pt-6">
                        <h2 class="mb-2 font-medium">{{ t('mat.by_boq') }}</h2>
                        <div v-for="b in consumption.boq" :key="b.boq_item_id" class="flex justify-between gap-2 border-b py-1 text-sm last:border-0"><span>{{ b.code ? b.code + ' ' : '' }}{{ b.description }}</span><span class="whitespace-nowrap">{{ money(b.value) }} / {{ money(b.amount) }}</span></div>
                        <p v-if="consumption.boq.length === 0" class="text-sm text-muted-foreground">{{ t('mat.none_yet') }}</p>
                    </CardContent></Card>
                </div>
            </div>

            <Card v-if="tab === 'stock'">
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left"><tr>
                            <th class="px-4 py-2">{{ t('mat.item') }}</th><th class="px-4 py-2 text-right">{{ t('mat.stock_qty') }}</th><th class="px-4 py-2 text-right">{{ t('mat.min_stock') }}</th>
                            <th class="px-4 py-2 text-right">{{ t('mat.avg_cost') }}</th><th class="px-4 py-2 text-right">{{ t('mat.value') }}</th>
                        </tr></thead>
                        <tbody>
                            <tr v-for="s in stock" :key="s.item_id" class="border-b last:border-0" :class="s.low ? 'bg-red-50 dark:bg-red-950/20' : ''">
                                <td class="px-4 py-2"><div class="font-medium">{{ s.name }}</div><div class="text-xs text-muted-foreground">{{ s.code }}</div></td>
                                <td class="px-4 py-2 text-right" :class="s.low ? 'font-medium text-red-600' : ''">{{ qty(s.qty) }} {{ s.unit }}<span v-if="s.low" class="ml-1 text-xs">({{ t('mat.low') }})</span></td>
                                <td class="px-4 py-2 text-right">{{ s.min_stock ? qty(s.min_stock) : '-' }}</td>
                                <td class="px-4 py-2 text-right">{{ money(s.avg_cost) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(s.value) }}</td>
                            </tr>
                            <tr v-if="stock.length === 0"><td colspan="5" class="px-4 py-8 text-center text-muted-foreground">{{ t('mat.no_stock') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>