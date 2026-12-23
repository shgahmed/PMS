<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can, canInventory } = usePermission();
const documentPermission = (type: string) => {
    if (type === 'receipt') return canInventory('core.inventory.receive');
    if (type === 'issue') return canInventory('core.inventory.issue');
    if (type === 'transfer') return can('core.inventory.transfer');
    if (type === 'adjustment') return can('core.inventory.adjustment');
    return false;
};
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
    doc_no: string;
    type: string;
    date: string;
    store: string | null;
    to_store: string | null;
    vendor: string | null;
    building: string | null;
    lines: number;
    total: number;
    by: string | null;
}

const props = defineProps<{
    docs: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    types: string[];
    stores: { id: number; name: string }[];
    filters: { type?: string; store_id?: string; from?: string; to?: string; search?: string };
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.inventory'), href: '/inventory' },
    { title: t('inventory.documents'), href: '#' },
]);

const f = reactive({
    search: props.filters.search ?? '',
    type: props.filters.type ?? '',
    store_id: props.filters.store_id ?? '',
    from: props.filters.from ?? '',
    to: props.filters.to ?? '',
});
let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
        router.get(route('core.inventory.documents.index'), query, { preserveState: true, replace: true });
    }, 300);
});

const money = (v: number) => v.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const badge: Record<string, string> = {
    receipt: 'bg-green-100 text-green-800',
    issue: 'bg-amber-100 text-amber-800',
    transfer: 'bg-blue-100 text-blue-800',
    adjustment: 'bg-purple-100 text-purple-800',
};
</script>

<template>
    <Head :title="t('inventory.documents')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h1 class="text-2xl font-semibold">{{ t('nav.core.inventory') }}</h1>
                <div class="flex flex-wrap gap-2">
                    <Button v-for="a in types" v-show="documentPermission(a)" :key="a" as-child variant="outline"><Link :href="route('core.inventory.documents.create', a)">{{ t(`enums.stock_doc.${a}`) }}</Link></Button>
                </div>
            </div>
            <InventoryTabs active="documents" />

            <div class="grid gap-3 md:grid-cols-5">
                <Input v-model="f.search" :placeholder="t('inventory.search_docs')" />
                <FormSelect v-model="f.type" :placeholder="t('common.all_types')"><option v-for="x in types" :key="x" :value="x">{{ t(`enums.stock_doc.${x}`) }}</option></FormSelect>
                <FormSelect v-model="f.store_id" :placeholder="t('inventory.all_stores')"><option v-for="s in stores" :key="s.id" :value="s.id">{{ s.name }}</option></FormSelect>
                <Input type="date" v-model="f.from" />
                <Input type="date" v-model="f.to" />
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('inventory.doc_no') }}</th>
                                <th class="px-4 py-2">{{ t('inventory.date') }}</th>
                                <th class="px-4 py-2">{{ t('inventory.type') }}</th>
                                <th class="px-4 py-2">{{ t('inventory.store') }}</th>
                                <th class="px-4 py-2">{{ t('inventory.related') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('inventory.lines') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('inventory.value') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in docs.data" :key="r.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2 font-medium">{{ r.doc_no }}</td>
                                <td class="px-4 py-2">{{ r.date }}</td>
                                <td class="px-4 py-2"><span class="rounded-full px-2 py-0.5 text-xs" :class="badge[r.type]">{{ t(`enums.stock_doc.${r.type}`) }}</span></td>
                                <td class="px-4 py-2">{{ r.store }}<span v-if="r.to_store"> → {{ r.to_store }}</span></td>
                                <td class="px-4 py-2">{{ r.vendor ?? r.building }}</td>
                                <td class="px-4 py-2 text-right">{{ r.lines }}</td>
                                <td class="px-4 py-2 text-right">{{ money(r.total) }}</td>
                                <td class="px-4 py-2 text-right"><Button as-child size="sm" variant="ghost"><Link :href="route('core.inventory.documents.show', r.id)">{{ t('common.view') }}</Link></Button></td>
                            </tr>
                            <tr v-if="docs.data.length === 0"><td colspan="8" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                    <Pagination :links="docs.links" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
