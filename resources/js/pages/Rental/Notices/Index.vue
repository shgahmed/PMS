<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
import FormSelect from '@/components/FormSelect.vue';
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
    title: string;
    body: string;
    building_id: number | null;
    building: string | null;
    starts_on: string;
    ends_on: string | null;
    is_pinned: boolean;
    live: boolean;
    by: string | null;
}

const props = defineProps<{
    rows: Row[];
    summary: { live: number; pinned: number; upcoming: number; ended: number };
    buildings: { id: number; name: string }[];
    filters: { view: string; building_id: string | number; q: string };
    canManage: boolean;
    today: string;
}>();

const { can } = usePermission();
const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.notices'), href: '/rental/notices' },
]);

const f = reactive({
    view: props.filters.view || 'all',
    building_id: String(props.filters.building_id ?? ''),
    q: props.filters.q ?? '',
});
watch(f, () => {
    const query: Record<string, string> = { view: f.view };
    if (f.building_id) query.building_id = f.building_id;
    if (f.q) query.q = f.q;
    router.get(route('rental.notices.index'), query, { preserveState: true, replace: true });
});

const canAdd = computed(() => can('rental.notices.add') || props.canManage);
const remove = (r: Row) => window.confirm(t('notices.confirm_delete')) && router.delete(route('rental.notices.destroy', r.id), { preserveScroll: true });

const statusLabel = (r: Row) => (r.live ? t('notices.live') : r.starts_on > props.today ? t('notices.upcoming') : t('notices.ended'));
const statusClass = (r: Row) => (r.live ? 'bg-green-100 text-green-800' : r.starts_on > props.today ? 'bg-amber-100 text-amber-800' : 'bg-muted text-muted-foreground');
</script>

<template>
    <Head :title="t('nav.rental.notices')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('nav.rental.notices') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('notices.hint') }}</p>
                </div>
                <Button v-if="canAdd" as-child><Link :href="route('rental.notices.create')">{{ t('notices.add') }}</Link></Button>
            </div>

            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <Card><CardContent class="pt-6">
                    <div class="text-sm text-muted-foreground">{{ t('notices.live') }}</div>
                    <div class="text-3xl font-semibold">{{ summary.live }}</div>
                </CardContent></Card>
                <Card><CardContent class="pt-6">
                    <div class="text-sm text-muted-foreground">{{ t('notices.pinned_n') }}</div>
                    <div class="text-3xl font-semibold">{{ summary.pinned }}</div>
                </CardContent></Card>
                <Card><CardContent class="pt-6">
                    <div class="text-sm text-muted-foreground">{{ t('notices.upcoming') }}</div>
                    <div class="text-3xl font-semibold">{{ summary.upcoming }}</div>
                </CardContent></Card>
                <Card><CardContent class="pt-6">
                    <div class="text-sm text-muted-foreground">{{ t('notices.ended') }}</div>
                    <div class="text-3xl font-semibold">{{ summary.ended }}</div>
                </CardContent></Card>
            </div>

            <div class="grid gap-3 md:grid-cols-3">
                <FormSelect v-model="f.view">
                    <option value="live">{{ t('notices.view_live') }}</option>
                    <option value="all">{{ t('notices.view_all') }}</option>
                </FormSelect>
                <FormSelect v-model="f.building_id" :placeholder="t('common.all_buildings')">
                    <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                </FormSelect>
                <Input v-model="f.q" :placeholder="t('notices.search')" />
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('notices.title') }}</th>
                                <th class="px-4 py-2">{{ t('units.building') }}</th>
                                <th class="px-4 py-2">{{ t('notices.starts_on') }}</th>
                                <th class="px-4 py-2">{{ t('notices.ends_on') }}</th>
                                <th class="px-4 py-2">{{ t('common.status') }}</th>
                                <th class="px-4 py-2">{{ t('notices.posted_by') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in rows" :key="r.id" class="border-b align-top last:border-0 hover:bg-muted/30" :class="{ 'bg-amber-50/60': r.is_pinned }">
                                <td class="px-4 py-2">
                                    <div class="font-medium">{{ r.is_pinned ? '📌 ' : '' }}{{ r.title }}</div>
                                    <div class="mt-0.5 line-clamp-2 text-xs text-muted-foreground">{{ r.body }}</div>
                                </td>
                                <td class="whitespace-nowrap px-4 py-2">{{ r.building ?? t('notices.all_buildings') }}</td>
                                <td class="whitespace-nowrap px-4 py-2">{{ r.starts_on }}</td>
                                <td class="whitespace-nowrap px-4 py-2">{{ r.ends_on ?? '—' }}</td>
                                <td class="px-4 py-2"><span class="rounded-full px-2 py-0.5 text-xs" :class="statusClass(r)">{{ statusLabel(r) }}</span></td>
                                <td class="whitespace-nowrap px-4 py-2">{{ r.by ?? '—' }}</td>
                                <td class="px-4 py-2">
                                    <div class="flex justify-end gap-1">
                                        <Button v-if="can('rental.notices.edit') || canManage" as-child size="sm" variant="outline">
                                            <Link :href="route('rental.notices.edit', r.id)">{{ t('common.edit') }}</Link>
                                        </Button>
                                        <Button v-if="can('rental.notices.delete') || canManage" size="sm" variant="ghost" @click="remove(r)">{{ t('common.delete') }}</Button>
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="rows.length === 0"><td colspan="7" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
