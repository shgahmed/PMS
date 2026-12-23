<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/vue3';
import { computed, reactive, watch } from 'vue';
import { useI18n } from 'vue-i18n';

type Row = Record<string, string | number | null>;

const props = defineProps<{
    rows: Row[];
    totals: Record<string, string>;
    categories: { name: string; name_bn: string | null; type: string; total: string; count: number }[];
    monthly: { month: number; income: string; operating: string; net: string; capital: string }[];
    year: number;
    filters: { from: string; to: string; building_id: string | number };
    buildings: { id: number; name: string }[];
}>();

const { t, locale } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.reports'), href: '/rental/reports' },
]);

const f = reactive({ from: props.filters.from, to: props.filters.to, building_id: String(props.filters.building_id ?? '') });
watch(f, () => {
    if (!f.from || !f.to) return;
    const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
    router.get(route('rental.reports.index'), query, { preserveState: true, replace: true });
});

const money = (v: string | number | null) => Number(v ?? 0).toLocaleString(undefined, { minimumFractionDigits: 2 });
const catName = (c: { name: string; name_bn: string | null }) => (locale.value === 'bn' && c.name_bn ? c.name_bn : c.name);
const monthName = (m: number) => new Date(2000, m - 1, 1).toLocaleString(locale.value === 'bn' ? 'bn-BD' : 'en-US', { month: 'long' });
const netClass = (v: string | number | null) => (Number(v) < 0 ? 'text-red-700' : 'text-green-700');
const print = () => window.print();
</script>

<template>
    <Head :title="t('reports.income_expense')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h1 class="text-2xl font-semibold">{{ t('reports.income_expense') }}</h1>
                <Button v-if="can('rental.reports.print')" variant="outline" class="print:hidden" @click="print">{{ t('common.print') }}</Button>
            </div>

            <div class="grid gap-3 md:grid-cols-3 print:hidden">
                <Input type="date" v-model="f.from" />
                <Input type="date" v-model="f.to" />
                <FormSelect v-model="f.building_id" :placeholder="t('common.all_buildings')">
                    <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                </FormSelect>
            </div>

            <div class="grid gap-3 md:grid-cols-4">
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('reports.income') }}</div><div class="text-xl font-semibold">{{ money(totals.income) }}</div></CardContent></Card>
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('reports.operating') }}</div><div class="text-xl font-semibold">{{ money(totals.operating) }}</div></CardContent></Card>
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('reports.net') }}</div><div class="text-xl font-semibold" :class="netClass(totals.net)">{{ money(totals.net) }}</div></CardContent></Card>
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('reports.capital') }}</div><div class="text-xl font-semibold">{{ money(totals.capital) }}</div></CardContent></Card>
            </div>

            <Card>
                <CardHeader><CardTitle>{{ t('reports.by_building') }}</CardTitle></CardHeader>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-y bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('units.building') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('reports.billed') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('reports.rent') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('reports.other') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('reports.income') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('reports.operating') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('reports.net') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('reports.capital') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in rows" :key="String(r.building_id)" class="border-b last:border-0">
                                <td class="px-4 py-2 font-medium">{{ r.building_id === null ? t('expenses.head_office') : r.name }}</td>
                                <td class="px-4 py-2 text-right text-muted-foreground">{{ money(r.billed) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(r.rent) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(r.other) }}</td>
                                <td class="px-4 py-2 text-right font-medium">{{ money(r.income) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(r.operating) }}</td>
                                <td class="px-4 py-2 text-right font-semibold" :class="netClass(r.net)">{{ money(r.net) }}</td>
                                <td class="px-4 py-2 text-right text-muted-foreground">{{ money(r.capital) }}</td>
                            </tr>
                        </tbody>
                        <tfoot>
                            <tr class="border-t font-semibold">
                                <td class="px-4 py-2">{{ t('due.total') }}</td>
                                <td class="px-4 py-2 text-right">{{ money(totals.billed) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(totals.rent) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(totals.other) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(totals.income) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(totals.operating) }}</td>
                                <td class="px-4 py-2 text-right" :class="netClass(totals.net)">{{ money(totals.net) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(totals.capital) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </CardContent>
            </Card>
            <p class="text-xs text-muted-foreground">{{ t('reports.note') }}</p>

            <div class="grid gap-4 lg:grid-cols-2">
                <Card>
                    <CardHeader><CardTitle>{{ t('reports.by_category') }}</CardTitle></CardHeader>
                    <CardContent class="p-0">
                        <table class="w-full text-sm">
                            <tbody>
                                <tr v-for="c in categories" :key="c.name" class="border-t">
                                    <td class="px-4 py-2">{{ catName(c) }} <small v-if="c.type === 'capital'" class="text-muted-foreground">({{ t('enums.category_type.capital') }})</small></td>
                                    <td class="px-4 py-2 text-right text-muted-foreground">{{ c.count }}</td>
                                    <td class="px-4 py-2 text-right">{{ money(c.total) }}</td>
                                </tr>
                                <tr v-if="categories.length === 0"><td class="px-4 py-6 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader><CardTitle>{{ t('reports.monthly', { year }) }}</CardTitle></CardHeader>
                    <CardContent class="p-0">
                        <table class="w-full text-sm">
                            <thead class="border-y bg-muted/50 text-left">
                                <tr>
                                    <th class="px-4 py-2">{{ t('bills.month') }}</th>
                                    <th class="px-4 py-2 text-right">{{ t('reports.income') }}</th>
                                    <th class="px-4 py-2 text-right">{{ t('reports.operating') }}</th>
                                    <th class="px-4 py-2 text-right">{{ t('reports.net') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="m in monthly" :key="m.month" class="border-b last:border-0">
                                    <td class="px-4 py-1.5">{{ monthName(m.month) }}</td>
                                    <td class="px-4 py-1.5 text-right">{{ money(m.income) }}</td>
                                    <td class="px-4 py-1.5 text-right">{{ money(m.operating) }}</td>
                                    <td class="px-4 py-1.5 text-right font-medium" :class="netClass(m.net)">{{ money(m.net) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
            </div>
        </div>
    </AppLayout>
</template>
