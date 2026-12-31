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
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    lease: Record<string, any>;
    deposits: { id: number; type: string; amount: string; date: string; method: string | null; note: string | null }[];
    depositBalance: string;
    depositTypes: string[];
    charges: { id: number; amount: string; name: string; name_bn: string | null }[];
    chargeTypes: { id: number; name: string; name_bn: string | null; default_amount: string | null }[];
    lateFeeTypes: string[];
    today: string;
    canManage: boolean;
    notice: { given_on: string | null; move_out_on: string; note: string | null } | null;
    rentChanges: { id: number; effective_on: string; old_rent: number; new_rent: number; pct: number | null; kind: string; note: string | null }[];
    settlement: {
        move_out_on: string;
        deposit_held: number;
        dues_total: number;
        dues_paid_from_deposit: number;
        dues_left: number;
        deductions_total: number;
        deductions_from_deposit: number;
        shortfall: number;
        refund: number;
        refund_method: string | null;
        notes: string | null;
        by: string | null;
        lines: { kind: string; description: string; amount: number }[];
    } | null;
    canSettle: boolean;
    advanceBill: { id: number; bill_no: string | null; total: string; balance: string; status: string } | null;
}>();

const { t } = useI18n();
const page = usePage();
// errors from actions that have no form of their own (e.g. activate)
const pageErrors = computed(() => {
    const own = ['terminated_at', 'termination_reason', 'type', 'amount', 'date', 'method', 'note', 'charge_type_id', 'given_on', 'move_out_on', 'new_rent', 'effective_on', 'due_day', 'grace_days', 'late_fee_type', 'late_fee_value', 'doc_url', 'end_date'];
    return Object.fromEntries(
        Object.entries((page.props.errors ?? {}) as Record<string, string>).filter(([k]) => !own.includes(k) && !(k === 'status' && showTerminate.value)),
    );
});
const l = computed(() => props.lease);
const holding = computed(() => ['active', 'expired'].includes(l.value.status));

const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.leases'), href: '/rental/leases' },
    { title: l.value.lease_no, href: '#' },
]);

const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });

const showTerminate = ref(false);
const terminateForm = useForm({ terminated_at: props.today, termination_reason: '' });
const terminate = () =>
    terminateForm.post(route('rental.leases.terminate', l.value.id), { preserveScroll: true, onSuccess: () => (showTerminate.value = false) });

const activate = () => router.post(route('rental.leases.activate', l.value.id), {}, { preserveScroll: true });

const depositForm = useForm({ type: 'received', amount: '', date: props.today, method: '', note: '' });
const addDeposit = () => depositForm.post(route('rental.leases.deposits.store', l.value.id), { preserveScroll: true, onSuccess: () => depositForm.reset('amount', 'note') });

const { locale } = useI18n();
const typeName = (c: { name: string; name_bn: string | null }) => (locale.value === 'bn' && c.name_bn ? c.name_bn : c.name);
const chargeForm = useForm({ charge_type_id: '' as number | string, amount: '' });
const addCharge = () => chargeForm.post(route('rental.leases.charges.store', l.value.id), { preserveScroll: true, onSuccess: () => chargeForm.reset() });
const removeCharge = (id: number) => router.delete(route('rental.leases.charges.destroy', [l.value.id, id]), { preserveScroll: true });
watch(
    () => chargeForm.charge_type_id,
    (id) => {
        const ct = props.chargeTypes.find((x) => x.id === Number(id));
        if (ct?.default_amount && !chargeForm.amount) chargeForm.amount = ct.default_amount;
    },
);

const noticeForm = useForm({ given_on: props.notice?.given_on ?? props.today, move_out_on: props.notice?.move_out_on ?? '', note: props.notice?.note ?? '' });
const saveNotice = () => noticeForm.post(route('rental.leases.notice', l.value.id), { preserveScroll: true });
const removeNotice = () => router.delete(route('rental.leases.notice.cancel', l.value.id), { preserveScroll: true, onSuccess: () => noticeForm.reset() });

