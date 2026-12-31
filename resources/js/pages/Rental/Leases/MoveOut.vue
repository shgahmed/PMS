<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    lease: { id: number; lease_no: string; status: string; tenant: string | null; unit_no: string | null; building: string | null; start_date: string; terminated_at: string | null };
    preview: { deposit: string; bills: { id: number; bill_no: string; month: string; balance: number }[]; dues: string; unbilled_estimate: string; final_month: string };
    date: string;
    today: string;
    kinds: string[];
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.leases'), href: '/rental/leases' },
    { title: props.lease.lease_no, href: route('rental.leases.show', props.lease.id) },
    { title: t('lifecycle.move_out'), href: '#' },
]);

const form = useForm({
    move_out_on: props.date,
    bill_final_month: true,
    refund_method: 'cash',
    notes: '',
    lines: [] as { kind: string; description: string; amount: string }[],
});

const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
const dateLocked = computed(() => !!props.lease.terminated_at);

// the dues depend on the move-out date, so reload the preview when it changes
const reload = () => router.get(route('rental.leases.move-out', props.lease.id), { date: form.move_out_on }, { preserveState: true, preserveScroll: true, replace: true, only: ['preview', 'date'] });

const addLine = () => form.lines.push({ kind: 'damage', description: '', amount: '' });
const removeLine = (i: number) => form.lines.splice(i, 1);

const deductions = computed(() => form.lines.reduce((s, x) => s + (Number(x.amount) || 0), 0));
const dues = computed(() => Number(props.preview.dues) + (form.bill_final_month ? Number(props.preview.unbilled_estimate) : 0));
const deposit = computed(() => Number(props.preview.deposit));
const afterDues = computed(() => Math.max(0, deposit.value - dues.value));
const refund = computed(() => Math.max(0, afterDues.value - deductions.value));
const uncovered = computed(() => Math.max(0, dues.value - deposit.value) + Math.max(0, deductions.value - afterDues.value));

const submit = () => {
    if (!window.confirm(t('lifecycle.confirm_settle'))) return;
    form.post(route('rental.leases.settle', props.lease.id), { preserveScroll: true });
};
const err = computed(() => form.errors as Record<string, string>);
</script>

