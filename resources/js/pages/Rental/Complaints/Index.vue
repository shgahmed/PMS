<script setup lang="ts">
import FormSelect from '@/components/FormSelect.vue';
import Pagination from '@/components/Pagination.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    complaints: { data: Record<string, any>[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    summary: { active: number; overdue: number; repeat: number; resolved_30d: number; avg_hours: number | null };
    filters: Record<string, string>;
    buildings: { id: number; name: string }[];
    categories: string[];
    priorities: string[];
    statuses: string[];
    canCreate: boolean;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.complaints'), href: '/rental/complaints' },
]);

const f = reactive({
    status: props.filters.status ?? 'active',
    building_id: props.filters.building_id ?? '',
    category: props.filters.category ?? '',
    priority: props.filters.priority ?? '',
    q: props.filters.q ?? '',
    mine: props.filters.mine ?? '',
    tenant_id: props.filters.tenant_id ?? '',
});
watch(f, () => {
    const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== '' && v !== null));
    router.get(route('rental.complaints.index'), query, { preserveState: true, replace: true });
});
const clearTenant = () => {
    f.tenant_id = '';
};

const prio: Record<string, string> = { low: 'bg-slate-100 text-slate-700', normal: 'bg-sky-100 text-sky-800', high: 'bg-amber-100 text-amber-800', urgent: 'bg-red-100 text-red-800' };
const stat: Record<string, string> = {
    open: 'bg-amber-100 text-amber-800',
    assigned: 'bg-blue-100 text-blue-800',
    in_progress: 'bg-indigo-100 text-indigo-800',
    resolved: 'bg-green-100 text-green-800',
    closed: 'bg-muted text-muted-foreground',
    cancelled: 'bg-muted text-muted-foreground',
};
</script>

<template>
    <Head :title="t('nav.rental.complaints')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('nav.rental.complaints') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('complaints.hint') }}</p>
                </div>
                <Button v-if="canCreate" as-child><Link :href="route('rental.complaints.create')">{{ t('complaints.add') }}</Link></Button>
            </div>

            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <Card><CardContent class="pt-6">
                    <div class="text-sm text-muted-foreground">{{ t('complaints.active') }}</div>
                    <div class="text-3xl font-semibold">{{ summary.active }}</div>
                </CardContent></Card>
                <Card><CardContent class="pt-6">
                    <div class="text-sm text-muted-foreground">{{ t('complaints.overdue') }}</div>
                    <div class="text-3xl font-semibold" :class="{ 'text-red-600': summary.overdue > 0 }">{{ summary.overdue }}</div>
                    <div v-if="summary.repeat" class="text-xs text-muted-foreground">{{ t('complaints.repeat_n', { n: summary.repeat }) }}</div>
                </CardContent></Card>
                <Card><CardContent class="pt-6">
                    <div class="text-sm text-muted-foreground">{{ t('complaints.resolved_30d') }}</div>
                    <div class="text-3xl font-semibold">{{ summary.resolved_30d }}</div>
                </CardContent></Card>
                <Card><CardContent class="pt-6">
                    <div class="text-sm text-muted-foreground">{{ t('complaints.avg_hours') }}</div>
                    <div class="text-3xl font-semibold">{{ summary.avg_hours === null ? '—' : summary.avg_hours }}</div>
                </CardContent></Card>
            </div>

            <div v-if="f.tenant_id" class="flex flex-wrap items-center gap-2 text-sm">
                <span class="rounded-full bg-muted px-2 py-0.5">{{ t('complaints.tenant') }} #{{ f.tenant_id }}</span>
                <Button size="sm" variant="outline" @click="clearTenant">{{ t('common.clear') }}</Button>
            </div>

            <div class="grid gap-3 md:grid-cols-3 lg:grid-cols-6">
                <FormSelect v-model="f.status">
                    <option value="active">{{ t('complaints.s_active') }}</option>
                    <option value="overdue">{{ t('complaints.s_overdue') }}</option>
                    <option v-for="s in statuses" :key="s" :value="s">{{ t(`enums.complaint_status.${s}`) }}</option>
                </FormSelect>
                <FormSelect v-model="f.building_id" :placeholder="t('common.all_buildings')">
                    <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                </FormSelect>
                <FormSelect v-model="f.category" :placeholder="t('complaints.all_categories')">
                    <option v-for="c in categories" :key="c" :value="c">{{ t(`enums.complaint_category.${c}`) }}</option>
                </FormSelect>
                <FormSelect v-model="f.priority" :placeholder="t('complaints.all_priorities')">
                    <option v-for="p in priorities" :key="p" :value="p">{{ t(`enums.complaint_priority.${p}`) }}</option>
                </FormSelect>
                <Input v-model="f.q" :placeholder="t('complaints.search')" />
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" :checked="f.mine === '1'" @change="f.mine = ($event.target as HTMLInputElement).checked ? '1' : ''" /> {{ t('complaints.mine') }}</label>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('complaints.ticket') }}</th>
                                <th class="px-4 py-2">{{ t('complaints.title') }}</th>
                                <th class="px-4 py-2">{{ t('units.building') }}</th>
                                <th class="px-4 py-2">{{ t('complaints.category') }}</th>
                                <th class="px-4 py-2">{{ t('complaints.priority') }}</th>
                                <th class="px-4 py-2">{{ t('common.status') }}</th>
                                <th class="px-4 py-2">{{ t('complaints.assignee') }}</th>
                                <th class="px-4 py-2">{{ t('complaints.due') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="c in complaints.data" :key="c.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="whitespace-nowrap px-4 py-2"><Link :href="route('rental.complaints.show', c.id)" class="font-medium underline-offset-2 hover:underline">{{ c.ticket_no }}</Link></td>
                                <td class="px-4 py-2">{{ c.title }}<span v-if="c.is_repeat" class="ml-2 rounded-full bg-purple-100 px-2 py-0.5 text-xs text-purple-800">{{ t('complaints.repeat') }}</span></td>
                                <td class="whitespace-nowrap px-4 py-2">{{ c.building }}<span v-if="c.unit"> / {{ c.unit }}</span><span v-else class="text-muted-foreground"> / {{ t('complaints.common_area') }}</span></td>
                                <td class="px-4 py-2">{{ t(`enums.complaint_category.${c.category}`) }}</td>
                                <td class="px-4 py-2"><span class="rounded-full px-2 py-0.5 text-xs" :class="prio[c.priority]">{{ t(`enums.complaint_priority.${c.priority}`) }}</span></td>
                                <td class="px-4 py-2"><span class="rounded-full px-2 py-0.5 text-xs" :class="stat[c.status]">{{ t(`enums.complaint_status.${c.status}`) }}</span></td>
                                <td class="px-4 py-2">{{ c.assignee ?? '—' }}</td>
                                <td class="whitespace-nowrap px-4 py-2" :class="{ 'font-medium text-red-600': c.overdue }">{{ c.due_at ?? '—' }}</td>
                            </tr>
                            <tr v-if="complaints.data.length === 0"><td colspan="8" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                    <Pagination :links="complaints.links" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
