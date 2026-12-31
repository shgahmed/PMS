<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface Line {
    id: number;
    staff_id: number;
    name: string | null;
    code: string | null;
    designation: string | null;
    pay_account: string | null;
    pay_method: string | null;
    salary_type: string;
    base_salary: number;
    days_in_month: number;
    service_days: number;
    present_days: number;
    absent_days: number;
    leave_days: number;
    unmarked_days: number;
    earned: number;
    adjustment: number;
    staff_deduction: number;
    bonus: number;
    advance_deduction: number;
    other_deduction: number;
    net: number;
    note: string | null;
    paid_amount: number;
    paid_on: string | null;
    expense_id: number | null;
    advance_owed: number | null;
}

const props = defineProps<{
    payroll: { id: number; month: string; building: string | null; status: string; finalized_at: string | null };
    lines: Line[];
    totals: { earned: number; adjustment: number; staff_deduction: number; bonus: number; advance: number; other: number; net: number; paid: number };
    methods: string[];
    today: string;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.staff'), href: '/staff' },
    { title: t('staff.payroll'), href: '/staff/payroll' },
    { title: props.payroll.month, href: '#' },
]);

const errors = computed(() => usePage().props.errors as Record<string, string>);
const isDraft = computed(() => props.payroll.status === 'draft');
const anyPaid = computed(() => props.lines.some((l) => l.paid_amount > 0));

const edits = reactive<Record<number, { bonus: number | string; other_deduction: number | string; advance_deduction: number | string; note: string }>>({});
// editable copies of the draft values; rebuilt whenever the server sends new lines
const sync = () => {
    for (const k of Object.keys(edits)) delete edits[Number(k)];
    for (const l of props.lines) edits[l.id] = { bonus: l.bonus, other_deduction: l.other_deduction, advance_deduction: l.advance_deduction, note: l.note ?? '' };
};
sync();
watch(() => props.lines, sync);
const dirty = (l: Line) => {
    const e = edits[l.id];
    return !!e && (Number(e.bonus) !== l.bonus || Number(e.other_deduction) !== l.other_deduction || Number(e.advance_deduction) !== l.advance_deduction || e.note !== (l.note ?? ''));
};
const save = (l: Line) =>
    router.put(route('core.staff.payroll.lines.update', l.id), edits[l.id], {
        preserveScroll: true,
    });

const percent = ref<number | string>(100);
const post = (name: string, data: Record<string, unknown> = {}) => router.post(route(name, props.payroll.id), data, { preserveScroll: true });
const applyBonus = () => confirm(t('staff.confirm_bonus', { n: percent.value })) && post('core.staff.payroll.bonus', { percent: percent.value });
const finalize = () => confirm(t('staff.confirm_finalize')) && post('core.staff.payroll.finalize');
const remove = () => confirm(t('common.confirm_delete')) && router.delete(route('core.staff.payroll.destroy', props.payroll.id));
const print = () => window.print();

const method = reactive<Record<number, string>>({});
const pay = (l: Line) =>
    router.post(route('core.staff.payroll.lines.pay', l.id), { method: method[l.id] ?? l.pay_method ?? 'cash', date: props.today }, { preserveScroll: true });

const money = (v: number) => v.toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 });
const days = (v: number) => v.toLocaleString(undefined, { maximumFractionDigits: 1 });
const badge: Record<string, string> = { draft: 'bg-amber-100 text-amber-800', final: 'bg-blue-100 text-blue-800', paid: 'bg-green-100 text-green-800' };
</script>

