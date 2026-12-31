<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormSelect from '@/components/FormSelect.vue';
import WhatsAppButton from '@/components/WhatsAppButton.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface Row {
    tenant_id: number;
    tenant: string | null;
    phone: string | null;
    wa: string | null;
    building: string | null;
    building_id: number;
    unit_no: string | null;
    bills: number;
    oldest_due: string;
    total: string;
    current: string;
    d1_30: string;
    d31_60: string;
    d61_90: string;
    d90_plus: string;
    items: DueBill[];
}

interface DueBill {
    id: number;
    bill_no: string;
    month: string;
    due_date: string;
    balance: string;
    bucket: string;
}

const props = defineProps<{
    rows: Row[];
    totals: Record<string, string>;
    advanceHeld: string;
    filters: { building_id?: string };
    buildings: { id: number; name: string }[];
    canReceive: boolean;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.due'), href: '/rental/due' },
]);

const building = ref(props.filters.building_id ?? '');
watch(building, (v) => router.get(route('rental.due.index'), v ? { building_id: v } : {}, { preserveState: true, replace: true }));

const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
const buckets = ['current', 'd1_30', 'd31_60', 'd61_90', 'd90_plus'] as const;

const popup = ref<{ title: string; bills: (DueBill & { tenant: string | null })[] } | null>(null);

const billsFor = (bucket: string | null, rows: Row[] = props.rows) =>
    rows.flatMap((row) => row.items.filter((bill) => bucket === null || bill.bucket === bucket).map((bill) => ({ ...bill, tenant: row.tenant })));

const openSummary = (key: string) => {
    if (Number(props.totals[key]) <= 0) return;
    const bills = billsFor(key === 'total' ? null : key);
    if (bills.length) popup.value = { title: t(`due.${key}`), bills };
};

const openRow = (row: Row, bucket: string) => {
    if (Number(row[bucket as keyof Row]) <= 0) return;
    const bills = billsFor(bucket, [row]);
    if (bills.length) popup.value = { title: `${row.tenant ?? ''} · ${t(`due.${bucket}`)}`, bills };
};
</script>

<template>
    <Head :title="t('nav.rental.due')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h1 class="text-2xl font-semibold">{{ t('nav.rental.due') }}</h1>
                <div class="w-64">
                    <FormSelect v-model="building" :placeholder="t('common.all_buildings')">
                        <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                    </FormSelect>
                </div>
            </div>

            <div class="grid gap-3 md:grid-cols-3 lg:grid-cols-6">
                <Card v-for="k in ['total', ...buckets]" :key="k">
                    <CardContent class="pt-4">
                        <div class="text-xs text-muted-foreground">{{ t(`due.${k}`) }}</div>
                        <button
                            v-if="(k === 'd90_plus' || k === 'total') && Number(totals[k]) > 0"
                            type="button"
                            class="text-lg font-semibold text-red-700 underline-offset-2 hover:underline"
                            @click="openSummary(k)"
                        >
                            {{ money(totals[k]) }}
                        </button>
                        <div v-else class="text-lg font-semibold" :class="{ 'text-red-700': k === 'd90_plus' || k === 'total' }">{{ money(totals[k]) }}</div>
                    </CardContent>
                </Card>
            </div>
            <p v-if="Number(advanceHeld) > 0" class="text-sm text-muted-foreground">{{ t('due.advance_held') }}: {{ money(advanceHeld) }}</p>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('leases.tenant') }}</th>
                                <th class="px-4 py-2">{{ t('units.building') }} / {{ t('units.unit_no') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('due.bills') }}</th>
                                <th v-for="k in buckets" :key="k" class="px-4 py-2 text-right">{{ t(`due.${k}`) }}</th>
                                <th class="px-4 py-2 text-right">{{ t('due.total') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in rows" :key="`${r.tenant_id}-${r.unit_no}`" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2">
                                    <Link :href="route('rental.tenants.ledger', r.tenant_id)" class="font-medium hover:underline">{{ r.tenant }}</Link>
                                    <div class="text-xs text-muted-foreground">{{ r.phone }}</div>
                                </td>
                                <td class="px-4 py-2">{{ r.building }} · {{ r.unit_no }}</td>
                                <td class="px-4 py-2 text-right">{{ r.bills }}</td>
                                <td v-for="k in buckets" :key="k" class="px-4 py-2 text-right" :class="{ 'text-muted-foreground': Number(r[k]) === 0, 'font-semibold text-red-700': k !== 'current' && Number(r[k]) > 0 }">
                                    <button
                                        v-if="k !== 'current' && Number(r[k]) > 0"
                                        type="button"
                                        class="font-semibold text-red-700 underline-offset-2 hover:underline"
                                        @click="openRow(r, k)"
                                    >
                                        {{ money(r[k]) }}
                                    </button>
                                    <template v-else>{{ money(r[k]) }}</template>
                                </td>
                                <td class="px-4 py-2 text-right font-semibold">{{ money(r.total) }}</td>
                                <td class="flex justify-end gap-1 px-4 py-2">
                                    <WhatsAppButton v-if="can('rental.due.whatsapp')" :href="r.wa" compact />
                                    <Button as-child size="sm" variant="outline">
                                        <Link :href="route('rental.tenants.ledger', r.tenant_id)">{{ t('due.statement') }}</Link>
                                    </Button>
                                    <Button v-if="canReceive" as-child size="sm" variant="outline">
                                        <Link :href="route('rental.payments.create', { building_id: r.building_id, tenant_id: r.tenant_id })">{{ t('payments.receive') }}</Link>
                                    </Button>
                                </td>
                            </tr>
                            <tr v-if="rows.length === 0">
                                <td colspan="10" class="px-4 py-8 text-center text-muted-foreground">{{ t('due.none') }}</td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>

        <Dialog :open="!!popup" @update:open="(open) => !open && (popup = null)">
            <DialogContent class="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{{ popup?.title }}</DialogTitle>
                    <DialogDescription>{{ t('due.bill_links') }}</DialogDescription>
                </DialogHeader>
                <ul class="flex flex-col gap-2 text-sm">
                    <li v-for="bill in popup?.bills ?? []" :key="bill.id" class="flex flex-wrap items-center justify-between gap-2 rounded-md border px-3 py-2">
                        <div>
                            <Link :href="route('rental.bills.show', bill.id)" class="font-medium underline">{{ bill.bill_no }}</Link>
                            <div class="text-xs text-muted-foreground">{{ bill.tenant }} · {{ bill.month }} · {{ t('bills.due_date') }} {{ bill.due_date }}</div>
                        </div>
                        <div class="flex items-center gap-3">
                            <span class="font-semibold">{{ money(bill.balance) }}</span>
                            <a :href="route('rental.bills.pdf', bill.id)" target="_blank" class="underline">PDF</a>
                        </div>
                    </li>
                </ul>
                <DialogFooter>
                    <Button type="button" variant="outline" @click="popup = null">{{ t('common.close') }}</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
