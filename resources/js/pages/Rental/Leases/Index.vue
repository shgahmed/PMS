<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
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

interface Row {
    id: number;
    lease_no: string;
    tenant: string | null;
    building: string | null;
    unit_no: string | null;
    start_date: string;
    end_date: string;
    rent: string;
    status: string;
    expiring_soon: boolean;
}

const props = defineProps<{
    leases: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    filters: { building_id?: string; status?: string; search?: string; expiring?: string };
    buildings: { id: number; name: string }[];
    statuses: string[];
    canManage: boolean;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.leases'), href: '/rental/leases' },
]);

const f = reactive({
    building_id: props.filters.building_id ?? '',
    status: props.filters.status ?? '',
    search: props.filters.search ?? '',
    expiring: !!props.filters.expiring,
});

let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query: Record<string, string> = {};
        if (f.building_id) query.building_id = String(f.building_id);
        if (f.status) query.status = f.status;
        if (f.search) query.search = f.search;
        if (f.expiring) query.expiring = '1';
        router.get(route('rental.leases.index'), query, { preserveState: true, replace: true });
    }, 300);
});

const money = (v: string) => Number(v).toLocaleString();
const statusClass = (s: string) =>
    ({
        active: 'bg-green-100 text-green-800',
        draft: 'bg-muted',
        expired: 'bg-amber-100 text-amber-800',
        terminated: 'bg-red-100 text-red-800',
        renewed: 'bg-blue-100 text-blue-800',
    })[s] ?? 'bg-muted';
</script>

<template>
    <Head :title="t('nav.rental.leases')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex items-center justify-between">
                <h1 class="text-2xl font-semibold">{{ t('nav.rental.leases') }} <span class="text-sm text-muted-foreground">({{ leases.total }})</span></h1>
                <div class="flex gap-2">
                    <Button v-if="can('rental.leases.renewals')" as-child variant="outline">
                        <Link :href="route('rental.leases.renewals')">{{ t('nav.rental.renewals') }}</Link>
                    </Button>
                    <Button v-if="can('rental.leases.add')" as-child>
                        <Link :href="route('rental.leases.create')">{{ t('leases.add') }}</Link>
                    </Button>
                </div>
            </div>

            <div class="grid gap-3 md:grid-cols-4">
                <Input v-model="f.search" :placeholder="t('leases.search')" />
                <FormSelect v-model="f.building_id" :placeholder="t('common.all_buildings')">
                    <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                </FormSelect>
                <FormSelect v-model="f.status" :placeholder="t('common.all_statuses')">
                    <option v-for="s in statuses" :key="s" :value="s">{{ t(`enums.lease_status.${s}`) }}</option>
                </FormSelect>
                <label class="flex items-center gap-2 text-sm">
                    <input type="checkbox" v-model="f.expiring" />
                    {{ t('leases.expiring_filter') }}
                </label>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('leases.lease_no') }}</th>
                                <th class="px-4 py-2">{{ t('leases.tenant') }}</th>
                                <th class="px-4 py-2">{{ t('units.building') }} / {{ t('units.unit_no') }}</th>
                                <th class="px-4 py-2">{{ t('leases.period') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('leases.rent') }}</th>
                                <th class="px-4 py-2">{{ t('common.status') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="l in leases.data" :key="l.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2 font-mono text-xs">
                                    <Link :href="route('rental.leases.show', l.id)" class="hover:underline">{{ l.lease_no }}</Link>
                                </td>
                                <td class="px-4 py-2 font-medium">{{ l.tenant }}</td>
                                <td class="px-4 py-2">{{ l.building }} · {{ l.unit_no }}</td>
                                <td class="px-4 py-2 text-xs">
                                    {{ l.start_date }} → {{ l.end_date }}
                                    <span v-if="l.expiring_soon" class="ml-1 rounded bg-amber-100 px-1.5 py-0.5 text-amber-800">{{ t('leases.expiring') }}</span>
                                </td>
                                <td class="px-4 py-2 text-right">{{ money(l.rent) }}</td>
                                <td class="px-4 py-2">
                                    <span class="rounded-full px-2 py-0.5 text-xs" :class="statusClass(l.status)">{{ t(`enums.lease_status.${l.status}`) }}</span>
                                </td>
                            </tr>
                            <tr v-if="leases.data.length === 0">
                                <td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <Pagination :links="leases.links" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
