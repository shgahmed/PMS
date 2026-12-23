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
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

interface Account {
    id: number;
    code: string;
    name: string;
    name_bn: string | null;
    type: string;
    group: string | null;
    description: string | null;
    is_system: boolean;
    is_active: boolean;
    lines: number;
}

const props = defineProps<{ accounts: Account[]; types: string[] }>();

const { t, locale } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.ledger'), href: '/accounting' },
    { title: t('ledger.tabs.chart'), href: '#' },
]);

const editing = ref<Account | null>(null);
const form = useForm({ code: '', name: '', name_bn: '', type: 'expense', group: '', description: '', is_active: true });

const edit = (a: Account | null) => {
    editing.value = a;
    form.clearErrors();
    form.code = a?.code ?? '';
    form.name = a?.name ?? '';
    form.name_bn = a?.name_bn ?? '';
    form.type = a?.type ?? 'expense';
    form.group = a?.group ?? '';
    form.description = a?.description ?? '';
    form.is_active = a?.is_active ?? true;
};
const reset = () => {
    editing.value = null;
    form.reset();
    form.clearErrors();
};
const save = () => {
    const done = { preserveScroll: true, onSuccess: reset };
    if (editing.value) form.put(route('core.ledger.chart.update', editing.value.id), done);
    else form.post(route('core.ledger.chart.store'), done);
};
const remove = (a: Account) => {
    if (confirm(t('ledger.delete_confirm', { name: a.name }))) router.delete(route('core.ledger.chart.destroy', a.id), { preserveScroll: true });
};
const name = (a: { name: string; name_bn: string | null }) => (locale.value === 'bn' && a.name_bn ? a.name_bn : a.name);
const grouped = computed(() => props.types.map((type) => ({ type, rows: props.accounts.filter((a) => a.type === type) })).filter((g) => g.rows.length));
const lockedType = computed(() => !!editing.value && (editing.value.is_system || editing.value.lines > 0));
</script>

<template>
    <Head :title="t('ledger.tabs.chart')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">{{ t('nav.core.ledger') }}</h1>
            <LedgerTabs active="chart" />

            <Card>
                <CardContent class="pt-6">
                    <form class="grid gap-3 md:grid-cols-4" @submit.prevent="save">
                        <div class="text-sm font-medium md:col-span-4">{{ editing ? t('ledger.edit_account') : t('ledger.add_account') }}</div>
                        <FormField :label="t('ledger.code')" for="code" :error="form.errors.code"><Input id="code" v-model="form.code" :disabled="!!editing?.is_system" maxlength="12" required /></FormField>
                        <FormField :label="t('ledger.name')" for="name" :error="form.errors.name"><Input id="name" v-model="form.name" maxlength="120" required /></FormField>
                        <FormField :label="t('ledger.name_bn')" for="name_bn" :error="form.errors.name_bn"><Input id="name_bn" v-model="form.name_bn" maxlength="120" /></FormField>
                        <FormField :label="t('ledger.type')" for="type" :error="form.errors.type">
                            <FormSelect id="type" v-model="form.type" :disabled="lockedType">
                                <option v-for="x in types" :key="x" :value="x">{{ t(`enums.account_type.${x}`) }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('ledger.group')" for="group" :error="form.errors.group"><Input id="group" v-model="form.group" maxlength="60" /></FormField>
                        <FormField :label="t('ledger.description')" for="description" :error="form.errors.description" class="md:col-span-2"><Input id="description" v-model="form.description" maxlength="250" /></FormField>
                        <label v-if="editing && !editing.is_system" class="flex items-center gap-2 self-end pb-2 text-sm"><input type="checkbox" v-model="form.is_active" /> {{ t('ledger.active') }}</label>
                        <div class="flex gap-2 md:col-span-4">
                            <Button v-if="editing ? can('core.ledger.edit') : can('core.ledger.add_account')" type="submit" :disabled="form.processing">{{ t('common.save') }}</Button>
                            <Button v-if="editing" type="button" variant="outline" @click="reset">{{ t('common.cancel') }}</Button>
                        </div>
                    </form>
                </CardContent>
            </Card>

            <Card v-for="g in grouped" :key="g.type">
                <CardContent class="overflow-x-auto p-0">
                    <div class="border-b bg-muted/50 px-3 py-2 text-sm font-medium">{{ t(`enums.account_type.${g.type}`) }}</div>
                    <table class="w-full text-sm">
                        <tbody>
                            <tr v-for="a in g.rows" :key="a.id" class="border-b last:border-0 hover:bg-muted/30" :class="{ 'text-muted-foreground': !a.is_active }">
                                <td class="w-24 px-3 py-1.5">{{ a.code }}</td>
                                <td class="px-3 py-1.5">
                                    <Link :href="route('core.ledger.account', a.id)" class="underline">{{ name(a) }}</Link>
                                    <span v-if="a.is_system" class="ml-2 rounded-full bg-muted px-2 py-0.5 text-xs">{{ t('ledger.system') }}</span>
                                    <span v-if="!a.is_active" class="ml-2 rounded-full bg-muted px-2 py-0.5 text-xs">{{ t('ledger.off') }}</span>
                                    <div v-if="a.description" class="text-xs text-muted-foreground">{{ a.description }}</div>
                                </td>
                                <td class="px-3 py-1.5 text-xs text-muted-foreground">{{ a.group }}</td>
                                <td class="px-3 py-1.5 text-right text-xs text-muted-foreground">{{ t('ledger.n_lines', { n: a.lines }) }}</td>
                                <td class="whitespace-nowrap px-3 py-1.5 text-right">
                                    <Button v-if="can('core.ledger.edit')" variant="ghost" size="sm" @click="edit(a)">{{ t('common.edit') }}</Button>
                                    <Button v-if="can('core.ledger.delete') && !a.is_system" variant="ghost" size="sm" @click="remove(a)">{{ t('common.delete') }}</Button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>