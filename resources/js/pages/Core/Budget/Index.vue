<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import { useI18n } from 'vue-i18n';

type Line = { budget: string; actual: string; left: string; percent: number | null; state: 'ok' | 'close' | 'over' | 'unbudgeted' | 'none' };
type CategoryRow = Line & { category_id: number; name: string | null; name_bn: string | null; type: string | null };
type BuildingRow = Line & { building_id: number | null; name: string | null };
type MonthRow = Line & { month: number };

const props = defineProps<{
    filters: { building_id: string; year: number; month: number | null };
    buildings: { id: number; name: string }[];
    canHeadOffice: boolean;
    canManage: boolean;
    years: number[];
    rows: CategoryRow[];
    byBuilding: BuildingRow[];
    byMonth: MonthRow[];
    totals: Line;
}>();

const { t, locale } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('budget.title'), href: '#' },
]);

const f = reactive({ building_id: props.filters.building_id, year: props.filters.year, month: props.filters.month ?? ('' as number | string) });
const go = () => router.get(route('core.budget.index'), { building_id: f.building_id, year: f.year, month: f.month === '' ? 'all' : f.month }, { preserveState: true, preserveScroll: true });
const monthName = (m: number) => new Date(2000, m - 1, 1).toLocaleString(locale.value === 'bn' ? 'bn-BD' : 'en-GB', { month: 'long' });
const name = (r: { name: string | null; name_bn: string | null }) => (locale.value === 'bn' && r.name_bn ? r.name_bn : r.name);
const num = (v: string) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const tone = (s: Line['state']) => ({ over: 'text-red-700', close: 'text-amber-700', ok: 'text-green-700', unbudgeted: 'text-muted-foreground', none: '' })[s];
const bar = (s: Line['state']) => ({ over: 'bg-red-500', close: 'bg-amber-500', ok: 'bg-green-500', unbudgeted: 'bg-muted', none: 'bg-muted' })[s];
const width = (r: Line) => `${Math.min(100, r.percent ?? 0)}%`;
const planUrl = computed(() => route('core.budget.edit', { building_id: f.building_id || undefined, year: f.year }));
</script>

