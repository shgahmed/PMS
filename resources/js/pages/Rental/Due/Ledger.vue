<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface Row {
    date: string;
    type: 'bill' | 'payment' | 'deposit';
    deposit_type: string | null;
    advance: boolean;
    ref: string | null;
    link: string | null;
    description: string;
    debit: string;
    credit: string;
    deposit: string;
    balance: string;
    deposit_balance: string;
}

const props = defineProps<{
    tenant: { id: number; name: string; phone: string };
    filters: { from: string; to: string };
    statement: {
        opening: string;
        opening_deposit: string;
        billed: string;
        paid: string;
        deposit_held: string;
        balance: string;
        rows: Row[];
    };
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.tenants'), href: '/rental/tenants' },
    { title: props.tenant.name, href: route('rental.tenants.show', props.tenant.id) },
    { title: t('due.statement'), href: '#' },
]);

const f = reactive({ from: props.filters.from, to: props.filters.to });
let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
        router.get(route('rental.tenants.ledger', props.tenant.id), query, { preserveState: true, replace: true });
    }, 300);
});

const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
const print = () => window.print();
const period = computed(() => {
    if (!props.filters.from && !props.filters.to) return t('due.all_dates');
    return `${props.filters.from || '…'} → ${props.filters.to || '…'}`;
});
const typeLabel = (row: Row) => {
    if (row.type === 'deposit') return t(`due.deposit_${row.deposit_type}`);
    if (row.type === 'bill' && row.advance) return t('bills.advance');
    return t(`due.type_${row.type}`);
};
const showOpening = computed(() => !!props.filters.from);
</script>

<template>
    <Head :title="`${t('due.statement')} - ${tenant.name}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('due.statement') }}</h1>
                    <p class="text-sm">
                        <Link :href="route('rental.tenants.show', tenant.id)" class="underline print:no-underline">{{ tenant.name }}</Link>
                        ({{ tenant.phone }})
                    </p>
                    <p class="text-sm text-muted-foreground">{{ t('due.period') }}: {{ period }}</p>
                </div>
                <div class="flex flex-wrap gap-2 print:hidden">
                    <Button as-child variant="outline"><Link :href="route('rental.tenants.show', tenant.id)">{{ t('common.back') }}</Link></Button>
                    <Button v-if="can('rental.due.print')" variant="outline" @click="print">{{ t('common.print') }}</Button>
                </div>
            </div>

            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('due.opening') }}</div><div class="text-lg font-semibold">{{ money(statement.opening) }}</div></CardContent></Card>
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('due.debit') }}</div><div class="text-lg font-semibold">{{ money(statement.billed) }}</div></CardContent></Card>
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('due.credit') }}</div><div class="text-lg font-semibold">{{ money(statement.paid) }}</div></CardContent></Card>
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('due.outstanding') }}</div><div class="text-lg font-semibold">{{ money(statement.balance) }}</div></CardContent></Card>
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('due.deposit_held') }}</div><div class="text-lg font-semibold">{{ money(statement.deposit_held) }}</div></CardContent></Card>
            </div>

            <div class="flex flex-wrap items-center gap-2 print:hidden">
                <span class="text-sm text-muted-foreground">{{ t('due.period') }}</span>
                <Input v-model="f.from" type="date" class="w-40" :aria-label="t('due.from')" />
                <Input v-model="f.to" type="date" class="w-40" :aria-label="t('due.to')" />
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('leases.date') }}</th>
                                <th class="px-4 py-2">{{ t('due.entry') }}</th>
                                <th class="px-4 py-2">{{ t('due.reference') }}</th>
                                <th class="px-4 py-2">{{ t('bills.description') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('due.debit') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('due.credit') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('due.outstanding') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('due.deposit') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('due.deposit_held') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="showOpening" class="border-b bg-muted/20">
                                <td class="px-4 py-2" colspan="6">{{ t('due.opening') }}</td>
                                <td class="px-4 py-2 text-right font-medium">{{ money(statement.opening) }}</td>
                                <td class="px-4 py-2"></td>
                                <td class="px-4 py-2 text-right font-medium">{{ money(statement.opening_deposit) }}</td>
                            </tr>
                            <tr v-for="(r, i) in statement.rows" :key="i" class="border-b last:border-0">
                                <td class="px-4 py-2 whitespace-nowrap">{{ r.date }}</td>
                                <td class="px-4 py-2">{{ typeLabel(r) }}</td>
                                <td class="px-4 py-2 font-mono text-xs">
                                    <Link v-if="r.link" :href="r.link" class="underline print:no-underline">{{ r.ref }}</Link>
                                    <span v-else>{{ r.ref }}</span>
                                </td>
                                <td class="px-4 py-2">{{ r.description }}</td>
                                <td class="px-4 py-2 text-right">{{ Number(r.debit) ? money(r.debit) : '' }}</td>
                                <td class="px-4 py-2 text-right text-green-700">{{ Number(r.credit) ? money(r.credit) : '' }}</td>
                                <td class="px-4 py-2 text-right">{{ money(r.balance) }}</td>
                                <td class="px-4 py-2 text-right">{{ Number(r.deposit) ? money(r.deposit) : '' }}</td>
                                <td class="px-4 py-2 text-right">{{ money(r.deposit_balance) }}</td>
                            </tr>
                            <tr v-if="statement.rows.length === 0 && !showOpening">
                                <td colspan="9" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
