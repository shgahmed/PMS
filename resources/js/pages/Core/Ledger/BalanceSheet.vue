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
    amount: string;
}

const props = defineProps<{
    sheet: {
        assets: { rows: Row[]; total: string };
        liabilities: { rows: Row[]; total: string };
        equity: { rows: Row[]; earlier: string; this_year: string; total: string };
        liabilities_and_equity: string;
        balanced: boolean;
        difference: string;
    };
    filters: { on: string; building_id: string };
    buildings: { id: number; name: string }[];
    seesAll: boolean;
}>();

const { t, locale } = useI18n();
const print = () => window.print();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.ledger'), href: '/accounting' },
    { title: t('ledger.tabs.balance'), href: '#' },
]);

const f = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
        router.get(route('core.ledger.balance'), query, { preserveState: true, replace: true });
    }, 300);
});

const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
const name = (r: { name: string; name_bn: string | null }) => (locale.value === 'bn' && r.name_bn ? r.name_bn : r.name);
</script>

<template>
    <Head :title="t('ledger.tabs.balance')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2 print:hidden">
                <h1 class="text-2xl font-semibold">{{ t('nav.core.ledger') }}</h1>
                <Button v-if="can('core.ledger.print')" variant="outline" @click="print">{{ t('common.print') }}</Button>
            </div>
            <LedgerTabs active="balance" class="print:hidden" />

            <div class="grid gap-3 md:grid-cols-3 print:hidden">
                <Input v-model="f.on" type="date" />
                <FormSelect v-model="f.building_id" :placeholder="t('common.all_buildings')">
                    <option v-if="seesAll" value="head_office">{{ t('expenses.head_office') }}</option>
                    <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                </FormSelect>
                <div class="flex items-center">
                    <span class="rounded-full px-2 py-0.5 text-xs" :class="sheet.balanced ? 'bg-green-100 text-green-800' : 'bg-amber-100 text-amber-900'">
                        {{ sheet.balanced ? t('ledger.balanced') : t('ledger.differ_by', { n: money(sheet.difference) }) }}
                    </span>
                </div>
            </div>
            <p v-if="!sheet.balanced && f.building_id" class="text-xs text-muted-foreground">{{ t('ledger.building_sheet_note') }}</p>

            <h2 class="hidden text-lg font-semibold print:block">{{ t('ledger.tabs.balance') }}: {{ f.on }}</h2>

            <div class="grid gap-4 md:grid-cols-2">
                <Card>
                    <CardContent class="p-0">
                        <div class="border-b bg-muted/50 px-3 py-2 text-sm font-medium">{{ t('ledger.assets') }}</div>
                        <table class="w-full text-sm">
                            <tbody>
                                <tr v-for="r in sheet.assets.rows" :key="r.id" class="border-b last:border-0 hover:bg-muted/30">
                                    <td class="px-3 py-1.5"><Link :href="route('core.ledger.account', { account: r.id, to: f.on })" class="underline"><span class="text-muted-foreground">{{ r.code }}</span> {{ name(r) }}</Link></td>
                                    <td class="px-3 py-1.5 text-right">{{ money(r.amount) }}</td>
                                </tr>
                                <tr v-if="sheet.assets.rows.length === 0"><td colspan="2" class="px-3 py-6 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                            </tbody>
                            <tfoot class="border-t-2 bg-muted/40 font-semibold">
                                <tr><td class="px-3 py-2">{{ t('ledger.total_assets') }}</td><td class="px-3 py-2 text-right">{{ money(sheet.assets.total) }}</td></tr>
                            </tfoot>
                        </table>
                    </CardContent>
                </Card>

                <div class="flex flex-col gap-4">
                    <Card>
                        <CardContent class="p-0">
                            <div class="border-b bg-muted/50 px-3 py-2 text-sm font-medium">{{ t('ledger.liabilities') }}</div>
                            <table class="w-full text-sm">
                                <tbody>
                                    <tr v-for="r in sheet.liabilities.rows" :key="r.id" class="border-b last:border-0 hover:bg-muted/30">
                                        <td class="px-3 py-1.5"><Link :href="route('core.ledger.account', { account: r.id, to: f.on })" class="underline"><span class="text-muted-foreground">{{ r.code }}</span> {{ name(r) }}</Link></td>
                                        <td class="px-3 py-1.5 text-right">{{ money(r.amount) }}</td>
                                    </tr>
                                    <tr v-if="sheet.liabilities.rows.length === 0"><td colspan="2" class="px-3 py-4 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                                </tbody>
                                <tfoot class="border-t bg-muted/40 font-semibold">
                                    <tr><td class="px-3 py-2">{{ t('ledger.total_liabilities') }}</td><td class="px-3 py-2 text-right">{{ money(sheet.liabilities.total) }}</td></tr>
                                </tfoot>
                            </table>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardContent class="p-0">
                            <div class="border-b bg-muted/50 px-3 py-2 text-sm font-medium">{{ t('ledger.equity') }}</div>
                            <table class="w-full text-sm">
                                <tbody>
                                    <tr v-for="r in sheet.equity.rows" :key="r.id" class="border-b hover:bg-muted/30">
                                        <td class="px-3 py-1.5"><Link :href="route('core.ledger.account', { account: r.id, to: f.on })" class="underline"><span class="text-muted-foreground">{{ r.code }}</span> {{ name(r) }}</Link></td>
                                        <td class="px-3 py-1.5 text-right">{{ money(r.amount) }}</td>
                                    </tr>
                                    <tr class="border-b"><td class="px-3 py-1.5">{{ t('ledger.profit_earlier') }}</td><td class="px-3 py-1.5 text-right">{{ money(sheet.equity.earlier) }}</td></tr>
                                    <tr><td class="px-3 py-1.5">{{ t('ledger.profit_this_year') }}</td><td class="px-3 py-1.5 text-right">{{ money(sheet.equity.this_year) }}</td></tr>
                                </tbody>
                                <tfoot class="border-t bg-muted/40 font-semibold">
                                    <tr><td class="px-3 py-2">{{ t('ledger.total_equity') }}</td><td class="px-3 py-2 text-right">{{ money(sheet.equity.total) }}</td></tr>
                                    <tr class="border-t-2"><td class="px-3 py-2">{{ t('ledger.total_le') }}</td><td class="px-3 py-2 text-right">{{ money(sheet.liabilities_and_equity) }}</td></tr>
                                </tfoot>
                            </table>
                        </CardContent>
                    </Card>
                </div>
            </div>
        </div>
    </AppLayout>
</template>