const rentForm = useForm({ new_rent: '' as number | string, effective_on: props.today, note: '' });
const saveRent = () => rentForm.post(route('rental.leases.rent', l.value.id), { preserveScroll: true, onSuccess: () => rentForm.reset('new_rent', 'note') });
const rentEditable = computed(() => ['draft', 'active', 'expired'].includes(l.value.status));
const termsEditable = computed(() => !['terminated', 'renewed'].includes(l.value.status));
const termsForm = useForm({
    due_day: props.lease.due_day ?? 5,
    grace_days: props.lease.grace_days ?? 0,
    late_fee_type: props.lease.late_fee_rule?.type ?? '',
    late_fee_value: props.lease.late_fee_rule?.value ?? '',
    doc_url: props.lease.doc_url ?? '',
    end_date: props.lease.end_date ?? '',
});
const saveTerms = () =>
    termsForm
        .transform(({ late_fee_type, late_fee_value, end_date, ...rest }) => ({
            ...rest,
            late_fee_type: late_fee_type || null,
            late_fee_value: late_fee_type ? late_fee_value : null,
            ...(l.value.status === 'draft' ? { end_date } : {}),
        }))
        .put(route('rental.leases.terms', l.value.id), { preserveScroll: true });
const field = (label: string, value: unknown) => ({ label, value });
const terms = computed(() => [
    field(t('leases.rent'), money(l.value.rent)),
    field(t('units.service_charge'), money(l.value.service_charge)),
    field(t('leases.advance_amount'), money(l.value.advance_amount)),
    field(t('leases.advance_rule'), l.value.advance_adjust_rule ? t(`enums.adjust_rule.${l.value.advance_adjust_rule}`) : '—'),
    field(t('leases.increment_pct'), `${l.value.increment_pct}% / ${l.value.increment_cycle_months} ${t('leases.months')}`),
    field(t('leases.next_increment'), l.value.next_increment_date ?? '—'),
    field(t('leases.due_day'), l.value.due_day),
    field(t('leases.grace_days'), l.value.grace_days),
    field(t('leases.notice_days'), l.value.notice_period_days),
    field(t('leases.late_fee_type'), l.value.late_fee_rule ? `${t(`enums.late_fee.${l.value.late_fee_rule.type}`)}: ${l.value.late_fee_rule.value}` : '—'),
    field(t('leases.doc_url'), l.value.doc_url || '—'),
]);
</script>

