<script setup lang="ts">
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
    receipt_no: string;
    date: string;
    tenant: string | null;
    building: string | null;
    amount: string;
    advance_credit: string;
    method: string;
    collector: string | null;
    status: string;
}

const props = defineProps<{
    payments: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    filters: { building_id?: string; method?: string; from?: string; to?: string; search?: string };
    buildings: { id: number; name: string }[];
    methods: string[];
    canReceive: boolean;
    canMake?: boolean;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.payments'), href: '/rental/payments' },
]);

const f = reactive({
    building_id: props.filters.building_id ?? '',
    method: props.filters.method ?? '',
    from: props.filters.from ?? '',
    to: props.filters.to ?? '',
    search: props.filters.search ?? '',
});

let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
        router.get(route('rental.payments.index'), query, { preserveState: true, replace: true });
    }, 300);
});

const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
</script>

<template>
    <Head :title="t('nav.rental.payments')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex items-center justify-between">
                <h1 class="text-2xl font-semibold">{{ t('nav.rental.payments') }} <span class="text-sm text-muted-foreground">({{ payments.total }})</span></h1>
                <div class="flex gap-2">
                    <Button v-if="canReceive" as-child><Link :href="route('rental.payments.create')">{{ t('payments.receive') }}</Link></Button>
                    <Button v-if="canMake" as-child><Link :href="route('rental.payments.make')">{{ t('payments.make') }}</Link></Button>
                </div>
            </div>

            <div class="grid gap-3 md:grid-cols-5">
                <Input v-model="f.search" :placeholder="t('payments.search')" />
                <FormSelect v-model="f.building_id" :placeholder="t('common.all_buildings')">
                    <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                </FormSelect>
                <FormSelect v-model="f.method" :placeholder="t('payments.all_methods')">
                    <option v-for="m in methods" :key="m" :value="m">{{ t(`enums.method.${m}`) }}</option>
                </FormSelect>
                <Input type="date" v-model="f.from" />
                <Input type="date" v-model="f.to" />
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('payments.receipt_no') }}</th>
                                <th class="px-4 py-2">{{ t('leases.date') }}</th>
                                <th class="px-4 py-2">{{ t('leases.tenant') }}</th>
                                <th class="px-4 py-2">{{ t('units.building') }}</th>
                                <th class="px-4 py-2">{{ t('leases.method') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('leases.amount') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('payments.advance') }}</th>
                                <th class="px-4 py-2">{{ t('payments.collected_by') }}</th>
                                <th class="px-4 py-2">{{ t('common.status') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="p in payments.data" :key="p.id" class="border-b last:border-0 hover:bg-muted/30" :class="{ 'text-muted-foreground line-through': p.status === 'reversed' || p.status === 'rejected' }">
                                <td class="px-4 py-2 font-mono text-xs"><Link :href="route('rental.payments.show', p.id)" class="hover:underline">{{ p.receipt_no }}</Link></td>
                                <td class="px-4 py-2">{{ p.date }}</td>
                                <td class="px-4 py-2 font-medium">{{ p.tenant }}</td>
                                <td class="px-4 py-2">{{ p.building }}</td>
                                <td class="px-4 py-2">{{ t(`enums.method.${p.method}`) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(p.amount) }}</td>
                                <td class="px-4 py-2 text-right">{{ Number(p.advance_credit) > 0 ? money(p.advance_credit) : '' }}</td>
                                <td class="px-4 py-2">{{ p.collector }}</td>
                                <td class="px-4 py-2">
                                    <span class="rounded-full px-2 py-0.5 text-xs" :class="p.status === 'pending' ? 'bg-amber-100 text-amber-900' : p.status === 'received' ? 'bg-green-100 text-green-800' : 'bg-muted'">{{ t(`payments.status_${p.status}`) }}</span>
                                </td>
                            </tr>
                            <tr v-if="payments.data.length === 0">
                                <td colspan="9" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <Pagination :links="payments.links" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
