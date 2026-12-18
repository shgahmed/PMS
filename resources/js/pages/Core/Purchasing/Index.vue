<script setup lang="ts">
import FormSelect from '@/components/FormSelect.vue';
import InventoryActionButtons from '@/components/inventory/InventoryActionButtons.vue';
import InventoryTabs from '@/components/inventory/InventoryTabs.vue';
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
    po_no: string;
    status: string;
    order_date: string;
    expected_on: string | null;
    vendor: string | null;
    store: string | null;
    total: number;
    by: string | null;
}

const props = defineProps<{
    orders: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    statuses: string[];
    vendors: { id: number; name: string }[];
    stores: { id: number; name: string }[];
    filters: { status?: string; vendor_id?: string; store_id?: string; search?: string };
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.inventory'), href: '/inventory' },
    { title: t('po.title'), href: '/purchasing' },
]);

const f = reactive({
    search: props.filters.search ?? '',
    status: props.filters.status ?? '',
    vendor_id: props.filters.vendor_id ?? '',
    store_id: props.filters.store_id ?? '',
});
let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
        router.get(route('core.purchasing.index'), query, { preserveState: true, replace: true });
    }, 300);
});

const money = (v: number) => v.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const badge = (s: string) =>
    ({
        draft: 'bg-muted text-muted-foreground',
        pending: 'bg-amber-100 text-amber-800',
        approved: 'bg-blue-100 text-blue-800',
        partial: 'bg-indigo-100 text-indigo-800',
        received: 'bg-green-100 text-green-800',
        rejected: 'bg-red-100 text-red-800',
        cancelled: 'bg-muted text-muted-foreground',
        closed: 'bg-muted text-muted-foreground',
    })[s] ?? 'bg-muted';
</script>

<template>
    <Head :title="t('po.title')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h1 class="text-2xl font-semibold">{{ t('nav.core.inventory') }}</h1>
                <InventoryActionButtons active="purchasing" />
            </div>
            <InventoryTabs active="purchasing" />

            <div class="grid gap-3 md:grid-cols-4">
                <Input v-model="f.search" :placeholder="t('po.search')" />
                <FormSelect v-model="f.status" :placeholder="t('common.all_statuses')">
                    <option value="open">{{ t('po.open') }}</option>
                    <option v-for="s in statuses" :key="s" :value="s">{{ t(`enums.po_status.${s}`) }}</option>
                </FormSelect>
                <FormSelect v-model="f.vendor_id" :placeholder="t('contracts.all_vendors')"><option v-for="v in vendors" :key="v.id" :value="v.id">{{ v.name }}</option></FormSelect>
                <FormSelect v-model="f.store_id" :placeholder="t('inventory.all_stores')"><option v-for="s in stores" :key="s.id" :value="s.id">{{ s.name }}</option></FormSelect>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('po.number') }}</th>
                                <th class="px-4 py-2">{{ t('contracts.vendor') }}</th>
                                <th class="px-4 py-2">{{ t('po.deliver_to') }}</th>
                                <th class="px-4 py-2">{{ t('po.order_date') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('po.total') }}</th>
                                <th class="px-4 py-2">{{ t('common.status') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in orders.data" :key="r.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2 font-medium"><Link :href="route('core.purchasing.show', r.id)" class="hover:underline">{{ r.po_no }}</Link></td>
                                <td class="px-4 py-2">{{ r.vendor }}</td>
                                <td class="px-4 py-2">{{ r.store }}</td>
                                <td class="px-4 py-2">{{ r.order_date }}<div v-if="r.expected_on" class="text-xs text-muted-foreground">{{ t('po.expected') }}: {{ r.expected_on }}</div></td>
                                <td class="px-4 py-2 text-right">{{ money(r.total) }}</td>
                                <td class="px-4 py-2"><span class="rounded-full px-2 py-0.5 text-xs" :class="badge(r.status)">{{ t(`enums.po_status.${r.status}`) }}</span></td>
                                <td class="px-4 py-2 text-right"><Button as-child size="sm" variant="outline"><Link :href="route('core.purchasing.show', r.id)">{{ t('common.view') }}</Link></Button></td>
                            </tr>
                            <tr v-if="orders.data.length === 0"><td colspan="7" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                    <Pagination :links="orders.links" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
