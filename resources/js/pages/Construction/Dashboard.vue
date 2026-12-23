<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { usePermission } from '@/composables/usePermission';
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const { can } = usePermission();

defineProps<{
    today: string;
    summary: { projects: number; behind: number; budget_warn: number; waiting_reports: number; pending_approvals: number };
    projects: {
        id: number; code: string; name: string; status: string; progress: number; planned: number | null; behind: boolean;
        budget: number; committed: number; actual: number; budget_percent: number; budget_state: string;
        labour: { workers: number; present_today: number; owed: number; paid_month: number }; low_stock: number;
        report_status: string | null; pending: Record<string, number>;
    }[];
    pending: { kind: string; project_id: number; project: string; label: string; url: string }[];
    reports_today: { id: number; name: string; status: string | null; report_id: number | null }[];
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('cdash.title'), href: '/construction' },
]);
const money = (v: number) => Number(v).toLocaleString(undefined, { maximumFractionDigits: 0 });
const bar = (s: string) => ({ ok: 'bg-primary', warn: 'bg-amber-500', over: 'bg-red-500' })[s] ?? 'bg-primary';
</script>

<template>
    <Head :title="t('cdash.title')" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div>
                <h1 class="text-2xl font-semibold">{{ t('cdash.title') }}</h1>
                <p class="text-sm text-muted-foreground">{{ t('cdash.hint') }}</p>
            </div>
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">{{ t('cdash.projects') }}</div><div class="text-2xl font-semibold">{{ summary.projects }}</div></CardContent></Card>
                <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">{{ t('cdash.behind') }}</div><div class="text-2xl font-semibold" :class="summary.behind ? 'text-amber-600' : ''">{{ summary.behind }}</div></CardContent></Card>
                <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">{{ t('cdash.budget_warn') }}</div><div class="text-2xl font-semibold" :class="summary.budget_warn ? 'text-red-600' : ''">{{ summary.budget_warn }}</div></CardContent></Card>
                <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">{{ t('cdash.waiting_reports') }}</div><div class="text-2xl font-semibold">{{ summary.waiting_reports }}</div></CardContent></Card>
                <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">{{ t('cdash.pending') }}</div><div class="text-2xl font-semibold">{{ summary.pending_approvals }}</div></CardContent></Card>
            </div>

            <div class="grid gap-4 lg:grid-cols-3">
                <Card class="lg:col-span-2">
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left"><tr>
                                <th class="px-4 py-2">{{ t('cons.project') }}</th>
                                <th class="min-w-28 px-4 py-2">{{ t('cdash.progress') }}</th>
                                <th class="min-w-28 px-4 py-2">{{ t('cdash.budget') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('lab.present_today') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="p in projects" :key="p.id" class="border-b last:border-0 hover:bg-muted/30">
                                    <td class="px-4 py-2">
                                        <div class="font-medium">{{ p.name }}</div>
                                        <div class="text-xs text-muted-foreground">{{ p.code }} · {{ t(`cons.status.${p.status}`) }}
                                            <span v-if="p.behind" class="ml-1 text-amber-600">· {{ t('cdash.behind') }}</span>
                                            <span v-if="p.low_stock" class="ml-1 text-red-600">· {{ t('cdash.low_stock') }} {{ p.low_stock }}</span>
                                        </div>
                                    </td>
                                    <td class="px-4 py-2">
                                        <div class="h-2 overflow-hidden rounded-full bg-muted"><div class="h-full rounded-full" :class="p.behind ? 'bg-amber-500' : 'bg-primary'" :style="{ width: Math.min(100, p.progress) + '%' }"></div></div>
                                        <div class="mt-0.5 text-xs text-muted-foreground">{{ p.progress }}% <span v-if="p.planned !== null">({{ t('cdash.planned') }} {{ p.planned }}%)</span></div>
                                    </td>
                                    <td class="px-4 py-2">
                                        <div class="h-2 overflow-hidden rounded-full bg-muted"><div class="h-full rounded-full" :class="bar(p.budget_state)" :style="{ width: Math.min(100, p.budget_percent) + '%' }"></div></div>
                                        <div class="mt-0.5 text-xs text-muted-foreground">{{ p.budget_percent }}% · {{ money(p.actual + p.committed) }} / {{ money(p.budget) }}</div>
                                    </td>
                                    <td class="px-4 py-2 text-right">{{ p.labour.present_today }}/{{ p.labour.workers }}</td>
                                    <td class="px-4 py-2 text-right"><div class="flex justify-end gap-1">
                                        <Button v-if="can('construction.reports.view')" as-child size="sm" variant="outline"><Link :href="route('construction.projects.reports', p.id)">{{ t('cdash.reports') }}</Link></Button>
                                        <Button as-child size="sm"><Link :href="route('construction.projects.show', p.id)">{{ t('common.view') }}</Link></Button>
                                    </div></td>
                                </tr>
                                <tr v-if="projects.length === 0">
                                    <td colspan="5" class="px-4 py-10 text-center">
                                        <p class="text-muted-foreground">{{ t('cdash.empty') }}</p>
                                        <div class="mt-3 flex flex-wrap justify-center gap-2">
                                            <Button v-if="can('construction.projects.add')" as-child><Link :href="route('construction.projects.create')">{{ t('cons.add') }}</Link></Button>
                                            <Button as-child variant="outline"><Link :href="route('construction.projects.index')">{{ t('cdash.view_projects') }}</Link></Button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
                <div class="flex flex-col gap-4">
                    <Card>
                        <CardContent class="pt-6">
                            <h2 class="mb-2 font-medium">{{ t('cdash.pending') }}</h2>
                            <div v-for="(item, i) in pending" :key="i" class="border-b py-2 text-sm last:border-0">
                                <Link :href="item.url" class="font-medium text-primary hover:underline">{{ item.label }}</Link>
                                <div class="text-xs text-muted-foreground">{{ t(`cdash.kinds.${item.kind}`) }} · {{ item.project }}</div>
                            </div>
                            <p v-if="pending.length === 0" class="text-sm text-muted-foreground">{{ t('common.no_data') }}</p>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardContent class="pt-6">
                            <h2 class="mb-2 font-medium">{{ t('cdash.report_today') }} <span class="text-xs font-normal text-muted-foreground">{{ today }}</span></h2>
                            <div v-for="r in reports_today" :key="r.id" class="flex items-center justify-between border-b py-2 text-sm last:border-0">
                                <span>{{ r.name }}</span>
                                <Link v-if="r.report_id" :href="route('construction.projects.site-reports.show', [r.id, r.report_id])" class="text-primary underline">{{ t(`sr.status.${r.status}`) }}</Link>
                                <span v-else class="text-amber-600">{{ t('cdash.no_report') }}</span>
                            </div>
                        </CardContent>
                    </Card>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
