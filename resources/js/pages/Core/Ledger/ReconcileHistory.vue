<script setup lang="ts">
import LedgerTabs from '@/components/LedgerTabs.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link } from '@inertiajs/vue3';
import { usePermission } from '@/composables/usePermission';
import { computed } from 'vue';

const { can } = usePermission();
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    bank: { id: number; name: string };
    items: { id: number; statement_date: string; balance: string; final: boolean; at: string | null; by: string | null; note: string | null }[];
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.ledger'), href: '/accounting' },
    { title: t('ledger.tabs.banks'), href: '/accounting/banks' },
    { title: props.bank.name, href: '#' },
]);
const money = (v: string) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
</script>

<template>
    <Head :title="bank.name" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex items-center justify-between gap-2">
                <h1 class="text-2xl font-semibold">{{ bank.name }}</h1>
                <Button variant="outline" as-child><Link :href="route('core.ledger.banks')">{{ t('ledger.back') }}</Link></Button>
            </div>
            <LedgerTabs active="banks" />
            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-3 py-2">{{ t('ledger.statement_date') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('ledger.statement_balance') }}</th>
                                <th class="px-3 py-2">{{ t('ledger.status') }}</th>
                                <th class="px-3 py-2">{{ t('ledger.memo') }}</th>
                                <th class="px-3 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="i in items" :key="i.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-3 py-1.5">{{ i.statement_date }}</td>
                                <td class="px-3 py-1.5 text-right">{{ money(i.balance) }}</td>
                                <td class="px-3 py-1.5">{{ i.final ? t('ledger.finalized_by', { at: i.at, by: i.by ?? '' }) : t('ledger.draft') }}</td>
                                <td class="px-3 py-1.5">{{ i.note }}</td>
                                <td class="px-3 py-1.5 text-right"><Link v-if="can('core.ledger.continue_reconciliation')" :href="route('core.ledger.banks.reconcile', i.id)" class="underline">{{ t('ledger.open') }}</Link></td>
                            </tr>
                            <tr v-if="items.length === 0"><td colspan="5" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>