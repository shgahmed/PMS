<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can: canPermission } = usePermission();
import FormSelect from '@/components/FormSelect.vue';
import LedgerTabs from '@/components/LedgerTabs.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    book: {
        rows: { id: number; code: string; name: string; name_bn: string | null; opening: string; receipts: string; payments: string; closing: string }[];
        totals: Record<string, string>;
    };
    filters: { from: string; to: string; building_id: string };
    buildings: { id: number; name: string }[];
    seesAll: boolean;
    can: { manage: boolean };
}>();

const { t, locale } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.ledger'), href: '/accounting' },
    { title: t('ledger.tabs.cash'), href: '#' },
]);

const f = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
        router.get(route('core.ledger.cash'), query, { preserveState: true, replace: true });
    }, 300);
});

const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
const name = (r: { name: string; name_bn: string | null }) => (locale.value === 'bn' && r.name_bn ? r.name_bn : r.name);
const query = computed(() => Object.fromEntries(Object.entries(f).filter(([, v]) => v !== '')));
</script>

<template>
    <Head :title="t('ledger.tabs.cash')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('nav.core.ledger') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('ledger.cash_help') }}</p>
                </div>
                <Button v-if="canPermission('core.ledger.transfer')" as-child><Link :href="route('core.ledger.transfer')">{{ t('ledger.transfer') }}</Link></Button>
            </div>
            <LedgerTabs active="cash" />

            <div class="grid gap-3 md:grid-cols-3">
                <Input v-model="f.from" type="date" />
                <Input v-model="f.to" type="date" />
                <FormSelect v-model="f.building_id" :placeholder="t('common.all_buildings')">
                    <option v-if="seesAll" value="head_office">{{ t('expenses.head_office') }}</option>
                    <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                </FormSelect>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-3 py-2">{{ t('ledger.account') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('ledger.opening') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('ledger.received') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('ledger.paid_out') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('ledger.closing') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in book.rows" :key="r.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-3 py-1.5"><Link :href="route('core.ledger.account', { account: r.id, ...query })" class="underline"><span class="text-muted-foreground">{{ r.code }}</span> {{ name(r) }}</Link></td>
                                <td class="px-3 py-1.5 text-right">{{ money(r.opening) }}</td>
                                <td class="px-3 py-1.5 text-right">{{ money(r.receipts) }}</td>
                                <td class="px-3 py-1.5 text-right">{{ money(r.payments) }}</td>
                                <td class="px-3 py-1.5 text-right font-medium">{{ money(r.closing) }}</td>
                            </tr>
                            <tr v-if="book.rows.length === 0"><td colspan="5" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                        <tfoot v-if="book.rows.length" class="border-t-2 bg-muted/40 font-semibold">
                            <tr>
                                <td class="px-3 py-2">{{ t('ledger.total') }}</td>
                                <td class="px-3 py-2 text-right">{{ money(book.totals.opening) }}</td>
                                <td class="px-3 py-2 text-right">{{ money(book.totals.receipts) }}</td>
                                <td class="px-3 py-2 text-right">{{ money(book.totals.payments) }}</td>
                                <td class="px-3 py-2 text-right">{{ money(book.totals.closing) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>