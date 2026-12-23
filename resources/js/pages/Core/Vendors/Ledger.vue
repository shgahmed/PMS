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

interface Entry {
    date: string;
    type: 'bill' | 'payment' | 'direct';
    ref: string;
    text: string | null;
    bill_id: number | null;
    expense_id: number | null;
    billed: string | null;
    paid: string | null;
    direct: string | null;
    balance: string;
}

const props = defineProps<{
    vendor: { id: number; name: string; phone: string | null; contact_person: string | null; type: string; is_active: boolean };
    filters: { from: string; to: string };
    ledger: { opening: string; entries: Entry[]; totals: { billed: string; paid: string; balance: string; overdue: string; direct: string } };
    canPay: boolean;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.vendors'), href: '/vendors' },
    { title: props.vendor.name, href: '#' },
]);

const f = reactive({ from: props.filters.from, to: props.filters.to });
let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
        router.get(route('core.vendors.ledger', props.vendor.id), query, { preserveState: true, replace: true });
    }, 300);
});

const money = (v: string | number | null) => (v === null ? '' : Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 }));
const link = (e: Entry) => (e.type === 'bill' && e.bill_id ? route('core.payables.show', e.bill_id) : e.expense_id ? route('core.expenses.show', e.expense_id) : null);
const printPage = () => window.print();
</script>

<template>
    <Head :title="`${t('payables.ledger')} - ${vendor.name}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ vendor.name }}</h1>
                    <p class="text-sm text-muted-foreground">
                        {{ t('payables.ledger') }} · {{ t(`enums.vendor_type.${vendor.type}`) }}<template v-if="vendor.phone"> · {{ vendor.phone }}</template>
                    </p>
                </div>
                <div class="flex flex-wrap gap-2 print:hidden">
                    <Button as-child variant="outline"><Link :href="route('core.vendors.index')">{{ t('common.back') }}</Link></Button>
                    <Button v-if="can('core.ledger.print')" variant="outline" @click="printPage">{{ t('common.print') }}</Button>
                    <Button v-if="can('core.payables.add')" as-child><Link :href="route('core.payables.create', { vendor_id: vendor.id })">{{ t('payables.add') }}</Link></Button>
                </div>
            </div>

            <div class="grid gap-3 md:grid-cols-4">
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('payables.billed') }}</div><div class="text-xl font-semibold">{{ money(ledger.totals.billed) }}</div></CardContent></Card>
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('payables.paid') }}</div><div class="text-xl font-semibold">{{ money(ledger.totals.paid) }}</div></CardContent></Card>
                <Card :class="{ 'border-amber-400': Number(ledger.totals.balance) > 0 }">
                    <CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('payables.we_owe') }}</div><div class="text-xl font-semibold">{{ money(ledger.totals.balance) }}</div></CardContent>
                </Card>
                <Card :class="{ 'border-red-400': Number(ledger.totals.overdue) > 0 }">
                    <CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('payables.overdue') }}</div><div class="text-xl font-semibold">{{ money(ledger.totals.overdue) }}</div></CardContent>
                </Card>
            </div>

            <div class="flex flex-wrap items-center gap-2 print:hidden">
                <span class="text-sm text-muted-foreground">{{ t('payables.period') }}</span>
                <Input v-model="f.from" type="date" class="w-40" />
                <Input v-model="f.to" type="date" class="w-40" />
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('leases.date') }}</th>
                                <th class="px-4 py-2">{{ t('payables.entry') }}</th>
                                <th class="px-4 py-2">{{ t('payables.reference') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('payables.billed') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('payables.paid') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('payables.balance') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="filters.from" class="border-b bg-muted/20">
                                <td class="px-4 py-2" colspan="5">{{ t('payables.opening') }}</td>
                                <td class="px-4 py-2 text-right font-medium">{{ money(ledger.opening) }}</td>
                            </tr>
                            <tr v-for="(e, i) in ledger.entries" :key="i" class="border-b last:border-0">
                                <td class="px-4 py-2">{{ e.date }}</td>
                                <td class="px-4 py-2">{{ t(`payables.type.${e.type}`) }}</td>
                                <td class="px-4 py-2">
                                    <component :is="link(e) ? Link : 'span'" v-bind="link(e) ? { href: link(e) } : {}" :class="link(e) ? 'underline' : ''">{{ e.ref }}</component>
                                    <div v-if="e.text" class="text-xs text-muted-foreground">{{ e.text }}</div>
                                </td>
                                <td class="px-4 py-2 text-right">{{ money(e.billed) }}</td>
                                <td class="px-4 py-2 text-right">
                                    {{ money(e.paid) }}
                                    <span v-if="e.direct" class="text-muted-foreground" :title="t('payables.direct_hint')">{{ money(e.direct) }} *</span>
                                </td>
                                <td class="px-4 py-2 text-right font-medium">{{ e.type === 'direct' ? '' : money(e.balance) }}</td>
                            </tr>
                            <tr v-if="ledger.entries.length === 0"><td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
            <p v-if="Number(ledger.totals.direct) > 0" class="text-xs text-muted-foreground">* {{ t('payables.direct_hint') }} ({{ money(ledger.totals.direct) }})</p>
        </div>
    </AppLayout>
</template>
