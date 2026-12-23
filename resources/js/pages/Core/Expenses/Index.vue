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
    voucher_no: string;
    date: string;
    building: string | null;
    category: { name: string; name_bn: string | null } | null;
    vendor: string | null;
    description: string | null;
    amount: string;
    payment_method: string;
    status: string;
    creator: string | null;
    has_receipt: boolean;
}

const props = defineProps<{
    expenses: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    filters: Record<string, string>;
    totals: { approved: string; pending_count: number; pending_amount: string };
    buildings: { id: number; name: string }[];
    categories: { id: number; name: string; name_bn: string | null }[];
    vendors: { id: number; name: string }[];
    statuses: string[];
    seesAll: boolean;
    canCreate: boolean;
    canApprove: boolean;
}>();

const { t, locale } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.expenses'), href: '/expenses' },
]);

const f = reactive({
    search: props.filters.search ?? '',
    building_id: props.filters.building_id ?? '',
    category_id: props.filters.category_id ?? '',
    vendor_id: props.filters.vendor_id ?? '',
    status: props.filters.status ?? '',
    from: props.filters.from ?? '',
    to: props.filters.to ?? '',
});

let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
        router.get(route('core.expenses.index'), query, { preserveState: true, replace: true });
    }, 300);
});

const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
const catName = (c: { name: string; name_bn: string | null } | null) => (c ? (locale.value === 'bn' && c.name_bn ? c.name_bn : c.name) : '');
const badge: Record<string, string> = {
    pending: 'bg-amber-100 text-amber-800',
    approved: 'bg-green-100 text-green-800',
    rejected: 'bg-red-100 text-red-800',
    cancelled: 'bg-muted text-muted-foreground',
};
</script>

<template>
    <Head :title="t('nav.core.expenses')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h1 class="text-2xl font-semibold">{{ t('nav.core.expenses') }} <span class="text-sm text-muted-foreground">({{ expenses.total }})</span></h1>
                <div class="flex gap-2">
                    <Button v-if="canApprove && can('core.expenses.categories')" as-child variant="outline"><Link :href="route('core.expenses.categories.index')">{{ t('expenses.categories') }}</Link></Button>
                    <Button v-if="canCreate" as-child><Link :href="route('core.expenses.create')">{{ t('expenses.add') }}</Link></Button>
                </div>
            </div>

            <div class="grid gap-3 md:grid-cols-3">
                <Card>
                    <CardContent class="pt-4">
                        <div class="text-xs text-muted-foreground">{{ t('expenses.approved_total') }}</div>
                        <div class="text-xl font-semibold">{{ money(totals.approved) }}</div>
                    </CardContent>
                </Card>
                <Card :class="{ 'border-amber-400': totals.pending_count > 0 }">
                    <CardContent class="pt-4">
                        <div class="text-xs text-muted-foreground">{{ t('expenses.pending_total') }}</div>
                        <div class="text-xl font-semibold">{{ totals.pending_count }} · {{ money(totals.pending_amount) }}</div>
                        <button v-if="totals.pending_count > 0" class="text-xs underline" @click="f.status = 'pending'">{{ t('expenses.show_pending') }}</button>
                    </CardContent>
                </Card>
            </div>

            <div class="grid gap-3 md:grid-cols-4">
                <Input v-model="f.search" :placeholder="t('expenses.search')" class="md:col-span-2" />
                <FormSelect v-model="f.building_id" :placeholder="t('common.all_buildings')">
                    <option v-if="seesAll" value="head_office">{{ t('expenses.head_office') }}</option>
                    <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                </FormSelect>
                <FormSelect v-model="f.status" :placeholder="t('common.all_statuses')">
                    <option v-for="s in statuses" :key="s" :value="s">{{ t(`enums.expense_status.${s}`) }}</option>
                </FormSelect>
                <FormSelect v-model="f.category_id" :placeholder="t('expenses.all_categories')">
                    <option v-for="c in categories" :key="c.id" :value="String(c.id)">{{ catName(c) }}</option>
                </FormSelect>
                <FormSelect v-model="f.vendor_id" :placeholder="t('expenses.all_vendors')">
                    <option v-for="v in vendors" :key="v.id" :value="String(v.id)">{{ v.name }}</option>
                </FormSelect>
                <Input type="date" v-model="f.from" />
                <Input type="date" v-model="f.to" />
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('expenses.voucher') }}</th>
                                <th class="px-4 py-2">{{ t('leases.date') }}</th>
                                <th class="px-4 py-2">{{ t('units.building') }}</th>
                                <th class="px-4 py-2">{{ t('expenses.category') }}</th>
                                <th class="px-4 py-2">{{ t('expenses.vendor') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('leases.amount') }}</th>
                                <th class="px-4 py-2">{{ t('common.status') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in expenses.data" :key="r.id" class="border-b last:border-0 hover:bg-muted/30" :class="{ 'text-muted-foreground': r.status === 'cancelled' || r.status === 'rejected' }">
                                <td class="px-4 py-2 font-mono text-xs">
                                    <Link :href="route('core.expenses.show', r.id)" class="hover:underline">{{ r.voucher_no }}</Link>
                                    <span v-if="r.has_receipt" title="receipt"> 📎</span>
                                </td>
                                <td class="px-4 py-2">{{ r.date }}</td>
                                <td class="px-4 py-2">{{ r.building ?? t('expenses.head_office') }}</td>
                                <td class="px-4 py-2">
                                    {{ catName(r.category) }}
                                    <div v-if="r.description" class="max-w-64 truncate text-xs text-muted-foreground">{{ r.description }}</div>
                                </td>
                                <td class="px-4 py-2">{{ r.vendor }}</td>
                                <td class="px-4 py-2 text-right" :class="{ 'line-through': r.status === 'cancelled' || r.status === 'rejected' }">{{ money(r.amount) }}</td>
                                <td class="px-4 py-2"><span class="rounded-full px-2 py-0.5 text-xs" :class="badge[r.status]">{{ t(`enums.expense_status.${r.status}`) }}</span></td>
                            </tr>
                            <tr v-if="expenses.data.length === 0"><td colspan="7" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                    <Pagination :links="expenses.links" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
