<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    accounts: { id: number; code: string; name: string; name_bn: string | null; type: string }[];
    buildings: { id: number; name: string }[];
    closedThrough: string | null;
}>();

const { t, locale } = useI18n();
const page = usePage();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.ledger'), href: '/accounting' },
    { title: t('ledger.new_entry'), href: '#' },
]);

const blank = () => ({ account_id: '' as number | string, building_id: '' as number | string, debit: '' as number | string, credit: '' as number | string, memo: '' });
const form = useForm({
    date: new Date().toISOString().slice(0, 10),
    memo: '',
    lines: [blank(), blank()],
});

const sum = (side: 'debit' | 'credit') => form.lines.reduce((s, l) => s + Math.round(Number(l[side] || 0) * 100), 0);
const diff = computed(() => sum('debit') - sum('credit'));
const ready = computed(() => sum('debit') > 0 && diff.value === 0);
const name = (a: { name: string; name_bn: string | null }) => (locale.value === 'bn' && a.name_bn ? a.name_bn : a.name);
const fmt = (cents: number) => (cents / 100).toLocaleString(undefined, { minimumFractionDigits: 2 });
const pageErrors = computed(() => Object.entries((page.props.errors ?? {}) as Record<string, string>).filter(([k]) => ['lines', 'date', 'entry'].includes(k)).map(([, m]) => m));

const addLine = () => form.lines.push(blank());
const removeLine = (i: number) => form.lines.length > 2 && form.lines.splice(i, 1);
// typing on one side clears the other: a line is either a debit or a credit
const onDebit = (i: number) => Number(form.lines[i].debit) > 0 && (form.lines[i].credit = '');
const onCredit = (i: number) => Number(form.lines[i].credit) > 0 && (form.lines[i].debit = '');
const submit = () => form.post(route('core.ledger.store'));
</script>

<template>
    <Head :title="t('ledger.new_entry')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <form class="flex flex-col gap-4 p-4" @submit.prevent="submit">
            <h1 class="text-2xl font-semibold">{{ t('ledger.new_entry') }}</h1>
            <p class="text-sm text-muted-foreground">{{ t('ledger.form_hint') }}</p>
            <p v-if="closedThrough" class="rounded-md bg-amber-100 px-3 py-2 text-sm text-amber-900">{{ t('ledger.closed_through', { date: closedThrough }) }}</p>
            <p v-for="(m, i) in pageErrors" :key="i" class="rounded-md bg-red-100 px-3 py-2 text-sm text-red-800">{{ m }}</p>

            <Card>
                <CardContent class="grid gap-4 pt-6 md:grid-cols-3">
                    <FormField :label="t('leases.date')" for="date" :error="form.errors.date"><Input id="date" type="date" v-model="form.date" :min="closedThrough ?? undefined" required /></FormField>
                    <FormField :label="t('ledger.memo')" for="memo" :error="form.errors.memo" class="md:col-span-2"><Input id="memo" v-model="form.memo" maxlength="250" /></FormField>
                </CardContent>
            </Card>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-3 py-2">{{ t('ledger.account') }}</th>
                                <th class="px-3 py-2">{{ t('units.building') }}</th>
                                <th class="px-3 py-2">{{ t('ledger.memo') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('ledger.debit') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('ledger.credit') }}</th>
                                <th class="px-3 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(l, i) in form.lines" :key="i" class="border-b last:border-0 align-top">
                                <td class="px-3 py-1.5 min-w-56">
                                    <FormSelect v-model="l.account_id" :placeholder="t('common.select')" required>
                                        <option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.code }} {{ name(a) }}</option>
                                    </FormSelect>
                                    <div v-if="(form.errors as Record<string, string>)[`lines.${i}.account_id`]" class="text-xs text-red-600">{{ (form.errors as Record<string, string>)[`lines.${i}.account_id`] }}</div>
                                </td>
                                <td class="px-3 py-1.5 min-w-40">
                                    <FormSelect v-model="l.building_id" :placeholder="t('expenses.head_office')">
                                        <option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option>
                                    </FormSelect>
                                </td>
                                <td class="px-3 py-1.5"><Input v-model="l.memo" maxlength="250" /></td>
                                <td class="px-3 py-1.5"><Input v-model="l.debit" type="number" step="0.01" min="0" class="text-right" @input="onDebit(i)" /></td>
                                <td class="px-3 py-1.5"><Input v-model="l.credit" type="number" step="0.01" min="0" class="text-right" @input="onCredit(i)" /></td>
                                <td class="px-3 py-1.5"><Button type="button" variant="ghost" size="sm" :disabled="form.lines.length <= 2" @click="removeLine(i)">✕</Button></td>
                            </tr>
                        </tbody>
                        <tfoot class="border-t-2 bg-muted/40 font-semibold">
                            <tr>
                                <td class="px-3 py-2" colspan="3"><Button type="button" variant="outline" size="sm" @click="addLine">+ {{ t('ledger.add_line') }}</Button></td>
                                <td class="px-3 py-2 text-right">{{ fmt(sum('debit')) }}</td>
                                <td class="px-3 py-2 text-right">{{ fmt(sum('credit')) }}</td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                </CardContent>
            </Card>

            <p v-if="!ready && sum('debit') + sum('credit') > 0" class="text-sm text-red-700">{{ t('ledger.out_of_balance', { n: fmt(Math.abs(diff)) }) }}</p>

            <div class="flex gap-2">
                <Button type="submit" :disabled="form.processing || !ready">{{ t('ledger.post') }}</Button>
                <Button as-child variant="outline"><Link :href="route('core.ledger.journal')">{{ t('common.cancel') }}</Link></Button>
            </div>
        </form>
    </AppLayout>
</template>