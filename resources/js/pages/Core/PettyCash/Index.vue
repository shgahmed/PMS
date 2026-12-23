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
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

defineProps<{
    accounts: { id: number; building: string | null; holder: string; float_amount: string; balance: string; is_active: boolean }[];
    canManage: boolean;
    seesAll: boolean;
    buildings: { id: number; name: string }[];
    users: { id: number; name: string }[];
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.pettycash'), href: '/petty-cash' },
]);

const form = useForm({ building_id: '' as number | string, holder_id: '' as number | string, float_amount: '' });
const open = () => form.post(route('core.pettycash.store'), { preserveScroll: true, onSuccess: () => form.reset() });
const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
</script>

<template>
    <Head :title="t('nav.core.pettycash')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">{{ t('nav.core.pettycash') }}</h1>
            <p class="text-sm text-muted-foreground">{{ t('pettycash.hint') }}</p>

            <Card v-if="can('core.pettycash.open')">
                <CardHeader><CardTitle>{{ t('pettycash.open') }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="grid items-end gap-3 md:grid-cols-4" @submit.prevent="open">
                        <FormField :label="t('units.building')" for="p_building" :error="form.errors.building_id">
                            <FormSelect id="p_building" v-model="form.building_id" :placeholder="seesAll ? t('expenses.head_office') : t('common.select')">
                                <option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('pettycash.holder')" for="p_holder" :error="form.errors.holder_id">
                            <FormSelect id="p_holder" v-model="form.holder_id" :placeholder="t('common.select')">
                                <option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('pettycash.float')" for="p_float" :error="form.errors.float_amount"><Input id="p_float" type="number" step="0.01" min="0" v-model="form.float_amount" required /></FormField>
                        <Button v-if="can('core.pettycash.open')" type="submit" :disabled="form.processing">{{ t('pettycash.open') }}</Button>
                    </form>
                </CardContent>
            </Card>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('units.building') }}</th>
                                <th class="px-4 py-2">{{ t('pettycash.holder') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('pettycash.float') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('pettycash.balance') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="a in accounts" :key="a.id" class="border-b last:border-0 hover:bg-muted/30" :class="{ 'text-muted-foreground': !a.is_active }">
                                <td class="px-4 py-2">{{ a.building ?? t('expenses.head_office') }}</td>
                                <td class="px-4 py-2 font-medium">{{ a.holder }} <span v-if="!a.is_active" class="ml-1 rounded bg-muted px-1.5 py-0.5 text-xs">{{ t('pettycash.closed') }}</span></td>
                                <td class="px-4 py-2 text-right">{{ money(a.float_amount) }}</td>
                                <td class="px-4 py-2 text-right font-semibold" :class="{ 'text-red-700': Number(a.balance) < Number(a.float_amount) * 0.2 && a.is_active }">{{ money(a.balance) }}</td>
                                <td class="px-4 py-2 text-right"><Button as-child size="sm" variant="outline"><Link :href="route('core.pettycash.show', a.id)">{{ t('common.view') }}</Link></Button></td>
                            </tr>
                            <tr v-if="accounts.length === 0"><td colspan="5" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
