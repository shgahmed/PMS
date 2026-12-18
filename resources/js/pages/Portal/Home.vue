<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import PortalLayout from '@/layouts/PortalLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

defineProps<{
    leases: { id: number; lease_no: string; building: string | null; unit_no: string | null; rent: number; start_date: string; end_date: string; planned_move_out: string | null }[];
    due: { total: number; overdue: number; next: { id: number; bill_no: string; billing_month: string; due_date: string; balance: string } | null };
    canPayOnline: boolean;
    lastPayment: { id: number; receipt_no: string; date: string; amount: string; method: string } | null;
    notices: { id: number; title: string; body: string; is_pinned: boolean; starts_on: string }[];
    openComplaints: number;
    smsOptOut: boolean;
}>();

const { t } = useI18n();
const toggleSms = (optOut: boolean) => {
    if (optOut && !confirm(t('portal.sms_confirm'))) return;
    router.post(route('portal.sms'), { opt_out: optOut }, { preserveScroll: true });
};
const money = (v: number | string) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 });
</script>

<template>
    <Head :title="t('portal.title')" />

    <PortalLayout>
        <Card :class="due.total > 0 ? 'border-amber-400' : 'border-green-400'">
            <CardContent class="flex flex-wrap items-center justify-between gap-3 pt-6">
                <div>
                    <div class="text-sm text-muted-foreground">{{ t('portal.total_due') }}</div>
                    <div class="text-3xl font-semibold" :class="due.total > 0 ? 'text-amber-700' : 'text-green-700'">৳ {{ money(due.total) }}</div>
                    <div v-if="due.next" class="mt-1 text-xs text-muted-foreground">
                        {{ t('portal.next_due', { bill: due.next.bill_no, date: due.next.due_date }) }}
                        <span v-if="due.overdue > 0" class="font-medium text-red-700"> · {{ t('portal.overdue_n', { n: due.overdue }) }}</span>
                    </div>
                    <div v-else class="mt-1 text-xs text-green-700">{{ t('portal.all_paid') }}</div>
                </div>
                <div v-if="due.next" class="flex flex-wrap gap-2">
                    <Button v-if="canPayOnline" as-child>
                        <a :href="route('portal.bills.pay', due.next.id)">{{ t('portal.pay_online') }}</a>
                    </Button>
                    <Button as-child variant="outline">
                        <Link :href="route('portal.bills.show', due.next.id)">{{ t('portal.view_bill') }}</Link>
                    </Button>
                </div>
            </CardContent>
        </Card>

        <div class="grid gap-4 md:grid-cols-2">
            <Card v-for="l in leases" :key="l.id">
                <CardHeader class="pb-2"><CardTitle class="text-base">{{ l.building }} · {{ l.unit_no }}</CardTitle></CardHeader>
                <CardContent class="flex flex-col gap-1 text-sm">
                    <div class="flex justify-between"><span class="text-muted-foreground">{{ t('portal.monthly_rent') }}</span><b>৳ {{ money(l.rent) }}</b></div>
                    <div class="flex justify-between"><span class="text-muted-foreground">{{ t('portal.lease_period') }}</span><span>{{ l.start_date }} → {{ l.end_date }}</span></div>
                    <div class="text-xs text-muted-foreground">{{ l.lease_no }}</div>
                    <p v-if="l.planned_move_out" class="mt-1 rounded bg-amber-100 px-2 py-1 text-xs text-amber-900">{{ t('portal.moving_out', { date: l.planned_move_out }) }}</p>
                </CardContent>
            </Card>

            <Card v-if="lastPayment">
                <CardHeader class="pb-2"><CardTitle class="text-base">{{ t('portal.last_payment') }}</CardTitle></CardHeader>
                <CardContent class="text-sm">
                    <div class="text-xl font-semibold">৳ {{ money(lastPayment.amount) }}</div>
                    <div class="text-muted-foreground">{{ lastPayment.date }} · {{ lastPayment.receipt_no }}</div>
                </CardContent>
            </Card>

            <Card>
                <CardHeader class="pb-2"><CardTitle class="text-base">{{ t('portal.nav.complaints') }}</CardTitle></CardHeader>
                <CardContent class="flex items-center justify-between text-sm">
                    <span>{{ t('portal.open_complaints', { n: openComplaints }) }}</span>
                    <Button as-child size="sm" variant="outline"><Link :href="route('portal.complaints')">{{ t('portal.report_problem') }}</Link></Button>
                </CardContent>
            </Card>
        </div>

        <Card>
            <CardHeader class="pb-2"><CardTitle class="text-base">{{ t('portal.sms_title') }}</CardTitle></CardHeader>
            <CardContent class="flex flex-wrap items-center justify-between gap-3 text-sm">
                <span :class="smsOptOut ? 'text-amber-800' : 'text-muted-foreground'">{{ smsOptOut ? t('portal.sms_off') : t('portal.sms_on') }}</span>
                <Button size="sm" variant="outline" @click="toggleSms(!smsOptOut)">{{ smsOptOut ? t('portal.sms_turn_on') : t('portal.sms_turn_off') }}</Button>
            </CardContent>
        </Card>

        <div v-if="notices.length" class="flex flex-col gap-3">
            <h2 class="text-lg font-semibold">{{ t('portal.notices') }}</h2>
            <Card v-for="n in notices" :key="n.id" :class="{ 'border-amber-400': n.is_pinned }">
                <CardHeader class="pb-1"><CardTitle class="text-base">{{ n.is_pinned ? '📌 ' : '' }}{{ n.title }}</CardTitle></CardHeader>
                <CardContent class="text-sm">
                    <p class="whitespace-pre-line">{{ n.body }}</p>
                    <p class="mt-1 text-xs text-muted-foreground">{{ n.starts_on }}</p>
                </CardContent>
            </Card>
        </div>
    </PortalLayout>
</template>
