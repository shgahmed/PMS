<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    accounts: { id: number; code: string; name: string; name_bn: string | null }[];
    buildings: { id: number; name: string }[];
    seesAll: boolean;
    closedThrough: string | null;
}>();

const { t, locale } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.ledger'), href: '/accounting' },
    { title: t('ledger.transfer'), href: '#' },
]);

const today = new Date().toISOString().slice(0, 10);
const form = useForm({ date: today, from_account_id: '' as number | string, to_account_id: '' as number | string, amount: '' as number | string, building_id: '' as number | string, memo: '' });
const name = (a: { name: string; name_bn: string | null }) => (locale.value === 'bn' && a.name_bn ? a.name_bn : a.name);
const submit = () => form.post(route('core.ledger.transfer.store'));
</script>

<template>
    <Head :title="t('ledger.transfer')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <form class="flex flex-col gap-4 p-4" @submit.prevent="submit">
            <h1 class="text-2xl font-semibold">{{ t('ledger.transfer') }}</h1>
            <p class="text-sm text-muted-foreground">{{ t('ledger.transfer_help') }}</p>
            <p v-if="closedThrough" class="rounded-md bg-amber-100 px-3 py-2 text-sm text-amber-900">{{ t('ledger.closed_through', { date: closedThrough }) }}</p>

            <Card>
                <CardContent class="grid gap-4 pt-6 md:grid-cols-2">
                    <FormField :label="t('ledger.from_account')" for="from" :error="form.errors.from_account_id">
                        <FormSelect id="from" v-model="form.from_account_id" :placeholder="t('common.select')" required>
                            <option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.code }} {{ name(a) }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('ledger.to_account')" for="to" :error="form.errors.to_account_id">
                        <FormSelect id="to" v-model="form.to_account_id" :placeholder="t('common.select')" required>
                            <option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.code }} {{ name(a) }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('leases.amount')" for="amount" :error="form.errors.amount"><Input id="amount" type="number" step="0.01" min="0.01" v-model="form.amount" required /></FormField>
                    <FormField :label="t('leases.date')" for="date" :error="form.errors.date"><Input id="date" type="date" :max="today" :min="closedThrough ?? undefined" v-model="form.date" required /></FormField>
                    <FormField :label="t('units.building')" for="building" :error="form.errors.building_id">
                        <FormSelect id="building" v-model="form.building_id" :placeholder="seesAll ? t('expenses.head_office') : t('common.select')">
                            <option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('ledger.memo')" for="memo" :error="form.errors.memo"><Input id="memo" v-model="form.memo" maxlength="200" /></FormField>
                </CardContent>
            </Card>

            <div class="flex gap-2">
                <Button type="submit" :disabled="form.processing">{{ t('common.save') }}</Button>
                <Button as-child variant="outline"><Link :href="route('core.ledger.cash')">{{ t('common.cancel') }}</Link></Button>
            </div>
        </form>
    </AppLayout>
</template>