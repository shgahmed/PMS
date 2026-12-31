<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface Row {
    id: number;
    lease_no: string;
    tenant: string | null;
    phone: string | null;
    building: string | null;
    unit_no: string | null;
    end_date: string;
    days_left: number;
    rent: number;
    suggested_rent: number;
    increment_pct: number;
    status: string;
    planned_move_out: string | null;
    notice_period_days: number;
}

const props = defineProps<{
    rows: Row[];
    buildings: { id: number; name: string }[];
    filters: { days: number; building_id: string | number };
    canManage: boolean;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.leases'), href: '/rental/leases' },
    { title: t('nav.rental.renewals'), href: '#' },
]);

const f = reactive({ days: String(props.filters.days), building_id: String(props.filters.building_id ?? '') });
watch(f, () => {
    const query: Record<string, string> = { days: f.days };
    if (f.building_id) query.building_id = f.building_id;
    router.get(route('rental.leases.renewals'), query, { preserveState: true, replace: true });
});

const money = (v: number) => v.toLocaleString();
const tone = (r: Row) => (r.days_left < 0 ? 'bg-red-100 text-red-800' : r.days_left <= 30 ? 'bg-amber-100 text-amber-800' : 'bg-muted');
const left = (r: Row) => (r.days_left < 0 ? t('lifecycle.over_n', { n: Math.abs(r.days_left) }) : t('lifecycle.left_n', { n: r.days_left }));
</script>

<template>
    <Head :title="t('lifecycle.renewals_title')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('lifecycle.renewals_title') }} <span class="text-sm text-muted-foreground">({{ rows.length }})</span></h1>
                    <p class="text-sm text-muted-foreground">{{ t('lifecycle.renewals_hint') }}</p>
                </div>
                <Button v-if="can('rental.leases.renewals')" as-child variant="outline" class="shrink-0">
                    <Link :href="route('rental.leases.renewals')">{{ t('nav.rental.renewals') }}</Link>
                </Button>
            </div>

            <div class="grid gap-3 md:grid-cols-4">
                <FormSelect v-model="f.days">
                    <option v-for="d in [30, 60, 90, 180]" :key="d" :value="String(d)">{{ t('lifecycle.window') }}: {{ t('lifecycle.days_n', { n: d }) }}</option>
                </FormSelect>
                <FormSelect v-model="f.building_id" :placeholder="t('common.all_buildings')">
                    <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                </FormSelect>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('leases.tenant') }}</th>
                                <th class="px-4 py-2">{{ t('units.building') }} / {{ t('units.unit_no') }}</th>
                                <th class="px-4 py-2">{{ t('leases.end_date') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('lifecycle.current_rent') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('lifecycle.suggested_rent') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in rows" :key="r.id" class="border-b align-top last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2">
                                    <Link :href="route('rental.leases.show', r.id)" class="font-medium hover:underline">{{ r.tenant }}</Link>
                                    <div class="text-xs text-muted-foreground">{{ r.phone }} · {{ r.lease_no }}</div>
                                </td>
                                <td class="px-4 py-2">{{ r.building }} · {{ r.unit_no }}</td>
                                <td class="px-4 py-2">
                                    {{ r.end_date }}
                                    <div><span class="rounded-full px-2 py-0.5 text-xs" :class="tone(r)">{{ left(r) }}</span></div>
                                    <div v-if="r.planned_move_out" class="mt-1 text-xs font-medium text-red-700">{{ t('lifecycle.leaving_on', { date: r.planned_move_out }) }}</div>
                                </td>
                                <td class="px-4 py-2 text-right">{{ money(r.rent) }}</td>
                                <td class="px-4 py-2 text-right">
                                    {{ money(r.suggested_rent) }}
                                    <div v-if="r.increment_pct > 0" class="text-xs text-muted-foreground">+{{ r.increment_pct }}%</div>
                                </td>
                                <td class="px-4 py-2">
                                    <div class="flex justify-end gap-2">
                                        <Button v-if="can('rental.leases.renew') && !r.planned_move_out" size="sm" as-child>
                                            <Link :href="route('rental.leases.create', { renew: r.id })">{{ t('lifecycle.renew') }}</Link>
                                        </Button>
                                        <Button v-if="can('rental.leases.notice')" size="sm" variant="outline" as-child>
                                            <Link :href="route('rental.leases.show', r.id)">{{ t('lifecycle.notice') }}</Link>
                                        </Button>
                                        <Button v-if="can('rental.leases.move_out')" size="sm" variant="destructive" as-child>
                                            <Link :href="route('rental.leases.move-out', r.id)">{{ t('lifecycle.move_out') }}</Link>
                                        </Button>
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="rows.length === 0">
                                <td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
