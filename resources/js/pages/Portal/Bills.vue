<script setup lang="ts">
import Pagination from '@/components/Pagination.vue';
import { Card, CardContent } from '@/components/ui/card';
import PortalLayout from '@/layouts/PortalLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

defineProps<{
    bills: {
        data: { id: number; bill_no: string; month: string; bill_kind?: string; due_date: string; total: number; paid: number; balance: number; status: string; overdue: boolean; place: string }[];
        links: { url: string | null; label: string; active: boolean }[];
    };
}>();

const { t } = useI18n();
const money = (v: number) => v.toLocaleString(undefined, { maximumFractionDigits: 2 });
const tone = (s: string, overdue: boolean) => (overdue ? 'bg-red-100 text-red-800' : s === 'paid' ? 'bg-green-100 text-green-800' : s === 'cancelled' ? 'bg-muted' : 'bg-amber-100 text-amber-800');
</script>

<template>
    <Head :title="t('portal.nav.bills')" />

    <PortalLayout>
        <h1 class="text-xl font-semibold">{{ t('portal.nav.bills') }}</h1>

        <Card>
            <CardContent class="p-0">
                <Link v-for="b in bills.data" :key="b.id" :href="route('portal.bills.show', b.id)" class="flex items-center justify-between gap-3 border-b px-4 py-3 last:border-0 hover:bg-muted/40">
                    <div>
                        <div class="font-medium">{{ b.bill_kind === 'advance' ? t('bills.advance') : b.month }} <span class="text-xs font-normal text-muted-foreground">· {{ b.bill_no }}</span></div>
                        <div class="text-xs text-muted-foreground">{{ b.place }} · {{ t('portal.due_on', { date: b.due_date }) }}</div>
                    </div>
                    <div class="text-right">
                        <div class="font-semibold">৳ {{ money(b.total) }}</div>
                        <span class="rounded-full px-2 py-0.5 text-xs" :class="tone(b.status, b.overdue)">
                            {{ b.overdue ? t('enums.bill_status.overdue') : t(`enums.bill_status.${b.status}`) }}<template v-if="b.balance > 0 && b.status !== 'cancelled'"> · ৳ {{ money(b.balance) }}</template>
                        </span>
                    </div>
                </Link>
                <p v-if="bills.data.length === 0" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</p>
                <Pagination :links="bills.links" />
            </CardContent>
        </Card>
    </PortalLayout>
</template>
