<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormField from '@/components/FormField.vue';
import StatusWatermark from '@/components/StatusWatermark.vue';
import WhatsAppButton from '@/components/WhatsAppButton.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    bill: Record<string, any>;
    allocations: { id: number; amount: string; payment_id: number; receipt_no: string; date: string; method: string; status: string }[];
    canGenerate: boolean;
    canPay?: boolean;
    canRequestPay?: boolean;
}>();

const { t } = useI18n();
const page = usePage();
const b = computed(() => props.bill);
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.bills'), href: '/rental/bills' },
    { title: b.value.bill_no ?? t('enums.bill_status.draft'), href: '#' },
]);

const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
const pageErrors = computed(() => Object.values((page.props.errors ?? {}) as Record<string, string>));

const draftForm = useForm({
    discount: props.bill.discount,
    due_date: props.bill.due_date,
    notes: props.bill.notes ?? '',
    items: (props.bill.items ?? []).map((item: { id: number; amount: string }) => ({ id: item.id, amount: item.amount })),
});
const saveDraft = () => draftForm.put(route('rental.bills.update', b.value.id), { preserveScroll: true });
const refreshUtilities = () => router.post(route('rental.bills.utilities', b.value.id), {}, { preserveScroll: true });
const issue = () => router.post(route('rental.bills.issue', b.value.id), {}, { preserveScroll: true });
const cancel = () => confirm(t('common.confirm_delete')) && router.post(route('rental.bills.cancel', b.value.id), {}, { preserveScroll: true });
const discard = () => confirm(t('common.confirm_delete')) && router.delete(route('rental.bills.destroy', b.value.id));
const print = () => window.print();
const requestPay = () => {
    if (b.value.status === 'draft' && !confirm(t('bills.confirm_request_draft'))) return;
    router.post(route('rental.bills.pay-request', b.value.id));
};

const statusLabel = computed(() => (b.value.overdue ? t('enums.bill_status.overdue') : t(`enums.bill_status.${b.value.status}`)));
</script>

