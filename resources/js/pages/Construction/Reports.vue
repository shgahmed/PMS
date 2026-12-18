<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

type Tab = 'progress' | 'budget' | 'material' | 'contractor' | 'labour';

const props = defineProps<{
    project: { id: number; code: string; name: string; status: string };
    tab: Tab;
    budget?: { lines: { name: string; budget: number; committed: number; actual: number; remaining: number; percent: number; state: string }[]; total: Record<string, number>; contingency: Record<string, number>; boq_total: number };
    material?: { stock: { name: string; qty: number; unit: string; value: number; low: boolean }[]; stock_value: number; low: { name: string; qty: number; min_stock: number }[]; consumption: { total: number; phases: { name: string | null; value: number }[]; boq: { description: string; value: number; amount: number }[] }; open_orders: { po_no: string; vendor: string; status: string; total: string }[] };
    contractor?: { vendor: string; orders: number; total: number; billed: number; paid: number; unpaid: number; retention_held: number; committed: number }[];
    labour?: { from: string; to: string; paid: number; owed: number; by_skill: { skill: string; amount: number }[]; payments: { pay_no: string; from: string; to: string; paid_on: string; total: string; method: string }[]; snapshot: Record<string, number> };
    progress?: { project: { progress: number; planned: number | null }; phases: { name: string; name_bn: string | null; weight: number; progress: number; planned_start: string | null; planned_end: string | null; tasks: number }[]; floors: { floor: string; boq: number; used: number; percent: number }[] };
}>();

const { t, locale } = useI18n();
const tabs: Tab[] = ['progress', 'budget', 'material', 'contractor', 'labour'];
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('cdash.title'), href: '/construction' },
    { title: props.project.name, href: route('construction.projects.show', props.project.id) },
    { title: t('cdash.reports'), href: '#' },
]);
const money = (v: number | string) => Number(v).toLocaleString(undefined, { maximumFractionDigits: 0 });
const bar = (s: string) => ({ ok: 'bg-primary', warn: 'bg-amber-500', over: 'bg-red-500' })[s] ?? 'bg-primary';
const go = (tab: Tab) => router.get(route('construction.projects.reports', props.project.id), { tab }, { preserveState: true, replace: true });
const from = ref(props.labour?.from ?? '');
const to = ref(props.labour?.to ?? '');
const filterLabour = () => router.get(route('construction.projects.reports', props.project.id), { tab: 'labour', from: from.value, to: to.value }, { preserveState: true });
const heat = (p: number) => (p >= 80 ? 'bg-green-500' : p >= 40 ? 'bg-amber-400' : p > 0 ? 'bg-orange-400' : 'bg-muted');
</script>

