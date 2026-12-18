<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface OpenBill {
    id: number;
    bill_no: string | null;
    billing_month: string;
    unit_no: string | null;
    due_date: string;
    balance: string;
    overdue: boolean;
}

const props = defineProps<{
    buildings: { id: number; name: string }[];
    tenants: { id: number; name: string; phone: string }[];
    openBills: OpenBill[];
    selected: { building_id: number | null; tenant_id: number | null; bill_id: number | null };
    methods: string[];
    today: string;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.payments'), href: '/rental/payments' },
    { title: t('payments.receive'), href: '#' },
]);

const form = useForm({
    building_id: (props.selected.building_id ?? '') as number | string,
    tenant_id: (props.selected.tenant_id ?? '') as number | string,
    bill_id: (props.selected.bill_id ?? '') as number | string,
    amount: '',
    date: props.today,
    method: 'cash',
    ref_no: '',
    note: '',
});

const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
const totalDue = computed(() => props.openBills.reduce((s, b) => s + Number(b.balance), 0));

// Selecting building / tenant reloads the dependent lists from the server.
function reload() {
    router.get(
        route('rental.payments.create'),
        { building_id: form.building_id || undefined, tenant_id: form.tenant_id || undefined, bill_id: form.bill_id || undefined },
        { preserveState: true, replace: true, only: ['tenants', 'openBills', 'selected'] },
    );
}
watch(
    () => form.building_id,
    (v, old) => {
        if (v !== old) {
            form.tenant_id = '';
            form.bill_id = '';
            reload();
        }
    },
);
watch(
    () => form.tenant_id,
    () => {
        form.bill_id = '';
        reload();
    },
);

// Prefill the amount with the chosen bill's balance (immediate for deep links with bill_id).
watch(
    () => [form.bill_id, props.openBills],
    () => {
        const b = props.openBills.find((x) => x.id === Number(form.bill_id));
        if (b && !form.amount) form.amount = b.balance;
    },
    { immediate: true },
);

const submit = () => form.post(route('rental.payments.store'));
</script>

<template>
    <Head :title="t('payments.receive')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <form class="flex flex-col gap-4 p-4" @submit.prevent="submit">
            <h1 class="text-2xl font-semibold">{{ t('payments.receive') }}</h1>

            <Card>
                <CardContent class="grid gap-4 pt-6 md:grid-cols-2">
                    <FormField :label="t('units.building')" for="building_id" :error="form.errors.building_id">
                        <FormSelect id="building_id" v-model="form.building_id" :placeholder="t('common.select')">
                            <option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('leases.tenant')" for="tenant_id" :error="form.errors.tenant_id">
                        <FormSelect id="tenant_id" v-model="form.tenant_id" :placeholder="t('common.select')" :disabled="!form.building_id">
                            <option v-for="x in tenants" :key="x.id" :value="x.id">{{ x.name }} — {{ x.phone }}</option>
                        </FormSelect>
                    </FormField>
                </CardContent>
            </Card>

            <Card v-if="form.tenant_id">
                <CardHeader class="flex-row items-center justify-between space-y-0">
                    <CardTitle>{{ t('payments.open_bills') }}</CardTitle>
                    <span class="text-sm">{{ t('due.total') }}: <b>{{ money(totalDue) }}</b></span>
                </CardHeader>
                <CardContent class="p-0">
                    <table class="w-full text-sm">
                        <tbody>
                            <tr v-for="b in openBills" :key="b.id" class="border-t">
                                <td class="px-4 py-2"><input type="radio" :value="b.id" v-model="form.bill_id" /></td>
                                <td class="px-4 py-2 font-mono text-xs">{{ b.bill_no }}</td>
                                <td class="px-4 py-2">{{ b.billing_month }} · {{ b.unit_no }}</td>
                                <td class="px-4 py-2" :class="{ 'text-red-700': b.overdue }">{{ b.due_date }}</td>
                                <td class="px-4 py-2 text-right">{{ money(b.balance) }}</td>
                            </tr>
                            <tr v-if="openBills.length === 0"><td class="px-4 py-4 text-center text-muted-foreground">{{ t('payments.no_open_bills') }}</td></tr>
                        </tbody>
                    </table>
                    <p class="border-t px-4 py-2 text-xs text-muted-foreground">{{ t('payments.allocation_hint') }}</p>
                </CardContent>
            </Card>

            <Card v-if="form.tenant_id">
                <CardContent class="grid gap-4 pt-6 md:grid-cols-3">
                    <FormField :label="t('leases.amount')" for="amount" :error="form.errors.amount"><Input id="amount" type="number" step="0.01" min="0" v-model="form.amount" required /></FormField>
                    <FormField :label="t('leases.date')" for="date" :error="form.errors.date"><Input id="date" type="date" :max="today" v-model="form.date" required /></FormField>
                    <FormField :label="t('leases.method')" for="method" :error="form.errors.method">
                        <FormSelect id="method" v-model="form.method">
                            <option v-for="m in methods" :key="m" :value="m">{{ t(`enums.method.${m}`) }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('payments.ref_no')" for="ref_no" :error="form.errors.ref_no"><Input id="ref_no" v-model="form.ref_no" /></FormField>
                    <FormField :label="t('common.notes')" for="note" :error="form.errors.note" class="md:col-span-2"><Input id="note" v-model="form.note" /></FormField>
                </CardContent>
            </Card>

            <div class="flex gap-2">
                <Button type="submit" :disabled="form.processing || !form.tenant_id">{{ t('payments.receive') }}</Button>
                <Button as-child variant="outline"><Link :href="route('rental.payments.index')">{{ t('common.cancel') }}</Link></Button>
            </div>
        </form>
    </AppLayout>
</template>