<template>
    <Head :title="l.lease_no" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">
                        {{ l.lease_no }}
                        <span class="ml-2 rounded-full bg-muted px-2 py-0.5 text-sm font-normal">{{ t(`enums.lease_status.${l.status}`) }}</span>
                    </h1>
                    <p class="text-sm">
                        {{ t('leases.tenant') }}: <b>{{ l.tenant?.name }}</b> ({{ l.tenant?.phone }}) · {{ l.building?.name }} / {{ l.unit?.unit_no }}
                        <span v-if="l.unit?.floor">({{ l.unit.floor }})</span>
                    </p>
                    <p class="text-sm text-muted-foreground">
                        {{ l.start_date }} → {{ l.end_date }}
                        <template v-if="l.terminated_at"> · {{ t('leases.moved_out') }}: {{ l.terminated_at }}</template>
                    </p>
                    <p v-if="l.parent" class="text-xs text-muted-foreground">
                        {{ t('leases.renewal_of') }}: <Link :href="route('rental.leases.show', l.parent.id)" class="underline">{{ l.parent.lease_no }}</Link>
                    </p>
                    <p v-if="l.successor_id" class="text-xs text-muted-foreground">
                        {{ t('leases.renewed_as') }}: <Link :href="route('rental.leases.show', l.successor_id)" class="underline">#{{ l.successor_id }}</Link>
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button v-if="can('rental.leases.activate') && l.status === 'draft'" @click="activate">{{ t('leases.activate') }}</Button>
                    <Button v-if="can('rental.leases.renew') && holding" as-child variant="outline">
                        <Link :href="route('rental.leases.create', { renew: l.id })">{{ t('leases.renew') }}</Link>
                    </Button>
                    <Button v-if="can('rental.leases.terminate') && holding" variant="destructive" @click="showTerminate = !showTerminate">{{ t('leases.terminate') }}</Button>
                    <Button v-if="can('rental.leases.move_out') && canSettle" as-child>
                        <Link :href="route('rental.leases.move-out', l.id)">{{ t('lifecycle.settle_btn') }}</Link>
                    </Button>
                </div>
            </div>

            <p v-for="(msg, key) in pageErrors" :key="key" class="rounded-md bg-red-100 px-3 py-2 text-sm text-red-800">{{ msg }}</p>

            <Card v-if="holding || (canSettle && l.status === 'terminated')">
                <CardHeader><CardTitle>{{ t('lifecycle.leave_title') }}</CardTitle></CardHeader>
                <CardContent class="flex flex-col gap-3 text-sm">
                    <p>{{ holding ? t('lifecycle.leave_intro') : t('lifecycle.leave_intro_terminated') }}</p>
                    <ol class="list-decimal space-y-1 pl-5">
                        <li>{{ t('lifecycle.leave_step_notice') }}</li>
                        <li>{{ t('lifecycle.leave_step_settle') }}</li>
                        <li>{{ t('lifecycle.leave_step_unit') }}</li>
                    </ol>
                    <div class="grid gap-3 md:grid-cols-2">
                        <div class="rounded-md border p-3">
                            <b>{{ t('lifecycle.settle_btn') }}</b>
                            <p class="mt-1 text-muted-foreground">{{ t('lifecycle.leave_settle_help') }}</p>
                        </div>
                        <div class="rounded-md border p-3">
                            <b>{{ t('leases.terminate') }}</b>
                            <p class="mt-1 text-muted-foreground">{{ t('lifecycle.leave_terminate_help') }}</p>
                        </div>
                    </div>
                    <p v-if="holding" class="text-muted-foreground">{{ t('lifecycle.leave_unit_held') }}</p>
                    <p v-else class="rounded-md bg-amber-100 px-3 py-2 text-amber-900">{{ t('lifecycle.leave_settle_pending') }}</p>
                    <Button v-if="can('rental.leases.move_out') && canSettle" as-child class="w-fit">
                        <Link :href="route('rental.leases.move-out', l.id)">{{ t('lifecycle.settle_btn') }}</Link>
                    </Button>
                </CardContent>
            </Card>

            <Card v-if="showTerminate">
                <CardContent class="flex flex-col gap-3 pt-6">
                    <p class="rounded-md bg-amber-100 px-3 py-2 text-sm text-amber-900">{{ t('lifecycle.terminate_warning') }}</p>
                    <form class="flex flex-wrap items-end gap-3" @submit.prevent="terminate">
                        <FormField :label="t('leases.moved_out')" for="t_at" :error="terminateForm.errors.terminated_at">
                            <Input id="t_at" type="date" :max="today" v-model="terminateForm.terminated_at" required />
                        </FormField>
                        <FormField :label="t('leases.reason')" for="t_reason" :error="terminateForm.errors.termination_reason" class="min-w-64 flex-1">
                            <Input id="t_reason" v-model="terminateForm.termination_reason" />
                        </FormField>
                        <p v-if="(terminateForm.errors as any).status" class="text-sm text-red-600">{{ (terminateForm.errors as any).status }}</p>
                        <Button type="submit" variant="destructive" :disabled="terminateForm.processing">{{ t('leases.terminate') }}</Button>
                    </form>
                    <Button v-if="can('rental.leases.move_out') && canSettle" as-child variant="outline" class="w-fit">
                        <Link :href="route('rental.leases.move-out', l.id)">{{ t('lifecycle.settle_btn') }}</Link>
                    </Button>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle>{{ t('leases.section_terms') }}</CardTitle></CardHeader>
                <CardContent class="grid gap-x-8 gap-y-2 text-sm md:grid-cols-2">
                    <div v-for="x in terms" :key="x.label" class="flex justify-between border-b py-1">
                        <span class="text-muted-foreground">{{ x.label }}</span>
                        <span class="font-medium">{{ x.value }}</span>
                    </div>
                    <p v-if="l.termination_reason" class="md:col-span-2">{{ t('leases.reason') }}: {{ l.termination_reason }}</p>
                    <p v-if="advanceBill" class="md:col-span-2 flex justify-between border-b py-1">
                        <span class="text-muted-foreground">{{ t('bills.advance') }}</span>
                        <Link :href="route('rental.bills.show', advanceBill.id)" class="font-medium underline">
                            {{ advanceBill.bill_no ?? t('enums.bill_status.draft') }} · {{ money(advanceBill.total) }} · {{ t(`enums.bill_status.${advanceBill.status}`) }}
                        </Link>
                    </p>
                </CardContent>
                <form
                    v-if="can('rental.leases.correct_terms') && termsEditable"
                    class="grid items-end gap-3 border-t p-4 md:grid-cols-3"
                    @submit.prevent="saveTerms"
                >
                    <FormField v-if="l.status === 'draft'" :label="t('leases.end_date')" for="t_end" :error="termsForm.errors.end_date">
                        <Input id="t_end" type="date" :min="l.start_date" v-model="termsForm.end_date" required />
                    </FormField>
                    <FormField :label="t('leases.due_day')" for="t_due" :error="termsForm.errors.due_day">
                        <Input id="t_due" type="number" min="1" max="28" v-model="termsForm.due_day" required />
                    </FormField>
                    <FormField :label="t('leases.grace_days')" for="t_grace" :error="termsForm.errors.grace_days">
                        <Input id="t_grace" type="number" min="0" max="60" v-model="termsForm.grace_days" required />
                    </FormField>
                    <FormField :label="t('leases.late_fee_type')" for="t_lft" :error="termsForm.errors.late_fee_type">
                        <FormSelect id="t_lft" v-model="termsForm.late_fee_type" :placeholder="t('leases.late_fee_none')">
                            <option v-for="o in lateFeeTypes" :key="o" :value="o">{{ t(`enums.late_fee.${o}`) }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField v-if="termsForm.late_fee_type" :label="t('leases.late_fee_value')" for="t_lfv" :error="termsForm.errors.late_fee_value">
                        <Input id="t_lfv" type="number" step="0.01" min="0" v-model="termsForm.late_fee_value" required />
                    </FormField>
                    <FormField :label="t('leases.doc_url')" for="t_doc" :error="termsForm.errors.doc_url" class="md:col-span-2">
                        <Input id="t_doc" v-model="termsForm.doc_url" />
                    </FormField>
                    <Button type="submit" :disabled="termsForm.processing">{{ t('leases.correct_terms') }}</Button>
                    <p v-if="(termsForm.errors as any).status" class="text-sm text-red-600 md:col-span-3">{{ (termsForm.errors as any).status }}</p>
                </form>
            </Card>

            <Card v-if="settlement">
                <CardHeader><CardTitle>{{ t('lifecycle.settlement') }} · {{ settlement.move_out_on }}</CardTitle></CardHeader>
                <CardContent class="grid gap-x-8 gap-y-2 text-sm md:grid-cols-2">
                    <div class="flex justify-between border-b py-1"><span class="text-muted-foreground">{{ t('lifecycle.deposit_held') }}</span><b>{{ money(settlement.deposit_held) }}</b></div>
                    <div class="flex justify-between border-b py-1"><span class="text-muted-foreground">{{ t('lifecycle.dues') }}</span><b>{{ money(settlement.dues_total) }}</b></div>
                    <div class="flex justify-between border-b py-1"><span class="text-muted-foreground">{{ t('lifecycle.paid_from_deposit') }}</span><b>{{ money(settlement.dues_paid_from_deposit) }}</b></div>
                    <div class="flex justify-between border-b py-1"><span class="text-muted-foreground">{{ t('lifecycle.dues_left') }}</span><b :class="settlement.dues_left > 0 ? 'text-red-700' : ''">{{ money(settlement.dues_left) }}</b></div>
                    <div class="flex justify-between border-b py-1"><span class="text-muted-foreground">{{ t('lifecycle.deductions_total') }}</span><b>{{ money(settlement.deductions_total) }}</b></div>
                    <div class="flex justify-between border-b py-1"><span class="text-muted-foreground">{{ t('lifecycle.deductions_taken') }}</span><b>{{ money(settlement.deductions_from_deposit) }}</b></div>
                    <div class="flex justify-between border-b py-1"><span class="text-muted-foreground">{{ t('lifecycle.shortfall') }}</span><b :class="settlement.shortfall > 0 ? 'text-red-700' : ''">{{ money(settlement.shortfall) }}</b></div>
                    <div class="flex justify-between border-b py-1 text-base">
                        <span>{{ t('lifecycle.refund') }}<span v-if="settlement.refund_method" class="text-xs text-muted-foreground"> ({{ t(`enums.method.${settlement.refund_method}`) }})</span></span>
                        <b>{{ money(settlement.refund) }}</b>
                    </div>
                    <ul v-if="settlement.lines.length" class="md:col-span-2">
                        <li v-for="(x, i) in settlement.lines" :key="i" class="flex justify-between py-0.5">
                            <span>{{ t(`enums.settlement_kind.${x.kind}`) }}: {{ x.description }}</span><span>{{ money(x.amount) }}</span>
                        </li>
                    </ul>
                    <p v-if="settlement.notes" class="md:col-span-2">{{ settlement.notes }}</p>
                    <p v-if="settlement.by" class="text-xs text-muted-foreground md:col-span-2">{{ t('lifecycle.settled_by') }}: {{ settlement.by }}</p>
                    <p class="md:col-span-2 text-muted-foreground">{{ t('lifecycle.leave_settled_unit') }}</p>
                </CardContent>
            </Card>

            <Card v-if="holding || notice">
                <CardHeader class="flex-row items-center justify-between space-y-0">
                    <CardTitle>{{ t('lifecycle.notice_title') }}</CardTitle>
                    <span class="text-xs text-muted-foreground">{{ t('lifecycle.notice_period_short', { n: l.notice_period_days }) }}</span>
                </CardHeader>
                <CardContent class="flex flex-col gap-3 text-sm">
                    <p v-if="notice" class="rounded-md bg-amber-100 px-3 py-2 text-amber-900">
                        {{ t('lifecycle.notice_given_on') }}: {{ notice.given_on }} · {{ t('lifecycle.planned_move_out') }}: <b>{{ notice.move_out_on }}</b>
                        <span v-if="notice.note"> — {{ notice.note }}</span>
                    </p>
                    <p v-else class="text-muted-foreground">{{ t('lifecycle.no_notice') }}</p>
                    <form v-if="can('rental.leases.notice') && holding" class="grid items-end gap-3 md:grid-cols-5" @submit.prevent="saveNotice">
                        <FormField :label="t('lifecycle.notice_given_on')" for="n_given" :error="noticeForm.errors.given_on"><Input id="n_given" type="date" :max="today" v-model="noticeForm.given_on" required /></FormField>
                        <FormField :label="t('lifecycle.planned_move_out')" for="n_out" :error="noticeForm.errors.move_out_on"><Input id="n_out" type="date" v-model="noticeForm.move_out_on" required /></FormField>
                        <FormField :label="t('lifecycle.notice_note')" for="n_note" :error="noticeForm.errors.note" class="md:col-span-1"><Input id="n_note" v-model="noticeForm.note" /></FormField>
                        <Button type="submit" :disabled="noticeForm.processing">{{ t('lifecycle.notice_save') }}</Button>
                        <Button v-if="notice" type="button" variant="outline" @click="removeNotice">{{ t('lifecycle.notice_remove') }}</Button>
                    </form>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle>{{ t('lifecycle.rent_history') }}</CardTitle></CardHeader>
                <CardContent class="p-0">
                    <table v-if="rentChanges.length" class="w-full text-sm">
                        <thead class="border-y bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('lifecycle.effective_on') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('lifecycle.old_rent') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('lifecycle.new_rent') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('lifecycle.pct') }}</th>
                                <th class="px-4 py-2">{{ t('common.notes') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="c in rentChanges" :key="c.id" class="border-b last:border-0">
                                <td class="px-4 py-2">{{ c.effective_on }} <span class="text-xs text-muted-foreground">({{ t(`lifecycle.kind_${c.kind}`) }})</span></td>
                                <td class="px-4 py-2 text-right">{{ money(c.old_rent) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(c.new_rent) }}</td>
                                <td class="px-4 py-2 text-right">{{ c.pct !== null ? `${c.pct > 0 ? '+' : ''}${c.pct}%` : '—' }}</td>
                                <td class="px-4 py-2">{{ c.note }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <p v-else class="px-4 py-3 text-sm text-muted-foreground">{{ t('common.no_data') }}</p>
                    <form v-if="can('rental.leases.change_rent') && rentEditable" class="grid items-end gap-3 border-t p-4 md:grid-cols-5" @submit.prevent="saveRent">
                        <FormField :label="t('lifecycle.new_rent')" for="r_new" :error="rentForm.errors.new_rent"><Input id="r_new" type="number" step="0.01" min="0" v-model="rentForm.new_rent" required /></FormField>
                        <FormField :label="t('lifecycle.effective_on')" for="r_eff" :error="rentForm.errors.effective_on"><Input id="r_eff" type="date" :min="l.start_date" v-model="rentForm.effective_on" required /></FormField>
                        <FormField :label="t('common.notes')" for="r_note" :error="rentForm.errors.note" class="md:col-span-2"><Input id="r_note" v-model="rentForm.note" /></FormField>
                        <Button type="submit" :disabled="rentForm.processing">{{ t('lifecycle.apply') }}</Button>
                    </form>
                    <p v-if="can('rental.leases.change_rent') && rentEditable" class="border-t px-4 py-2 text-xs text-muted-foreground">{{ t('lifecycle.rent_change_hint') }}</p>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle>{{ t('leases.fixed_charges') }}</CardTitle></CardHeader>
                <CardContent class="p-0">
                    <table class="w-full text-sm">
                        <tbody>
                            <tr v-for="c in charges" :key="c.id" class="border-t">
                                <td class="px-4 py-2">{{ typeName(c) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(c.amount) }}</td>
                                <td v-if="can('rental.leases.delete_charge')" class="px-4 py-2 text-right">
                                    <Button size="sm" variant="ghost" @click="removeCharge(c.id)">{{ t('common.delete') }}</Button>
                                </td>
                            </tr>
                            <tr v-if="charges.length === 0"><td class="px-4 py-4 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                    <p class="border-t px-4 py-2 text-xs text-muted-foreground">{{ t('leases.fixed_charges_hint') }}</p>
                    <form v-if="can('rental.leases.add_charge') && holding" class="grid items-end gap-3 border-t p-4 md:grid-cols-4" @submit.prevent="addCharge">
                        <FormField :label="t('leases.charge_type')" for="c_type" :error="chargeForm.errors.charge_type_id">
                            <FormSelect id="c_type" v-model="chargeForm.charge_type_id" :placeholder="t('common.select')">
                                <option v-for="o in chargeTypes" :key="o.id" :value="o.id">{{ typeName(o) }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('leases.amount')" for="c_amount" :error="chargeForm.errors.amount"><Input id="c_amount" type="number" step="0.01" min="0" v-model="chargeForm.amount" required /></FormField>
                        <Button type="submit" :disabled="chargeForm.processing">{{ t('common.add') }}</Button>
                    </form>
                </CardContent>
            </Card>

            <Card>
                <CardHeader class="flex-row items-center justify-between space-y-0">
                    <CardTitle>{{ t('leases.deposit_ledger') }}</CardTitle>
                    <span class="text-sm">{{ t('leases.deposit_held') }}: <b>{{ money(depositBalance) }}</b></span>
                </CardHeader>
                <CardContent class="p-0">
                    <table class="w-full text-sm">
                        <thead class="border-y bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('leases.date') }}</th>
                                <th class="px-4 py-2">{{ t('leases.entry_type') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('leases.amount') }}</th>
                                <th class="px-4 py-2">{{ t('leases.method') }}</th>
                                <th class="px-4 py-2">{{ t('common.notes') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="d in deposits" :key="d.id" class="border-b last:border-0">
                                <td class="px-4 py-2">{{ d.date }}</td>
                                <td class="px-4 py-2">{{ t(`enums.deposit_type.${d.type}`) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(d.amount) }}</td>
                                <td class="px-4 py-2">{{ d.method }}</td>
                                <td class="px-4 py-2">{{ d.note }}</td>
                            </tr>
                            <tr v-if="deposits.length === 0">
                                <td colspan="5" class="px-4 py-6 text-center text-muted-foreground">{{ t('common.no_data') }}</td>
                            </tr>
                        </tbody>
                    </table>

                    <form v-if="can('rental.leases.add_deposit') && l.status !== 'renewed'" class="grid items-end gap-3 border-t p-4 md:grid-cols-6" @submit.prevent="addDeposit">
                        <FormField :label="t('leases.entry_type')" for="d_type" :error="depositForm.errors.type">
                            <FormSelect id="d_type" v-model="depositForm.type">
                                <option v-for="o in depositTypes" :key="o" :value="o">{{ t(`enums.deposit_type.${o}`) }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('leases.amount')" for="d_amount" :error="depositForm.errors.amount"><Input id="d_amount" type="number" step="0.01" min="0" v-model="depositForm.amount" required /></FormField>
                        <FormField :label="t('leases.date')" for="d_date" :error="depositForm.errors.date"><Input id="d_date" type="date" v-model="depositForm.date" required /></FormField>
                        <FormField :label="t('leases.method')" for="d_method" :error="depositForm.errors.method"><Input id="d_method" v-model="depositForm.method" placeholder="cash / bkash / bank" /></FormField>
                        <FormField :label="t('common.notes')" for="d_note" :error="depositForm.errors.note"><Input id="d_note" v-model="depositForm.note" /></FormField>
                        <Button type="submit" :disabled="depositForm.processing">{{ t('common.add') }}</Button>
                    </form>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
