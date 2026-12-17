<script setup lang="ts">
import FormSelect from '@/components/FormSelect.vue';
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
    item_id: number;
    item: string;
    code: string | null;
    unit: string;
    category: string | null;
    store: string;
    qty: number;
    avg_cost: number;
    value: number;
    min_stock: number;
    is_low: boolean;
}

const props = defineProps<{
    rows: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    summary: { value: number; items: number; low: number };
    stores: { id: number; name: string; building: string | null }[];
    categories: string[];
    filters: { store_id?: string; category?: string; search?: string; low?: string };
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.inventory'), href: '/inventory' },
]);

const f = reactive({
    store_id: props.filters.store_id ?? '',
    category: props.filters.category ?? '',
    search: props.filters.search ?? '',
    low: props.filters.low === '1' || props.filters.low === 'true',
});
let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query: Record<string, string> = {};
        if (f.store_id) query.store_id = String(f.store_id);
        if (f.category) query.category = f.category;
        if (f.search) query.search = f.search;
        if (f.low) query.low = '1';
        router.get(route('core.inventory.index'), query, { preserveState: true, replace: true });
    }, 300);
});

const money = (v: number) => v.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const num = (v: number) => v.toLocaleString(undefined, { maximumFractionDigits: 3 });
const actions = ['receipt', 'issue', 'transfer', 'adjustment'] as const;
</script>

<template>
    <Head :title="t('nav.core.inventory')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h1 class="text-2xl font-semibold">{{ t('nav.core.inventory') }}</h1>
                <div class="flex flex-wrap gap-2">
                    <Button v-for="a in actions" :key="a" as-child :variant="a === 'receipt' ? 'default' : 'outline'">
                        <Link :href="route('core.inventory.documents.create', a)">{{ t(`enums.stock_doc.${a}`) }}</Link>
                    </Button>
                </div>
            </div>

            <InventoryTabs active="stock" />

            <div class="grid gap-3 md:grid-cols-3">
                <Card><CardContent class="pt-6"><div class="text-sm text-muted-foreground">{{ t('inventory.stock_value') }}</div><div class="text-2xl font-semibold">{{ money(summary.value) }}</div></CardContent></Card>
                <Card><CardContent class="pt-6"><div class="text-sm text-muted-foreground">{{ t('inventory.items_in_stock') }}</div><div class="text-2xl font-semibold">{{ summary.items }}</div></CardContent></Card>
                <Card :class="summary.low > 0 ? 'border-red-300' : ''">
                    <CardContent class="pt-6">
                        <div class="text-sm text-muted-foreground">{{ t('inventory.low_stock') }}</div>
                        <div class="text-2xl font-semibold" :class="summary.low > 0 ? 'text-red-600' : ''">{{ summary.low }}</div>
                    </CardContent>
                </Card>
            </div>

            <div class="grid gap-3 md:grid-cols-4">
                <Input v-model="f.search" :placeholder="t('inventory.search')" />
                <FormSelect v-model="f.store_id" :placeholder="t('inventory.all_stores')">
                    <option v-for="s in stores" :key="s.id" :value="s.id">{{ s.name }}</option>
                </FormSelect>
                <FormSelect v-model="f.category" :placeholder="t('inventory.all_categories')">
                    <option v-for="c in categories" :key="c" :value="c">{{ c }}</option>
                </FormSelect>
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="f.low" /> {{ t('inventory.only_low') }}</label>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('inventory.item') }}</th>
                                <th class="px-4 py-2">{{ t('inventory.store') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('inventory.on_hand') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('inventory.min_stock') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('inventory.avg_cost') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('inventory.value') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in rows.data" :key="r.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2">
                                    <div class="font-medium">{{ r.item }}</div>
                                    <div class="text-xs text-muted-foreground">{{ [r.code, r.category].filter(Boolean).join(' · ') }}</div>
                                </td>
                                <td class="px-4 py-2">{{ r.store }}</td>
                                <td class="px-4 py-2 text-right" :class="r.is_low ? 'font-semibold text-red-600' : ''">
                                    {{ num(r.qty) }} {{ r.unit }}
                                    <span v-if="r.is_low" class="ml-1 rounded-full bg-red-100 px-2 py-0.5 text-xs text-red-800">{{ t('inventory.low') }}</span>
                                </td>
                                <td class="px-4 py-2 text-right text-muted-foreground">{{ r.min_stock ? num(r.min_stock) : '' }}</td>
                                <td class="px-4 py-2 text-right">{{ money(r.avg_cost) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(r.value) }}</td>
                                <td class="px-4 py-2 text-right">
                                    <Button as-child size="sm" variant="ghost"><Link :href="route('core.inventory.items.card', { item: r.item_id, store_id: filters.store_id || undefined })">{{ t('inventory.card') }}</Link></Button>
                                </td>
                            </tr>
                            <tr v-if="rows.data.length === 0"><td colspan="7" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                    <Pagination :links="rows.links" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
