<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { usePermission } from '@/composables/usePermission';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

interface Item {
    id: number;
    code: string | null;
    description: string;
    trade: string;
    cost_head: string;
    phase_id: number | null;
    floor: string | null;
    unit: string;
    qty: string;
    rate: string;
    amount: string;
    notes: string | null;
}

const props = defineProps<{
    project: { id: number; code: string; name: string; status: string; open: boolean };
    version: { id: number; label: string; version_no: number; note: string | null; current: boolean };
    versions: { id: number; label: string; note: string | null; at: string }[];
    editable: boolean;
    frozenByBudget: boolean;
    items: Item[];
    totals: { total: number; by_trade: Record<string, number>; by_head: Record<string, number>; by_phase: Record<string, number>; count: number };
    phases: { id: number; name: string }[];
    trades: string[];
    heads: string[];
    units: string[];
}>();

const { t } = useI18n();
const { can } = usePermission();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('boq.title'), href: '/construction/boq' },
    { title: props.project.name, href: '#' },
]);
const money = (v: string | number) => Number(v).toLocaleString(undefined, { maximumFractionDigits: 2 });
const phaseName = (id: number | null) => props.phases.find((p) => p.id === id)?.name ?? '—';

// ───── filter ─────
const q = ref('');
const tradeFilter = ref('');
const shown = computed(() =>
    props.items.filter(
        (i) => (!tradeFilter.value || i.trade === tradeFilter.value) && (!q.value || `${i.code ?? ''} ${i.description} ${i.floor ?? ''}`.toLowerCase().includes(q.value.toLowerCase())),
    ),
);
const shownTotal = computed(() => shown.value.reduce((s, i) => s + Number(i.amount), 0));

// ───── edit ─────
const editing = ref<number | 'new' | null>(null);
const f = useForm({ code: '', description: '', trade: 'civil', cost_head: 'material', phase_id: '' as string | number, floor: '', unit: 'cft', qty: '' as string | number, rate: '' as string | number, notes: '' });
const open = (i: Item | null) => {
    f.clearErrors();
    editing.value = i ? i.id : 'new';
    f.code = i?.code ?? '';
    f.description = i?.description ?? '';
    f.trade = i?.trade ?? 'civil';
    f.cost_head = i?.cost_head ?? 'material';
    f.phase_id = i?.phase_id ?? '';
    f.floor = i?.floor ?? '';
    f.unit = i?.unit ?? 'cft';
    f.qty = i ? Number(i.qty) : '';
    f.rate = i ? Number(i.rate) : '';
    f.notes = i?.notes ?? '';
};
const preview = computed(() => Math.round(Number(f.qty || 0) * Number(f.rate || 0) * 100) / 100);
const save = () => {
    const opts = { preserveScroll: true, onSuccess: () => (editing.value = null) };
    editing.value === 'new' ? f.post(route('construction.projects.boq.items.store', props.project.id), opts) : f.put(route('construction.projects.boq.items.update', [props.project.id, editing.value]), opts);
};
const remove = (i: Item) => confirm(t('common.confirm_delete')) && router.delete(route('construction.projects.boq.items.destroy', [props.project.id, i.id]), { preserveScroll: true });

// ───── versions ─────
const pick = (e: Event) => {
    const id = (e.target as HTMLSelectElement).value;
    router.get(route('construction.projects.boq', props.project.id), id && Number(id) !== props.versions[0].id ? { version: id } : {});
};
const note = ref('');
const revise = () => router.post(route('construction.projects.boq.revise', props.project.id), { note: note.value });
</script>

