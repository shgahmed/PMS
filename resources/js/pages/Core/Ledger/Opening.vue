<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import LedgerTabs from '@/components/LedgerTabs.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

type Account = { id: number; code: string; name: string; name_bn: string | null; type: string };
type Line = { account_id: number | string; building_id: number | string; debit: number | string; credit: number | string };

const props = defineProps<{
    accounts: Account[];
    buildings: { id: number; name: string; code: string }[];
    current: { id: number; entry_no: string; date: string; lines: Line[]; plug: { side: 'debit' | 'credit'; amount: string } | null } | null;
    closedThrough: string | null;
}>();

const { t, locale } = useI18n();
const page = usePage();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.ledger'), href: '/accounting' },
    { title: t('ledger.tabs.opening'), href: '#' },
]);

const blank = (): Line => ({ account_id: '', building_id: '', debit: '', credit: '' });
const form = useForm({
    date: props.current?.date ?? new Date().toISOString().slice(0, 10),
    lines: props.current?.lines.length ? props.current.lines.map((l) => ({ ...l, building_id: l.building_id ?? '' })) : [blank(), blank(), blank()],
});

const cents = (v: number | string) => Math.round(Number(v || 0) * 100);
const sum = (side: 'debit' | 'credit') => form.lines.reduce((s, l) => s + cents(l[side]), 0);
const plug = computed(() => sum('debit') - sum('credit'));
const fmt = (c: number) => (c / 100).toLocaleString(undefined, { minimumFractionDigits: 2 });
const name = (a: Account) => (locale.value === 'bn' && a.name_bn ? a.name_bn : a.name);
const pageErrors = computed(() => Object.entries((page.props.errors ?? {}) as Record<string, string>).filter(([k]) => ['lines', 'date'].includes(k)).map(([, m]) => m));
const err = (k: string) => (form.errors as Record<string, string>)[k];

const addLine = () => form.lines.push(blank());
const removeLine = (i: number) => form.lines.length > 1 && form.lines.splice(i, 1);
const onDebit = (i: number) => Number(form.lines[i].debit) > 0 && (form.lines[i].credit = '');
const onCredit = (i: number) => Number(form.lines[i].credit) > 0 && (form.lines[i].debit = '');
const submit = () => form.post(route('core.ledger.opening.store'));

