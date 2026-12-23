<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/vue3';
import { ArrowDownRight, ArrowUpRight } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

type Change = { value: string; change: number | null };
type Point = { month: string; income: string; expense: string; net: string };

const props = defineProps<{
    data: {
        month: string;
        kpi: {
            income: Change;
            expense: Change;
            net: Change;
            occupancy: number | null;
            efficiency: number | null;
            vacancy_loss: string;
            vacant_units: number;
            avg_rent: string | null;
            expense_ratio: number | null;
            outstanding: string;
            contract_rent: string;
        };
        trend: Point[];
        forecast: { rows: (Point & { leases: number; contract: string })[]; efficiency: number; basis: { cost: string; has_history: boolean } };
        vacancy: { id: number; building: string; unit_no: string; rent: string; days: number | null }[];
        compare: Record<string, any>[];
    };
    filters: { building_id: string };
    buildings: { id: number; name: string }[];
}>();

const { t, locale } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('analytics.title'), href: '/rental/analytics' },
]);

const building = ref(props.filters.building_id);
const choose = () => router.get(route('rental.analytics.index'), building.value ? { building_id: building.value } : {}, { preserveState: true, replace: true });
const print = () => window.print();

const money = (v: string | number | null) => (v === null || v === undefined ? '—' : Number(v).toLocaleString(undefined, { maximumFractionDigits: 0 }));
const compact = (v: number) => new Intl.NumberFormat(undefined, { notation: 'compact', maximumFractionDigits: 1 }).format(v);
const percent = (v: number | null) => (v === null ? '—' : v + '%');
const monthName = (m: string) => new Date(m + '-01').toLocaleDateString(locale.value === 'bn' ? 'bn-BD' : 'en-US', { month: 'short', year: '2-digit' });
const neg = (v: string | number) => Number(v) < 0;

/* one series: the twelve months behind us, then the months ahead (lighter) */
const series = computed(() => [
    ...props.data.trend.map((p) => ({ ...p, ahead: false })),
    ...props.data.forecast.rows.map((p) => ({ month: p.month, income: p.income, expense: p.expense, net: p.net, ahead: true })),
]);
const peak = computed(() => Math.max(1, ...series.value.flatMap((p) => [Number(p.income), Number(p.expense)])));
const h = (v: string) => Math.max(1, (Number(v) / peak.value) * 100);

const totals = computed(() => ({
    income: props.data.trend.reduce((s, p) => s + Number(p.income), 0),
    expense: props.data.trend.reduce((s, p) => s + Number(p.expense), 0),
}));

const cards = computed(() => {
    const k = props.data.kpi;
    return [
        { key: 'income', value: money(k.income.value), change: k.income.change, goodWhenUp: true },
        { key: 'expense', value: money(k.expense.value), change: k.expense.change, goodWhenUp: false },
        { key: 'net', value: money(k.net.value), change: k.net.change, goodWhenUp: true, negative: neg(k.net.value) },
        { key: 'occupancy', value: percent(k.occupancy) },
        { key: 'efficiency', value: percent(k.efficiency) },
        { key: 'expense_ratio', value: percent(k.expense_ratio) },
        { key: 'vacancy_loss', value: money(k.vacancy_loss), sub: t('analytics.vacant_n', { n: k.vacant_units }) },
        { key: 'avg_rent', value: money(k.avg_rent), sub: t('analytics.contract_rent', { amount: money(k.contract_rent) }) },
        { key: 'outstanding', value: money(k.outstanding) },
    ];
});

const tone = (c: { change?: number | null; goodWhenUp?: boolean }) => {
    if (c.change === null || c.change === undefined || c.change === 0) return 'text-muted-foreground';
    return (c.change > 0) === !!c.goodWhenUp ? 'text-emerald-600' : 'text-rose-600';
};

const best = computed(() => {
    const nets = props.data.compare.map((b) => Number(b.net));
    return { max: Math.max(...nets), min: Math.min(...nets) };
});
</script>

