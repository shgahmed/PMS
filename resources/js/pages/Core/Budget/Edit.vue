<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import { useI18n } from 'vue-i18n';

type Category = { id: number; name: string; name_bn: string | null; type: string };

const props = defineProps<{
    filters: { building_id: string; year: number };
    buildings: { id: number; name: string }[];
    canHeadOffice: boolean;
    years: number[];
    categories: Category[];
    plan: Record<string, Record<string, string>>;
}>();

const { t, locale } = useI18n();
const page = usePage();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('budget.title'), href: route('core.budget.index') },
    { title: t('budget.plan'), href: '#' },
]);

const months = Array.from({ length: 12 }, (_, i) => i + 1);
const monthName = (m: number) => new Date(2000, m - 1, 1).toLocaleString(locale.value === 'bn' ? 'bn-BD' : 'en-GB', { month: 'short' });
const name = (c: Category) => (locale.value === 'bn' && c.name_bn ? c.name_bn : c.name);

const grid = reactive<Record<number, Record<number, string | number>>>({});
for (const c of props.categories) {
    grid[c.id] = {};
    for (const m of months) {
        const v = props.plan?.[c.id]?.[m];
        grid[c.id][m] = v !== undefined && Number(v) > 0 ? v : '';
    }
}

const form = useForm({ building_id: props.filters.building_id, year: props.filters.year, amounts: grid });
const copy = useForm({ building_id: props.filters.building_id, year: props.filters.year, from_year: props.filters.year - 1, percent: 0 as number | string });

const rowTotal = (id: number) => months.reduce((s, m) => s + Number(grid[id][m] || 0), 0);
const colTotal = (m: number) => props.categories.reduce((s, c) => s + Number(grid[c.id][m] || 0), 0);
const grand = computed(() => props.categories.reduce((s, c) => s + rowTotal(c.id), 0));
const num = (v: number) => v.toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 });
const fill = (id: number) => {
    const first = months.map((m) => grid[id][m]).find((v) => Number(v) > 0);
    if (first !== undefined) months.forEach((m) => (grid[id][m] = first));
};
const groups = computed(() => [
    { key: 'operating', rows: props.categories.filter((c) => c.type !== 'capital') },
    { key: 'capital', rows: props.categories.filter((c) => c.type === 'capital') },
].filter((g) => g.rows.length));

const open = (b: string, y: number) => router.get(route('core.budget.edit'), { building_id: b, year: y });
const buildingName = computed(() => (props.filters.building_id === 'head_office' ? t('budget.head_office') : (props.buildings.find((b) => String(b.id) === props.filters.building_id)?.name ?? '')));
const errors = computed(() => Object.values((page.props.errors ?? {}) as Record<string, string>));
const save = () => form.put(route('core.budget.save'));
const doCopy = () => copy.post(route('core.budget.copy'));
</script>

<template>
    <Head :title="t('budget.plan')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">{{ t('budget.edit_title', { name: buildingName, year: filters.year }) }}</h1>
            <p class="text-sm text-muted-foreground">{{ t('budget.edit_hint') }}</p>
            <p v-for="(m, i) in errors" :key="i" class="rounded-md bg-red-100 px-3 py-2 text-sm text-red-800">{{ m }}</p>

            <div class="flex flex-wrap gap-2">
                <FormSelect :model-value="filters.building_id" @update:model-value="(v: string) => open(v, filters.year)">
                    <option v-if="canHeadOffice" value="head_office">{{ t('budget.head_office') }}</option>
                    <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                </FormSelect>
                <FormSelect :model-value="filters.year" @update:model-value="(v: number) => open(filters.building_id, v)">
                    <option v-for="y in years" :key="y" :value="y">{{ y }}</option>
                </FormSelect>
                <Button as-child variant="outline"><Link :href="route('core.budget.index', { building_id: filters.building_id, year: filters.year, month: 'all' })">{{ t('budget.report') }}</Link></Button>
            </div>

            <form class="flex flex-col gap-4" @submit.prevent="save">
                <Card v-for="g in groups" :key="g.key">
                    <CardHeader class="pb-2"><CardTitle class="text-base">{{ t(`budget.${g.key}`) }}</CardTitle></CardHeader>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-y bg-muted/50 text-left">
                                <tr>
                                    <th class="min-w-40 px-2 py-2">{{ t('budget.category') }}</th>
                                    <th v-for="m in months" :key="m" class="px-1 py-2 text-center">{{ monthName(m) }}</th>
                                    <th class="px-2 py-2 text-right">{{ t('budget.year_total') }}</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="c in g.rows" :key="c.id" class="border-b last:border-0">
                                    <td class="px-2 py-1">{{ name(c) }}</td>
                                    <td v-for="m in months" :key="m" class="px-0.5 py-1"><Input v-model="grid[c.id][m]" type="number" step="0.01" min="0" class="h-8 w-24 px-1 text-right" /></td>
                                    <td class="px-2 py-1 text-right font-medium">{{ num(rowTotal(c.id)) }}</td>
                                    <td class="px-1 py-1"><Button type="button" variant="ghost" size="sm" @click="fill(c.id)">{{ t('budget.fill_row') }}</Button></td>
                                </tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>

                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <tbody>
                                <tr class="font-semibold">
                                    <td class="min-w-40 px-2 py-2">{{ t('budget.month_total') }}</td>
                                    <td v-for="m in months" :key="m" class="px-1 py-2 text-right">{{ num(colTotal(m)) }}</td>
                                    <td class="px-2 py-2 text-right">{{ num(grand) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>

                <div><Button type="submit" :disabled="form.processing">{{ t('budget.save') }}</Button></div>
            </form>

            <Card>
                <CardHeader class="pb-2"><CardTitle class="text-base">{{ t('budget.copy_title') }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="flex flex-wrap items-end gap-3" @submit.prevent="doCopy">
                        <FormField :label="t('budget.copy_from')" for="from_year"><FormSelect v-model="copy.from_year"><option v-for="y in years" :key="y" :value="y">{{ y }}</option></FormSelect></FormField>
                        <FormField :label="t('budget.copy_percent')" for="percent" :error="copy.errors.percent"><Input id="percent" v-model="copy.percent" type="number" step="0.1" class="w-28" /></FormField>
                        <Button v-if="can('core.budget.copy')" type="submit" variant="outline" :disabled="copy.processing">{{ t('budget.copy_do') }}</Button>
                    </form>
                    <p class="mt-2 text-xs text-muted-foreground">{{ t('budget.copy_hint') }}</p>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>