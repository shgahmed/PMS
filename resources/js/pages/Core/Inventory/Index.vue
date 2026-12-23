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
import { usePermission } from '@/composables/usePermission';
import { computed, reactive, watch } from 'vue';

const { can } = usePermission();
import { useI18n } from 'vue-i18n';

interface StockRow {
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

interface DocRow {
    id: number;
    doc_no: string;
    type: string;
    date: string;
    store: string | null;
    vendor: string | null;
    building: string | null;
    po_no: string | null;
    purpose: string | null;
    lines: number;
    total: number;
    by: string | null;
}

type Page<T> = { data: T[]; links: { url: string | null; label: string; active: boolean }[]; total: number };

const props = defineProps<{
    rows: Page<StockRow> | null;
    docs: Page<DocRow> | null;
    summary: { value: number; items: number; low: number };
    stores: { id: number; name: string; building: string | null }[];
    categories: string[];
    filters: { store_id?: string; category?: string; search?: string; low?: string; flow?: string; from?: string; to?: string };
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
    flow: props.filters.flow === 'receipt' || props.filters.flow === 'issue' ? props.filters.flow : '',
    from: props.filters.from ?? '',
    to: props.filters.to ?? '',
});

const isFlow = computed(() => f.flow === 'receipt' || f.flow === 'issue');

let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query: Record<string, string> = {};
        if (f.store_id) query.store_id = String(f.store_id);
        if (f.search) query.search = f.search;
        if (f.flow) {
            query.flow = f.flow;
            if (f.from) query.from = f.from;
            if (f.to) query.to = f.to;
        } else {
            if (f.category) query.category = f.category;
            if (f.low) query.low = '1';
        }
        router.get(route('core.inventory.index'), query, { preserveState: true, replace: true });
    }, 300);
});

const money = (v: number) => v.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const num = (v: number) => v.toLocaleString(undefined, { maximumFractionDigits: 3 });
const badge: Record<string, string> = {
    receipt: 'bg-green-100 text-green-800',
    issue: 'bg-amber-100 text-amber-800',
};
</script>

<template>
    <Head :title="t('nav.core.inventory')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h1 class="text-2xl font-semibold">{{ t('nav.core.inventory') }}</h1>
                <InventoryActionButtons />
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

            <div class="grid gap-3 md:grid-cols-2 xl:grid-cols-6">
                <FormSelect v-model="f.flow" :placeholder="t('inventory.flow_stock')">
                    <option value="receipt">{{ t('inventory.flow_receipt') }}</option>
                    <option value="issue">{{ t('inventory.flow_issue') }}</option>
                </FormSelect>
                <Input
                    v-model="f.search"
                    :placeholder="isFlow ? t('inventory.search_docs') : t('inventory.search')"
                />
                <FormSelect v-model="f.store_id" :placeholder="t('inventory.all_stores')">
                    <option v-for="s in stores" :key="s.id" :value="s.id">{{ s.name }}</option>
                </FormSelect>
                <template v-if="isFlow">
                    <Input v-model="f.from" type="date" :title="t('inventory.from_date')" />
                    <Input v-model="f.to" type="date" :title="t('inventory.to_date')" />
                </template>
                <template v-else>
                    <FormSelect v-model="f.category" :placeholder="t('inventory.all_categories')">
                        <option v-for="c in categories" :key="c" :value="c">{{ c }}</option>
                    </FormSelect>
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="f.low" /> {{ t('inventory.only_low') }}</label>
                </template>
            </div>

            <Card v-if="isFlow && docs">
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('inventory.doc_no') }}</th>
                                <th class="px-4 py-2">{{ t('inventory.date') }}</th>
                                <th class="px-4 py-2">{{ t('inventory.type') }}</th>
                                <th class="px-4 py-2">{{ t('inventory.store') }}</th>
                                <th class="px-4 py-2">{{ f.flow === 'receipt' ? t('inventory.vendor') : t('inventory.used_in') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('inventory.lines') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('inventory.value') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in docs.data" :key="r.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2 font-medium">{{ r.doc_no }}</td>
                                <td class="px-4 py-2">{{ r.date }}</td>
                                <td class="px-4 py-2">
                                    <span class="rounded-full px-2 py-0.5 text-xs" :class="badge[r.type] ?? 'bg-muted'">{{ t(`enums.stock_doc.${r.type}`) }}</span>
                                    <div v-if="r.po_no" class="text-xs text-muted-foreground">{{ r.po_no }}</div>
                                </td>
                                <td class="px-4 py-2">{{ r.store }}</td>
                                <td class="px-4 py-2">{{ f.flow === 'receipt' ? (r.vendor ?? '—') : (r.building || r.purpose || '—') }}</td>
                                <td class="px-4 py-2 text-right">{{ r.lines }}</td>
                                <td class="px-4 py-2 text-right">{{ money(r.total) }}</td>
                                <td class="px-4 py-2 text-right">
                                    <Button as-child size="sm" variant="ghost">
                                        <Link :href="route('core.inventory.documents.show', r.id)">{{ t('common.view') }}</Link>
                                    </Button>
                                </td>
                            </tr>
                            <tr v-if="docs.data.length === 0">
                                <td colspan="8" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <Pagination :links="docs.links" />
                </CardContent>
            </Card>

            <Card v-else-if="rows">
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
                                    <Button v-if="can('core.inventory.card')" as-child size="sm" variant="ghost"><Link :href="route('core.inventory.items.card', { item: r.item_id, store_id: filters.store_id || undefined })">{{ t('inventory.card') }}</Link></Button>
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
