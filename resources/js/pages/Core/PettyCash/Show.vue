<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormField from '@/components/FormField.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    account: { id: number; building: string | null; holder: string; float_amount: string; balance: string; is_active: boolean };
    txns: { id: number; date: string; type: string; amount: string; note: string | null; expense_id: number | null; voucher_no: string | null }[];
    canManage: boolean;
    today: string;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.pettycash'), href: '/petty-cash' },
    { title: props.account.holder, href: '#' },
]);

const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
const out = (type: string) => ['expense', 'return'].includes(type);

const replenish = useForm({ amount: '', date: props.today, note: '' });
const giveBack = useForm({ amount: '', date: props.today, note: '' });
const doReplenish = () => replenish.post(route('core.pettycash.replenish', props.account.id), { preserveScroll: true, onSuccess: () => replenish.reset('amount', 'note') });
const doReturn = () => giveBack.post(route('core.pettycash.return', props.account.id), { preserveScroll: true, onSuccess: () => giveBack.reset('amount', 'note') });
const toggle = () => router.post(route('core.pettycash.toggle', props.account.id), {}, { preserveScroll: true });
</script>

<template>
    <Head :title="t('nav.core.pettycash')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ account.holder }} <span v-if="!account.is_active" class="ml-2 rounded bg-muted px-2 py-0.5 text-sm font-normal">{{ t('pettycash.closed') }}</span></h1>
                    <p class="text-sm text-muted-foreground">{{ account.building ?? t('expenses.head_office') }} · {{ t('pettycash.float') }}: {{ money(account.float_amount) }}</p>
                </div>
                <div class="flex items-center gap-3">
                    <div class="text-right">
                        <div class="text-xs text-muted-foreground">{{ t('pettycash.balance') }}</div>
                        <div class="text-2xl font-semibold">{{ money(account.balance) }}</div>
                    </div>
                    <Button v-if="can('core.pettycash.toggle')" variant="outline" @click="toggle">{{ account.is_active ? t('pettycash.close') : t('pettycash.reopen') }}</Button>
                    <Button as-child variant="outline"><Link :href="route('core.pettycash.index')">{{ t('common.back') }}</Link></Button>
                </div>
            </div>

            <div v-if="(can('core.pettycash.replenish') || can('core.pettycash.return')) && account.is_active" class="grid gap-4 md:grid-cols-2">
                <Card>
                    <CardHeader><CardTitle>{{ t('pettycash.replenish') }}</CardTitle></CardHeader>
                    <CardContent>
                        <form class="grid items-end gap-3 md:grid-cols-3" @submit.prevent="doReplenish">
                            <FormField :label="t('leases.amount')" for="r_amount" :error="replenish.errors.amount"><Input id="r_amount" type="number" step="0.01" min="0" v-model="replenish.amount" required /></FormField>
                            <FormField :label="t('leases.date')" for="r_date" :error="replenish.errors.date"><Input id="r_date" type="date" :max="today" v-model="replenish.date" required /></FormField>
                            <Button v-if="can('core.pettycash.replenish')" type="submit" :disabled="replenish.processing">{{ t('common.add') }}</Button>
                        </form>
                    </CardContent>
                </Card>
                <Card>
                    <CardHeader><CardTitle>{{ t('pettycash.return') }}</CardTitle></CardHeader>
                    <CardContent>
                        <form class="grid items-end gap-3 md:grid-cols-3" @submit.prevent="doReturn">
                            <FormField :label="t('leases.amount')" for="b_amount" :error="giveBack.errors.amount"><Input id="b_amount" type="number" step="0.01" min="0" v-model="giveBack.amount" required /></FormField>
                            <FormField :label="t('leases.date')" for="b_date" :error="giveBack.errors.date"><Input id="b_date" type="date" :max="today" v-model="giveBack.date" required /></FormField>
                            <Button v-if="can('core.pettycash.return')" type="submit" variant="outline" :disabled="giveBack.processing">{{ t('common.add') }}</Button>
                        </form>
                    </CardContent>
                </Card>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('leases.date') }}</th>
                                <th class="px-4 py-2">{{ t('leases.entry_type') }}</th>
                                <th class="px-4 py-2">{{ t('common.notes') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('leases.amount') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="x in txns" :key="x.id" class="border-b last:border-0">
                                <td class="px-4 py-2">{{ x.date }}</td>
                                <td class="px-4 py-2">{{ t(`enums.petty_type.${x.type}`) }}</td>
                                <td class="px-4 py-2">
                                    <Link v-if="x.expense_id" :href="route('core.expenses.show', x.expense_id)" class="font-mono text-xs underline">{{ x.voucher_no }}</Link>
                                    <template v-else>{{ x.note }}</template>
                                </td>
                                <td class="px-4 py-2 text-right" :class="out(x.type) ? 'text-red-700' : 'text-green-700'">{{ out(x.type) ? '−' : '+' }}{{ money(x.amount) }}</td>
                            </tr>
                            <tr v-if="txns.length === 0"><td colspan="4" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
