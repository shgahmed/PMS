<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormSelect from '@/components/FormSelect.vue';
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
    bill_no: string | null;
    billing_month: string;
    bill_kind?: string;
    tenant: string | null;
    building: string | null;
    unit_no: string | null;
    due_date: string;
    total: string;
    paid_amount: string;
    balance: string;
    status: string;
    overdue: boolean;
}

const props = defineProps<{
    bills: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    totals: { total: string; paid: string; balance: string; drafts: number };
    filters: { month: string; building_id?: string; status?: string; search?: string };
    buildings: { id: number; name: string }[];
    statuses: string[];
    canGenerate: boolean;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.bills'), href: '/rental/bills' },
]);

const f = reactive({
    month: props.filters.month ?? '',
    building_id: props.filters.building_id ?? '',
    status: props.filters.status ?? '',
    search: props.filters.search ?? '',
});

let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
        router.get(route('rental.bills.index'), query, { preserveState: true, replace: true });
    }, 300);
});

const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
const statusLabel = (b: Row) => (b.overdue ? t('enums.bill_status.overdue') : t(`enums.bill_status.${b.status}`));
const statusClass = (b: Row) =>
    b.overdue
        ? 'bg-red-100 text-red-800'
        : ({ paid: 'bg-green-100 text-green-800', partial: 'bg-amber-100 text-amber-800', issued: 'bg-blue-100 text-blue-800', cancelled: 'bg-muted line-through' }[b.status] ?? 'bg-muted');

const canUseMonth = computed(() => Boolean(f.building_id && f.month && f.month !== 'all'));
const canGenerateMonthly = computed(() => props.canGenerate && canUseMonth.value);
const generateMonthly = () => {
    if (!canGenerateMonthly.value) return;
    if (confirm(t('bills.confirm_generate_monthly', { month: f.month }))) {
        router.post(route('rental.bills.generate-monthly'), { building_id: f.building_id, month: f.month }, { preserveScroll: true });
    }
};
const canIssueAll = computed(() => props.canGenerate && props.totals.drafts > 0 && canUseMonth.value);
const issueAll = () => {
    if (confirm(t('bills.confirm_issue_all', { n: props.totals.drafts }))) {
        router.post(route('rental.bills.issue-all'), { building_id: f.building_id, month: f.month }, { preserveScroll: true });
    }
};
</script>

<template>
    <Head :title="t('nav.rental.bills')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h1 class="text-2xl font-semibold">{{ t('nav.rental.bills') }} <span class="text-sm text-muted-foreground">({{ bills.total }})</span></h1>
                <div class="flex gap-2">
                    <Button v-if="canIssueAll && can('rental.bills.issue_all')" variant="secondary" @click="issueAll">{{ t('bills.issue_all') }} ({{ totals.drafts }})</Button>
                    <Button v-if="canGenerateMonthly && can('rental.bills.generate_drafts')" @click="generateMonthly">{{ t('bills.generate_monthly') }}</Button>
                    <Button v-if="canGenerate && f.status === 'draft' && can('rental.bills.generate_bills')" as-child>
                        <Link :href="route('rental.bills.create')">{{ t('bills.generate') }}</Link>
                    </Button>
                </div>
            </div>

            <div class="grid gap-3 md:grid-cols-4">
                <Input type="month" v-model="f.month" />
                <FormSelect v-model="f.building_id" :placeholder="t('common.all_buildings')">
                    <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                </FormSelect>
                <FormSelect v-model="f.status" :placeholder="t('common.all_statuses')">
                    <option v-for="s in statuses" :key="s" :value="s">{{ t(`enums.bill_status.${s}`) }}</option>
                </FormSelect>
                <Input v-model="f.search" :placeholder="t('bills.search')" />
            </div>

            <div class="grid gap-3 md:grid-cols-3">
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('bills.billed') }}</div><div class="text-xl font-semibold">{{ money(totals.total) }}</div></CardContent></Card>
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('bills.collected') }}</div><div class="text-xl font-semibold text-green-700">{{ money(totals.paid) }}</div></CardContent></Card>
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('bills.outstanding') }}</div><div class="text-xl font-semibold text-red-700">{{ money(totals.balance) }}</div></CardContent></Card>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('bills.bill_no') }}</th>
                                <th class="px-4 py-2">{{ t('bills.month') }}</th>
                                <th class="px-4 py-2">{{ t('leases.tenant') }}</th>
                                <th class="px-4 py-2">{{ t('units.building') }} / {{ t('units.unit_no') }}</th>
                                <th class="px-4 py-2">{{ t('bills.due_date') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('bills.total') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('bills.balance') }}</th>
                                <th class="px-4 py-2">{{ t('common.status') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="b in bills.data" :key="b.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2 font-mono text-xs">
                                    <Link :href="route('rental.bills.show', b.id)" class="hover:underline">{{ b.bill_no ?? t('enums.bill_status.draft') }}</Link>
                                </td>
                                <td class="px-4 py-2">
                                    {{ b.billing_month }}
                                    <span v-if="b.bill_kind === 'advance'" class="ml-1 rounded-full bg-muted px-2 py-0.5 text-xs">{{ t('bills.advance') }}</span>
                                </td>
                                <td class="px-4 py-2 font-medium">{{ b.tenant }}</td>
                                <td class="px-4 py-2">{{ b.building }} · {{ b.unit_no }}</td>
                                <td class="px-4 py-2">{{ b.due_date }}</td>
                                <td class="px-4 py-2 text-right">{{ money(b.total) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(b.balance) }}</td>
                                <td class="px-4 py-2"><span class="rounded-full px-2 py-0.5 text-xs" :class="statusClass(b)">{{ statusLabel(b) }}</span></td>
                            </tr>
                            <tr v-if="bills.data.length === 0">
                                <td colspan="8" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <Pagination :links="bills.links" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