<template>
    <Head :title="`${t('boq.title')} — ${project.name}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('boq.title') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ project.code }} · {{ project.name }}</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <select class="h-9 rounded-md border bg-background px-2 text-sm" :value="version.id" @change="pick">
                        <option v-for="v in versions" :key="v.id" :value="v.id">{{ v.label }} ({{ v.at }})</option>
                    </select>
                    <Button v-if="editable && can('construction.boq.add')" size="sm" @click="open(null)">{{ t('boq.add_item') }}</Button>
                    <Button v-if="editable && can('construction.boq.import')" as-child size="sm" variant="outline"><Link :href="route('construction.projects.boq.import', project.id)">{{ t('boq.import') }}</Link></Button>
                    <Button v-if="can('construction.boq.export')" as-child size="sm" variant="outline"><a :href="route('construction.projects.boq.export', { project: project.id, version: version.id })">{{ t('boq.export') }}</a></Button>
                    <Button v-if="can('construction.budget.view')" as-child size="sm" variant="outline"><Link :href="route('construction.projects.budget', project.id)">{{ t('boq.budget') }}</Link></Button>
                </div>
            </div>

            <p v-if="!project.open" class="rounded-md border bg-muted/50 p-2 text-sm">{{ t('boq.project_closed') }}</p>
            <div v-else-if="!version.current" class="rounded-md border bg-muted/50 p-2 text-sm">{{ t('boq.history', { label: version.label }) }}</div>
            <div v-else-if="frozenByBudget" class="flex flex-wrap items-center gap-2 rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">
                <span class="flex-1">{{ t('boq.frozen') }}</span>
                <input v-model="note" :placeholder="t('boq.revision_note')" maxlength="250" class="h-8 rounded-md border bg-background px-2 text-foreground" />
                <Button v-if="can('construction.boq.revise')" size="sm" @click="revise">{{ t('boq.revise') }}</Button>
            </div>
            <p v-if="version.note" class="text-sm text-muted-foreground">{{ version.label }}: {{ version.note }}</p>

            <div class="grid gap-4 md:grid-cols-3">
                <Card>
                    <CardHeader><CardTitle class="text-base">{{ t('boq.total') }}</CardTitle></CardHeader>
                    <CardContent><div class="text-3xl font-semibold">{{ money(totals.total) }}</div><div class="text-sm text-muted-foreground">{{ t('boq.n_items', { n: totals.count }) }}</div></CardContent>
                </Card>
                <Card>
                    <CardHeader><CardTitle class="text-base">{{ t('boq.by_head') }}</CardTitle></CardHeader>
                    <CardContent class="space-y-0.5 text-sm">
                        <div v-for="(v, k) in totals.by_head" :key="k" class="flex justify-between"><span>{{ t(`boq.head.${k}`) }}</span><span>{{ money(v) }}</span></div>
                        <div v-if="!Object.keys(totals.by_head).length" class="text-muted-foreground">—</div>
                    </CardContent>
                </Card>
                <Card>
                    <CardHeader><CardTitle class="text-base">{{ t('boq.by_trade') }}</CardTitle></CardHeader>
                    <CardContent class="space-y-0.5 text-sm">
                        <div v-for="(v, k) in totals.by_trade" :key="k" class="flex justify-between"><span>{{ t(`boq.trade.${k}`) }}</span><span>{{ money(v) }}</span></div>
                        <div v-if="!Object.keys(totals.by_trade).length" class="text-muted-foreground">—</div>
                    </CardContent>
                </Card>
            </div>

            <Card v-if="editing !== null">
                <CardHeader><CardTitle class="text-base">{{ editing === 'new' ? t('boq.add_item') : t('boq.edit_item') }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="grid gap-3 md:grid-cols-4" @submit.prevent="save">
                        <FormField :label="t('boq.code')" for="b_code" :error="f.errors.code"><Input id="b_code" v-model="f.code" maxlength="30" /></FormField>
                        <FormField :label="t('boq.description')" for="b_desc" :error="f.errors.description" class="md:col-span-3"><Input id="b_desc" v-model="f.description" maxlength="250" required /></FormField>
                        <FormField :label="t('boq.trade_label')" for="b_trade" :error="f.errors.trade">
                            <FormSelect id="b_trade" v-model="f.trade"><option v-for="k in trades" :key="k" :value="k">{{ t(`boq.trade.${k}`) }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('boq.head_label')" for="b_head" :error="f.errors.cost_head">
                            <FormSelect id="b_head" v-model="f.cost_head"><option v-for="k in heads" :key="k" :value="k">{{ t(`boq.head.${k}`) }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('boq.phase')" for="b_phase" :error="f.errors.phase_id">
                            <FormSelect id="b_phase" v-model="f.phase_id" :placeholder="t('common.select')"><option v-for="p in phases" :key="p.id" :value="p.id">{{ p.name }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('boq.floor')" for="b_floor" :error="f.errors.floor"><Input id="b_floor" v-model="f.floor" maxlength="40" /></FormField>
                        <FormField :label="t('boq.unit')" for="b_unit" :error="f.errors.unit"><Input id="b_unit" v-model="f.unit" list="boq-units" maxlength="15" required /><datalist id="boq-units"><option v-for="u in units" :key="u" :value="u" /></datalist></FormField>
                        <FormField :label="t('boq.qty')" for="b_qty" :error="f.errors.qty"><Input id="b_qty" type="number" min="0" step="0.001" v-model="f.qty" required /></FormField>
                        <FormField :label="t('boq.rate')" for="b_rate" :error="f.errors.rate"><Input id="b_rate" type="number" min="0" step="0.01" v-model="f.rate" required /></FormField>
                        <FormField :label="t('boq.amount')" for="b_amt"><div id="b_amt" class="flex h-9 items-center text-sm font-medium">{{ money(preview) }}</div></FormField>
                        <FormField :label="t('common.notes')" for="b_notes" :error="f.errors.notes" class="md:col-span-4"><Input id="b_notes" v-model="f.notes" maxlength="250" /></FormField>
                        <p v-if="f.errors.version || f.errors.project" class="text-sm text-red-600 md:col-span-4">{{ f.errors.version || f.errors.project }}</p>
                        <div class="flex gap-2 md:col-span-4">
                            <Button type="submit" size="sm" :disabled="f.processing">{{ t('common.save') }}</Button>
                            <Button type="button" size="sm" variant="outline" @click="editing = null">{{ t('common.cancel') }}</Button>
                        </div>
                    </form>
                </CardContent>
            </Card>

            <div class="grid gap-3 md:grid-cols-3">
                <Input v-model="q" :placeholder="t('boq.search')" />
                <FormSelect v-model="tradeFilter" :placeholder="t('boq.all_trades')"><option v-for="k in trades" :key="k" :value="k">{{ t(`boq.trade.${k}`) }}</option></FormSelect>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-3 py-2">{{ t('boq.code') }}</th>
                                <th class="px-3 py-2">{{ t('boq.description') }}</th>
                                <th class="px-3 py-2">{{ t('boq.phase') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('boq.qty') }}</th>
                                <th class="px-3 py-2">{{ t('boq.unit') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('boq.rate') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('boq.amount') }}</th>
                                <th v-if="editable" class="px-3 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="i in shown" :key="i.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-3 py-2 text-muted-foreground">{{ i.code ?? '' }}</td>
                                <td class="px-3 py-2">
                                    <div class="font-medium">{{ i.description }}</div>
                                    <div class="text-xs text-muted-foreground">{{ [t(`boq.trade.${i.trade}`), t(`boq.head.${i.cost_head}`), i.floor, i.notes].filter(Boolean).join(' · ') }}</div>
                                </td>
                                <td class="px-3 py-2">{{ phaseName(i.phase_id) }}</td>
                                <td class="px-3 py-2 text-right">{{ money(i.qty) }}</td>
                                <td class="px-3 py-2">{{ i.unit }}</td>
                                <td class="px-3 py-2 text-right">{{ money(i.rate) }}</td>
                                <td class="px-3 py-2 text-right font-medium">{{ money(i.amount) }}</td>
                                <td v-if="editable" class="whitespace-nowrap px-3 py-2 text-right">
                                    <Button v-if="can('construction.boq.edit')" size="sm" variant="outline" @click="open(i)">{{ t('common.edit') }}</Button>
                                    <Button v-if="can('construction.boq.delete')" size="sm" variant="ghost" class="text-red-600" @click="remove(i)">{{ t('common.delete') }}</Button>
                                </td>
                            </tr>
                            <tr v-if="shown.length === 0"><td colspan="8" class="px-3 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                        <tfoot v-if="shown.length" class="border-t bg-muted/30 font-medium">
                            <tr><td colspan="6" class="px-3 py-2 text-right">{{ t('boq.total') }}</td><td class="px-3 py-2 text-right">{{ money(shownTotal) }}</td><td v-if="editable"></td></tr>
                        </tfoot>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