// CSV: account_code,debit,credit,building_code  (first row may be a header)
const sample = () => {
    const blob = new Blob(['account_code,debit,credit,building_code\n1010,50000,,\n1020,250000,,\n2200,,100000,\n'], { type: 'text/csv' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = 'opening-balances-sample.csv';
    a.click();
};
const skipped = ref<string[]>([]);
const loadCsv = async (e: Event) => {
    const file = (e.target as HTMLInputElement).files?.[0];
    if (!file) return;
    const rows = (await file.text()).split(/\r?\n/).map((r) => r.split(',').map((c) => c.trim().replace(/^"|"$/g, '')));
    const lines: Line[] = [];
    skipped.value = [];
    for (const r of rows) {
        if (!r[0] || r[0].toLowerCase().startsWith('account')) continue;
        const account = props.accounts.find((a) => a.code === r[0]);
        const building = r[3] ? props.buildings.find((b) => b.code === r[3]) : null;
        if (!account || (r[3] && !building)) {
            skipped.value.push(r.join(','));
            continue;
        }
        lines.push({ account_id: account.id, building_id: building?.id ?? '', debit: r[1] ?? '', credit: r[2] ?? '' });
    }
    if (lines.length) form.lines = lines;
    (e.target as HTMLInputElement).value = '';
};
</script>

<template>
    <Head :title="t('ledger.tabs.opening')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">{{ t('ledger.title') }}</h1>
            <LedgerTabs active="opening" />

            <p class="text-sm text-muted-foreground">{{ t('ledger.opening.hint') }}</p>
            <p v-if="current" class="rounded-md bg-blue-100 px-3 py-2 text-sm text-blue-900">
                {{ t('ledger.opening.current', { no: current.entry_no, date: current.date }) }}
                <Link :href="route('core.ledger.show', current.id)" class="underline">{{ t('ledger.opening.view') }}</Link>
            </p>
            <p v-if="closedThrough" class="rounded-md bg-amber-100 px-3 py-2 text-sm text-amber-900">{{ t('ledger.closed_through', { date: closedThrough }) }}</p>
            <p v-for="(m, i) in pageErrors" :key="i" class="rounded-md bg-red-100 px-3 py-2 text-sm text-red-800">{{ m }}</p>
            <p v-if="skipped.length" class="rounded-md bg-amber-100 px-3 py-2 text-sm text-amber-900">{{ t('ledger.opening.skipped', { rows: skipped.join(' | ') }) }}</p>

            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <Card>
                    <CardContent class="grid items-end gap-4 pt-6 md:grid-cols-3">
                        <FormField :label="t('ledger.opening.date')" for="date" :error="form.errors.date"><Input id="date" type="date" v-model="form.date" :min="closedThrough ?? undefined" :max="new Date().toISOString().slice(0, 10)" required /></FormField>
                        <div class="flex gap-2 md:col-span-2">
                            <label class="inline-flex cursor-pointer items-center rounded-md border px-3 py-2 text-sm hover:bg-muted">
                                {{ t('ledger.opening.upload') }}
                                <input type="file" accept=".csv,text/csv" class="hidden" @change="loadCsv" />
                            </label>
                            <Button type="button" variant="outline" @click="sample">{{ t('ledger.opening.sample') }}</Button>
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left">
                                <tr>
                                    <th class="px-3 py-2">{{ t('ledger.account') }}</th>
                                    <th class="px-3 py-2">{{ t('units.building') }}</th>
                                    <th class="px-3 py-2 text-right">{{ t('ledger.debit') }}</th>
                                    <th class="px-3 py-2 text-right">{{ t('ledger.credit') }}</th>
                                    <th class="px-3 py-2"></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(l, i) in form.lines" :key="i" class="border-b align-top last:border-0">
                                    <td class="min-w-56 px-3 py-1.5">
                                        <FormSelect v-model="l.account_id" :placeholder="t('common.select')" required>
                                            <option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.code }} {{ name(a) }}</option>
                                        </FormSelect>
                                        <div v-if="err(`lines.${i}.account_id`)" class="text-xs text-red-600">{{ err(`lines.${i}.account_id`) }}</div>
                                    </td>
                                    <td class="min-w-40 px-3 py-1.5">
                                        <FormSelect v-model="l.building_id" :placeholder="t('expenses.head_office')">
                                            <option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option>
                                        </FormSelect>
                                    </td>
                                    <td class="px-3 py-1.5"><Input v-model="l.debit" type="number" step="0.01" min="0" class="text-right" @input="onDebit(i)" /></td>
                                    <td class="px-3 py-1.5"><Input v-model="l.credit" type="number" step="0.01" min="0" class="text-right" @input="onCredit(i)" /></td>
                                    <td class="px-3 py-1.5"><Button type="button" variant="ghost" size="sm" :disabled="form.lines.length <= 1" @click="removeLine(i)">✕</Button></td>
                                </tr>
                            </tbody>
                            <tfoot class="border-t-2 bg-muted/40 font-semibold">
                                <tr>
                                    <td class="px-3 py-2" colspan="2"><Button type="button" variant="outline" size="sm" @click="addLine">+ {{ t('ledger.add_line') }}</Button></td>
                                    <td class="px-3 py-2 text-right">{{ fmt(sum('debit')) }}</td>
                                    <td class="px-3 py-2 text-right">{{ fmt(sum('credit')) }}</td>
                                    <td></td>
                                </tr>
                                <tr v-if="plug !== 0" class="font-normal text-muted-foreground">
                                    <td class="px-3 py-2" colspan="2">{{ t('ledger.opening.plug') }}</td>
                                    <td class="px-3 py-2 text-right">{{ plug < 0 ? fmt(-plug) : '' }}</td>
                                    <td class="px-3 py-2 text-right">{{ plug > 0 ? fmt(plug) : '' }}</td>
                                    <td></td>
                                </tr>
                            </tfoot>
                        </table>
                    </CardContent>
                </Card>

                <div class="flex gap-2">
                    <Button type="submit" :disabled="form.processing || sum('debit') + sum('credit') === 0">{{ current ? t('ledger.opening.replace') : t('ledger.opening.save') }}</Button>
                </div>
            </form>
        </div>
    </AppLayout>
</template>