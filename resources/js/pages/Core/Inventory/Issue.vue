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
    doc_no: string;
    date: string;
    store: string | null;
    building: string | null;
    purpose: string | null;
    lines: number;
    total: number;
    by: string | null;
}

const props = defineProps<{
    issues: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    stores: { id: number; name: string }[];
    filters: { store_id?: string; from?: string; to?: string; search?: string };
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.inventory'), href: '/inventory' },
    { title: t('inventory.issue'), href: '#' },
]);

const f = reactive({
    search: props.filters.search ?? '',
    store_id: props.filters.store_id ?? '',
    from: props.filters.from ?? '',
    to: props.filters.to ?? '',
});
let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
        router.get(route('core.inventory.issue.index'), query, { preserveState: true, replace: true });
    }, 300);
});

const money = (v: number) => v.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
</script>

<template>
    <Head :title="t('inventory.issue')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h1 class="text-2xl font-semibold">{{ t('nav.core.inventory') }}</h1>
                <InventoryActionButtons active="issue" />
            </div>
            <InventoryTabs active="issue" />

            <div class="grid gap-3 md:grid-cols-4">
                <Input v-model="f.search" :placeholder="t('inventory.search_docs')" />
                <FormSelect v-model="f.store_id" :placeholder="t('inventory.all_stores')">
                    <option v-for="s in stores" :key="s.id" :value="s.id">{{ s.name }}</option>
                </FormSelect>
                <Input v-model="f.from" type="date" />
                <Input v-model="f.to" type="date" />
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('inventory.doc_no') }}</th>
                                <th class="px-4 py-2">{{ t('inventory.date') }}</th>
                                <th class="px-4 py-2">{{ t('inventory.store') }}</th>
                                <th class="px-4 py-2">{{ t('inventory.used_in') }}</th>
                                <th class="px-4 py-2">{{ t('inventory.purpose') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('inventory.lines') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('inventory.value') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in issues.data" :key="r.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2 font-medium">{{ r.doc_no }}</td>
                                <td class="px-4 py-2">{{ r.date }}</td>
                                <td class="px-4 py-2">{{ r.store }}</td>
                                <td class="px-4 py-2">{{ r.building ?? '—' }}</td>
                                <td class="px-4 py-2">{{ r.purpose ?? '—' }}</td>
                                <td class="px-4 py-2 text-right">{{ r.lines }}</td>
                                <td class="px-4 py-2 text-right">{{ money(r.total) }}</td>
                                <td class="px-4 py-2 text-right">
                                    <Button as-child size="sm" variant="ghost">
                                        <Link :href="route('core.inventory.documents.show', r.id)">{{ t('common.view') }}</Link>
                                    </Button>
                                </td>
                            </tr>
                            <tr v-if="issues.data.length === 0">
                                <td colspan="8" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <Pagination :links="issues.links" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>