<template>
    <Head :title="t('analytics.title')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-5 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('analytics.title') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('analytics.subtitle', { month: monthName(data.month) }) }}</p>
                </div>
                <div class="flex items-center gap-2 print:hidden">
                    <FormSelect v-model="building" :placeholder="t('common.all_buildings')" @update:model-value="choose">
                        <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                    </FormSelect>
                    <Button v-if="can('rental.reports.print')" variant="outline" @click="print">{{ t('common.print') }}</Button>
                </div>
            </div>

            <!-- KPI cards -->
            <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                <Card v-for="c in cards" :key="c.key">
                    <CardContent class="pt-4">
                        <div class="flex items-start justify-between gap-2">
                            <div class="text-xs text-muted-foreground">{{ t(`analytics.kpi.${c.key}`) }}</div>
                            <span v-if="c.change !== undefined" class="inline-flex items-center gap-0.5 text-xs font-medium" :class="tone(c)">
                                <template v-if="c.change === null">—</template>
                                <template v-else>
                                    <component :is="c.change >= 0 ? ArrowUpRight : ArrowDownRight" class="h-3.5 w-3.5" />{{ Math.abs(c.change) }}%
                                </template>
                            </span>
                        </div>
                        <div class="mt-1 text-2xl font-semibold tabular-nums" :class="c.negative ? 'text-rose-600' : ''">{{ c.value }}</div>
                        <div class="mt-1 text-xs text-muted-foreground">{{ c.sub ?? t(`analytics.hint.${c.key}`) }}</div>
                    </CardContent>
                </Card>
            </div>

            <!-- trend + forecast chart -->
            <Card>
                <CardHeader class="flex-row flex-wrap items-center justify-between gap-3 space-y-0 pb-2">
                    <CardTitle class="text-sm font-semibold">{{ t('analytics.trend') }}</CardTitle>
                    <div class="flex flex-wrap gap-4 text-xs text-muted-foreground">
                        <span class="inline-flex items-center gap-2"><span class="h-2 w-2 rounded-full bg-emerald-500" />{{ t('analytics.income') }} <b class="text-foreground">{{ money(totals.income) }}</b></span>
                        <span class="inline-flex items-center gap-2"><span class="h-2 w-2 rounded-full bg-rose-500" />{{ t('analytics.expense') }} <b class="text-foreground">{{ money(totals.expense) }}</b></span>
                        <span class="inline-flex items-center gap-2"><span class="h-2 w-2 rounded-full border border-dashed border-foreground/50" />{{ t('analytics.forecast_legend') }}</span>
                    </div>
                </CardHeader>
                <CardContent>
                    <div class="relative flex h-56 items-end gap-1.5 border-b">
                        <div class="pointer-events-none absolute inset-x-0 top-0 flex justify-between border-t border-dashed text-[10px] text-muted-foreground/70"><span>{{ compact(peak) }}</span></div>
                        <div
                            v-for="p in series"
                            :key="p.month"
                            class="flex h-full flex-1 items-end justify-center gap-0.5"
                            :title="`${monthName(p.month)}\n${t('analytics.income')}: ${money(p.income)}\n${t('analytics.expense')}: ${money(p.expense)}\n${t('analytics.net')}: ${money(p.net)}`"
                        >
                            <div class="w-1/2 max-w-4 rounded-t bg-emerald-500" :class="p.ahead ? 'border border-dashed border-emerald-600 bg-emerald-500/25' : ''" :style="{ height: h(p.income) + '%' }" />
                            <div class="w-1/2 max-w-4 rounded-t bg-rose-500" :class="p.ahead ? 'border border-dashed border-rose-600 bg-rose-500/25' : ''" :style="{ height: h(p.expense) + '%' }" />
                        </div>
                    </div>
                    <div class="mt-2 flex gap-1.5">
                        <span v-for="p in series" :key="p.month" class="flex-1 text-center text-[11px]" :class="p.ahead ? 'italic text-muted-foreground' : 'text-muted-foreground'">{{ monthName(p.month) }}</span>
                    </div>
                </CardContent>
            </Card>

            <div class="grid gap-4 lg:grid-cols-2">
                <!-- forecast -->
                <Card>
                    <CardHeader class="pb-2"><CardTitle class="text-sm font-semibold">{{ t('analytics.forecast') }}</CardTitle></CardHeader>
                    <CardContent class="p-0">
                        <table class="w-full text-sm">
                            <thead class="border-y bg-muted/50 text-left">
                                <tr>
                                    <th class="px-4 py-2">{{ t('bills.month') }}</th>
                                    <th class="px-4 py-2 text-right">{{ t('analytics.leases') }}</th>
                                    <th class="px-4 py-2 text-right">{{ t('analytics.contract') }}</th>
                                    <th class="px-4 py-2 text-right">{{ t('analytics.income') }}</th>
                                    <th class="px-4 py-2 text-right">{{ t('analytics.expense') }}</th>
                                    <th class="px-4 py-2 text-right">{{ t('analytics.net') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="r in data.forecast.rows" :key="r.month" class="border-b last:border-0">
                                    <td class="px-4 py-2">{{ monthName(r.month) }}</td>
                                    <td class="px-4 py-2 text-right text-muted-foreground">{{ r.leases }}</td>
                                    <td class="px-4 py-2 text-right text-muted-foreground">{{ money(r.contract) }}</td>
                                    <td class="px-4 py-2 text-right">{{ money(r.income) }}</td>
                                    <td class="px-4 py-2 text-right">{{ money(r.expense) }}</td>
                                    <td class="px-4 py-2 text-right font-semibold" :class="neg(r.net) ? 'text-rose-600' : 'text-emerald-600'">{{ money(r.net) }}</td>
                                </tr>
                            </tbody>
                        </table>
                        <p class="px-4 py-3 text-xs text-muted-foreground">
                            {{ t('analytics.forecast_note', { efficiency: data.forecast.efficiency, cost: money(data.forecast.basis.cost) }) }}
                            <span v-if="!data.forecast.basis.has_history"> {{ t('analytics.no_history') }}</span>
                        </p>
                    </CardContent>
                </Card>

                <!-- vacancy loss -->
                <Card>
                    <CardHeader class="flex-row items-center justify-between space-y-0 pb-2">
                        <CardTitle class="text-sm font-semibold">{{ t('analytics.vacancy') }}</CardTitle>
                        <span class="text-sm font-semibold text-rose-600">{{ money(data.kpi.vacancy_loss) }} / {{ t('analytics.per_month') }}</span>
                    </CardHeader>
                    <CardContent class="p-0">
                        <table class="w-full text-sm">
                            <thead class="border-y bg-muted/50 text-left">
                                <tr>
                                    <th class="px-4 py-2">{{ t('units.building') }}</th>
                                    <th class="px-4 py-2">{{ t('analytics.unit') }}</th>
                                    <th class="px-4 py-2 text-right">{{ t('analytics.empty_days') }}</th>
                                    <th class="px-4 py-2 text-right">{{ t('analytics.rent') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="v in data.vacancy" :key="v.id" class="border-b last:border-0">
                                    <td class="px-4 py-2">{{ v.building }}</td>
                                    <td class="px-4 py-2 font-medium">{{ v.unit_no }}</td>
                                    <td class="px-4 py-2 text-right text-muted-foreground">{{ v.days ?? '—' }}</td>
                                    <td class="px-4 py-2 text-right">{{ money(v.rent) }}</td>
                                </tr>
                                <tr v-if="data.vacancy.length === 0"><td colspan="4" class="px-4 py-6 text-center text-muted-foreground">{{ t('analytics.no_vacancy') }}</td></tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
            </div>

            <!-- building comparison -->
            <Card>
                <CardHeader class="pb-2"><CardTitle class="text-sm font-semibold">{{ t('analytics.compare', { month: monthName(data.month) }) }}</CardTitle></CardHeader>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-y bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('units.building') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('analytics.kpi.occupancy') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('analytics.income') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('analytics.expense') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('analytics.net') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('analytics.kpi.efficiency') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('analytics.kpi.outstanding') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('analytics.kpi.vacancy_loss') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('analytics.income_per_unit') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('analytics.cost_per_unit') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="b in data.compare" :key="b.id" class="border-b last:border-0">
                                <td class="px-4 py-2 font-medium">{{ b.name }}</td>
                                <td class="px-4 py-2 text-right">
                                    <div class="ml-auto flex w-28 items-center justify-end gap-2">
                                        <div class="h-1.5 flex-1 overflow-hidden rounded-full bg-muted"><div class="h-full rounded-full bg-sky-500" :style="{ width: (b.occupancy ?? 0) + '%' }" /></div>
                                        <span class="w-12 text-xs tabular-nums">{{ percent(b.occupancy) }}</span>
                                    </div>
                                </td>
                                <td class="px-4 py-2 text-right tabular-nums">{{ money(b.income) }}</td>
                                <td class="px-4 py-2 text-right tabular-nums">{{ money(b.expense) }}</td>
                                <td class="px-4 py-2 text-right font-semibold tabular-nums" :class="neg(b.net) ? 'text-rose-600' : 'text-emerald-600'">
                                    {{ money(b.net) }}
                                    <span v-if="data.compare.length > 1 && Number(b.net) === best.max" class="ml-1 rounded bg-emerald-500/15 px-1 text-[10px] text-emerald-700">{{ t('analytics.best') }}</span>
                                    <span v-else-if="data.compare.length > 1 && Number(b.net) === best.min" class="ml-1 rounded bg-rose-500/15 px-1 text-[10px] text-rose-700">{{ t('analytics.lowest') }}</span>
                                </td>
                                <td class="px-4 py-2 text-right tabular-nums">{{ percent(b.efficiency) }}</td>
                                <td class="px-4 py-2 text-right tabular-nums" :class="Number(b.outstanding) > 0 ? 'text-rose-600' : 'text-muted-foreground'">{{ money(b.outstanding) }}</td>
                                <td class="px-4 py-2 text-right tabular-nums text-muted-foreground">{{ money(b.vacancy_loss) }}</td>
                                <td class="px-4 py-2 text-right tabular-nums text-muted-foreground">{{ money(b.income_per_unit) }}</td>
                                <td class="px-4 py-2 text-right tabular-nums text-muted-foreground">{{ money(b.cost_per_unit) }}</td>
                            </tr>
                            <tr v-if="data.compare.length === 0"><td colspan="10" class="px-4 py-6 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
            <p class="text-xs text-muted-foreground">{{ t('analytics.note') }}</p>
        </div>
    </AppLayout>
</template>
