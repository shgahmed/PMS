<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormField from '@/components/FormField.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{ payment: Record<string, any>; canReverse: boolean; canReview?: boolean; canApprove?: boolean; canReject?: boolean }>();

const { t } = useI18n();
const page = usePage();
const p = computed(() => props.payment);
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.payments'), href: '/rental/payments' },
    { title: p.value.receipt_no, href: '#' },
]);

const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
const pageErrors = computed(() => Object.values((page.props.errors ?? {}) as Record<string, string>));

const print = () => window.print();

const reverseForm = useForm({ reason: '' });
const reverse = () => confirm(t('payments.confirm_reverse')) && reverseForm.post(route('rental.payments.reverse', p.value.id), { preserveScroll: true });
const flash = computed(() => (page.props.flash ?? {}) as { success?: string; error?: string });
const pending = computed(() => p.value.status === 'pending');
const rejected = computed(() => p.value.status === 'rejected');
const approve = () => confirm(t('payments.confirm_approve')) && useForm({}).post(route('rental.payments.approve', p.value.id), { preserveScroll: true });
const rejectForm = useForm({ reason: '' });
const reject = () => confirm(t('payments.confirm_reject')) && rejectForm.post(route('rental.payments.reject', p.value.id), { preserveScroll: true });
</script>

<template>
    <Head :title="p.receipt_no" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <p v-for="(m, i) in pageErrors" :key="i" class="rounded-md bg-red-100 px-3 py-2 text-sm text-red-800 print:hidden">{{ m }}</p>
            <p v-if="flash.error" class="rounded-md bg-red-100 px-3 py-2 text-sm text-red-800 print:hidden">{{ flash.error }}</p>
            <p v-if="flash.success" class="rounded-md bg-green-100 px-3 py-2 text-sm text-green-800 print:hidden">{{ flash.success }}</p>

            <div class="flex items-center justify-between print:hidden">
                <h1 class="text-2xl font-semibold">{{ pending || rejected ? t('payments.request') : t('payments.receipt') }}</h1>
                <div class="flex gap-2">
                    <Button as-child variant="outline"><Link :href="route('rental.payments.index')">{{ t('common.back') }}</Link></Button>
                    <Button v-if="can('rental.payments.print') && !pending && !rejected" @click="print">{{ t('common.print') }}</Button>
                </div>
            </div>

            <Card class="max-w-2xl">
                <CardContent class="flex flex-col gap-3 pt-6">
                    <div class="text-center">
                        <div class="text-lg font-bold">{{ p.building?.name }}</div>
                        <div class="text-xs text-muted-foreground">{{ p.building?.address }}</div>
                        <div class="mt-1 text-sm font-semibold uppercase tracking-wide">{{ pending || rejected ? t('payments.request') : t('payments.money_receipt') }}</div>
                    </div>
                    <p v-if="p.status === 'reversed'" class="rounded bg-red-100 px-3 py-2 text-center text-sm font-semibold text-red-800">
                        {{ t('payments.reversed') }} — {{ p.reversed_reason }}
                    </p>
                    <p v-if="pending" class="rounded bg-amber-100 px-3 py-2 text-center text-sm font-semibold text-amber-900">{{ t('payments.pending_note') }}</p>
                    <p v-if="rejected" class="rounded bg-red-100 px-3 py-2 text-center text-sm font-semibold text-red-800">{{ t('payments.rejected') }} — {{ p.review_note }}</p>
                    <div class="grid grid-cols-2 gap-y-1 text-sm">
                        <span class="text-muted-foreground">{{ pending || rejected ? t('payments.request_no') : t('payments.receipt_no') }}</span><b>{{ p.receipt_no }}</b>
                        <span class="text-muted-foreground">{{ t('leases.date') }}</span><span>{{ p.date }}</span>
                        <span class="text-muted-foreground">{{ t('leases.tenant') }}</span><span>{{ p.tenant?.name }} ({{ p.tenant?.phone }})</span>
                        <span class="text-muted-foreground">{{ t('leases.method') }}</span><span>{{ t(`enums.method.${p.method}`) }}<template v-if="p.ref_no"> · {{ p.ref_no }}</template></span>
                        <span v-if="!pending && !rejected" class="text-muted-foreground">{{ t('payments.collected_by') }}</span><span v-if="!pending && !rejected">{{ p.collector }}</span>
                        <template v-if="p.reviewer && !pending">
                            <span class="text-muted-foreground">{{ rejected ? t('payments.rejected_by') : t('payments.approved_by') }}</span><span>{{ p.reviewer }}</span>
                        </template>
                    </div>
                    <div class="border-y py-2 text-center">
                        <div class="text-xs text-muted-foreground">{{ t('leases.amount') }}</div>
                        <div class="text-2xl font-bold">{{ money(p.amount) }}</div>
                    </div>
                    <table class="w-full text-sm">
                        <tbody>
                            <tr v-for="a in p.allocations" :key="a.id">
                                <td class="py-1">
                                    <Link :href="route('rental.bills.show', a.bill_id)" class="underline print:no-underline">{{ a.bill_no }}</Link>
                                    <span class="text-xs text-muted-foreground"> ({{ a.billing_month }})</span>
                                </td>
                                <td class="py-1 text-right">{{ money(a.amount) }}</td>
                            </tr>
                            <tr v-if="Number(p.advance_credit) > 0">
                                <td class="py-1">{{ t('payments.advance_credit') }}</td>
                                <td class="py-1 text-right">{{ money(p.advance_credit) }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <p v-if="p.note" class="text-xs">{{ p.note }}</p>
                    <div class="mt-8 flex justify-between text-xs text-muted-foreground">
                        <span class="border-t px-4 pt-1">{{ t('payments.tenant_sign') }}</span>
                        <span class="border-t px-4 pt-1">{{ t('payments.authorised_sign') }}</span>
                    </div>
                </CardContent>
            </Card>

            <Card v-if="canReview && (canApprove || canReject)" class="max-w-2xl print:hidden">
                <CardContent class="flex flex-col gap-3 pt-6">
                    <Button v-if="canApprove" @click="approve">{{ t('payments.approve') }}</Button>
                    <form v-if="canReject" class="flex flex-wrap items-end gap-3" @submit.prevent="reject">
                        <FormField :label="t('payments.reject_reason')" for="reject_reason" :error="rejectForm.errors.reason" class="min-w-64 flex-1"><Input id="reject_reason" v-model="rejectForm.reason" required /></FormField>
                        <Button type="submit" variant="destructive" :disabled="rejectForm.processing">{{ t('payments.reject') }}</Button>
                    </form>
                </CardContent>
            </Card>

            <Card v-if="canReverse && p.status === 'received'" class="max-w-2xl print:hidden">
                <CardContent class="pt-6">
                    <form class="flex flex-wrap items-end gap-3" @submit.prevent="reverse">
                        <FormField :label="t('leases.reason')" for="reason" :error="reverseForm.errors.reason" class="min-w-64 flex-1"><Input id="reason" v-model="reverseForm.reason" required /></FormField>
                        <Button type="submit" variant="destructive" :disabled="reverseForm.processing">{{ t('payments.reverse') }}</Button>
                    </form>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
