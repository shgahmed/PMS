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

interface Row {
    id: number;
    code: string;
    name: string;
    name_bn: string | null;
    type: string;
    open_dr: string;
    open_cr: string;
    move_dr: string;
    move_cr: string;
    close_dr: string;
    close_cr: string;
}

const props = defineProps<{
    trial: { rows: Row[]; totals: Record<string, string>; balanced: boolean };
    filters: { from: string; to: string; building_id: string };
    checks: { key: string; label: string; books: string; records: string; ok: boolean; diff: string }[];
    closedThrough: string | null;
    enabled: boolean;
    can: { manage: boolean; close: boolean };
    buildings: { id: number; name: string }[];
    seesAll: boolean;
}>();

const { t, locale } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.ledger'), href: '/accounting' },
]);

const f = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
        router.get(route('core.ledger.trial'), query, { preserveState: true, replace: true });
    }, 300);
});

const money = (v: string | number) => (Number(v) === 0 ? '' : Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 }));
const moneyAlways = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
const name = (r: { name: string; name_bn: string | null }) => (locale.value === 'bn' && r.name_bn ? r.name_bn : r.name);
const query = computed(() => Object.fromEntries(Object.entries(f).filter(([, v]) => v !== '')));
</script>

<template>
    <Head :title="t('nav.core.ledger')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('nav.core.ledger') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('ledger.subtitle') }}</p>
                </div>
                <Button v-if="canPermission('core.ledger.new_entry')" as-child><Link :href="route('core.ledger.create')">{{ t('ledger.new_entry') }}</Link></Button>
            </div>

            <LedgerTabs active="trial" />

            <div v-if="!enabled" class="rounded-md border border-amber-400 bg-amber-50 p-3 text-sm text-amber-900">{{ t('ledger.switched_off') }}</div>
            <div v-if="closedThrough" class="text-sm text-muted-foreground">{{ t('ledger.closed_through', { date: closedThrough }) }}</div>

            <Card v-if="checks.length">
                <CardContent class="pt-4">
                    <div class="mb-2 text-sm font-medium">{{ t('ledger.checks') }}</div>
                    <p class="mb-2 text-xs text-muted-foreground">{{ t('ledger.checks_help') }}</p>
                    <table class="w-full text-sm">
                        <thead class="text-left text-xs text-muted-foreground">
                            <tr>
                                <th class="py-1">{{ t('ledger.check') }}</th>
                                <th class="py-1 text-right">{{ t('ledger.in_books') }}</th>
                                <th class="py-1 text-right">{{ t('ledger.in_records') }}</th>
                                <th class="py-1 text-right">{{ t('ledger.difference') }}</th>
                                <th class="py-1"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="c in checks" :key="c.key" class="border-t">
                                <td class="py-1">{{ t(`ledger.check_names.${c.key}`, c.label) }}</td>
                                <td class="py-1 text-right">{{ moneyAlways(c.books) }}</td>
                                <td class="py-1 text-right">{{ moneyAlways(c.records) }}</td>
                                <td class="py-1 text-right">{{ moneyAlways(c.diff) }}</td>
                                <td class="py-1 text-right">
                                    <span class="rounded-full px-2 py-0.5 text-xs" :class="c.ok ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'">
                                        {{ c.ok ? t('ledger.agree') : t('ledger.differ') }}
                                    </span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>

            <div class="grid gap-3 md:grid-cols-4">
                <Input v-model="f.from" type="date" />
                <Input v-model="f.to" type="date" />
                <FormSelect v-model="f.building_id" :placeholder="t('common.all_buildings')">
                    <option v-if="seesAll" value="head_office">{{ t('expenses.head_office') }}</option>
                    <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                </FormSelect>
                <div class="flex items-center">
                    <span class="rounded-full px-2 py-0.5 text-xs" :class="trial.balanced ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'">
                        {{ trial.balanced ? t('ledger.balanced') : t('ledger.not_balanced') }}
                    </span>
                </div>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-3 py-2" rowspan="2">{{ t('ledger.account') }}</th>
                                <th class="px-3 py-2 text-center" colspan="2">{{ t('ledger.opening') }}</th>
                                <th class="px-3 py-2 text-center" colspan="2">{{ t('ledger.movement') }}</th>
                                <th class="px-3 py-2 text-center" colspan="2">{{ t('ledger.closing') }}</th>
                            </tr>
                            <tr class="text-xs text-muted-foreground">
                                <template v-for="n in 3" :key="n">
                                    <th class="px-3 py-1 text-right">{{ t('ledger.debit') }}</th>
                                    <th class="px-3 py-1 text-right">{{ t('ledger.credit') }}</th>
                                </template>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in trial.rows" :key="r.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-3 py-1.5">
                                    <Link :href="route('core.ledger.account', { account: r.id, ...query })" class="underline">
                                        <span class="text-muted-foreground">{{ r.code }}</span> {{ name(r) }}
                                    </Link>
                                </td>
                                <td class="px-3 py-1.5 text-right">{{ money(r.open_dr) }}</td>
                                <td class="px-3 py-1.5 text-right">{{ money(r.open_cr) }}</td>
                                <td class="px-3 py-1.5 text-right">{{ money(r.move_dr) }}</td>
                                <td class="px-3 py-1.5 text-right">{{ money(r.move_cr) }}</td>
                                <td class="px-3 py-1.5 text-right">{{ money(r.close_dr) }}</td>
                                <td class="px-3 py-1.5 text-right">{{ money(r.close_cr) }}</td>
                            </tr>
                            <tr v-if="trial.rows.length === 0"><td colspan="7" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                        <tfoot v-if="trial.rows.length" class="border-t-2 bg-muted/40 font-semibold">
                            <tr>
                                <td class="px-3 py-2">{{ t('ledger.total') }}</td>
                                <td class="px-3 py-2 text-right">{{ moneyAlways(trial.totals.open_dr) }}</td>
                                <td class="px-3 py-2 text-right">{{ moneyAlways(trial.totals.open_cr) }}</td>
                                <td class="px-3 py-2 text-right">{{ moneyAlways(trial.totals.move_dr) }}</td>
                                <td class="px-3 py-2 text-right">{{ moneyAlways(trial.totals.move_cr) }}</td>
                                <td class="px-3 py-2 text-right">{{ moneyAlways(trial.totals.close_dr) }}</td>
                                <td class="px-3 py-2 text-right">{{ moneyAlways(trial.totals.close_cr) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>