<template>
    <Head :title="`${t('staff.payroll')} ${payroll.month}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">
                        {{ t('staff.payroll') }} {{ payroll.month }}
                        <span class="ml-2 rounded-full px-2 py-0.5 align-middle text-xs font-normal" :class="badge[payroll.status]">{{ t(`enums.payroll_status.${payroll.status}`) }}</span>
                    </h1>
                    <p class="text-sm text-muted-foreground">{{ payroll.building ?? t('inventory.head_office') }}</p>
                </div>
                <div class="flex flex-wrap gap-2 print:hidden">
                    <template v-if="isDraft">
                        <Button v-if="can('core.payroll.recalculate')" variant="outline" @click="post('core.staff.payroll.recalculate')">{{ t('staff.recalculate') }}</Button>
                        <Button v-if="can('core.payroll.finalize')" @click="finalize">{{ t('staff.finalize') }}</Button>
                        <Button v-if="can('core.payroll.delete')" variant="ghost" @click="remove">{{ t('common.delete') }}</Button>
                    </template>
                    <Button v-else-if="payroll.status === 'final' && !anyPaid && can('core.payroll.reopen')" variant="outline" @click="post('core.staff.payroll.reopen')">{{ t('staff.reopen') }}</Button>
                    <Button v-if="can('core.payroll.print')" variant="outline" @click="print">{{ t('common.print') }}</Button>
                    <Button as-child variant="outline"><Link :href="route('core.staff.payroll.index')">{{ t('common.back') }}</Link></Button>
                </div>
            </div>

            <div v-if="Object.keys(errors).length" class="rounded-md border border-red-300 bg-red-50 p-3 text-sm text-red-700 print:hidden">
                <div v-for="(message, key) in errors" :key="key">{{ message }}</div>
            </div>

            <Card v-if="isDraft" class="print:hidden">
                <CardContent class="flex flex-wrap items-center gap-3 pt-6 text-sm">
                    <span>{{ t('staff.draft_hint') }}</span>
                    <span class="ml-auto flex items-center gap-2">
                        {{ t('staff.bonus_all') }}
                        <Input v-model="percent" type="number" min="0" max="500" step="1" class="w-20" /> %
                        <Button v-if="can('core.payroll.bonus')" size="sm" variant="outline" @click="applyBonus">{{ t('staff.apply') }}</Button>
                    </span>
                </CardContent>
            </Card>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-3 py-2">{{ t('common.name') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('staff.days') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('staff.earned') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('staff.adjustment_short') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('staff.deduction_short') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('staff.bonus') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('staff.advance_deduction') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('staff.other_deduction') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('staff.net') }}</th>
                                <th class="px-3 py-2 print:hidden"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="l in lines" :key="l.id" class="border-b align-top last:border-0">
                                <td class="px-3 py-2">
                                    <div class="font-medium">{{ l.name }}</div>
                                    <div class="text-xs text-muted-foreground">{{ l.code }} · {{ l.designation ? t(`enums.designation.${l.designation}`) : '' }}</div>
                                    <div class="text-xs text-muted-foreground">{{ money(l.base_salary) }} / {{ l.salary_type === 'daily' ? t('staff.per_day') : t('staff.per_month') }}</div>
                                    <div v-if="l.pay_account" class="text-xs text-muted-foreground">{{ l.pay_account }}</div>
                                </td>
                                <td class="px-3 py-2 text-right text-xs">
                                    <div>{{ t('staff.worked') }}: {{ days(l.present_days) }}</div>
                                    <div :class="l.absent_days > 0 ? 'text-red-600' : 'text-muted-foreground'">{{ t('staff.absent') }}: {{ days(l.absent_days) }}</div>
                                    <div class="text-muted-foreground">{{ t('staff.leave') }}: {{ days(l.leave_days) }}</div>
                                    <div v-if="l.unmarked_days > 0" class="text-muted-foreground">{{ t('staff.not_marked') }}: {{ days(l.unmarked_days) }}</div>
                                </td>
                                <td class="px-3 py-2 text-right">{{ money(l.earned) }}</td>
                                <td class="px-3 py-2 text-right">{{ l.adjustment ? money(l.adjustment) : '' }}</td>
                                <td class="px-3 py-2 text-right">{{ l.staff_deduction ? money(l.staff_deduction) : '' }}</td>

                                <template v-if="isDraft">
                                    <td class="px-3 py-2"><Input v-model="edits[l.id].bonus" type="number" min="0" step="0.01" class="ml-auto w-28 text-right" /></td>
                                    <td class="px-3 py-2">
                                        <Input v-model="edits[l.id].advance_deduction" type="number" min="0" step="0.01" class="ml-auto w-28 text-right" />
                                        <div v-if="l.advance_owed" class="text-right text-xs text-amber-700">{{ t('staff.owes', { n: money(l.advance_owed) }) }}</div>
                                    </td>
                                    <td class="px-3 py-2"><Input v-model="edits[l.id].other_deduction" type="number" min="0" step="0.01" class="ml-auto w-28 text-right" /></td>
                                </template>
                                <template v-else>
                                    <td class="px-3 py-2 text-right">{{ l.bonus ? money(l.bonus) : '' }}</td>
                                    <td class="px-3 py-2 text-right">{{ l.advance_deduction ? money(l.advance_deduction) : '' }}</td>
                                    <td class="px-3 py-2 text-right">{{ l.other_deduction ? money(l.other_deduction) : '' }}</td>
                                </template>

                                <td class="px-3 py-2 text-right font-semibold" :class="l.net < 0 ? 'text-red-600' : ''">{{ money(l.net) }}</td>

                                <td class="px-3 py-2 text-right print:hidden">
                                    <template v-if="isDraft">
                                        <Input v-model="edits[l.id].note" :placeholder="t('common.notes')" class="mb-1 w-40" />
                                        <Button v-if="dirty(l) && can('core.payroll.edit_line')" size="sm" @click="save(l)">{{ t('common.save') }}</Button>
                                    </template>
                                    <template v-else-if="l.paid_amount > 0">
                                        <span class="rounded-full bg-green-100 px-2 py-0.5 text-xs text-green-800">{{ t('staff.paid') }} {{ l.paid_on }}</span>
                                        <Button v-if="l.expense_id" as-child size="sm" variant="ghost"><Link :href="route('core.expenses.show', l.expense_id)">{{ t('staff.voucher') }}</Link></Button>
                                    </template>
                                    <div v-else-if="l.net > 0" class="flex items-center justify-end gap-1">
                                        <FormSelect v-model="method[l.id]" class="w-28" :placeholder="l.pay_method ? t(`enums.expense_method.${l.pay_method}`) : ''">
                                            <option v-for="x in methods" :key="x" :value="x">{{ t(`enums.expense_method.${x}`) }}</option>
                                        </FormSelect>
                                        <Button v-if="can('core.payroll.pay')" size="sm" @click="pay(l)">{{ t('staff.pay_now') }}</Button>
                                    </div>
                                    <div v-if="l.note && !isDraft" class="text-xs text-muted-foreground">{{ l.note }}</div>
                                </td>
                            </tr>
                        </tbody>
                        <tfoot>
                            <tr class="border-t bg-muted/30 font-semibold">
                                <td class="px-3 py-2" colspan="2">{{ t('inventory.total') }}</td>
                                <td class="px-3 py-2 text-right">{{ money(totals.earned) }}</td>
                                <td class="px-3 py-2 text-right">{{ money(totals.adjustment) }}</td>
                                <td class="px-3 py-2 text-right">{{ money(totals.staff_deduction) }}</td>
                                <td class="px-3 py-2 text-right">{{ money(totals.bonus) }}</td>
                                <td class="px-3 py-2 text-right">{{ money(totals.advance) }}</td>
                                <td class="px-3 py-2 text-right">{{ money(totals.other) }}</td>
                                <td class="px-3 py-2 text-right">{{ money(totals.net) }}</td>
                                <td class="px-3 py-2 text-right text-xs font-normal print:hidden">{{ t('staff.paid') }}: {{ money(totals.paid) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
