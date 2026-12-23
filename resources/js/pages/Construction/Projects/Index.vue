<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface Row {
    id: number;
    code: string;
    name: string;
    status: string;
    building: string | null;
    manager: string | null;
    planned_start: string | null;
    planned_end: string | null;
    budget_total: string;
    progress: number;
    planned_progress: number | null;
    behind: number | null;
}

const props = defineProps<{
    projects: Row[];
    filters: { status: string; q: string };
    statuses: string[];
    canManage: boolean;
}>();

const { t } = useI18n();
const money = (v: string | number) => Number(v).toLocaleString(undefined, { maximumFractionDigits: 0 });
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('cons.title'), href: '/construction/projects' },
]);

const f = reactive({ status: props.filters.status, q: props.filters.q });
let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
        router.get(route('construction.projects.index'), query, { preserveState: true, replace: true });
    }, 300);
});

const badge = (s: string) =>
    ({
        planning: 'bg-muted text-muted-foreground',
        approvals: 'bg-blue-100 text-blue-800',
        active: 'bg-green-100 text-green-800',
        on_hold: 'bg-amber-100 text-amber-800',
        completed: 'bg-emerald-100 text-emerald-800',
        handed_over: 'bg-emerald-100 text-emerald-800',
        cancelled: 'bg-red-100 text-red-800',
    })[s] ?? 'bg-muted';
</script>

<template>
    <Head :title="t('cons.title')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('cons.title') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('cons.hint') }}</p>
                </div>
                <Button v-if="can('construction.projects.add')" as-child><Link :href="route('construction.projects.create')">{{ t('cons.add') }}</Link></Button>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <Button size="sm" :variant="f.status === '' ? 'default' : 'outline'" @click="f.status = ''">{{ t('common.all_statuses') }}</Button>
                <Button v-for="s in statuses" :key="s" size="sm" :variant="f.status === s ? 'default' : 'outline'" @click="f.status = s">{{ t(`cons.status.${s}`) }}</Button>
                <Input v-model="f.q" :placeholder="t('cons.search')" class="ml-auto max-w-xs" />
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('cons.project') }}</th>
                                <th class="px-4 py-2">{{ t('common.status') }}</th>
                                <th class="px-4 py-2">{{ t('cons.manager') }}</th>
                                <th class="px-4 py-2">{{ t('cons.period') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('cons.budget') }}</th>
                                <th class="min-w-40 px-4 py-2">{{ t('cons.progress') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in projects" :key="r.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2">
                                    <Link :href="route('construction.projects.show', r.id)" class="font-medium hover:underline">{{ r.name }}</Link>
                                    <div class="text-xs text-muted-foreground">{{ r.code }}</div>
                                </td>
                                <td class="px-4 py-2"><span class="rounded-full px-2 py-0.5 text-xs" :class="badge(r.status)">{{ t(`cons.status.${r.status}`) }}</span></td>
                                <td class="px-4 py-2">{{ r.manager ?? '—' }}</td>
                                <td class="whitespace-nowrap px-4 py-2">{{ r.planned_start ?? '—' }} → {{ r.planned_end ?? '—' }}</td>
                                <td class="px-4 py-2 text-right">{{ money(r.budget_total) }}</td>
                                <td class="px-4 py-2">
                                    <div class="h-2 w-full overflow-hidden rounded-full bg-muted">
                                        <div class="h-full rounded-full bg-primary" :style="{ width: r.progress + '%' }"></div>
                                    </div>
                                    <div class="mt-0.5 flex justify-between text-xs text-muted-foreground">
                                        <span>{{ r.progress }}%</span>
                                        <span v-if="r.behind !== null" :class="r.behind > 5 ? 'text-red-600' : 'text-green-700'">
                                            {{ r.behind > 5 ? t('cons.behind', { n: r.behind }) : t('cons.on_track') }}
                                        </span>
                                    </div>
                                </td>
                                <td class="whitespace-nowrap px-4 py-2 text-right">
                                    <Button v-if="can('construction.projects.open_schedule')" as-child size="sm" variant="outline"><Link :href="route('construction.projects.schedule', r.id)">{{ t('cons.schedule') }}</Link></Button>
                                </td>
                            </tr>
                            <tr v-if="projects.length === 0">
                                <td colspan="7" class="px-4 py-10 text-center">
                                    <p class="text-muted-foreground">{{ t('cons.empty') }}</p>
                                    <Button v-if="can('construction.projects.add')" as-child class="mt-3"><Link :href="route('construction.projects.create')">{{ t('cons.add') }}</Link></Button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>