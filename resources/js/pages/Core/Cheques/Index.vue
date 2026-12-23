<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can: canPermission } = usePermission();
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import LedgerTabs from '@/components/LedgerTabs.vue';
import Pagination from '@/components/Pagination.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface Row {
    id: number;
    direction: string;
    cheque_no: string | null;
    bank_name: string | null;
    party_name: string;
    amount: string;
    cheque_date: string;
    status: string;
    status_date: string | null;
    building: string | null;
    note: string | null;
    due: boolean;
    post_dated: boolean;
    deposit_bank: string | null;
    linked: boolean;
}

const props = defineProps<{
    cheques: { data: Row[]; links: { url: string | null; label: string; active: boolean }[] };
    filters: Record<string, string>;
    totals: { in_hand: string; to_clear: string; due: number };
    buildings: { id: number; name: string }[];
    banks: { id: number; bank_name: string; account_no: string | null }[];
    seesAll: boolean;
    statuses: string[];
    can: { manage: boolean };
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.ledger'), href: '/accounting' },
    { title: t('ledger.tabs.cheques'), href: '#' },
]);

const f = reactive({
    search: props.filters.search ?? '',
    direction: props.filters.direction ?? '',
    status: props.filters.status ?? '',
    building_id: props.filters.building_id ?? '',
    from: props.filters.from ?? '',
    to: props.filters.to ?? '',
});
let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
        router.get(route('core.ledger.cheques'), query, { preserveState: true, replace: true });
    }, 300);
});

const today = new Date().toISOString().slice(0, 10);
const add = useForm({ direction: 'received', cheque_no: '', bank_name: '', party_name: '', amount: '' as number | string, cheque_date: today, building_id: '' as number | string, note: '' });
const adding = ref(false);
const create = () => add.post(route('core.ledger.cheques.store'), { preserveScroll: true, onSuccess: () => { add.reset(); adding.value = false; } });

// one small form under the row for what is being done to a cheque
const acting = ref<{ id: number; kind: 'deposit' | 'clear' | 'bounce' | 'cancel' } | null>(null);
const act = useForm({ date: today, bank_account_id: '' as number | string, reason: '' });
const begin = (id: number, kind: 'deposit' | 'clear' | 'bounce' | 'cancel') => {
    acting.value = { id, kind };
    act.reset();
    act.clearErrors();
};
const run = () => {
    if (!acting.value) return;
    const { id, kind } = acting.value;
    if (kind === 'bounce' && !confirm(t('ledger.bounce_confirm'))) return;
    act.post(route(`core.ledger.cheques.${kind}`, id), { preserveScroll: true, onSuccess: () => (acting.value = null) });
};

const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
const tone: Record<string, string> = {
    pending: 'bg-blue-100 text-blue-800',
    deposited: 'bg-amber-100 text-amber-800',
    cleared: 'bg-green-100 text-green-800',
    bounced: 'bg-red-100 text-red-800',
    cancelled: 'bg-muted text-muted-foreground',
};
const live = (r: Row) => r.status === 'pending' || r.status === 'deposited';
</script>

