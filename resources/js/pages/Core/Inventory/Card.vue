<script setup lang="ts">
import FormSelect from '@/components/FormSelect.vue';
import Pagination from '@/components/Pagination.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface Move {
    id: number;
    date: string;
    store: string | null;
    doc_id: number;
    doc_no: string | null;
    type: string | null;
    note: string | null;
    qty: number;
    unit_cost: number;
    balance: number;
}

const props = defineProps<{
    item: { id: number; code: string | null; name: string; unit: string; category: string | null; min_stock: string | number };
    movements: { data: Move[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    balances: { store: string | null; qty: number; avg_cost: number; value: number }[];
    stores: { id: number; name: string }[];
    filters: { store_id?: string };
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.inventory'), href: '/inventory' },
    { title: props.item.name, href: '#' },
]);

const store = ref(props.filters.store_id ?? '');
watch(store, (v) => router.get(route('core.inventory.items.card', props.item.id), v ? { store_id: v } : {}, { preserveState: true, replace: true }));

const num = (v: number) => v.toLocaleString(undefined, { maximumFractionDigits: 3 });
const money = (v: number) => v.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 4 });
</script>

<template>
    <Head :title="item.name" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ item.name }}</h1>
                    <p class="text-sm text-muted-foreground">{{ [item.code, item.category, item.unit].filter(Boolean).join(' · ') }}</p>
                </div>
                <Button as-child variant="outline"><Link :href="route('core.inventory.index')">{{ t('common.back') }}</Link></Button>
            </div>

            <div class="grid gap-3 md:grid-cols-3">
                <Card v-for="b in balances" :key="b.store ?? ''">
                    <CardContent class="pt-6">
                        <div class="text-sm text-muted-foreground">{{ b.store }}</div>
                        <div class="text-2xl font-semibold">{{ num(b.qty) }} <span class="text-sm font-normal">{{ item.unit }}</span></div>
                        <div class="text-xs text-muted-foreground">{{ t('inventory.avg_cost') }} {{ money(b.avg_cost) }} · {{ t('inventory.value') }} {{ money(b.value) }}</div>
                    </CardContent>
                </Card>
            </div>

            <Card>
                <CardHeader class="flex-row items-center justify-between">
                    <CardTitle>{{ t('inventory.card') }}</CardTitle>
                    <div class="w-56"><FormSelect v-model="store" :placeholder="t('inventory.all_stores')"><option v-for="s in stores" :key="s.id" :value="s.id">{{ s.name }}</option></FormSelect></div>
                </CardHeader>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('inventory.date') }}</th>
                                <th class="px-4 py-2">{{ t('inventory.doc_no') }}</th>
                                <th class="px-4 py-2">{{ t('inventory.store') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('inventory.qty') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('inventory.unit_cost') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('inventory.balance') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="m in movements.data" :key="m.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2">{{ m.date }}</td>
                                <td class="px-4 py-2">
                                    <Link :href="route('core.inventory.documents.show', m.doc_id)" class="font-medium hover:underline">{{ m.doc_no }}</Link>
                                    <div class="text-xs text-muted-foreground">{{ m.type ? t(`enums.stock_doc.${m.type}`) : '' }}{{ m.note ? ` · ${m.note}` : '' }}</div>
                                </td>
                                <td class="px-4 py-2">{{ m.store }}</td>
                                <td class="px-4 py-2 text-right font-medium" :class="m.qty < 0 ? 'text-red-600' : 'text-green-700'">{{ m.qty > 0 ? '+' : '' }}{{ num(m.qty) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(m.unit_cost) }}</td>
                                <td class="px-4 py-2 text-right">{{ num(m.balance) }}</td>
                            </tr>
                            <tr v-if="movements.data.length === 0"><td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                    <Pagination :links="movements.links" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
