<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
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

interface Row {
    id: number;
    code: string;
    name: string;
    name_bn: string | null;
    group: string | null;
    amount: string;
}
interface Section {
    rows: Row[];
    total: string;
}

const props = defineProps<{
    statement: { income: Section; expense: Section; net: string; net_cents: number };
    byBuilding: { rows: { building_id: number | null; name: string | null; income: string; expense: string; net: string }[]; totals: Record<string, string> } | null;
    filters: { from: string; to: string; building_id: string };
    buildings: { id: number; name: string }[];
    seesAll: boolean;
}>();

const { t, locale } = useI18n();
const print = () => window.print();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.ledger'), href: '/accounting' },
    { title: t('ledger.tabs.profit'), href: '#' },
]);

const f = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
        router.get(route('core.ledger.profit'), query, { preserveState: true, replace: true });
    }, 300);
});

const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
const name = (r: { name: string; name_bn: string | null }) => (locale.value === 'bn' && r.name_bn ? r.name_bn : r.name);
const loss = computed(() => props.statement.net_cents < 0);
const query = computed(() => ({ from: f.from, to: f.to, ...(f.building_id ? { building_id: f.building_id } : {}) }));
</script>

<template>
    <Head :title="t('ledger.tabs.profit')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2 print:hidden">
                <h1 class="text-2xl font-semibold">{{ t('nav.core.ledger') }}</h1>
                <Button v-if="can('core.ledger.print')" variant="outline" @click="print">{{ t('common.print') }}</Button>
            </div>
            <LedgerTabs active="profit" class="print:hidden" />

            <div class="grid gap-3 md:grid-cols-3 print:hidden">
                <Input v-model="f.from" type="date" />
                <Input v-model="f.to" type="date" />
                <FormSelect v-model="f.building_id" :placeholder="t('common.all_buildings')">
                    <option v-if="seesAll" value="head_office">{{ t('expenses.head_office') }}</option>
                    <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                </FormSelect>
            </div>

            <h2 class="hidden text-lg font-semibold print:block">{{ t('ledger.tabs.profit') }}: {{ f.from }} – {{ f.to }}</h2>

            <div class="grid gap-3 md:grid-cols-3">
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('ledger.income') }}</div><div class="text-xl font-semibold">{{ money(statement.income.total) }}</div></CardContent></Card>
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('ledger.costs') }}</div><div class="text-xl font-semibold">{{ money(statement.expense.total) }}</div></CardContent></Card>
                <Card :class="loss ? 'border-red-400' : 'border-green-500'">
                    <CardContent class="pt-4">
                        <div class="text-xs text-muted-foreground">{{ loss ? t('ledger.loss') : t('ledger.profit') }}</div>
                        <div class="text-xl font-semibold">{{ money(statement.net) }}</div>
                    </CardContent>
                </Card>
            </div>

            <div class="grid gap-4 md:grid-cols-2">
                <Card v-for="s in (['income', 'expense'] as const)" :key="s">
                    <CardContent class="p-0">
                        <div class="border-b bg-muted/50 px-3 py-2 text-sm font-medium">{{ s === 'income' ? t('ledger.income') : t('ledger.costs') }}</div>
                        <table class="w-full text-sm">
                            <tbody>
                                <tr v-for="r in statement[s].rows" :key="r.id" class="border-b last:border-0 hover:bg-muted/30">
                                    <td class="px-3 py-1.5">
                                        <Link :href="route('core.ledger.account', { account: r.id, ...query })" class="underline"><span class="text-muted-foreground">{{ r.code }}</span> {{ name(r) }}</Link>
                                    </td>
                                    <td class="px-3 py-1.5 text-right">{{ money(r.amount) }}</td>
                                </tr>
                                <tr v-if="statement[s].rows.length === 0"><td colspan="2" class="px-3 py-6 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                            </tbody>
                            <tfoot class="border-t-2 bg-muted/40 font-semibold">
                                <tr><td class="px-3 py-2">{{ t('ledger.total') }}</td><td class="px-3 py-2 text-right">{{ money(statement[s].total) }}</td></tr>
                            </tfoot>
                        </table>
                    </CardContent>
                </Card>
            </div>

            <Card v-if="byBuilding && byBuilding.rows.length">
                <CardContent class="overflow-x-auto p-0">
                    <div class="border-b bg-muted/50 px-3 py-2 text-sm font-medium">{{ t('ledger.by_building') }}</div>
                    <table class="w-full text-sm">
                        <thead class="border-b text-left text-xs text-muted-foreground">
                            <tr>
                                <th class="px-3 py-2">{{ t('units.building') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('ledger.income') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('ledger.costs') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('ledger.result') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in byBuilding.rows" :key="r.building_id ?? 'ho'" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-3 py-1.5">{{ r.name ?? t('expenses.head_office') }}</td>
                                <td class="px-3 py-1.5 text-right">{{ money(r.income) }}</td>
                                <td class="px-3 py-1.5 text-right">{{ money(r.expense) }}</td>
                                <td class="px-3 py-1.5 text-right font-medium" :class="Number(r.net) < 0 ? 'text-red-700' : ''">{{ money(r.net) }}</td>
                            </tr>
                        </tbody>
                        <tfoot class="border-t-2 bg-muted/40 font-semibold">
                            <tr>
                                <td class="px-3 py-2">{{ t('ledger.total') }}</td>
                                <td class="px-3 py-2 text-right">{{ money(byBuilding.totals.income) }}</td>
                                <td class="px-3 py-2 text-right">{{ money(byBuilding.totals.expense) }}</td>
                                <td class="px-3 py-2 text-right">{{ money(byBuilding.totals.net) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>