<template>
    <Head :title="t('ledger.tabs.cheques')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('nav.core.ledger') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('ledger.cheques_help') }}</p>
                </div>
                <Button v-if="canPermission('core.ledger.add_cheque')" @click="adding = !adding">{{ t('ledger.add_cheque') }}</Button>
            </div>
            <LedgerTabs active="cheques" />

            <Card v-if="adding && canPermission('core.ledger.add_cheque')">
                <CardContent class="pt-6">
                    <form class="grid gap-3 md:grid-cols-4" @submit.prevent="create">
                        <FormField :label="t('ledger.direction')" for="dir" :error="add.errors.direction">
                            <FormSelect id="dir" v-model="add.direction"><option value="received">{{ t('ledger.dir.received') }}</option><option value="issued">{{ t('ledger.dir.issued') }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('ledger.cheque_no')" for="cno" :error="add.errors.cheque_no"><Input id="cno" v-model="add.cheque_no" maxlength="40" /></FormField>
                        <FormField :label="t('ledger.bank_name')" for="cb" :error="add.errors.bank_name"><Input id="cb" v-model="add.bank_name" maxlength="100" /></FormField>
                        <FormField :label="t('ledger.party')" for="cp" :error="add.errors.party_name"><Input id="cp" v-model="add.party_name" maxlength="120" required /></FormField>
                        <FormField :label="t('leases.amount')" for="ca" :error="add.errors.amount"><Input id="ca" type="number" step="0.01" min="0.01" v-model="add.amount" required /></FormField>
                        <FormField :label="t('ledger.cheque_date')" for="cd" :error="add.errors.cheque_date"><Input id="cd" type="date" v-model="add.cheque_date" required /></FormField>
                        <FormField :label="t('units.building')" for="cbld" :error="add.errors.building_id">
                            <FormSelect id="cbld" v-model="add.building_id" :placeholder="seesAll ? t('expenses.head_office') : t('common.select')"><option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('common.notes')" for="cn" :error="add.errors.note"><Input id="cn" v-model="add.note" maxlength="250" /></FormField>
                        <div class="flex gap-2 md:col-span-4"><Button type="submit" :disabled="add.processing">{{ t('common.save') }}</Button><Button type="button" variant="outline" @click="adding = false">{{ t('common.cancel') }}</Button></div>
                    </form>
                </CardContent>
            </Card>

            <div class="grid gap-3 md:grid-cols-3">
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('ledger.in_hand') }}</div><div class="text-xl font-semibold">{{ money(totals.in_hand) }}</div></CardContent></Card>
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('ledger.to_clear') }}</div><div class="text-xl font-semibold">{{ money(totals.to_clear) }}</div></CardContent></Card>
                <Card :class="{ 'border-amber-400': totals.due > 0 }">
                    <CardContent class="pt-4">
                        <div class="text-xs text-muted-foreground">{{ t('ledger.due_cheques') }}</div>
                        <div class="text-xl font-semibold">{{ totals.due }}</div>
                        <button v-if="totals.due > 0" class="text-xs underline" @click="f.status = 'due'">{{ t('ledger.show_due') }}</button>
                    </CardContent>
                </Card>
            </div>

            <div class="grid gap-3 md:grid-cols-6">
                <Input v-model="f.search" :placeholder="t('ledger.cheque_search')" class="md:col-span-2" />
                <FormSelect v-model="f.direction" :placeholder="t('ledger.all_directions')"><option value="received">{{ t('ledger.dir.received') }}</option><option value="issued">{{ t('ledger.dir.issued') }}</option></FormSelect>
                <FormSelect v-model="f.status" :placeholder="t('common.all_statuses')"><option v-for="s in statuses" :key="s" :value="s">{{ t(`ledger.cheque_status.${s}`) }}</option></FormSelect>
                <Input v-model="f.from" type="date" />
                <Input v-model="f.to" type="date" />
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-3 py-2">{{ t('ledger.cheque_date') }}</th>
                                <th class="px-3 py-2">{{ t('ledger.direction') }}</th>
                                <th class="px-3 py-2">{{ t('ledger.cheque_no') }}</th>
                                <th class="px-3 py-2">{{ t('ledger.party') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('leases.amount') }}</th>
                                <th class="px-3 py-2">{{ t('ledger.status') }}</th>
                                <th class="px-3 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <template v-for="r in cheques.data" :key="r.id">
                                <tr class="border-b hover:bg-muted/30" :class="{ 'text-muted-foreground': !live(r) }">
                                    <td class="px-3 py-1.5">
                                        {{ r.cheque_date }}
                                        <div v-if="r.post_dated" class="text-xs text-blue-700">{{ t('ledger.post_dated') }}</div>
                                        <div v-else-if="r.due" class="text-xs font-medium text-amber-700">{{ t('ledger.is_due') }}</div>
                                    </td>
                                    <td class="px-3 py-1.5">{{ t(`ledger.dir.${r.direction}`) }}</td>
                                    <td class="px-3 py-1.5">{{ r.cheque_no ?? '—' }}<div v-if="r.bank_name" class="text-xs text-muted-foreground">{{ r.bank_name }}</div></td>
                                    <td class="px-3 py-1.5">{{ r.party_name }}<div class="text-xs text-muted-foreground">{{ r.building ?? t('expenses.head_office') }}</div><div v-if="r.note" class="text-xs text-muted-foreground">{{ r.note }}</div></td>
                                    <td class="px-3 py-1.5 text-right">{{ money(r.amount) }}</td>
                                    <td class="px-3 py-1.5">
                                        <span class="rounded-full px-2 py-0.5 text-xs" :class="tone[r.status]">{{ t(`ledger.cheque_status.${r.status}`) }}</span>
                                        <div v-if="r.status_date" class="text-xs text-muted-foreground">{{ r.status_date }}</div>
                                        <div v-if="r.deposit_bank" class="text-xs text-muted-foreground">{{ r.deposit_bank }}</div>
                                    </td>
                                    <td v-if="canPermission('core.ledger.cheque_deposit') || canPermission('core.ledger.cheque_clear') || canPermission('core.ledger.cheque_bounce') || canPermission('core.ledger.cheque_cancel')" class="whitespace-nowrap px-3 py-1.5 text-right">
                                        <template v-if="live(r)">
