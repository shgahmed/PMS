<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import LedgerTabs from '@/components/LedgerTabs.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import { useI18n } from 'vue-i18n';

interface Bank {
    id: number;
    bank_name: string;
    branch: string | null;
    account_no: string | null;
    account_title: string | null;
    is_active: boolean;
    code: string;
    book_balance: string;
    draft_id: number | null;
    last: { date: string; balance: string } | null;
}

defineProps<{ banks: Bank[]; candidates: { id: number; code: string; name: string }[] }>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.ledger'), href: '/accounting' },
    { title: t('ledger.tabs.banks'), href: '#' },
]);

const form = useForm({ bank_name: '', branch: '', account_no: '', account_title: '', account_id: '' as number | string });
const add = () => form.post(route('core.ledger.banks.store'), { preserveScroll: true, onSuccess: () => form.reset() });

const today = new Date().toISOString().slice(0, 10);
const starting = reactive<Record<number, { statement_date: string; statement_balance: string }>>({});
const open = (id: number) => (starting[id] = { statement_date: today, statement_balance: '' });
const start = (id: number) => router.post(route('core.ledger.banks.start', id), starting[id]);
const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
</script>

<template>
    <Head :title="t('ledger.tabs.banks')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">{{ t('nav.core.ledger') }}</h1>
            <LedgerTabs active="banks" />
            <p class="text-sm text-muted-foreground">{{ t('ledger.banks_help') }}</p>

            <Card v-for="b in banks" :key="b.id" :class="{ 'opacity-60': !b.is_active }">
                <CardContent class="pt-4">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <div class="font-medium">{{ b.bank_name }}<span v-if="b.branch" class="text-muted-foreground"> · {{ b.branch }}</span></div>
                            <div class="text-xs text-muted-foreground">{{ b.account_no }}<span v-if="b.account_title"> · {{ b.account_title }}</span> · {{ t('ledger.code') }} {{ b.code }}</div>
                            <div class="mt-1 text-xs text-muted-foreground">
                                {{ b.last ? t('ledger.last_reconciled', { date: b.last.date, balance: money(b.last.balance) }) : t('ledger.never_reconciled') }}
                            </div>
                        </div>
                        <div class="text-right">
                            <div class="text-xs text-muted-foreground">{{ t('ledger.book_balance') }}</div>
                            <div class="text-lg font-semibold">{{ money(b.book_balance) }}</div>
                        </div>
                    </div>
                    <div class="mt-3 flex flex-wrap items-end gap-2">
                        <Button v-if="b.draft_id && can('core.ledger.continue_reconciliation')" as-child><Link :href="route('core.ledger.banks.reconcile', b.draft_id)">{{ t('ledger.continue_rec') }}</Link></Button>
                        <Button v-else-if="!starting[b.id] && can('core.ledger.start_reconciliation')" variant="outline" @click="open(b.id)">{{ t('ledger.start_rec') }}</Button>
                        <Button v-if="can('core.ledger.reconciliation_history')" variant="ghost" as-child><Link :href="route('core.ledger.banks.history', b.id)">{{ t('ledger.history') }}</Link></Button>
                    </div>
                    <form v-if="starting[b.id]" class="mt-3 grid gap-3 md:grid-cols-4" @submit.prevent="start(b.id)">
                        <FormField :label="t('ledger.statement_date')" :for="`d${b.id}`"><Input :id="`d${b.id}`" type="date" :max="today" v-model="starting[b.id].statement_date" required /></FormField>
                        <FormField :label="t('ledger.statement_balance')" :for="`s${b.id}`"><Input :id="`s${b.id}`" type="number" step="0.01" v-model="starting[b.id].statement_balance" required /></FormField>
                        <div class="flex items-end gap-2"><Button type="submit">{{ t('ledger.start_rec') }}</Button><Button type="button" variant="outline" @click="delete starting[b.id]">{{ t('common.cancel') }}</Button></div>
                    </form>
                </CardContent>
            </Card>
            <p v-if="banks.length === 0" class="text-sm text-muted-foreground">{{ t('ledger.no_banks') }}</p>

            <Card>
                <CardContent class="pt-6">
                    <form class="grid gap-3 md:grid-cols-4" @submit.prevent="add">
                        <div class="text-sm font-medium md:col-span-4">{{ t('ledger.add_bank') }}</div>
                        <FormField :label="t('ledger.bank_name')" for="bank_name" :error="form.errors.bank_name"><Input id="bank_name" v-model="form.bank_name" maxlength="100" required /></FormField>
                        <FormField :label="t('ledger.branch')" for="branch" :error="form.errors.branch"><Input id="branch" v-model="form.branch" maxlength="100" /></FormField>
                        <FormField :label="t('ledger.account_no')" for="account_no" :error="form.errors.account_no"><Input id="account_no" v-model="form.account_no" maxlength="50" /></FormField>
                        <FormField :label="t('ledger.account_title')" for="account_title" :error="form.errors.account_title"><Input id="account_title" v-model="form.account_title" maxlength="120" /></FormField>
                        <FormField :label="t('ledger.use_existing')" for="existing" :error="form.errors.account_id" class="md:col-span-2">
                            <FormSelect id="existing" v-model="form.account_id" :placeholder="t('ledger.make_new_account')">
                                <option v-for="a in candidates" :key="a.id" :value="a.id">{{ a.code }} {{ a.name }}</option>
                            </FormSelect>
                        </FormField>
                        <div class="flex items-end"><Button v-if="can('core.ledger.bank_account')" type="submit" :disabled="form.processing">{{ t('common.save') }}</Button></div>
                    </form>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>