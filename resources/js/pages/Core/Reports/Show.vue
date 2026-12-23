<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import { useI18n } from 'vue-i18n';

type Column = { key: string; label: string; type: 'text' | 'money' | 'int' | 'percent' | 'date' | 'decimal' };
type Filter = string | { key: string; options: string[]; default: string };

const props = defineProps<{
    report: { key: string; title: string; desc: string; filters: Filter[]; group: string };
    values: { building: string; from: string; to: string; choice: Record<string, string> };
    buildings: { id: number; name: string }[];
    canHeadOffice: boolean;
    result: { columns: Column[]; rows: Record<string, string | number | null>[]; totals?: Record<string, string | number | null>; note?: string };
    generatedAt: string;
    presets: { label: string; from: string; to: string }[];
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('reportcenter.title'), href: route('core.reports.index') },
    { title: props.report.title, href: '#' },
]);

const has = (name: string) => props.report.filters.includes(name);
const choices = computed(() => props.report.filters.filter((f): f is Exclude<Filter, string> => typeof f !== 'string'));

const f = reactive({ building_id: props.values.building, from: props.values.from, to: props.values.to, ...props.values.choice });
const query = () => {
    const q: Record<string, string> = {};
    if (has('building') && f.building_id) q.building_id = f.building_id;
    if (has('period')) {
        q.from = f.from;
        q.to = f.to;
    }
    for (const c of choices.value) q[c.key] = (f as Record<string, string>)[c.key];

    return q;
};
const run = () => router.get(route('core.reports.show', props.report.key), query(), { preserveState: true, preserveScroll: true });
const exportUrl = (format: string) => route('core.reports.export', { key: props.report.key, format }) + (Object.keys(query()).length ? '?' + new URLSearchParams(query()).toString() : '');
const print = () => window.print();
const usePreset = (p: { from: string; to: string }) => {
    f.from = p.from;
    f.to = p.to;
    run();
};

const show = (c: Column, v: string | number | null | undefined) => {
    if (v === null || v === undefined || v === '') return '';
    if (c.type === 'money') return Number(v).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    if (c.type === 'int') return Number(v).toLocaleString();
    if (c.type === 'decimal') return Number(v).toLocaleString(undefined, { maximumFractionDigits: 1 });
    if (c.type === 'percent') return `${Number(v).toLocaleString(undefined, { maximumFractionDigits: 1 })}%`;

    return String(v);
};
const numeric = (c: Column) => ['money', 'int', 'percent', 'decimal'].includes(c.type);
const periodText = computed(() => (has('period') ? `${props.values.from} - ${props.values.to}` : ''));
</script>

<template>
    <Head :title="report.title" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-end justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ report.title }}</h1>
                    <p class="text-sm text-muted-foreground">{{ report.desc }}</p>
                    <p v-if="periodText" class="hidden text-sm print:block">{{ periodText }}</p>
                </div>
                <div class="flex flex-wrap gap-2 print:hidden">
                    <Button v-if="can('core.reports.export')" as-child variant="outline"><a :href="exportUrl('xlsx')">{{ t('reportcenter.excel') }}</a></Button>
                    <Button v-if="can('core.reports.export')" as-child variant="outline"><a :href="exportUrl('csv')">CSV</a></Button>
                    <Button v-if="can('core.reports.export')" variant="outline" @click="print">{{ t('reportcenter.pdf') }}</Button>
                    <Button as-child variant="ghost"><Link :href="route('core.reports.index')">{{ t('common.back') }}</Link></Button>
                </div>
            </div>

            <Card class="print:hidden">
                <CardContent class="flex flex-wrap items-end gap-3 pt-4">
                    <FormField v-if="has('building')" :label="t('reportcenter.building')" for="building"><FormSelect v-model="f.building_id" :placeholder="t('reportcenter.all_buildings')"><option v-if="canHeadOffice" value="head_office">{{ t('budget.head_office') }}</option><option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option></FormSelect></FormField>
                    <template v-if="has('period')">
                        <FormField :label="t('reportcenter.from')" for="from"><Input id="from" v-model="f.from" type="date" /></FormField>
                        <FormField :label="t('reportcenter.to')" for="to"><Input id="to" v-model="f.to" type="date" /></FormField>
                    </template>
                    <FormField v-for="c in choices" :key="c.key" :label="t(`reportcenter.choice.${c.key}`)" :for="c.key">
                        <FormSelect v-model="(f as Record<string, string>)[c.key]"><option v-for="o in c.options" :key="o" :value="o">{{ t(`reportcenter.options.${c.key}.${o}`) }}</option></FormSelect>
                    </FormField>
                    <Button @click="run">{{ t('reportcenter.run') }}</Button>
                    <div v-if="presets.length" class="flex flex-wrap gap-2">
                        <Button v-for="p in presets" :key="p.label" size="sm" variant="outline" @click="usePreset(p)">{{ p.label }}</Button>
                    </div>
                </CardContent>
            </Card>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr><th v-for="c in result.columns" :key="c.key" class="px-3 py-2" :class="numeric(c) ? 'text-right' : ''">{{ c.label }}</th></tr>
                        </thead>
                        <tbody>
                            <tr v-if="!result.rows.length"><td :colspan="result.columns.length" class="px-3 py-6 text-center text-muted-foreground">{{ t('reportcenter.empty') }}</td></tr>
                            <tr v-for="(r, i) in result.rows" :key="i" class="border-b last:border-0">
                                <td v-for="c in result.columns" :key="c.key" class="px-3 py-2" :class="numeric(c) ? 'text-right' : ''">{{ show(c, r[c.key]) }}</td>
                            </tr>
                        </tbody>
                        <tfoot v-if="result.totals && result.rows.length" class="border-t-2 bg-muted/40 font-semibold">
                            <tr>
                                <td v-for="(c, i) in result.columns" :key="c.key" class="px-3 py-2" :class="numeric(c) ? 'text-right' : ''">{{ result.totals[c.key] !== undefined ? show(c, result.totals[c.key]) : i === 0 ? t('budget.total') : '' }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </CardContent>
            </Card>

            <p v-if="result.note" class="text-xs text-muted-foreground">{{ result.note }}</p>
            <p class="text-xs text-muted-foreground">{{ t('reportcenter.generated', { at: generatedAt }) }}</p>
        </div>
    </AppLayout>
</template>