<script setup lang="ts">
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface Row {
    id: number;
    asset_id: number;
    asset: string | null;
    category: string | null;
    category_label: string | null;
    location: string | null;
    building: string | null;
    title: string;
    next_due_on: string;
    days: number;
    overdue: boolean;
    assignee: string | null;
    est_cost: number;
}

const props = defineProps<{
    rows: Row[];
    buildings: { id: number; name: string }[];
    filters: { building_id: string | number; days: number };
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.maintenance'), href: '/rental/maintenance' },
]);

const f = reactive({ building_id: props.filters.building_id ?? '', days: props.filters.days ?? 14 });
watch(f, () => {
    const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
    router.get(route('rental.maintenance.index'), query, { preserveState: true, replace: true });
});

const when = (r: Row) => (r.days < 0 ? t('assets.overdue_by', { n: -r.days }) : r.days === 0 ? t('assets.due_today') : t('assets.due_in', { n: r.days }));
</script>

<template>
    <Head :title="t('assets.board')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('assets.board') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('assets.board_hint') }}</p>
                </div>
                <Button as-child variant="outline"><Link :href="route('rental.assets.index')">{{ t('assets.title') }}</Link></Button>
            </div>

            <div class="grid gap-3 md:grid-cols-4">
                <FormSelect v-model="f.building_id" :placeholder="t('common.all_buildings')"><option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option></FormSelect>
                <FormSelect v-model="f.days">
                    <option v-for="d in [7, 14, 30, 60, 90]" :key="d" :value="d">{{ t('assets.within') }} {{ t('assets.days_n', { n: d }) }}</option>
                </FormSelect>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('assets.job') }}</th>
                                <th class="px-4 py-2">{{ t('assets.asset') }}</th>
                                <th class="px-4 py-2">{{ t('units.building') }}</th>
                                <th class="px-4 py-2">{{ t('assets.next_due_on') }}</th>
                                <th class="px-4 py-2">{{ t('assets.assignee') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in rows" :key="r.id" class="border-b last:border-0 hover:bg-muted/30" :class="r.overdue ? 'bg-red-50/50' : ''">
                                <td class="px-4 py-2 font-medium">{{ r.title }}</td>
                                <td class="px-4 py-2">{{ r.asset }}<div class="text-xs text-muted-foreground">{{ [r.category_label || r.category, r.location].filter(Boolean).join(' · ') }}</div></td>
                                <td class="px-4 py-2">{{ r.building }}</td>
                                <td class="px-4 py-2">{{ r.next_due_on }}<div class="text-xs" :class="r.overdue ? 'text-red-600' : 'text-muted-foreground'">{{ when(r) }}</div></td>
                                <td class="px-4 py-2">{{ r.assignee ?? t('assets.unassigned') }}</td>
                                <td class="px-4 py-2 text-right"><Button v-if="can('rental.assets.mark_done')" as-child size="sm" variant="outline"><Link :href="route('rental.assets.show', r.asset_id)">{{ t('assets.mark_done') }}</Link></Button></td>
                            </tr>
                            <tr v-if="rows.length === 0"><td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ t('assets.all_ok') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
