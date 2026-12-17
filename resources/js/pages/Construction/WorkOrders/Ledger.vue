<script setup lang="ts">
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    project: { id: number; code: string; name: string };
    rows: { vendor_id: number; vendor: string; orders: number; total: number; billed: number; net_billed: number; paid: number; unpaid: number; retention_held: number; advance_open: number; committed: number }[];
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('wo.title'), href: route('construction.workorders.index', { project: props.project.id }) },
    { title: t('wo.ledger'), href: '#' },
]);
const money = (v: number) => Number(v).toLocaleString(undefined, { maximumFractionDigits: 0 });
const sum = (k: keyof (typeof props.rows)[number]) => props.rows.reduce((s, r) => s + Number(r[k]), 0);
const cols = ['total', 'billed', 'net_billed', 'paid', 'unpaid', 'retention_held', 'advance_open', 'committed'] as const;
const heads: Record<(typeof cols)[number], string> = { total: 'wo.total', billed: 'wo.billed_value', net_billed: 'wo.net', paid: 'wo.paid', unpaid: 'wo.unpaid', retention_held: 'wo.retention_held', advance_open: 'wo.ledger_advance_open', committed: 'wo.committed' };
</script>

<template>
    <Head :title="`${t('wo.ledger')} - ${project.name}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div>
                <h1 class="text-2xl font-semibold">{{ t('wo.ledger') }}<span class="ml-2 text-base font-normal text-muted-foreground">{{ project.name }}</span></h1>
                <p class="text-sm text-muted-foreground">{{ t('wo.ledger_hint') }}</p>
            </div>
            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left"><tr>
                            <th class="px-4 py-2">{{ t('wo.contractor') }}</th><th class="px-4 py-2 text-right">{{ t('wo.ledger_orders') }}</th>
                            <th v-for="c in cols" :key="c" class="px-4 py-2 text-right">{{ t(heads[c]) }}</th>
                        </tr></thead>
                        <tbody>
                            <tr v-for="r in rows" :key="r.vendor_id" class="border-b last:border-0">
                                <td class="px-4 py-2 font-medium">{{ r.vendor }}</td><td class="px-4 py-2 text-right">{{ r.orders }}</td>
                                <td v-for="c in cols" :key="c" class="px-4 py-2 text-right">{{ money(r[c]) }}</td>
                            </tr>
                            <tr v-if="rows.length === 0"><td :colspan="2 + cols.length" class="px-4 py-8 text-center text-muted-foreground">{{ t('wo.empty') }}</td></tr>
                        </tbody>
                        <tfoot v-if="rows.length" class="border-t bg-muted/30 font-medium"><tr>
                            <td class="px-4 py-2">{{ t('wo.totals') }}</td><td class="px-4 py-2 text-right">{{ sum('orders') }}</td>
                            <td v-for="c in cols" :key="c" class="px-4 py-2 text-right">{{ money(sum(c)) }}</td>
                        </tr></tfoot>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>