<template>
    <Head :title="t('lifecycle.settle_title')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div>
                <h1 class="text-2xl font-semibold">{{ t('lifecycle.settle_title') }}</h1>
                <p class="text-sm">
                    <b>{{ lease.tenant }}</b> · {{ lease.building }} / {{ lease.unit_no }} · {{ lease.lease_no }}
                </p>
                <p class="text-sm text-muted-foreground">{{ t('lifecycle.settle_hint') }}</p>
                <ol class="mt-2 list-decimal space-y-1 pl-5 text-sm">
                    <li>{{ t('lifecycle.leave_step_settle') }}</li>
                    <li>{{ t('lifecycle.leave_step_unit') }}</li>
                </ol>
            </div>

            <p v-if="err.status" class="rounded-md bg-red-100 px-3 py-2 text-sm text-red-800">{{ err.status }}</p>

            <form class="grid gap-4 lg:grid-cols-3" @submit.prevent="submit">
                <div class="flex flex-col gap-4 lg:col-span-2">
                    <Card>
                        <CardContent class="grid gap-3 pt-6 md:grid-cols-2">
                            <FormField :label="t('lifecycle.move_out_date')" for="mo_date" :error="form.errors.move_out_on">
                                <div class="flex gap-2">
                                    <Input id="mo_date" type="date" :min="lease.start_date" :max="today" v-model="form.move_out_on" :disabled="dateLocked" required />
                                    <Button v-if="!dateLocked" type="button" variant="outline" @click="reload">{{ t('lifecycle.show_preview') }}</Button>
                                </div>
                            </FormField>
                            <label class="flex items-start gap-2 pt-6 text-sm">
                                <input type="checkbox" v-model="form.bill_final_month" class="mt-1" />
                                <span>
                                    {{ t('lifecycle.bill_final_month') }}
                                    <span class="block text-xs text-muted-foreground">{{ t('lifecycle.bill_final_hint') }}</span>
                                </span>
                            </label>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader><CardTitle>{{ t('lifecycle.open_bills') }}</CardTitle></CardHeader>
                        <CardContent class="p-0">
                            <table class="w-full text-sm">
                                <tbody>
                                    <tr v-for="b in preview.bills" :key="b.id" class="border-t">
                                        <td class="px-4 py-2 font-mono text-xs">{{ b.bill_no }}</td>
                                        <td class="px-4 py-2">{{ b.month }}</td>
                                        <td class="px-4 py-2 text-right">{{ money(b.balance) }}</td>
                                    </tr>
                                    <tr v-if="Number(preview.unbilled_estimate) > 0 && form.bill_final_month" class="border-t text-muted-foreground">
                                        <td class="px-4 py-2" colspan="2">{{ t('lifecycle.unbilled') }} · {{ preview.final_month }}</td>
                                        <td class="px-4 py-2 text-right">{{ money(preview.unbilled_estimate) }}</td>
                                    </tr>
                                    <tr v-if="preview.bills.length === 0 && !(Number(preview.unbilled_estimate) > 0 && form.bill_final_month)">
                                        <td class="px-4 py-4 text-center text-muted-foreground">{{ t('lifecycle.no_open_bills') }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader class="flex-row items-center justify-between space-y-0">
                            <CardTitle>{{ t('lifecycle.deductions') }}</CardTitle>
                            <Button type="button" size="sm" variant="outline" @click="addLine">{{ t('lifecycle.add_deduction') }}</Button>
                        </CardHeader>
                        <CardContent class="flex flex-col gap-3">
                            <div v-for="(line, i) in form.lines" :key="i" class="grid items-start gap-2 md:grid-cols-[9rem_1fr_9rem_auto]">
                                <FormSelect v-model="line.kind">
                                    <option v-for="k in kinds" :key="k" :value="k">{{ t(`enums.settlement_kind.${k}`) }}</option>
                                </FormSelect>
                                <FormField :label="''" :for="`l_d_${i}`" :error="err[`lines.${i}.description`]">
                                    <Input :id="`l_d_${i}`" v-model="line.description" :placeholder="t('lifecycle.description')" required />
                                </FormField>
                                <FormField :label="''" :for="`l_a_${i}`" :error="err[`lines.${i}.amount`]">
                                    <Input :id="`l_a_${i}`" type="number" step="0.01" min="0.01" v-model="line.amount" required />
                                </FormField>
                                <Button type="button" variant="ghost" size="sm" @click="removeLine(i)">{{ t('common.delete') }}</Button>
                            </div>
                            <p v-if="form.lines.length === 0" class="text-sm text-muted-foreground">—</p>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardContent class="grid gap-3 pt-6 md:grid-cols-3">
                            <FormField :label="t('lifecycle.refund_method')" for="mo_method" :error="form.errors.refund_method">
                                <FormSelect id="mo_method" v-model="form.refund_method">
                                    <option v-for="m in ['cash', 'bank', 'bkash', 'nagad', 'cheque']" :key="m" :value="m">{{ t(`enums.method.${m}`) }}</option>
                                </FormSelect>
                            </FormField>
                            <FormField :label="t('common.notes')" for="mo_notes" :error="form.errors.notes" class="md:col-span-2">
                                <Input id="mo_notes" v-model="form.notes" />
                            </FormField>
                        </CardContent>
                    </Card>
                </div>

                <Card class="h-fit">
                    <CardHeader><CardTitle>{{ t('lifecycle.settlement') }}</CardTitle></CardHeader>
                    <CardContent class="flex flex-col gap-2 text-sm">
                        <div class="flex justify-between"><span class="text-muted-foreground">{{ t('lifecycle.deposit_held') }}</span><b>{{ money(deposit) }}</b></div>
                        <div class="flex justify-between"><span class="text-muted-foreground">− {{ t('lifecycle.dues') }}</span><b>{{ money(dues) }}</b></div>
                        <div class="flex justify-between"><span class="text-muted-foreground">− {{ t('lifecycle.deductions') }}</span><b>{{ money(deductions) }}</b></div>
                        <div class="flex justify-between border-t pt-2 text-base"><span>{{ t('lifecycle.refund_after') }}</span><b>{{ money(refund) }}</b></div>
                        <p v-if="uncovered > 0" class="rounded-md bg-amber-100 px-3 py-2 text-xs text-amber-900">
                            {{ money(uncovered) }} — {{ t('lifecycle.short_after') }}
                        </p>
                        <Button type="submit" variant="destructive" :disabled="form.processing">{{ t('lifecycle.settle_btn') }}</Button>
                        <Button as-child variant="ghost">
                            <Link :href="route('rental.leases.show', lease.id)">{{ t('common.cancel') }}</Link>
                        </Button>
                    </CardContent>
                </Card>
            </form>
        </div>
    </AppLayout>
</template>
