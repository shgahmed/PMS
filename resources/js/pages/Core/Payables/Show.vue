<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormField from '@/components/FormField.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    bill: {
        id: number;
        bill_no: string | null;
        description: string | null;
        notes: string | null;
        status: string;
        cancel_reason: string | null;
        amount: string;
        bill_date: string;
        due_date: string | null;
        vendor: { id: number; name: string; phone: string | null } | null;
        building: string | null;
        creator: string | null;
        paid: string;
        pending: string;
        balance: string;
        left_to_pay: string;
        state: string;
    };
    payments: { id: number; voucher_no: string; date: string; amount: string; status: string; payment_method: string; creator: string | null }[];
    canPay: boolean;
    canEdit: boolean;
    canCancel: boolean;
}>();

const { t } = useI18n();
const page = usePage();
const label = computed(() => props.bill.bill_no ?? `#${props.bill.id}`);
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.payables'), href: '/payables' },
    { title: label.value, href: '#' },
]);
const errors = computed(() => Object.values((page.props.errors ?? {}) as Record<string, string>));

const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
const tone: Record<string, string> = {
    open: 'bg-blue-100 text-blue-800',
    partial: 'bg-amber-100 text-amber-800',
    overdue: 'bg-red-100 text-red-800',
    paid: 'bg-green-100 text-green-800',
    cancelled: 'bg-muted text-muted-foreground',
};
const badge: Record<string, string> = { pending: 'bg-amber-100 text-amber-800', approved: 'bg-green-100 text-green-800', rejected: 'bg-red-100 text-red-800', cancelled: 'bg-muted text-muted-foreground' };

const cancelling = ref(false);
const cancelForm = useForm({ reason: '' });
const submitCancel = () => cancelForm.post(route('core.payables.cancel', props.bill.id), { onSuccess: () => (cancelling.value = false) });
</script>

<template>
    <Head :title="label" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">
                        {{ t('payables.bill') }} {{ label }}
                        <span class="ml-2 rounded-full px-2 py-0.5 text-sm font-normal" :class="tone[bill.state]">{{ t(`enums.payable_state.${bill.state}`) }}</span>
                    </h1>
                    <p class="text-sm text-muted-foreground">
                        <Link v-if="bill.vendor" :href="route('core.vendors.ledger', bill.vendor.id)" class="underline">{{ bill.vendor.name }}</Link>
                        · {{ bill.building ?? t('expenses.head_office') }} · {{ bill.bill_date }}
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button as-child variant="outline"><Link :href="route('core.payables.index')">{{ t('common.back') }}</Link></Button>
                    <Button v-if="canEdit && can('core.payables.edit')" as-child variant="outline"><Link :href="route('core.payables.edit', bill.id)">{{ t('common.edit') }}</Link></Button>
                    <Button v-if="canCancel && can('core.payables.cancel')" variant="outline" @click="cancelling = true">{{ t('payables.cancel_bill') }}</Button>
                    <Button v-if="canPay" as-child><Link :href="route('core.expenses.create', { bill: bill.id })">{{ t('payables.pay') }}</Link></Button>
                </div>
            </div>

            <p v-for="(m, i) in errors" :key="i" class="rounded-md bg-red-100 px-3 py-2 text-sm text-red-800">{{ m }}</p>

            <Card v-if="cancelling">
                <CardContent class="pt-6">
                    <form class="flex flex-wrap items-end gap-3" @submit.prevent="submitCancel">
                        <FormField :label="t('leases.reason')" for="reason" :error="cancelForm.errors.reason" class="min-w-64 flex-1"><Input id="reason" v-model="cancelForm.reason" required /></FormField>
                        <Button type="submit" variant="destructive" :disabled="cancelForm.processing">{{ t('payables.cancel_bill') }}</Button>
                        <Button type="button" variant="ghost" @click="cancelling = false">{{ t('common.cancel') }}</Button>
                    </form>
                </CardContent>
            </Card>

            <div class="grid gap-3 md:grid-cols-4">
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('leases.amount') }}</div><div class="text-xl font-semibold">{{ money(bill.amount) }}</div></CardContent></Card>
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('payables.paid') }}</div><div class="text-xl font-semibold">{{ money(bill.paid) }}</div>
                    <div v-if="Number(bill.pending) > 0" class="text-xs text-amber-700">{{ t('payables.waiting', { amount: money(bill.pending) }) }}</div></CardContent></Card>
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('payables.balance') }}</div><div class="text-xl font-semibold">{{ money(bill.balance) }}</div></CardContent></Card>
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('payables.due_date') }}</div><div class="text-xl font-semibold">{{ bill.due_date ?? '—' }}</div></CardContent></Card>
            </div>

            <Card v-if="bill.description || bill.notes || bill.cancel_reason">
                <CardContent class="grid gap-2 pt-6 text-sm">
                    <p v-if="bill.description">{{ bill.description }}</p>
                    <p v-if="bill.notes" class="text-muted-foreground">{{ bill.notes }}</p>
                    <p v-if="bill.cancel_reason">{{ t('leases.reason') }}: <b>{{ bill.cancel_reason }}</b></p>
                </CardContent>
            </Card>

            <Card>
                <CardHeader class="pb-2"><CardTitle class="text-base">{{ t('payables.payments') }}</CardTitle></CardHeader>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-y bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('expenses.voucher') }}</th>
                                <th class="px-4 py-2">{{ t('leases.date') }}</th>
                                <th class="px-4 py-2">{{ t('expenses.payment_method') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('leases.amount') }}</th>
                                <th class="px-4 py-2">{{ t('common.status') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="p in payments" :key="p.id" class="border-b last:border-0">
                                <td class="px-4 py-2"><Link :href="route('core.expenses.show', p.id)" class="underline">{{ p.voucher_no }}</Link></td>
                                <td class="px-4 py-2">{{ p.date }}</td>
                                <td class="px-4 py-2">{{ t(`enums.expense_method.${p.payment_method}`) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(p.amount) }}</td>
                                <td class="px-4 py-2"><span class="rounded-full px-2 py-0.5 text-xs" :class="badge[p.status]">{{ t(`enums.expense_status.${p.status}`) }}</span></td>
                            </tr>
                            <tr v-if="payments.length === 0"><td colspan="5" class="px-4 py-6 text-center text-muted-foreground">{{ t('payables.no_payments') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