<template>
    <Head :title="t('budget.title')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-end justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('budget.title') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('budget.subtitle') }}</p>
                </div>
                <Button v-if="can('core.budget.plan')" as-child><Link :href="planUrl">{{ t('budget.plan') }}</Link></Button>
            </div>

            <div class="flex flex-wrap gap-2">
                <FormSelect v-model="f.building_id" :placeholder="t('budget.all_buildings')" @update:model-value="go">
                    <option v-if="canHeadOffice" value="head_office">{{ t('budget.head_office') }}</option>
                    <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                </FormSelect>
                <FormSelect v-model="f.year" @update:model-value="go">
                    <option v-for="y in years" :key="y" :value="y">{{ y }}</option>
                </FormSelect>
                <FormSelect v-model="f.month" :placeholder="t('budget.whole_year')" @update:model-value="go">
                    <option v-for="m in 12" :key="m" :value="m">{{ monthName(m) }}</option>
                </FormSelect>
            </div>

            <div class="grid gap-3 md:grid-cols-4">
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('budget.budget') }}</div><div class="text-xl font-semibold">{{ num(totals.budget) }}</div></CardContent></Card>
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('budget.actual') }}</div><div class="text-xl font-semibold">{{ num(totals.actual) }}</div></CardContent></Card>
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('budget.left') }}</div><div class="text-xl font-semibold" :class="Number(totals.left) < 0 ? 'text-red-700' : ''">{{ num(totals.left) }}</div></CardContent></Card>
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('budget.used') }}</div><div class="text-xl font-semibold" :class="tone(totals.state)">{{ totals.percent === null ? '-' : totals.percent + '%' }}</div></CardContent></Card>
            </div>

            <Card>
                <CardHeader class="pb-2"><CardTitle class="text-base">{{ t('budget.by_category') }}</CardTitle></CardHeader>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-y bg-muted/50 text-left">
                            <tr>
                                <th class="px-3 py-2">{{ t('budget.category') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('budget.budget') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('budget.actual') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('budget.left') }}</th>
                                <th class="min-w-40 px-3 py-2">{{ t('budget.used') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="!rows.length"><td colspan="5" class="px-3 py-6 text-center text-muted-foreground">{{ t('budget.none') }}</td></tr>
                            <tr v-for="r in rows" :key="r.category_id" class="border-b last:border-0">
                                <td class="px-3 py-2">{{ name(r) }}</td>
                                <td class="px-3 py-2 text-right">{{ num(r.budget) }}</td>
                                <td class="px-3 py-2 text-right">{{ num(r.actual) }}</td>
                                <td class="px-3 py-2 text-right" :class="Number(r.left) < 0 ? 'text-red-700' : ''">{{ num(r.left) }}</td>
                                <td class="px-3 py-2">
                                    <div class="flex items-center gap-2">
                                        <div class="h-2 w-24 overflow-hidden rounded bg-muted"><div class="h-2" :class="bar(r.state)" :style="{ width: width(r) }"></div></div>
                                        <span :class="tone(r.state)">{{ r.percent === null ? t(`budget.state.${r.state}`) : r.percent + '%' }}</span>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                        <tfoot v-if="rows.length" class="border-t-2 bg-muted/40 font-semibold">
                            <tr>
                                <td class="px-3 py-2">{{ t('budget.total') }}</td>
                                <td class="px-3 py-2 text-right">{{ num(totals.budget) }}</td>
                                <td class="px-3 py-2 text-right">{{ num(totals.actual) }}</td>
                                <td class="px-3 py-2 text-right" :class="Number(totals.left) < 0 ? 'text-red-700' : ''">{{ num(totals.left) }}</td>
                                <td class="px-3 py-2" :class="tone(totals.state)">{{ totals.percent === null ? '' : totals.percent + '%' }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </CardContent>
            </Card>

            <Card v-if="byBuilding.length > 1 || (byBuilding.length === 1 && byBuilding[0].building_id === null)">
                <CardHeader class="pb-2"><CardTitle class="text-base">{{ t('budget.by_building') }}</CardTitle></CardHeader>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-y bg-muted/50 text-left">
                            <tr>
                                <th class="px-3 py-2">{{ t('budget.building') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('budget.budget') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('budget.actual') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('budget.left') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('budget.used') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in byBuilding" :key="r.building_id ?? 0" class="border-b last:border-0">
                                <td class="px-3 py-2">{{ r.name ?? t('budget.head_office') }}</td>
                                <td class="px-3 py-2 text-right">{{ num(r.budget) }}</td>
                                <td class="px-3 py-2 text-right">{{ num(r.actual) }}</td>
                                <td class="px-3 py-2 text-right" :class="Number(r.left) < 0 ? 'text-red-700' : ''">{{ num(r.left) }}</td>
                                <td class="px-3 py-2 text-right" :class="tone(r.state)">{{ r.percent === null ? '-' : r.percent + '%' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>

            <Card v-if="byMonth.length">
                <CardHeader class="pb-2"><CardTitle class="text-base">{{ t('budget.by_month') }}</CardTitle></CardHeader>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-y bg-muted/50 text-left">
                            <tr>
                                <th class="px-3 py-2">{{ t('budget.month') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('budget.budget') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('budget.actual') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('budget.left') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('budget.used') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in byMonth" :key="r.month" class="border-b last:border-0">
                                <td class="px-3 py-2">{{ monthName(r.month) }}</td>
                                <td class="px-3 py-2 text-right">{{ num(r.budget) }}</td>
                                <td class="px-3 py-2 text-right">{{ num(r.actual) }}</td>
                                <td class="px-3 py-2 text-right" :class="Number(r.left) < 0 ? 'text-red-700' : ''">{{ num(r.left) }}</td>
                                <td class="px-3 py-2 text-right" :class="tone(r.state)">{{ r.percent === null ? '-' : r.percent + '%' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>

            <p class="text-xs text-muted-foreground">{{ t('budget.note') }}</p>
        </div>
    </AppLayout>
</template>