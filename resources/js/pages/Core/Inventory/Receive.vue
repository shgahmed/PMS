<script setup lang="ts">
import InventoryActionButtons from '@/components/inventory/InventoryActionButtons.vue';
import InventoryTabs from '@/components/inventory/InventoryTabs.vue';
import Pagination from '@/components/Pagination.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

interface OrderRow {
    id: number;
    po_no: string;
    status: string;
    order_date: string;
    expected_on: string | null;
    vendor: string | null;
    store: string | null;
    remaining_lines: number;
    remaining_qty: number;
}

interface ReceiptRow {
    id: number;
    doc_no: string;
    date: string;
    store: string | null;
    vendor: string | null;
    po_no: string | null;
    lines: number;
    total: number;
    by: string | null;
}

defineProps<{
    orders: { data: OrderRow[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    receipts: { data: ReceiptRow[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    can: { receive: boolean };
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.inventory'), href: '/inventory' },
    { title: t('inventory.receive'), href: '#' },
]);

const money = (v: number) => v.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const qty = (v: number) => v.toLocaleString(undefined, { maximumFractionDigits: 3 });
const badge = (s: string) =>
    ({
        approved: 'bg-blue-100 text-blue-800',
        partial: 'bg-indigo-100 text-indigo-800',
    })[s] ?? 'bg-muted';
</script>

<template>
    <Head :title="t('inventory.receive')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h1 class="text-2xl font-semibold">{{ t('nav.core.inventory') }}</h1>
                <InventoryActionButtons active="receive" />
            </div>
            <InventoryTabs active="receive" />

            <Card>
                <CardHeader class="pb-2">
                    <CardTitle class="text-base">{{ t('inventory.ready_to_receive') }}</CardTitle>
                </CardHeader>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('po.number') }}</th>
                                <th class="px-4 py-2">{{ t('contracts.vendor') }}</th>
                                <th class="px-4 py-2">{{ t('po.deliver_to') }}</th>
                                <th class="px-4 py-2">{{ t('po.order_date') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('inventory.remaining_items') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('inventory.remaining_qty') }}</th>
                                <th class="px-4 py-2">{{ t('common.status') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in orders.data" :key="r.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2 font-medium">
                                    <Link :href="route('core.purchasing.show', r.id)" class="hover:underline">{{ r.po_no }}</Link>
                                </td>
                                <td class="px-4 py-2">{{ r.vendor }}</td>
                                <td class="px-4 py-2">{{ r.store }}</td>
                                <td class="px-4 py-2">
                                    {{ r.order_date }}
                                    <div v-if="r.expected_on" class="text-xs text-muted-foreground">{{ t('po.expected') }}: {{ r.expected_on }}</div>
                                </td>
                                <td class="px-4 py-2 text-right">{{ r.remaining_lines }}</td>
                                <td class="px-4 py-2 text-right">{{ qty(r.remaining_qty) }}</td>
                                <td class="px-4 py-2">
                                    <span class="rounded-full px-2 py-0.5 text-xs" :class="badge(r.status)">{{ t(`enums.po_status.${r.status}`) }}</span>
                                </td>
                                <td class="px-4 py-2 text-right">
                                    <Button v-if="can.receive" as-child size="sm" variant="outline">
                                        <Link :href="route('core.purchasing.show', r.id)">{{ t('inventory.receive') }}</Link>
                                    </Button>
                                    <Button v-else as-child size="sm" variant="ghost">
                                        <Link :href="route('core.purchasing.show', r.id)">{{ t('common.view') }}</Link>
                                    </Button>
                                </td>
                            </tr>
                            <tr v-if="orders.data.length === 0">
                                <td colspan="8" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <Pagination :links="orders.links" />
                </CardContent>
            </Card>

            <Card>
                <CardHeader class="pb-2">
                    <CardTitle class="text-base">{{ t('inventory.recent_receipts') }}</CardTitle>
                </CardHeader>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('inventory.doc_no') }}</th>
                                <th class="px-4 py-2">{{ t('inventory.date') }}</th>
                                <th class="px-4 py-2">{{ t('inventory.store') }}</th>
                                <th class="px-4 py-2">{{ t('inventory.vendor') }}</th>
                                <th class="px-4 py-2">{{ t('inventory.po_ref') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('inventory.lines') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('inventory.value') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in receipts.data" :key="r.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2 font-medium">{{ r.doc_no }}</td>
                                <td class="px-4 py-2">{{ r.date }}</td>
                                <td class="px-4 py-2">{{ r.store }}</td>
                                <td class="px-4 py-2">{{ r.vendor ?? '—' }}</td>
                                <td class="px-4 py-2">{{ r.po_no ?? '—' }}</td>
                                <td class="px-4 py-2 text-right">{{ r.lines }}</td>
                                <td class="px-4 py-2 text-right">{{ money(r.total) }}</td>
                                <td class="px-4 py-2 text-right">
                                    <Button as-child size="sm" variant="ghost">
                                        <Link :href="route('core.inventory.documents.show', r.id)">{{ t('common.view') }}</Link>
                                    </Button>
                                </td>
                            </tr>
                            <tr v-if="receipts.data.length === 0">
                                <td colspan="8" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <Pagination :links="receipts.links" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>