<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    tenant: { id: number; name: string; phone: string };
    rows: { date: string; ref: string | null; type: string; link: string; description: string; debit: string; credit: string; balance: string }[];
    balance: string;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.due'), href: '/rental/due' },
    { title: props.tenant.name, href: '#' },
]);

const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
const print = () => window.print();
</script>

<template>
    <Head :title="`${t('due.ledger')} - ${tenant.name}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('due.ledger') }}</h1>
                    <p class="text-sm">{{ tenant.name }} ({{ tenant.phone }})</p>
                </div>
                <Button v-if="can('rental.due.print')" variant="outline" class="print:hidden" @click="print">{{ t('common.print') }}</Button>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('leases.date') }}</th>
                                <th class="px-4 py-2">{{ t('due.reference') }}</th>
                                <th class="px-4 py-2">{{ t('bills.description') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('due.debit') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('due.credit') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('bills.balance') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(r, i) in rows" :key="i" class="border-b last:border-0">
                                <td class="px-4 py-2">{{ r.date }}</td>
                                <td class="px-4 py-2 font-mono text-xs"><Link :href="r.link" class="underline print:no-underline">{{ r.ref }}</Link></td>
                                <td class="px-4 py-2">{{ r.description }}</td>
                                <td class="px-4 py-2 text-right">{{ Number(r.debit) ? money(r.debit) : '' }}</td>
                                <td class="px-4 py-2 text-right text-green-700">{{ Number(r.credit) ? money(r.credit) : '' }}</td>
                                <td class="px-4 py-2 text-right">{{ money(r.balance) }}</td>
                            </tr>
                            <tr v-if="rows.length === 0"><td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                        <tfoot v-if="rows.length">
                            <tr class="border-t font-semibold"><td colspan="5" class="px-4 py-2 text-right">{{ t('due.outstanding') }}</td><td class="px-4 py-2 text-right">{{ money(balance) }}</td></tr>
                        </tfoot>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
