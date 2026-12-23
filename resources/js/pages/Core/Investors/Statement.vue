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

type Lines = { code: string; name: string; name_bn: string | null; amount: string; mine: string }[];
type Row = { building_id: number; name: string; share: string; income: string; expense: string; net: string; my_income: string; my_expense: string; my_net: string; income_lines: Lines; expense_lines: Lines };

const props = defineProps<{
    investor: { id: number; name: string; email: string | null } | null;
    portal: boolean;
    filters: { year: number; month: number | null };
    years: number[];
    statement: { buildings: Row[]; totals: Record<string, string> } | null;
}>();

const { t, locale } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    ...(props.portal ? [] : [{ title: t('investors.title'), href: route('core.investors.index') }]),
    { title: props.portal ? t('investors.mine') : (props.investor?.name ?? ''), href: '#' },
]);

const f = reactive({ year: props.filters.year, month: props.filters.month ?? ('' as number | string) });
const url = () => (props.portal || !props.investor ? route('core.myinvestments') : route('core.investors.statement', props.investor.id));
const go = () => router.get(url(), { year: f.year, month: f.month === '' ? 'all' : f.month }, { preserveState: true });
const monthName = (m: number) => new Date(2000, m - 1, 1).toLocaleString(locale.value === 'bn' ? 'bn-BD' : 'en-GB', { month: 'long' });
const period = computed(() => (props.filters.month ? `${monthName(props.filters.month)} ${props.filters.year}` : String(props.filters.year)));
const num = (v: string) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const label = (l: { name: string; name_bn: string | null }) => (locale.value === 'bn' && l.name_bn ? l.name_bn : l.name);
const print = () => window.print();
const send = () => props.investor && router.post(route('core.investors.mail', props.investor.id), { year: props.filters.year, month: props.filters.month }, { preserveScroll: true });
</script>

<template>
    <Head :title="t('investors.statement')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-end justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('investors.statement') }}<span v-if="investor">: {{ investor.name }}</span></h1>
                    <p class="text-sm text-muted-foreground">{{ period }}</p>
                </div>
                <div class="flex flex-wrap gap-2 print:hidden">
                    <FormSelect v-model="f.year" @update:model-value="go"><option v-for="y in years" :key="y" :value="y">{{ y }}</option></FormSelect>
                    <FormSelect v-model="f.month" :placeholder="t('budget.whole_year')" @update:model-value="go"><option v-for="m in 12" :key="m" :value="m">{{ monthName(m) }}</option></FormSelect>
                    <Button v-if="portal || can('core.investors.print')" variant="outline" @click="print">{{ t('common.print') }}</Button>
                    <Button v-if="!portal && investor && filters.month && can('core.investors.send_mail')" variant="outline" :disabled="!investor.email" @click="send">{{ t('investors.send_mail') }}</Button>
                    <Button v-if="!portal" as-child variant="outline"><Link :href="route('core.investors.index')">{{ t('common.back') }}</Link></Button>
                </div>
            </div>

            <p v-if="!investor" class="rounded-md bg-amber-100 px-3 py-3 text-sm text-amber-900">{{ t('investors.not_linked') }}</p>
            <p v-else-if="!statement?.buildings.length" class="rounded-md bg-muted px-3 py-3 text-sm">{{ t('investors.no_buildings') }}</p>

            <template v-if="statement && statement.buildings.length">
                <div class="grid gap-3 md:grid-cols-3">
                    <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('investors.my_income') }}</div><div class="text-xl font-semibold">{{ num(statement.totals.my_income) }}</div></CardContent></Card>
                    <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('investors.my_expense') }}</div><div class="text-xl font-semibold">{{ num(statement.totals.my_expense) }}</div></CardContent></Card>
                    <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('investors.my_net') }}</div><div class="text-xl font-semibold" :class="Number(statement.totals.my_net) < 0 ? 'text-red-700' : 'text-green-700'">{{ num(statement.totals.my_net) }}</div></CardContent></Card>
                </div>

                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left">
                                <tr>
                                    <th class="px-3 py-2">{{ t('investors.building') }}</th>
                                    <th class="px-3 py-2 text-right">{{ t('investors.share') }}</th>
                                    <th class="px-3 py-2 text-right">{{ t('investors.income') }}</th>
                                    <th class="px-3 py-2 text-right">{{ t('investors.expense') }}</th>
                                    <th class="px-3 py-2 text-right">{{ t('investors.net') }}</th>
                                    <th class="px-3 py-2 text-right">{{ t('investors.my_net') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="b in statement.buildings" :key="b.building_id" class="border-b last:border-0">
                                    <td class="px-3 py-2">{{ b.name }}</td>
                                    <td class="px-3 py-2 text-right">{{ b.share }}%</td>
                                    <td class="px-3 py-2 text-right">{{ num(b.income) }}</td>
                                    <td class="px-3 py-2 text-right">{{ num(b.expense) }}</td>
                                    <td class="px-3 py-2 text-right">{{ num(b.net) }}</td>
                                    <td class="px-3 py-2 text-right font-semibold">{{ num(b.my_net) }}</td>
                                </tr>
                            </tbody>
                            <tfoot class="border-t-2 bg-muted/40 font-semibold">
                                <tr>
                                    <td class="px-3 py-2" colspan="2">{{ t('budget.total') }}</td>
                                    <td class="px-3 py-2 text-right">{{ num(statement.totals.income) }}</td>
                                    <td class="px-3 py-2 text-right">{{ num(statement.totals.expense) }}</td>
                                    <td class="px-3 py-2 text-right">{{ num(statement.totals.net) }}</td>
                                    <td class="px-3 py-2 text-right">{{ num(statement.totals.my_net) }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </CardContent>
                </Card>

                <Card v-for="b in statement.buildings" :key="`d${b.building_id}`" class="break-inside-avoid">
                    <CardHeader class="pb-2"><CardTitle class="text-base">{{ b.name }} ({{ b.share }}%)</CardTitle></CardHeader>
                    <CardContent class="grid gap-4 md:grid-cols-2">
                        <div v-for="part in [{ key: 'income', rows: b.income_lines }, { key: 'expense', rows: b.expense_lines }]" :key="part.key">
                            <div class="mb-1 text-sm font-medium">{{ t(`investors.${part.key}`) }}</div>
                            <table class="w-full text-sm">
                                <thead class="text-left text-xs text-muted-foreground"><tr><th class="py-1"></th><th class="py-1 text-right">{{ t('investors.whole') }}</th><th class="py-1 text-right">{{ t('investors.mine') }}</th></tr></thead>
                                <tbody>
                                    <tr v-if="!part.rows.length"><td colspan="3" class="py-1 text-muted-foreground">-</td></tr>
                                    <tr v-for="l in part.rows" :key="l.code" class="border-t">
                                        <td class="py-1">{{ label(l) }}</td>
                                        <td class="py-1 text-right">{{ num(l.amount) }}</td>
                                        <td class="py-1 text-right">{{ num(l.mine) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </CardContent>
                </Card>
                <p class="text-xs text-muted-foreground">{{ t('investors.note_books') }}</p>
            </template>
        </div>
    </AppLayout>
</template>