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
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

interface Line {
    category_id: number;
    name: string | null;
    name_bn: string | null;
    source: 'boq' | 'manual' | 'contingency' | 'none';
    budget: number;
    committed: number;
    actual: number;
    remaining: number;
    percent: number;
    state: 'ok' | 'warn' | 'over';
}
interface Transfer {
    id: number;
    from: string | null;
    from_bn: string | null;
    to: string | null;
    to_bn: string | null;
    amount: string;
    reason: string;
    status: 'pending' | 'approved' | 'rejected';
    by: string | null;
    decided_by: string | null;
    decision_note: string | null;
    at: string;
}

const props = defineProps<{
    project: { id: number; code: string; name: string; status: string; open: boolean };
    budget: { status: 'draft' | 'approved'; total: string; contingency_percent: string; approved_at: string | null; approved_by: string | null; boq_version: string | null } | null;
    lines: Line[];
    total: { budget: number; committed: number; actual: number; remaining: number; percent: number; state: 'ok' | 'warn' | 'over' };
    boqTotal: number;
    contingency: { budget: number; used: number; moved: number };
    transfers: Transfer[];
    categories: { id: number; name: string; name_bn: string | null }[];
    canEdit: boolean;
    canApprove: boolean;
}>();

const { t, locale } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('budgetc.title'), href: '/construction/budget' },
    { title: props.project.name, href: '#' },
]);
const money = (v: number | string) => Number(v).toLocaleString(undefined, { maximumFractionDigits: 2 });
const label = (en: string | null, bn: string | null) => (locale.value === 'bn' && bn ? bn : (en ?? '—'));
const bar = (s: string) => ({ ok: 'bg-primary', warn: 'bg-amber-500', over: 'bg-red-500' })[s] ?? 'bg-primary';
const stateBadge = (s: string) => ({ ok: 'bg-green-100 text-green-800', warn: 'bg-amber-100 text-amber-800', over: 'bg-red-100 text-red-800' })[s] ?? '';

const draft = computed(() => props.budget?.status !== 'approved');

// ───── build / approve ─────
const build = useForm({ contingency_percent: props.budget?.contingency_percent ?? '5' });
const doBuild = () => build.post(route('construction.projects.budget.build', props.project.id), { preserveScroll: true });
const approve = () => confirm(t('budgetc.confirm_approve')) && router.post(route('construction.projects.budget.approve', props.project.id), {}, { preserveScroll: true });
const submit = () => confirm(t('budgetc.confirm_submit', t('budgetc.confirm_approve'))) && router.post(route('construction.projects.budget.submit', props.project.id), {}, { preserveScroll: true });
const reopen = () => confirm(t('budgetc.confirm_reopen')) && router.post(route('construction.projects.budget.reopen', props.project.id), {}, { preserveScroll: true });

// ───── hand-typed lines ─────
const manual = useForm({ category_id: '' as string | number, amount: '' as string | number });
const addManual = () => manual.post(route('construction.projects.budget.manual', props.project.id), { preserveScroll: true, onSuccess: () => manual.reset('amount') });
const editManual = (l: Line) => {
    manual.category_id = l.category_id;
    manual.amount = l.budget;
};

// ───── transfers ─────
const showTransfer = ref(false);
const tf = useForm({ from_category_id: '' as string | number, to_category_id: '' as string | number, amount: '' as string | number, reason: '' });
const askTransfer = () => tf.post(route('construction.projects.budget.transfer', props.project.id), { preserveScroll: true, onSuccess: () => { tf.reset(); showTransfer.value = false; } });
const decide = (tr: Transfer, decision: 'approve' | 'reject') => {
    const note = decision === 'reject' ? (prompt(t('budgetc.reject_reason')) ?? '') : '';
    router.post(route('construction.projects.budget.decide', [props.project.id, tr.id]), { decision, note }, { preserveScroll: true });
};
const budgeted = computed(() => props.lines.filter((l) => l.budget > 0));
const transferErrors = computed(() => Object.values(tf.errors).join(' '));
</script>

