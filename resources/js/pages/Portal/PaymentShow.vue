<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import PortalLayout from '@/layouts/PortalLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

defineProps<{
    payment: {
        id: number;
        receipt_no: string;
        date: string;
        amount: number;
        method: string;
        ref_no: string | null;
        advance_credit: number;
        building: { name: string; address: string | null } | null;
        tenant: string;
        allocations: { bill_no: string | null; month: string | null; amount: number }[];
    };
}>();

const { t } = useI18n();
const printPage = () => window.print();
const money = (v: number) => v.toLocaleString(undefined, { minimumFractionDigits: 2 });
</script>

<template>
    <Head :title="payment.receipt_no" />

    <PortalLayout>
        <div class="flex items-center justify-between print:hidden">
            <h1 class="text-xl font-semibold">{{ t('payments.receipt') }}</h1>
            <div class="flex gap-2">
                <Button as-child variant="outline" size="sm"><Link :href="route('portal.payments')">{{ t('common.back') }}</Link></Button>
                <Button size="sm" @click="printPage">{{ t('common.print') }}</Button>
            </div>
        </div>

        <Card class="max-w-2xl">
            <CardContent class="flex flex-col gap-3 pt-6">
                <div class="text-center">
                    <div class="text-lg font-bold">{{ payment.building?.name }}</div>
                    <div class="text-xs text-muted-foreground">{{ payment.building?.address }}</div>
                    <div class="mt-1 text-sm font-semibold uppercase tracking-wide">{{ t('payments.money_receipt') }}</div>
                </div>
                <div class="grid grid-cols-2 gap-y-1 text-sm">
                    <span class="text-muted-foreground">{{ t('payments.receipt_no') }}</span><b>{{ payment.receipt_no }}</b>
                    <span class="text-muted-foreground">{{ t('leases.date') }}</span><span>{{ payment.date }}</span>
                    <span class="text-muted-foreground">{{ t('leases.tenant') }}</span><span>{{ payment.tenant }}</span>
                    <span class="text-muted-foreground">{{ t('leases.method') }}</span><span>{{ t(`enums.method.${payment.method}`) }}<template v-if="payment.ref_no"> · {{ payment.ref_no }}</template></span>
                </div>
                <div class="border-y py-2 text-center">
                    <div class="text-xs text-muted-foreground">{{ t('leases.amount') }}</div>
                    <div class="text-2xl font-bold">৳ {{ money(payment.amount) }}</div>
                </div>
                <table class="w-full text-sm">
                    <tbody>
                        <tr v-for="(a, k) in payment.allocations" :key="k">
                            <td class="py-1">{{ a.bill_no }} <span class="text-xs text-muted-foreground">({{ a.month }})</span></td>
                            <td class="py-1 text-right">{{ money(a.amount) }}</td>
                        </tr>
                        <tr v-if="payment.advance_credit > 0">
                            <td class="py-1">{{ t('payments.advance_credit') }}</td>
                            <td class="py-1 text-right">{{ money(payment.advance_credit) }}</td>
                        </tr>
                    </tbody>
                </table>
            </CardContent>
        </Card>
    </PortalLayout>
</template>
