<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import ApprovalSignatures, { type SignatureRow } from '@/components/ApprovalSignatures.vue';
import FormField from '@/components/FormField.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    expense: Record<string, any>;
    canApprove: boolean;
    canEdit: boolean;
    canCancel: boolean;
    autoLimit: string;
    approval_signatures?: SignatureRow[];
}>();

const { t, locale } = useI18n();
const page = usePage();
const x = computed(() => props.expense);
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.expenses'), href: '/expenses' },
    { title: x.value.voucher_no, href: '#' },
]);

const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
const catName = computed(() => (locale.value === 'bn' && x.value.category?.name_bn ? x.value.category.name_bn : x.value.category?.name));
const pageErrors = computed(() => Object.entries((page.props.errors ?? {}) as Record<string, string>).filter(([k]) => !['reason'].includes(k)).map(([, m]) => m));
const badge: Record<string, string> = {
    pending: 'bg-amber-100 text-amber-800',
    approved: 'bg-green-100 text-green-800',
    rejected: 'bg-red-100 text-red-800',
    cancelled: 'bg-muted text-muted-foreground',
};

const approve = () => router.post(route('core.expenses.approve', x.value.id), {}, { preserveScroll: true });

const mode = ref<'reject' | 'cancel' | null>(null);
const reasonForm = useForm({ reason: '' });
const submitReason = () =>
    reasonForm.post(route(mode.value === 'reject' ? 'core.expenses.reject' : 'core.expenses.cancel', x.value.id), {
        preserveScroll: true,
        onSuccess: () => {
            mode.value = null;
            reasonForm.reset();
        },
    });
</script>

<template>
    <Head :title="x.voucher_no" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">
                        {{ x.voucher_no }}
                        <span class="ml-2 rounded-full px-2 py-0.5 text-sm font-normal" :class="badge[x.status]">{{ t(`enums.expense_status.${x.status}`) }}</span>
                    </h1>
                    <p class="text-sm text-muted-foreground">{{ x.date }} · {{ x.building ?? t('expenses.head_office') }}<span v-if="x.recurring" class="ml-2 rounded bg-muted px-1.5 py-0.5 text-xs">{{ t('recurring.made_by_standing_order') }}</span></p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button as-child variant="outline"><Link :href="route('core.expenses.index')">{{ t('common.back') }}</Link></Button>
                    <Button v-if="canEdit && can('core.expenses.edit')" as-child variant="outline"><Link :href="route('core.expenses.edit', x.id)">{{ t('common.edit') }}</Link></Button>
                    <Button v-if="canApprove" @click="approve">{{ t('expenses.approve') }}</Button>
                    <Button v-if="canApprove && can('core.expenses.reject')" variant="destructive" @click="mode = 'reject'">{{ t('expenses.reject') }}</Button>
                    <Button v-if="canCancel && can('core.expenses.cancel')" variant="outline" @click="mode = 'cancel'">{{ t('expenses.cancel') }}</Button>
                </div>
            </div>

            <p v-for="(m, i) in pageErrors" :key="i" class="rounded-md bg-red-100 px-3 py-2 text-sm text-red-800">{{ m }}</p>

            <Card v-if="mode">
                <CardContent class="pt-6">
                    <form class="flex flex-wrap items-end gap-3" @submit.prevent="submitReason">
                        <FormField :label="t('leases.reason')" for="reason" :error="reasonForm.errors.reason" class="min-w-64 flex-1"><Input id="reason" v-model="reasonForm.reason" required /></FormField>
                        <Button type="submit" variant="destructive" :disabled="reasonForm.processing">{{ mode === 'reject' ? t('expenses.reject') : t('expenses.cancel') }}</Button>
                        <Button type="button" variant="ghost" @click="mode = null">{{ t('common.cancel') }}</Button>
                    </form>
                </CardContent>
            </Card>

            <Card class="max-w-3xl">
                <CardContent class="grid gap-x-8 gap-y-2 pt-6 text-sm md:grid-cols-2">
                    <div class="flex justify-between border-b py-1"><span class="text-muted-foreground">{{ t('leases.amount') }}</span><b class="text-lg">{{ money(x.amount) }}</b></div>
                    <div class="flex justify-between border-b py-1"><span class="text-muted-foreground">{{ t('expenses.category') }}</span><span>{{ catName }} <small v-if="x.category?.type === 'capital'">({{ t('enums.category_type.capital') }})</small></span></div>
                    <div class="flex justify-between border-b py-1"><span class="text-muted-foreground">{{ t('expenses.vendor') }}</span><span>{{ x.vendor?.name ?? '—' }}</span></div>
                    <div v-if="x.bill" class="flex justify-between border-b py-1"><span class="text-muted-foreground">{{ t('payables.bill') }}</span><Link :href="route('core.payables.show', x.bill.id)" class="underline">{{ x.bill.bill_no ?? '#' + x.bill.id }}</Link></div>
                    <div class="flex justify-between border-b py-1">
                        <span class="text-muted-foreground">{{ t('expenses.payment_method') }}</span>
                        <span>{{ t(`enums.expense_method.${x.payment_method}`) }}<template v-if="x.petty_cash_holder"> ({{ x.petty_cash_holder }})</template></span>
                    </div>
                    <div class="flex justify-between border-b py-1"><span class="text-muted-foreground">{{ t('expenses.entered_by') }}</span><span>{{ x.creator ?? '—' }}</span></div>
                    <div class="flex justify-between border-b py-1">
                        <span class="text-muted-foreground">{{ t('expenses.approved_by') }}</span>
                        <span v-if="x.status === 'approved'">{{ x.approver ?? t('expenses.auto_approved', { limit: money(autoLimit) }) }} · {{ x.approved_at }}</span>
                        <span v-else>—</span>
                    </div>
                    <p v-if="x.description" class="md:col-span-2">{{ x.description }}</p>
                    <p v-if="x.notes" class="text-muted-foreground md:col-span-2">{{ x.notes }}</p>
                    <p v-if="x.status_reason" class="md:col-span-2">{{ t('leases.reason') }}: <b>{{ x.status_reason }}</b></p>
                </CardContent>
            </Card>

            <Card v-if="x.has_receipt && can('core.expenses.receipt')" class="max-w-3xl">
                <CardContent class="flex flex-col gap-2 pt-6">
                    <div class="text-sm font-medium">{{ t('expenses.receipt') }}</div>
                    <a :href="route('core.expenses.receipt', x.id)" target="_blank" rel="noopener">
                        <img v-if="x.receipt_is_image" :src="route('core.expenses.receipt', x.id)" alt="receipt" class="max-h-96 rounded border" />
                        <span v-else class="text-sm underline">{{ t('expenses.open_receipt') }}</span>
                    </a>
                </CardContent>
            </Card>

            <ApprovalSignatures v-if="approval_signatures?.length" class="max-w-3xl" :signatures="approval_signatures" />
        </div>
    </AppLayout>
</template>