<template>
    <Head :title="`${t('budgetc.title')} — ${project.name}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="flex items-center gap-2 text-2xl font-semibold">
                        {{ t('budgetc.title') }}
                        <span v-if="budget" class="rounded-full px-2 py-0.5 text-xs font-normal" :class="budget.status === 'approved' ? 'bg-green-100 text-green-800' : 'bg-muted text-muted-foreground'">{{ t(`budgetc.status.${budget.status}`) }}</span>
                    </h1>
                    <p class="text-sm text-muted-foreground">
                        {{ project.code }} · {{ project.name }}
                        <span v-if="budget?.boq_version"> · {{ t('budgetc.from_boq', { v: budget.boq_version }) }}</span>
                        <span v-if="budget?.approved_at"> · {{ t('budgetc.approved_by', { who: budget.approved_by ?? '', at: budget.approved_at }) }}</span>
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button v-if="canApprove && budget && draft && Number(budget.total) > 0 && can('construction.budget.approve')" size="sm" @click="approve">{{ t('budgetc.approve') }}</Button>
                    <Button v-else-if="project.open && budget && draft && Number(budget.total) > 0 && can('construction.budget.submit')" size="sm" @click="submit">{{ t('budgetc.submit', 'Send for approval') }}</Button>
                    <Button v-if="project.open && budget && !draft && can('construction.budget.reopen')" size="sm" variant="outline" @click="reopen">{{ t('budgetc.reopen') }}</Button>
                    <Button v-if="canEdit" as-child size="sm" variant="outline"><Link :href="route('construction.projects.boq', project.id)">{{ t('boq.title') }}</Link></Button>
                </div>
            </div>

            <p v-if="!project.open" class="rounded-md border bg-muted/50 p-2 text-sm">{{ t('budgetc.closed') }}</p>
            <p v-for="(m, k) in ($page.props.errors as Record<string, string>)" :key="k" class="rounded-md border border-red-300 bg-red-50 p-2 text-sm text-red-800">{{ m }}</p>

            <div class="grid gap-4 md:grid-cols-4">
                <Card><CardHeader><CardTitle class="text-base">{{ t('budgetc.budget') }}</CardTitle></CardHeader><CardContent><div class="text-2xl font-semibold">{{ money(total.budget) }}</div><div class="text-xs text-muted-foreground">{{ t('budgetc.boq_total') }}: {{ money(boqTotal) }}</div></CardContent></Card>
                <Card><CardHeader><CardTitle class="text-base">{{ t('budgetc.actual') }}</CardTitle></CardHeader><CardContent><div class="text-2xl font-semibold">{{ money(total.actual) }}</div><div class="text-xs text-muted-foreground">{{ t('budgetc.committed') }}: {{ money(total.committed) }}</div></CardContent></Card>
                <Card><CardHeader><CardTitle class="text-base">{{ t('budgetc.remaining') }}</CardTitle></CardHeader><CardContent><div class="text-2xl font-semibold" :class="total.remaining < 0 ? 'text-red-600' : ''">{{ money(total.remaining) }}</div></CardContent></Card>
                <Card>
                    <CardHeader><CardTitle class="text-base">{{ t('budgetc.used') }}</CardTitle></CardHeader>
                    <CardContent>
                        <div class="text-2xl font-semibold">{{ total.percent }}%</div>
                        <div class="mt-1 h-2 overflow-hidden rounded-full bg-muted"><div class="h-full rounded-full" :class="bar(total.state)" :style="{ width: Math.min(100, total.percent) + '%' }"></div></div>
                    </CardContent>
                </Card>
            </div>

            <Card v-if="project.open && draft && (can('construction.budget.build') || can('construction.budget.manual'))">
                <CardHeader><CardTitle class="text-base">{{ t('budgetc.build_title') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3">
                    <p class="text-sm text-muted-foreground">{{ t('budgetc.build_hint') }}</p>
                    <form class="flex flex-wrap items-end gap-3" @submit.prevent="doBuild">
                        <FormField :label="t('budgetc.contingency')" for="bd_cont"><Input id="bd_cont" type="number" min="0" max="50" step="0.01" v-model="build.contingency_percent" class="w-28" /></FormField>
                        <Button v-if="can('construction.budget.build')" type="submit" :disabled="build.processing">{{ budget ? t('budgetc.rebuild') : t('budgetc.build') }}</Button>
                    </form>
                    <form class="flex flex-wrap items-end gap-3 border-t pt-3" @submit.prevent="addManual">
                        <FormField :label="t('budgetc.manual')" for="bd_cat" :error="manual.errors.category_id">
                            <FormSelect id="bd_cat" v-model="manual.category_id" :placeholder="t('common.select')" required><option v-for="c in categories" :key="c.id" :value="c.id">{{ label(c.name, c.name_bn) }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('budgetc.amount')" for="bd_amt" :error="manual.errors.amount"><Input id="bd_amt" type="number" min="0" step="0.01" v-model="manual.amount" class="w-40" required /></FormField>
                        <Button v-if="can('construction.budget.manual')" type="submit" variant="outline" :disabled="manual.processing">{{ t('common.save') }}</Button>
                        <span class="text-xs text-muted-foreground">{{ t('budgetc.manual_hint') }}</span>
                    </form>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('budgetc.lines') }}</CardTitle></CardHeader>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-3 py-2">{{ t('budgetc.cost_head') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('budgetc.budget') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('budgetc.committed') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('budgetc.actual') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('budgetc.remaining') }}</th>
                                <th class="min-w-32 px-3 py-2">{{ t('budgetc.used') }}</th>
                                <th v-if="project.open && draft && can('construction.budget.manual')" class="px-3 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="l in lines" :key="l.category_id" class="border-b last:border-0">
                                <td class="px-3 py-2">{{ label(l.name, l.name_bn) }}<span class="ml-2 text-xs text-muted-foreground">{{ t(`budgetc.source.${l.source}`) }}</span></td>
                                <td class="px-3 py-2 text-right">{{ money(l.budget) }}</td>
                                <td class="px-3 py-2 text-right">{{ money(l.committed) }}</td>
                                <td class="px-3 py-2 text-right">{{ money(l.actual) }}</td>
                                <td class="px-3 py-2 text-right" :class="l.remaining < 0 ? 'text-red-600' : ''">{{ money(l.remaining) }}</td>
                                <td class="px-3 py-2">
                                    <div class="h-2 overflow-hidden rounded-full bg-muted"><div class="h-full rounded-full" :class="bar(l.state)" :style="{ width: Math.min(100, l.percent) + '%' }"></div></div>
                                    <span class="mt-0.5 inline-block rounded-full px-1.5 text-xs" :class="stateBadge(l.state)">{{ l.percent }}%</span>
                                </td>
                                <td v-if="project.open && draft && can('construction.budget.manual')" class="px-3 py-2 text-right"><Button v-if="l.source === 'manual'" size="sm" variant="ghost" @click="editManual(l)">{{ t('common.edit') }}</Button></td>
                            </tr>
                            <tr v-if="lines.length === 0"><td colspan="7" class="px-3 py-8 text-center text-muted-foreground">{{ t('budgetc.no_lines') }}</td></tr>
                        </tbody>
                        <tfoot v-if="lines.length" class="border-t bg-muted/30 font-medium">
                            <tr><td class="px-3 py-2">{{ t('boq.total') }}</td><td class="px-3 py-2 text-right">{{ money(total.budget) }}</td><td class="px-3 py-2 text-right">{{ money(total.committed) }}</td><td class="px-3 py-2 text-right">{{ money(total.actual) }}</td><td class="px-3 py-2 text-right">{{ money(total.remaining) }}</td><td></td><td v-if="project.open && draft && can('construction.budget.manual')"></td></tr>
                        </tfoot>
                    </table>
                </CardContent>
            </Card>

            <Card v-if="contingency.budget > 0">
                <CardHeader><CardTitle class="text-base">{{ t('budgetc.contingency_use') }}</CardTitle></CardHeader>
                <CardContent class="text-sm">
                    {{ t('budgetc.contingency_text', { budget: money(contingency.budget), used: money(contingency.used), moved: money(contingency.moved) }) }}
                </CardContent>
            </Card>

            <Card v-if="budget && !draft">
                <CardHeader class="flex-row items-center justify-between">
                    <CardTitle class="text-base">{{ t('budgetc.transfers') }}</CardTitle>
                    <Button v-if="project.open && !showTransfer && can('construction.budget.transfer')" size="sm" variant="outline" @click="showTransfer = true">{{ t('budgetc.ask_transfer') }}</Button>
                </CardHeader>
                <CardContent class="space-y-4">
                    <form v-if="showTransfer" class="grid gap-3 rounded-md border p-3 md:grid-cols-4" @submit.prevent="askTransfer">
                        <FormField :label="t('budgetc.from')" for="t_from" :error="tf.errors.from_category_id">
                            <FormSelect id="t_from" v-model="tf.from_category_id" :placeholder="t('common.select')" required><option v-for="l in budgeted" :key="l.category_id" :value="l.category_id">{{ label(l.name, l.name_bn) }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('budgetc.to')" for="t_to" :error="tf.errors.to_category_id">
                            <FormSelect id="t_to" v-model="tf.to_category_id" :placeholder="t('common.select')" required><option v-for="c in categories" :key="c.id" :value="c.id">{{ label(c.name, c.name_bn) }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('budgetc.amount')" for="t_amt" :error="tf.errors.amount"><Input id="t_amt" type="number" min="0" step="0.01" v-model="tf.amount" required /></FormField>
                        <FormField :label="t('budgetc.reason')" for="t_reason" :error="tf.errors.reason"><Input id="t_reason" v-model="tf.reason" maxlength="250" required /></FormField>
                        <p v-if="tf.errors.budget || tf.errors.project" class="text-sm text-red-600 md:col-span-4">{{ transferErrors }}</p>
                        <div class="flex gap-2 md:col-span-4">
                            <Button type="submit" size="sm" :disabled="tf.processing">{{ t('budgetc.send_request') }}</Button>
                            <Button type="button" size="sm" variant="outline" @click="showTransfer = false">{{ t('common.cancel') }}</Button>
                        </div>
                    </form>

                    <ul class="divide-y text-sm">
                        <li v-for="tr in transfers" :key="tr.id" class="flex flex-wrap items-start justify-between gap-2 py-2">
                            <div>
                                <div class="font-medium">{{ money(tr.amount) }}: {{ label(tr.from, tr.from_bn) }} → {{ label(tr.to, tr.to_bn) }}</div>
                                <div class="text-xs text-muted-foreground">{{ tr.reason }} · {{ tr.by }} · {{ tr.at }}<span v-if="tr.decided_by"> · {{ tr.decided_by }}<span v-if="tr.decision_note">: {{ tr.decision_note }}</span></span></div>
                            </div>
                            <div class="flex items-center gap-2">
                                <span class="rounded-full px-2 py-0.5 text-xs" :class="tr.status === 'approved' ? 'bg-green-100 text-green-800' : tr.status === 'rejected' ? 'bg-red-100 text-red-800' : 'bg-amber-100 text-amber-800'">{{ t(`budgetc.tr.${tr.status}`) }}</span>
                                <template v-if="canApprove && tr.status === 'pending'">
<Button v-if="can('construction.budget.decide_transfer')" size="sm" @click="decide(tr, 'approve')">{{ t('budgetc.approve_transfer') }}</Button>
                            <Button v-if="can('construction.budget.decide_transfer')" size="sm" variant="outline" @click="decide(tr, 'reject')">{{ t('budgetc.reject') }}</Button>
                                </template>
                            </div>
                        </li>
                        <li v-if="transfers.length === 0" class="py-2 text-muted-foreground">{{ t('common.no_data') }}</li>
                    </ul>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
