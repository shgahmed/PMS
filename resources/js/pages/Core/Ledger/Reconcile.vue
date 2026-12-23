<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

interface Line {
    id: number;
    date: string;
    entry_id: number;
    entry_no: string;
    memo: string | null;
    debit: string | null;
    credit: string | null;
    ticked: boolean;
}

const props = defineProps<{
    rec: { id: number; statement_date: string; statement_balance: string; note: string | null; final: boolean; finalized_at: string | null; by: string | null; bank: string; bank_id: number };
    lines: Line[];
    summary: { book: string; cleared: string; statement: string; difference: string; balanced: boolean; outstanding_in: string; outstanding_out: string };
}>();

const { t } = useI18n();
const page = usePage();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.ledger'), href: '/accounting' },
    { title: t('ledger.tabs.banks'), href: '/accounting/banks' },
    { title: props.rec.bank, href: '#' },
]);

const ticked = ref<Set<number>>(new Set(props.lines.filter((l) => l.ticked).map((l) => l.id)));
const toggle = (id: number) => {
    const s = new Set(ticked.value);
    s.has(id) ? s.delete(id) : s.add(id);
    ticked.value = s;
};

// the difference on screen follows the ticks at once; the server confirms it on save
const cents = (v: string | null) => Math.round(Number(v ?? 0) * 100);
const savedTicked = computed(() => props.lines.filter((l) => l.ticked));
const base = computed(() => cents(props.summary.cleared) - savedTicked.value.reduce((s, l) => s + cents(l.debit) - cents(l.credit), 0));
const clearedNow = computed(() => base.value + props.lines.filter((l) => ticked.value.has(l.id)).reduce((s, l) => s + cents(l.debit) - cents(l.credit), 0));
const differenceNow = computed(() => cents(props.summary.statement) - clearedNow.value);
const fmt = (c: number) => (c / 100).toLocaleString(undefined, { minimumFractionDigits: 2 });
const money = (v: string | null) => (v === null ? '' : Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 }));

const pageErrors = computed(() => Object.values((page.props.errors ?? {}) as Record<string, string>));
const payload = () => ({ lines: [...ticked.value] });
const save = () => router.post(route('core.ledger.banks.save', props.rec.id), payload(), { preserveScroll: true });
const finalize = () => confirm(t('ledger.finalize_confirm')) && router.post(route('core.ledger.banks.finalize', props.rec.id), payload());
const discard = () => confirm(t('ledger.discard_confirm')) && router.delete(route('core.ledger.banks.discard', props.rec.id));
const tickAll = () => (ticked.value = new Set(props.lines.map((l) => l.id)));
const untickAll = () => (ticked.value = new Set());
</script>

<template>
    <Head :title="rec.bank" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ rec.bank }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('ledger.statement_of', { date: rec.statement_date }) }}</p>
                </div>
                <Button variant="outline" as-child><Link :href="route('core.ledger.banks')">{{ t('ledger.back') }}</Link></Button>
            </div>

            <p v-for="(m, i) in pageErrors" :key="i" class="rounded-md bg-red-100 px-3 py-2 text-sm text-red-800">{{ m }}</p>
            <p v-if="rec.final" class="rounded-md bg-green-100 px-3 py-2 text-sm text-green-800">{{ t('ledger.finalized_by', { at: rec.finalized_at, by: rec.by ?? '' }) }}</p>

            <div class="grid gap-3 md:grid-cols-4">
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('ledger.statement_balance') }}</div><div class="text-lg font-semibold">{{ money(summary.statement) }}</div></CardContent></Card>
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('ledger.cleared_balance') }}</div><div class="text-lg font-semibold">{{ fmt(clearedNow) }}</div></CardContent></Card>
                <Card :class="differenceNow === 0 ? 'border-green-500' : 'border-amber-400'">
                    <CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('ledger.difference') }}</div><div class="text-lg font-semibold">{{ fmt(differenceNow) }}</div></CardContent>
                </Card>
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('ledger.book_balance') }}</div><div class="text-lg font-semibold">{{ money(summary.book) }}</div></CardContent></Card>
            </div>

            <div v-if="!rec.final" class="flex flex-wrap gap-2">
<Button v-if="can('core.ledger.save_reconciliation')" @click="save">{{ t('common.save') }}</Button>
            <Button v-if="can('core.ledger.finalize_reconciliation')" :disabled="differenceNow !== 0" @click="finalize">{{ t('ledger.finalize') }}</Button>
                <Button variant="outline" @click="tickAll">{{ t('ledger.tick_all') }}</Button>
                <Button variant="outline" @click="untickAll">{{ t('ledger.untick_all') }}</Button>
                <Button v-if="can('core.ledger.discard_reconciliation')" variant="destructive" @click="discard">{{ t('ledger.discard') }}</Button>
            </div>
            <p v-if="!rec.final" class="text-xs text-muted-foreground">{{ t('ledger.rec_help') }}</p>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="w-10 px-3 py-2"></th>
                                <th class="px-3 py-2">{{ t('leases.date') }}</th>
                                <th class="px-3 py-2">{{ t('ledger.entry') }}</th>
                                <th class="px-3 py-2">{{ t('ledger.memo') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('ledger.deposit') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('ledger.withdrawal') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="l in lines" :key="l.id" class="border-b last:border-0 hover:bg-muted/30" :class="{ 'bg-green-50': ticked.has(l.id) }">
                                <td class="px-3 py-1.5"><input type="checkbox" :checked="ticked.has(l.id)" :disabled="rec.final" @change="toggle(l.id)" /></td>
                                <td class="px-3 py-1.5">{{ l.date }}</td>
                                <td class="px-3 py-1.5"><Link :href="route('core.ledger.show', l.entry_id)" class="underline">{{ l.entry_no }}</Link></td>
                                <td class="px-3 py-1.5">{{ l.memo }}</td>
                                <td class="px-3 py-1.5 text-right">{{ money(l.debit) }}</td>
                                <td class="px-3 py-1.5 text-right">{{ money(l.credit) }}</td>
                            </tr>
                            <tr v-if="lines.length === 0"><td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>