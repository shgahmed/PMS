<script setup lang="ts">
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
    issue_date: string | null;
    due_date: string;
    total: string;
    balance: string;
    status: string;
    overdue: boolean;
}

const props = defineProps<{
    invoices: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    filters: { month: string; building_id?: string; search?: string };
    buildings: { id: number; name: string }[];
    customer: boolean;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.invoices'), href: '/rental/invoices' },
]);

const f = reactive({
    month: props.filters.month ?? '',
    building_id: props.filters.building_id ?? '',
    search: props.filters.search ?? '',
});

let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
        router.get(route('rental.invoices.index'), query, { preserveState: true, replace: true });
    }, 300);
});

const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
const pdfQuery = computed(() => {
    const query = new URLSearchParams();
    if (f.month) query.set('month', f.month);
    if (f.building_id) query.set('building_id', f.building_id);
    if (f.search) query.set('search', f.search);
    const text = query.toString();
    return text ? `?${text}` : '';
});
</script>

<template>
    <Head :title="t('nav.rental.invoices')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h1 class="text-2xl font-semibold">{{ t('nav.rental.invoices') }} <span class="text-sm text-muted-foreground">({{ invoices.total }})</span></h1>
                <Button as-child variant="outline">
                    <a :href="route('rental.invoices.pdf') + pdfQuery" target="_blank">{{ t('common.print') }}</a>
                </Button>
            </div>

            <div class="grid gap-3" :class="customer ? 'md:grid-cols-2' : 'md:grid-cols-3'">
                <Input type="month" v-model="f.month" />
                <FormSelect v-if="!customer" v-model="f.building_id" :placeholder="t('common.all_buildings')">
                    <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                </FormSelect>
                <Input v-model="f.search" :placeholder="t('bills.search')" />
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('bills.bill_no') }}</th>
                                <th class="px-4 py-2">{{ t('bills.month') }}</th>
                                <th v-if="!customer" class="px-4 py-2">{{ t('leases.tenant') }}</th>
                                <th class="px-4 py-2">{{ t('units.building') }} / {{ t('units.unit_no') }}</th>
                                <th class="px-4 py-2">{{ t('bills.due_date') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('bills.total') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('bills.balance') }}</th>
                                <th class="px-4 py-2">{{ t('common.status') }}</th>
                                <th class="px-4 py-2">{{ t('common.print') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in invoices.data" :key="row.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2 font-mono text-xs">
                                    <Link :href="route('rental.bills.show', row.id)" class="hover:underline">{{ row.bill_no }}</Link>
                                </td>
                                <td class="px-4 py-2">
                                    {{ row.billing_month }}
                                    <span v-if="row.bill_kind === 'advance'" class="ml-1 rounded-full bg-muted px-2 py-0.5 text-xs">{{ t('bills.advance') }}</span>
                                </td>
                                <td v-if="!customer" class="px-4 py-2 font-medium">{{ row.tenant }}</td>
                                <td class="px-4 py-2">{{ row.building }} · {{ row.unit_no }}</td>
                                <td class="px-4 py-2">{{ row.due_date }}</td>
                                <td class="px-4 py-2 text-right">{{ money(row.total) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(row.balance) }}</td>
                                <td class="px-4 py-2">{{ t(`enums.bill_status.${row.overdue ? 'overdue' : row.status}`) }}</td>
                                <td class="px-4 py-2">
                                    <a :href="route('rental.bills.pdf', row.id)" target="_blank" class="underline">PDF</a>
                                </td>
                            </tr>
                            <tr v-if="invoices.data.length === 0">
                                <td :colspan="customer ? 8 : 9" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <Pagination :links="invoices.links" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