<template>
    <Head :title="`${t('cdash.reports')} - ${project.name}`" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div>
                <h1 class="text-2xl font-semibold">{{ t('cdash.reports') }}<span class="ml-2 text-base font-normal text-muted-foreground">{{ project.name }}</span></h1>
                <p class="text-sm text-muted-foreground">{{ project.code }} · {{ t(`cons.status.${project.status}`) }}</p>
            </div>
            <div class="flex flex-wrap gap-1 border-b">
                <button v-for="k in tabs" :key="k" type="button" class="-mb-px border-b-2 px-3 py-2 text-sm" :class="tab === k ? 'border-primary font-medium' : 'border-transparent text-muted-foreground'" @click="go(k)">{{ t(`cdash.tabs.${k}`) }}</button>
            </div>

            <template v-if="tab === 'progress' && progress">
                <div class="text-sm">{{ t('cdash.progress') }}: <span class="font-medium">{{ progress.project.progress }}%</span>
                    <span v-if="progress.project.planned !== null" class="text-muted-foreground"> · {{ t('cdash.planned') }} {{ progress.project.planned }}%</span>
                </div>
                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left"><tr>
                                <th class="px-4 py-2">{{ t('cdash.phases') }}</th><th class="px-4 py-2 text-right">{{ t('cdash.weight') }}</th>
                                <th class="min-w-36 px-4 py-2">{{ t('cdash.progress') }}</th><th class="px-4 py-2">{{ t('cons.period') }}</th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="p in progress.phases" :key="p.name" class="border-b last:border-0">
                                    <td class="px-4 py-2">{{ locale === 'bn' && p.name_bn ? p.name_bn : p.name }} <span class="text-xs text-muted-foreground">({{ p.tasks }})</span></td>
                                    <td class="px-4 py-2 text-right">{{ p.weight }}</td>
                                    <td class="px-4 py-2"><div class="h-2 overflow-hidden rounded-full bg-muted"><div class="h-full rounded-full bg-primary" :style="{ width: Math.min(100, p.progress) + '%' }"></div></div><div class="text-xs text-muted-foreground">{{ p.progress }}%</div></td>
                                    <td class="px-4 py-2 text-xs text-muted-foreground">{{ p.planned_start ?? '?' }} → {{ p.planned_end ?? '?' }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
                <div v-if="progress.floors.length">
                    <h2 class="mb-2 font-medium">{{ t('cdash.floors') }}</h2>
                    <div class="grid gap-2 sm:grid-cols-3 lg:grid-cols-4">
                        <div v-for="f in progress.floors" :key="f.floor" class="rounded-md border p-3 text-sm">
                            <div class="font-medium">{{ f.floor }}</div>
                            <div class="mt-2 h-3 overflow-hidden rounded-full bg-muted"><div class="h-full rounded-full" :class="heat(f.percent)" :style="{ width: Math.min(100, f.percent) + '%' }"></div></div>
                            <div class="mt-1 text-xs text-muted-foreground">{{ money(f.used) }} / {{ money(f.boq) }} ({{ f.percent }}%)</div>
                        </div>
                    </div>
                </div>
            </template>

            <template v-if="tab === 'budget' && budget">
                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left"><tr>
                                <th class="px-4 py-2">{{ t('budgetc.title') }}</th><th class="px-4 py-2 text-right">{{ t('budgetc.budget') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('budgetc.committed') }}</th><th class="px-4 py-2 text-right">{{ t('budgetc.actual') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('budgetc.remaining') }}</th><th class="min-w-28 px-4 py-2">%</th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="l in budget.lines" :key="l.name" class="border-b last:border-0">
                                    <td class="px-4 py-2">{{ l.name }}</td><td class="px-4 py-2 text-right">{{ money(l.budget) }}</td>
                                    <td class="px-4 py-2 text-right">{{ money(l.committed) }}</td><td class="px-4 py-2 text-right">{{ money(l.actual) }}</td>
                                    <td class="px-4 py-2 text-right" :class="l.remaining < 0 ? 'text-red-600' : ''">{{ money(l.remaining) }}</td>
                                    <td class="px-4 py-2"><div class="h-2 overflow-hidden rounded-full bg-muted"><div class="h-full rounded-full" :class="bar(l.state)" :style="{ width: Math.min(100, l.percent) + '%' }"></div></div></td>
                                </tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
                <Button as-child variant="outline" size="sm"><Link :href="route('construction.projects.budget', project.id)">{{ t('budgetc.title') }}</Link></Button>
            </template>

            <template v-if="tab === 'material' && material">
                <div class="grid gap-3 sm:grid-cols-3">
                    <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">{{ t('cdash.stock_value') }}</div><div class="text-xl font-semibold">{{ money(material.stock_value) }}</div></CardContent></Card>
                    <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">{{ t('cdash.low_stock') }}</div><div class="text-xl font-semibold" :class="material.low.length ? 'text-red-600' : ''">{{ material.low.length }}</div></CardContent></Card>
                    <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">{{ t('mat.used_value') }}</div><div class="text-xl font-semibold">{{ money(material.consumption.total) }}</div></CardContent></Card>
                </div>
                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left"><tr>
                                <th class="px-4 py-2">{{ t('mat.item') }}</th><th class="px-4 py-2 text-right">{{ t('mat.stock_qty') }}</th><th class="px-4 py-2 text-right">{{ t('mat.value') }}</th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="s in material.stock" :key="s.name" class="border-b last:border-0" :class="s.low ? 'bg-red-50' : ''">
                                    <td class="px-4 py-2">{{ s.name }}</td><td class="px-4 py-2 text-right">{{ s.qty }} {{ s.unit }}</td><td class="px-4 py-2 text-right">{{ money(s.value) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
            </template>

            <template v-if="tab === 'contractor' && contractor">
                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left"><tr>
                                <th class="px-4 py-2">{{ t('wo.contractor') }}</th><th class="px-4 py-2 text-right">{{ t('wo.ledger_orders') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('wo.total') }}</th><th class="px-4 py-2 text-right">{{ t('wo.billed_value') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('wo.paid') }}</th><th class="px-4 py-2 text-right">{{ t('wo.unpaid') }}</th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="r in contractor" :key="r.vendor" class="border-b last:border-0">
                                    <td class="px-4 py-2 font-medium">{{ r.vendor }}</td><td class="px-4 py-2 text-right">{{ r.orders }}</td>
                                    <td class="px-4 py-2 text-right">{{ money(r.total) }}</td><td class="px-4 py-2 text-right">{{ money(r.billed) }}</td>
                                    <td class="px-4 py-2 text-right">{{ money(r.paid) }}</td><td class="px-4 py-2 text-right">{{ money(r.unpaid) }}</td>
                                </tr>
                                <tr v-if="contractor.length === 0"><td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ t('wo.empty') }}</td></tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
            </template>

            <template v-if="tab === 'labour' && labour">
                <div class="flex flex-wrap items-end gap-2">
                    <Input type="date" v-model="from" class="w-40" /><Input type="date" v-model="to" class="w-40" />
                    <button type="button" class="rounded-md border px-3 py-1.5 text-sm" @click="filterLabour">{{ t('common.view') }}</button>
                </div>
                <div class="grid gap-3 sm:grid-cols-3">
                    <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">{{ t('cdash.paid') }}</div><div class="text-xl font-semibold">{{ money(labour.paid) }}</div></CardContent></Card>
                    <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">{{ t('cdash.owed') }}</div><div class="text-xl font-semibold">{{ money(labour.owed) }}</div></CardContent></Card>
                    <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">{{ t('lab.workers') }}</div><div class="text-xl font-semibold">{{ labour.snapshot.workers }}</div></CardContent></Card>
                </div>
                <Card>
                    <CardContent class="pt-6">
                        <h2 class="mb-2 font-medium">{{ t('cdash.by_skill') }}</h2>
                        <div v-for="s in labour.by_skill" :key="s.skill" class="flex justify-between border-b py-1 text-sm last:border-0">
                            <span>{{ t(`lab.skills.${s.skill}`) }}</span><span>{{ money(s.amount) }}</span>
                        </div>
                        <p v-if="labour.by_skill.length === 0" class="text-sm text-muted-foreground">{{ t('common.no_data') }}</p>
                    </CardContent>
                </Card>
            </template>
        </div>
    </AppLayout>
</template>