<template>
    <Head :title="b.bill_no ?? t('enums.bill_status.draft')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <StatusWatermark :status="b.status" :overdue="b.overdue" />
        <div class="flex flex-col gap-4 p-4">
            <p v-for="(m, i) in pageErrors" :key="i" class="rounded-md bg-red-100 px-3 py-2 text-sm text-red-800 print:hidden">{{ m }}</p>

            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">
                        {{ t('bills.invoice') }} {{ b.bill_no ?? '' }}
                        <span class="ml-2 rounded-full bg-muted px-2 py-0.5 text-sm font-normal">{{ statusLabel }}</span>
                    </h1>
                    <p class="text-sm">
                        {{ b.building?.name }} · {{ t('units.unit_no') }} {{ b.unit_no }} · {{ t('leases.tenant') }}:
                        <Link :href="route('rental.tenants.ledger', b.tenant.id)" class="font-medium underline print:no-underline">{{ b.tenant?.name }}</Link>
                        ({{ b.tenant?.phone }})
                    </p>
                    <p class="text-sm text-muted-foreground">
                        <template v-if="b.bill_kind === 'advance'">{{ t('bills.advance') }} · </template>{{ t('bills.month') }}: {{ b.billing_month }} · {{ t('bills.issue_date') }}: {{ b.issue_date ?? '—' }} · {{ t('bills.due_date') }}: {{ b.due_date }}
                        · {{ t('leases.lease_no') }}: {{ b.lease?.lease_no }}
                    </p>
                </div>
                <div class="flex flex-wrap gap-2 print:hidden">
                    <Button v-if="can('rental.bills.print')" variant="outline" @click="print">{{ t('common.print') }}</Button>
                    <WhatsAppButton v-if="can('rental.bills.whatsapp')" :href="b.wa" />
                    <Button v-if="canPay" @click="router.post(route('rental.bills.pay', b.id))">{{ t('bills.pay_rent') }}</Button>
                    <Button v-if="canRequestPay && can('rental.bills.generate_drafts')" @click="requestPay">{{ t('bills.pay_rent') }}</Button>
                    <Button v-if="canGenerate && b.status === 'draft' && can('rental.bills.refresh_meters')" variant="outline" @click="refreshUtilities">{{ t('bills.refresh_meters') }}</Button>
                    <Button v-if="canGenerate && b.status === 'draft' && can('rental.bills.issue')" @click="issue">{{ t('bills.issue') }}</Button>
                    <Button v-if="canGenerate && b.status === 'draft' && can('rental.bills.discard')" variant="destructive" @click="discard">{{ t('bills.discard') }}</Button>
                    <Button v-if="canGenerate && b.status === 'issued' && can('rental.bills.cancel')" variant="destructive" @click="cancel">{{ t('bills.cancel') }}</Button>
                </div>
            </div>

            <Card>
                <CardContent class="p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr><th class="px-4 py-2">{{ t('bills.description') }}</th><th class="px-4 py-2 text-right">{{ t('leases.amount') }}</th></tr>
                        </thead>
                        <tbody>
                            <tr v-for="i in b.items" :key="i.id" class="border-b">
                                <td class="px-4 py-2">{{ i.description }}</td>
                                <td class="px-4 py-2 text-right">{{ money(i.amount) }}</td>
                            </tr>
                            <tr v-if="Number(b.discount) > 0" class="border-b"><td class="px-4 py-2">{{ t('bills.discount') }}</td><td class="px-4 py-2 text-right">− {{ money(b.discount) }}</td></tr>
                            <tr class="font-semibold"><td class="px-4 py-2 text-right">{{ t('bills.total') }}</td><td class="px-4 py-2 text-right">{{ money(b.total) }}</td></tr>
                            <tr><td class="px-4 py-1 text-right text-muted-foreground">{{ t('bills.paid') }}</td><td class="px-4 py-1 text-right">{{ money(b.paid_amount) }}</td></tr>
                            <tr class="font-semibold"><td class="px-4 py-2 text-right">{{ t('bills.balance') }}</td><td class="px-4 py-2 text-right">{{ money(b.balance) }}</td></tr>
                        </tbody>
                    </table>
                    <p v-if="Number(b.previous_due) > 0" class="border-t px-4 py-2 text-xs text-muted-foreground">
                        {{ t('bills.previous_due_note', { amount: money(b.previous_due) }) }}
                    </p>
                    <p v-if="b.notes" class="border-t px-4 py-2 text-xs">{{ b.notes }}</p>
                </CardContent>
            </Card>

            <Card v-if="b.status === 'draft' && canGenerate" class="print:hidden">
                <CardHeader><CardTitle>{{ t('bills.edit_draft') }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="grid gap-3" @submit.prevent="saveDraft">
                        <div v-for="(item, index) in draftForm.items" :key="item.id" class="grid items-end gap-3 md:grid-cols-2">
                            <p class="text-sm">{{ b.items[index]?.description }}</p>
                            <FormField :label="t('leases.amount')" :for="`item-${item.id}`" :error="draftForm.errors[`items.${index}.amount`]">
                                <Input :id="`item-${item.id}`" type="number" step="0.01" min="0" v-model="item.amount" />
                            </FormField>
                        </div>
                        <div class="grid items-end gap-3 md:grid-cols-4">
                            <FormField :label="t('bills.discount')" for="discount" :error="draftForm.errors.discount"><Input id="discount" type="number" step="0.01" min="0" v-model="draftForm.discount" /></FormField>
                            <FormField :label="t('bills.due_date')" for="due" :error="draftForm.errors.due_date"><Input id="due" type="date" v-model="draftForm.due_date" required /></FormField>
                            <FormField :label="t('common.notes')" for="notes" :error="draftForm.errors.notes"><Input id="notes" v-model="draftForm.notes" /></FormField>
                            <Button v-if="can('rental.bills.edit')" type="submit" :disabled="draftForm.processing">{{ t('common.save') }}</Button>
                        </div>
                    </form>
                </CardContent>
            </Card>

            <Card v-if="allocations.length">
                <CardHeader><CardTitle>{{ t('bills.payments_applied') }}</CardTitle></CardHeader>
                <CardContent class="p-0">
                    <table class="w-full text-sm">
                        <tbody>
                            <tr v-for="a in allocations" :key="a.id" class="border-t" :class="{ 'text-muted-foreground line-through': a.status === 'reversed' }">
                                <td class="px-4 py-2"><Link :href="route('rental.payments.show', a.payment_id)" class="font-mono text-xs underline">{{ a.receipt_no }}</Link></td>
                                <td class="px-4 py-2">{{ a.date }}</td>
                                <td class="px-4 py-2">{{ t(`enums.method.${a.method}`) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(a.amount) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
