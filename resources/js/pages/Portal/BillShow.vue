<script setup lang="ts">
import StatusWatermark from '@/components/StatusWatermark.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import PortalLayout from '@/layouts/PortalLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

defineProps<{
    bill: {
        id: number;
        bill_no: string;
        month: string;
        bill_kind?: string;
        status: string;
        overdue?: boolean;
        issue_date: string | null;
        due_date: string;
        place: string;
        subtotal: number;
        late_fee: number;
        discount: number;
        advance_adjusted: number;
        total: number;
        paid: number;
        balance: number;
        previous_due: number;
        items: { description: string; amount: number }[];
        payments: { receipt_no: string; date: string; method: string; amount: number }[];
    };
    canPayOnline: boolean;
}>();

const { t } = useI18n();
const printPage = () => window.print();
const money = (v: number) => v.toLocaleString(undefined, { minimumFractionDigits: 2 });
</script>

<template>
    <Head :title="bill.bill_no" />

    <PortalLayout>
        <StatusWatermark :status="bill.status" :overdue="bill.overdue" />
        <div class="flex items-start justify-between gap-2">
            <div>
                <h1 class="text-xl font-semibold">{{ bill.bill_no }}</h1>
                <p class="text-sm text-muted-foreground">{{ bill.place }} · {{ bill.bill_kind === 'advance' ? t('bills.advance') : bill.month }} · {{ t(`enums.bill_status.${bill.overdue ? 'overdue' : bill.status}`) }}</p>
                <p class="text-xs text-muted-foreground">{{ t('portal.issued_on', { date: bill.issue_date ?? '—' }) }} · {{ t('portal.due_on', { date: bill.due_date }) }}</p>
            </div>
            <div class="flex flex-wrap gap-2 print:hidden">
                <Button v-if="canPayOnline" as-child size="sm">
                    <a :href="route('portal.bills.pay', bill.id)">{{ t('portal.pay_online') }}</a>
                </Button>
                <Button variant="outline" size="sm" @click="printPage">{{ t('common.print') }}</Button>
                <Button as-child variant="outline" size="sm"><Link :href="route('portal.bills')">{{ t('common.back') }}</Link></Button>
            </div>
        </div>
        <p v-if="canPayOnline" class="text-xs text-muted-foreground print:hidden">{{ t('portal.pay_hint') }}</p>

        <Card>
            <CardContent class="p-0">
                <table class="w-full text-sm">
                    <tbody>
                        <tr v-for="(i, k) in bill.items" :key="k" class="border-b">
                            <td class="px-4 py-2">{{ i.description }}</td>
                            <td class="px-4 py-2 text-right">{{ money(i.amount) }}</td>
                        </tr>
                        <tr v-if="bill.late_fee > 0" class="border-b"><td class="px-4 py-2">{{ t('portal.late_fee') }}</td><td class="px-4 py-2 text-right">{{ money(bill.late_fee) }}</td></tr>
                        <tr v-if="bill.discount > 0" class="border-b"><td class="px-4 py-2">{{ t('portal.discount') }}</td><td class="px-4 py-2 text-right">− {{ money(bill.discount) }}</td></tr>
                        <tr v-if="bill.advance_adjusted > 0" class="border-b"><td class="px-4 py-2">{{ t('portal.advance_adjusted') }}</td><td class="px-4 py-2 text-right">− {{ money(bill.advance_adjusted) }}</td></tr>
                        <tr class="border-b font-semibold"><td class="px-4 py-2">{{ t('portal.total') }}</td><td class="px-4 py-2 text-right">{{ money(bill.total) }}</td></tr>
                        <tr class="border-b"><td class="px-4 py-2">{{ t('portal.paid') }}</td><td class="px-4 py-2 text-right">{{ money(bill.paid) }}</td></tr>
                        <tr class="font-semibold" :class="bill.balance > 0 ? 'text-amber-700' : 'text-green-700'"><td class="px-4 py-2">{{ t('portal.balance') }}</td><td class="px-4 py-2 text-right">৳ {{ money(bill.balance) }}</td></tr>
                    </tbody>
                </table>
                <p v-if="bill.previous_due > 0" class="border-t px-4 py-2 text-xs text-muted-foreground">{{ t('portal.previous_due', { amount: money(bill.previous_due) }) }}</p>
            </CardContent>
        </Card>

        <Card v-if="bill.payments.length">
            <CardHeader class="pb-2"><CardTitle class="text-base">{{ t('portal.nav.payments') }}</CardTitle></CardHeader>
            <CardContent class="p-0">
                <div v-for="(p, k) in bill.payments" :key="k" class="flex justify-between border-t px-4 py-2 text-sm">
                    <span>{{ p.date }} · {{ p.receipt_no }} <span class="text-xs text-muted-foreground">({{ t(`enums.method.${p.method}`) }})</span></span>
                    <b>{{ money(p.amount) }}</b>
                </div>
            </CardContent>
        </Card>
    </PortalLayout>
</template>