<Button v-if="r.direction === 'received' && r.status === 'pending' && canPermission('core.ledger.cheque_deposit')" size="sm" variant="outline" @click="begin(r.id, 'deposit')">{{ t('ledger.act.deposit') }}</Button>
                <Button v-if="(r.direction === 'issued' || r.status === 'deposited') && canPermission('core.ledger.cheque_clear')" size="sm" variant="outline" @click="begin(r.id, 'clear')">{{ t('ledger.act.clear') }}</Button>
                <Button v-if="canPermission('core.ledger.cheque_bounce')" size="sm" variant="ghost" @click="begin(r.id, 'bounce')">{{ t('ledger.act.bounce') }}</Button>
                <Button v-if="r.status === 'pending' && canPermission('core.ledger.cheque_cancel')" size="sm" variant="ghost" @click="begin(r.id, 'cancel')">{{ t('ledger.act.cancel') }}</Button>
                                        </template>
                                    </td>
                                    <td v-else></td>
                                </tr>
                                <tr v-if="acting && acting.id === r.id" class="border-b bg-muted/30">
                                    <td colspan="7" class="px-3 py-3">
                                        <form class="flex flex-wrap items-end gap-3" @submit.prevent="run">
                                            <div class="text-sm font-medium">{{ t(`ledger.act.${acting.kind}`) }}</div>
                                            <FormField v-if="acting.kind !== 'cancel'" :label="t('leases.date')" for="ad" :error="act.errors.date"><Input id="ad" type="date" :max="today" v-model="act.date" required /></FormField>
                                            <FormField v-if="acting.kind === 'deposit'" :label="t('ledger.deposit_into')" for="ab" :error="act.errors.bank_account_id">
                                                <FormSelect id="ab" v-model="act.bank_account_id" :placeholder="t('common.select')"><option v-for="b in banks" :key="b.id" :value="b.id">{{ b.bank_name }} {{ b.account_no }}</option></FormSelect>
                                            </FormField>
                                            <FormField v-if="acting.kind === 'bounce' || acting.kind === 'cancel'" :label="t('ledger.reason')" for="ar" :error="act.errors.reason"><Input id="ar" v-model="act.reason" maxlength="200" /></FormField>
                                            <Button type="submit" :disabled="act.processing" :variant="acting.kind === 'bounce' ? 'destructive' : 'default'">{{ t('common.save') }}</Button>
                                            <Button type="button" variant="outline" @click="acting = null">{{ t('common.cancel') }}</Button>
                                            <p v-if="acting.kind === 'bounce' && r.linked && r.direction === 'received'" class="basis-full text-xs text-muted-foreground">{{ t('ledger.bounce_help') }}</p>
                                            <p v-if="(act.errors as Record<string, string>).status" class="basis-full text-sm text-red-700">{{ (act.errors as Record<string, string>).status }}</p>
                                        </form>
                                    </td>
                                </tr>
                            </template>
                            <tr v-if="cheques.data.length === 0"><td colspan="7" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                    <Pagination :links="cheques.links" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>