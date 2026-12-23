<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormSelect from '@/components/FormSelect.vue';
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
    bill_no: string | null;
    vendor: string | null;
    vendor_id: number;
    building: string | null;
    bill_date: string;
    due_date: string | null;
    description: string | null;
    amount: string;
    paid: string;
    balance: string;
    state: string;
}

const props = defineProps<{
    rows: Row[];
    filters: Record<string, string>;
    pagination: { page: number; per_page: number; total: number; last_page: number };
    totals: { owed: string; overdue: string; bills: number };
    vendors: { id: number; name: string }[];
    buildings: { id: number; name: string }[];
    seesAll: boolean;
    states: string[];
    canPay: boolean;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.payables'), href: '/payables' },
]);

const f = reactive({
    search: props.filters.search ?? '',
    vendor_id: props.filters.vendor_id ?? '',
    building_id: props.filters.building_id ?? '',
    state: props.filters.state ?? '',
    from: props.filters.from ?? '',
    to: props.filters.to ?? '',
});

const go = (page = 1) => {
    const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
    if (page > 1) query.page = String(page);
    router.get(route('core.payables.index'), query, { preserveState: true, replace: true });
};

let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => go(1), 300);
});

const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
const tone: Record<string, string> = {
    open: 'bg-blue-100 text-blue-800',
    partial: 'bg-amber-100 text-amber-800',
    overdue: 'bg-red-100 text-red-800',
    paid: 'bg-green-100 text-green-800',
    cancelled: 'bg-muted text-muted-foreground',
};
</script>

<template>
    <Head :title="t('nav.core.payables')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('nav.core.payables') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('payables.subtitle') }}</p>
                </div>
                <Button v-if="can('core.payables.add')" as-child><Link :href="route('core.payables.create')">{{ t('payables.add') }}</Link></Button>
            </div>

            <div class="grid gap-3 md:grid-cols-3">
                <Card>
                    <CardContent class="pt-4">
                        <div class="text-xs text-muted-foreground">{{ t('payables.we_owe') }}</div>
                        <div class="text-xl font-semibold">{{ money(totals.owed) }}</div>
                        <div class="text-xs text-muted-foreground">{{ t('payables.n_bills', { n: totals.bills }) }}</div>
                    </CardContent>
                </Card>
                <Card :class="{ 'border-red-400': Number(totals.overdue) > 0 }">
                    <CardContent class="pt-4">
                        <div class="text-xs text-muted-foreground">{{ t('payables.overdue') }}</div>
                        <div class="text-xl font-semibold">{{ money(totals.overdue) }}</div>
                        <button v-if="Number(totals.overdue) > 0" class="text-xs underline" @click="f.state = 'overdue'">{{ t('payables.show_overdue') }}</button>
                    </CardContent>
                </Card>
            </div>

            <div class="grid gap-3 md:grid-cols-4">
                <Input v-model="f.search" :placeholder="t('payables.search')" class="md:col-span-2" />
                <FormSelect v-model="f.vendor_id" :placeholder="t('expenses.all_vendors')">
                    <option v-for="v in vendors" :key="v.id" :value="String(v.id)">{{ v.name }}</option>
                </FormSelect>
                <FormSelect v-model="f.building_id" :placeholder="t('common.all_buildings')">
                    <option v-if="seesAll" value="head_office">{{ t('expenses.head_office') }}</option>
                    <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                </FormSelect>
                <FormSelect v-model="f.state" :placeholder="t('common.all_statuses')">
                    <option v-for="s in states" :key="s" :value="s">{{ t(`enums.payable_state.${s}`) }}</option>
                </FormSelect>
                <Input v-model="f.from" type="date" />
                <Input v-model="f.to" type="date" />
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('payables.bill') }}</th>
                                <th class="px-4 py-2">{{ t('expenses.vendor') }}</th>
                                <th class="px-4 py-2">{{ t('units.building') }}</th>
                                <th class="px-4 py-2">{{ t('leases.date') }}</th>
                                <th class="px-4 py-2">{{ t('payables.due_date') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('leases.amount') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('payables.paid') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('payables.balance') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in rows" :key="r.id" class="border-b last:border-0 hover:bg-muted/30" :class="{ 'text-muted-foreground': r.state === 'cancelled' }">
                                <td class="px-4 py-2">
                                    <Link :href="route('core.payables.show', r.id)" class="font-medium underline">{{ r.bill_no ?? '#' + r.id }}</Link>
                                    <div v-if="r.description" class="text-xs text-muted-foreground">{{ r.description }}</div>
                                </td>
                                <td class="px-4 py-2"><Link :href="route('core.vendors.ledger', r.vendor_id)" class="underline">{{ r.vendor }}</Link></td>
                                <td class="px-4 py-2">{{ r.building ?? t('expenses.head_office') }}</td>
                                <td class="px-4 py-2">{{ r.bill_date }}</td>
                                <td class="px-4 py-2">{{ r.due_date ?? '—' }}</td>
                                <td class="px-4 py-2 text-right">{{ money(r.amount) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(r.paid) }}</td>
                                <td class="px-4 py-2 text-right font-medium">{{ money(r.balance) }}</td>
                                <td class="px-4 py-2"><span class="rounded-full px-2 py-0.5 text-xs" :class="tone[r.state]">{{ t(`enums.payable_state.${r.state}`) }}</span></td>
                            </tr>
                            <tr v-if="rows.length === 0"><td colspan="9" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                    <div v-if="pagination.last_page > 1" class="flex items-center justify-between border-t px-4 py-3 text-sm">
                        <span class="text-muted-foreground">{{ pagination.total }} · {{ pagination.page }}/{{ pagination.last_page }}</span>
                        <div class="flex gap-2">
                            <Button size="sm" variant="outline" :disabled="pagination.page <= 1" @click="go(pagination.page - 1)">‹</Button>
                            <Button size="sm" variant="outline" :disabled="pagination.page >= pagination.last_page" @click="go(pagination.page + 1)">›</Button>
                        </div>
                    </div>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
