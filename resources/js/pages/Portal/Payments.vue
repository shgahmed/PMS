<script setup lang="ts">
import Pagination from '@/components/Pagination.vue';
import { Card, CardContent } from '@/components/ui/card';
import PortalLayout from '@/layouts/PortalLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

defineProps<{
    payments: {
        data: { id: number; receipt_no: string; date: string; amount: number; method: string; ref_no: string | null }[];
        links: { url: string | null; label: string; active: boolean }[];
    };
}>();

const { t } = useI18n();
const money = (v: number) => v.toLocaleString(undefined, { maximumFractionDigits: 2 });
</script>

<template>
    <Head :title="t('portal.nav.payments')" />

    <PortalLayout>
        <h1 class="text-xl font-semibold">{{ t('portal.nav.payments') }}</h1>

        <Card>
            <CardContent class="p-0">
                <div v-for="p in payments.data" :key="p.id" class="flex items-center justify-between gap-3 border-b px-4 py-3 last:border-0">
                    <div>
                        <Link :href="route('portal.payments.show', p.id)" class="font-medium hover:underline">{{ p.receipt_no }}</Link>
                        <div class="text-xs text-muted-foreground">
                            {{ p.date }} · {{ t(`enums.method.${p.method}`) }}<template v-if="p.ref_no"> · {{ p.ref_no }}</template>
                        </div>
                    </div>
                    <div class="font-semibold text-green-700">৳ {{ money(p.amount) }}</div>
                </div>
                <p v-if="payments.data.length === 0" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</p>
                <Pagination :links="payments.links" />
            </CardContent>
        </Card>
    </PortalLayout>
</template>
