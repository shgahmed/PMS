<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    expense: Record<string, any> | null;
    bill: { id: number; bill_no: string | null; vendor_id: number; vendor: string | null; building_id: number | null; description: string | null; left: string } | null;
    buildings: { id: number; name: string }[];
    categories: { id: number; name: string; name_bn: string | null; type: string }[];
    vendors: { id: number; name: string }[];
    methods: string[];
    pettyAccounts: { id: number; building_id: number | null; holder: string; balance: string }[];
    seesAll: boolean;
    today: string;
    autoLimit: string;
    canApprove: boolean;
}>();

const { t, locale } = useI18n();
const page = usePage();
const editing = computed(() => props.expense !== null);
const title = computed(() => (editing.value ? t('expenses.edit') : t('expenses.add')));
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.expenses'), href: '/expenses' },
    { title: title.value, href: '#' },
]);

const e = props.expense;
const form = useForm({
    building_id: (e?.building_id ?? props.bill?.building_id ?? (props.seesAll ? '' : (props.buildings[0]?.id ?? ''))) as number | string,
    category_id: (e?.category_id ?? '') as number | string,
    vendor_id: (e?.vendor_id ?? props.bill?.vendor_id ?? '') as number | string,
    vendor_bill_id: (e?.vendor_bill_id ?? props.bill?.id ?? '') as number | string,
    date: e?.date ?? props.today,
    description: e?.description ?? (props.bill ? (props.bill.description ? `Payment: ${props.bill.description}` : `Payment of bill ${props.bill.bill_no ?? props.bill.id}`) : ''),
    amount: e?.amount ?? props.bill?.left ?? '',
    payment_method: e?.payment_method ?? 'cash',
    petty_cash_account_id: (e?.petty_cash_account_id ?? '') as number | string,
    notes: e?.notes ?? '',
    receipt: null as File | null,
});

const catName = (c: { name: string; name_bn: string | null }) => (locale.value === 'bn' && c.name_bn ? c.name_bn : c.name);

// Only the petty cash accounts of the chosen building (or head office) can pay for it.
const accounts = computed(() => props.pettyAccounts.filter((a) => (a.building_id ?? '') === (form.building_id === '' ? '' : Number(form.building_id))));
watch(
    () => [form.building_id, form.payment_method],
    () => {
        if (!accounts.value.some((a) => a.id === Number(form.petty_cash_account_id))) {
            form.petty_cash_account_id = accounts.value.length === 1 ? accounts.value[0].id : '';
        }
    },
    { immediate: true },
);

const needsApproval = computed(() => !props.canApprove && Number(form.amount) > Number(props.autoLimit));
const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
const pageErrors = computed(() => Object.entries((page.props.errors ?? {}) as Record<string, string>).filter(([k]) => k === 'status' || k === 'vendor_bill_id').map(([, m]) => m));

const onFile = (ev: Event) => (form.receipt = (ev.target as HTMLInputElement).files?.[0] ?? null);

const submit = () => {
    if (editing.value) {
        form.transform((d) => ({ ...d, _method: 'put' })).post(route('core.expenses.update', props.expense!.id), { forceFormData: true });
    } else {
        form.post(route('core.expenses.store'), { forceFormData: true });
    }
};
</script>

<template>
    <Head :title="title" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <form class="flex flex-col gap-4 p-4" @submit.prevent="submit">
            <h1 class="text-2xl font-semibold">{{ title }}</h1>
            <p v-if="bill" class="rounded-md bg-blue-50 px-3 py-2 text-sm text-blue-900">{{ t('payables.paying', { no: bill.bill_no ?? '#' + bill.id, vendor: bill.vendor ?? '', left: money(bill.left) }) }}</p>
            <p v-for="(m, i) in pageErrors" :key="i" class="rounded-md bg-red-100 px-3 py-2 text-sm text-red-800">{{ m }}</p>

            <Card>
                <CardContent class="grid gap-4 pt-6 md:grid-cols-2">
                    <FormField :label="t('units.building')" for="building_id" :error="form.errors.building_id">
                        <FormSelect id="building_id" v-model="form.building_id" :disabled="!!bill && bill.building_id !== null" :placeholder="seesAll ? t('expenses.head_office') : t('common.select')">
                            <option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('expenses.category')" for="category_id" :error="form.errors.category_id">
                        <FormSelect id="category_id" v-model="form.category_id" :placeholder="t('common.select')">
                            <option v-for="c in categories" :key="c.id" :value="c.id">{{ catName(c) }}{{ c.type === 'capital' ? ` (${t('enums.category_type.capital')})` : '' }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('expenses.vendor')" for="vendor_id" :error="form.errors.vendor_id">
                        <FormSelect id="vendor_id" v-model="form.vendor_id" :disabled="!!bill" :placeholder="t('expenses.no_vendor')">
                            <option v-for="v in vendors" :key="v.id" :value="v.id">{{ v.name }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('leases.date')" for="date" :error="form.errors.date"><Input id="date" type="date" :max="today" v-model="form.date" required /></FormField>

                    <FormField :label="t('leases.amount')" for="amount" :error="form.errors.amount">
                        <Input id="amount" type="number" step="0.01" min="0" v-model="form.amount" required />
                        <p v-if="needsApproval" class="text-xs text-amber-700">{{ t('expenses.needs_approval', { limit: money(autoLimit) }) }}</p>
                    </FormField>
                    <FormField :label="t('expenses.payment_method')" for="payment_method" :error="form.errors.payment_method">
                        <FormSelect id="payment_method" v-model="form.payment_method">
                            <option v-for="m in methods" :key="m" :value="m">{{ t(`enums.expense_method.${m}`) }}</option>
                        </FormSelect>
                    </FormField>

                    <FormField v-if="form.payment_method === 'petty_cash'" :label="t('expenses.petty_account')" for="petty" :error="form.errors.petty_cash_account_id" class="md:col-span-2">
                        <FormSelect id="petty" v-model="form.petty_cash_account_id" :placeholder="t('common.select')">
                            <option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.holder }} — {{ t('pettycash.balance') }}: {{ money(a.balance) }}</option>
                        </FormSelect>
                        <p v-if="accounts.length === 0" class="text-xs text-amber-700">{{ t('expenses.no_petty_account') }}</p>
                    </FormField>

                    <FormField :label="t('expenses.description')" for="description" :error="form.errors.description" class="md:col-span-2"><Input id="description" v-model="form.description" /></FormField>
                    <FormField :label="t('expenses.receipt')" for="receipt" :error="form.errors.receipt" class="md:col-span-2">
                        <input id="receipt" type="file" accept="image/*,application/pdf" class="text-sm" @change="onFile" />
                        <p v-if="editing && expense?.has_receipt" class="text-xs text-muted-foreground">{{ t('expenses.receipt_replace') }}</p>
                    </FormField>
                    <FormField :label="t('common.notes')" for="notes" :error="form.errors.notes" class="md:col-span-2"><Input id="notes" v-model="form.notes" /></FormField>
                </CardContent>
            </Card>

            <div class="flex gap-2">
                <Button type="submit" :disabled="form.processing">{{ t('common.save') }}</Button>
                <Button as-child variant="outline"><Link :href="route('core.expenses.index')">{{ t('common.cancel') }}</Link></Button>
            </div>
        </form>
    </AppLayout>
</template>
