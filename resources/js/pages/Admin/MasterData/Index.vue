<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { usePermission } from '@/composables/usePermission';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

interface Item {
    id: number;
    type: string;
    code: string;
    name: string;
    name_bn: string | null;
    sort_order: number;
    is_active: boolean;
    is_system: boolean;
}

interface ExpenseCat {
    id: number;
    name: string;
    name_bn: string | null;
    type: string;
    module: string;
    is_active: boolean;
    expenses_count: number;
}

interface ChargeTypeRow {
    id: number;
    code: string;
    name: string;
    name_bn: string | null;
    sort_order: number;
    is_active: boolean;
}

const props = defineProps<{
    type: string;
    types: string[];
    items: Item[];
    expenseCategories: ExpenseCat[];
    expenseTypes: string[];
    chargeTypes: ChargeTypeRow[];
}>();

const { t, locale } = useI18n();
const { can } = usePermission();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.admin.master_data'), href: '/admin/master-data' },
]);
const inventoryBtn =
    'rounded-lg border px-3.5 py-2 text-sm font-semibold transition border-slate-300 bg-white text-slate-800 hover:border-primary/40 hover:bg-primary/5 hover:text-primary dark:border-border dark:bg-card dark:text-foreground';

const form = useForm({ type: props.type, code: '', name: '', name_bn: '', sort_order: 100 });
const expenseForm = useForm({ name: '', name_bn: '', type: 'operating' });
const chargeForm = useForm({ code: '', name: '', name_bn: '' });

const switchType = (type: string) => router.get(route('admin.master-data.index', { type }), {}, { preserveState: true, replace: true });

const add = () => {
    form.type = props.type;
    form.post(route('admin.master-data.store'), {
        preserveScroll: true,
        onSuccess: () => form.reset('code', 'name', 'name_bn'),
    });
};

const save = (row: Item) =>
    router.put(
        route('admin.master-data.update', row.id),
        { name: row.name, name_bn: row.name_bn, is_active: row.is_active, sort_order: row.sort_order },
        { preserveScroll: true },
    );

const toggle = (row: Item) => {
    row.is_active = !row.is_active;
    save(row);
};

const remove = (row: Item) => {
    if (!confirm(t('common.confirm_delete'))) return;
    router.delete(route('admin.master-data.destroy', row.id), { preserveScroll: true });
};

const addExpense = () =>
    expenseForm.post(route('admin.master-data.expenses.store'), {
        preserveScroll: true,
        onSuccess: () => expenseForm.reset('name', 'name_bn'),
    });

const toggleExpense = (c: ExpenseCat) =>
    router.put(
        route('admin.master-data.expenses.update', c.id),
        { name: c.name, name_bn: c.name_bn, is_active: !c.is_active },
        { preserveScroll: true },
    );

const expenseLabel = (c: ExpenseCat) => (locale.value === 'bn' && c.name_bn ? c.name_bn : c.name);
const chargeLabel = (c: ChargeTypeRow) => (locale.value === 'bn' && c.name_bn ? c.name_bn : c.name);
const isExpense = computed(() => props.type === 'expense_category');
const isCharge = computed(() => props.type === 'charge_type');

const addCharge = () =>
    chargeForm.post(route('admin.master-data.charges.store'), {
        preserveScroll: true,
        onSuccess: () => chargeForm.reset('code', 'name', 'name_bn'),
    });

const toggleCharge = (c: ChargeTypeRow) =>
    router.put(
        route('admin.master-data.charges.update', c.id),
        { name: c.name, name_bn: c.name_bn, is_active: !c.is_active },
        { preserveScroll: true },
    );
</script>

<template>
    <Head :title="t('nav.admin.master_data')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div>
                <h1 class="text-2xl font-bold tracking-tight text-foreground">{{ t('nav.admin.master_data') }}</h1>
                <p class="mt-1 text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('master.hint') }}</p>
            </div>

            <div class="flex flex-wrap gap-2">
                <button
                    v-for="ty in types"
                    :key="ty"
                    type="button"
                    class="rounded-lg border px-3.5 py-2 text-sm font-semibold transition"
                    :class="
                        type === ty
                            ? 'border-primary bg-primary text-white shadow-sm'
                            : 'border-slate-300 bg-white text-slate-800 hover:border-primary/40 hover:bg-primary/5 hover:text-primary dark:border-border dark:bg-card dark:text-foreground'
                    "
                    @click="switchType(ty)"
                >
                    {{ t(`master.types.${ty}`) }}
                </button>
                <template v-if="can('core.inventory.manage')">
                    <Link :href="route('core.inventory.items.index')" :class="inventoryBtn">{{ t('inventory.items') }}</Link>
                    <Link :href="route('core.inventory.stores.index')" :class="inventoryBtn">{{ t('inventory.stores') }}</Link>
                </template>
            </div>

            <template v-if="isCharge">
                <Card>
                    <CardHeader><CardTitle>{{ t('master.charge_add') }}</CardTitle></CardHeader>
                    <CardContent>
                        <form class="grid items-end gap-3 md:grid-cols-4" @submit.prevent="addCharge">
                            <FormField :label="t('master.code')" for="ch_code" :error="chargeForm.errors.code">
                                <Input id="ch_code" v-model="chargeForm.code" maxlength="30" required placeholder="e.g. gas" />
                            </FormField>
                            <FormField :label="t('common.name')" for="ch_name" :error="chargeForm.errors.name">
                                <Input id="ch_name" v-model="chargeForm.name" required />
                            </FormField>
                            <FormField :label="t('master.name_bn')" for="ch_bn" :error="chargeForm.errors.name_bn">
                                <Input id="ch_bn" v-model="chargeForm.name_bn" />
                            </FormField>
                            <Button v-if="can('core.settings.add_master_data')" type="submit" :disabled="chargeForm.processing">{{ t('common.add') }}</Button>
                        </form>
                    </CardContent>
                </Card>

                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left">
                                <tr>
                                    <th class="px-4 py-2">{{ t('master.code') }}</th>
                                    <th class="px-4 py-2">{{ t('common.name') }}</th>
                                    <th class="px-4 py-2"></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="c in chargeTypes"
                                    :key="c.id"
                                    class="border-b last:border-0"
                                    :class="{ 'text-muted-foreground': !c.is_active }"
                                >
                                    <td class="px-4 py-2 font-mono text-xs">{{ c.code }}</td>
                                    <td class="px-4 py-2">{{ chargeLabel(c) }}</td>
                                    <td class="px-4 py-2 text-right">
                                        <Button v-if="can('core.settings.edit_master_data')" size="sm" variant="outline" @click="toggleCharge(c)">
                                            {{ c.is_active ? t('expenses.switch_off') : t('expenses.switch_on') }}
                                        </Button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
            </template>

            <template v-else-if="isExpense">
                <Card>
                    <CardHeader><CardTitle>{{ t('expenses.add_category') }}</CardTitle></CardHeader>
                    <CardContent>
                        <form class="grid items-end gap-3 md:grid-cols-4" @submit.prevent="addExpense">
                            <FormField :label="t('common.name')" for="e_name" :error="expenseForm.errors.name">
                                <Input id="e_name" v-model="expenseForm.name" required />
                            </FormField>
                            <FormField :label="t('expenses.name_bn')" for="e_bn" :error="expenseForm.errors.name_bn">
                                <Input id="e_bn" v-model="expenseForm.name_bn" />
                            </FormField>
                            <FormField :label="t('expenses.category_kind')" for="e_type" :error="expenseForm.errors.type">
                                <FormSelect id="e_type" v-model="expenseForm.type">
                                    <option v-for="o in expenseTypes" :key="o" :value="o">{{ t(`enums.category_type.${o}`) }}</option>
                                </FormSelect>
                            </FormField>
                            <Button v-if="can('core.settings.add_master_data')" type="submit" :disabled="expenseForm.processing">{{ t('common.add') }}</Button>
                        </form>
                        <p class="mt-2 text-xs text-muted-foreground">{{ t('expenses.capital_hint') }}</p>
                    </CardContent>
                </Card>

                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left">
                                <tr>
                                    <th class="px-4 py-2">{{ t('common.name') }}</th>
                                    <th class="px-4 py-2">{{ t('expenses.category_kind') }}</th>
                                    <th class="px-4 py-2 text-right">{{ t('nav.core.expenses') }}</th>
                                    <th class="px-4 py-2"></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="c in expenseCategories"
                                    :key="c.id"
                                    class="border-b last:border-0"
                                    :class="{ 'text-muted-foreground': !c.is_active }"
                                >
                                    <td class="px-4 py-2">{{ expenseLabel(c) }}</td>
                                    <td class="px-4 py-2">{{ t(`enums.category_type.${c.type}`) }}</td>
                                    <td class="px-4 py-2 text-right">{{ c.expenses_count }}</td>
                                    <td class="px-4 py-2 text-right">
                                        <Button v-if="can('core.settings.edit_master_data')" size="sm" variant="outline" @click="toggleExpense(c)">
                                            {{ c.is_active ? t('expenses.switch_off') : t('expenses.switch_on') }}
                                        </Button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
            </template>

            <template v-else>
                <Card>
                    <CardHeader><CardTitle>{{ t('master.add') }}</CardTitle></CardHeader>
                    <CardContent>
                        <form class="grid items-end gap-3 md:grid-cols-5" @submit.prevent="add">
                            <FormField :label="t('master.code')" for="m_code" :error="form.errors.code">
                                <Input id="m_code" v-model="form.code" maxlength="60" required placeholder="e.g. parking" />
                            </FormField>
                            <FormField :label="t('common.name')" for="m_name" :error="form.errors.name">
                                <Input id="m_name" v-model="form.name" maxlength="120" required />
                            </FormField>
                            <FormField :label="t('master.name_bn')" for="m_bn" :error="form.errors.name_bn">
                                <Input id="m_bn" v-model="form.name_bn" maxlength="120" />
                            </FormField>
                            <FormField :label="t('master.sort')" for="m_sort" :error="form.errors.sort_order">
                                <Input id="m_sort" type="number" min="0" v-model="form.sort_order" />
                            </FormField>
                            <Button v-if="can('core.settings.add_master_data')" type="submit" :disabled="form.processing">{{ t('common.add') }}</Button>
                        </form>
                        <p class="mt-2 text-xs text-muted-foreground">{{ t('master.add_hint') }}</p>
                    </CardContent>
                </Card>

                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left">
                                <tr>
                                    <th class="px-4 py-2">{{ t('master.code') }}</th>
                                    <th class="px-4 py-2">{{ t('common.name') }}</th>
                                    <th class="px-4 py-2">{{ t('master.name_bn') }}</th>
                                    <th class="px-4 py-2 w-24">{{ t('master.sort') }}</th>
                                    <th class="px-4 py-2"></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="row in items"
                                    :key="row.id"
                                    class="border-b last:border-0"
                                    :class="{ 'text-muted-foreground': !row.is_active }"
                                >
                                    <td class="px-4 py-2 font-mono text-xs">
                                        {{ row.code }}
                                        <span v-if="row.is_system" class="ml-1 text-[10px] uppercase tracking-wide text-muted-foreground">{{ t('master.system') }}</span>
                                    </td>
                                    <td class="px-4 py-2">
                                        <Input v-model="row.name" class="h-8" :disabled="!can('core.settings.edit_master_data')" @change="save(row)" />
                                    </td>
                                    <td class="px-4 py-2">
                                        <Input v-model="row.name_bn" class="h-8" :disabled="!can('core.settings.edit_master_data')" @change="save(row)" />
                                    </td>
                                    <td class="px-4 py-2">
                                        <Input v-model.number="row.sort_order" type="number" min="0" class="h-8" :disabled="!can('core.settings.edit_master_data')" @change="save(row)" />
                                    </td>
                                    <td class="px-4 py-2 text-right">
                                        <div class="flex justify-end gap-2">
                                            <Button v-if="can('core.settings.edit_master_data')" size="sm" variant="outline" @click="toggle(row)">
                                                {{ row.is_active ? t('expenses.switch_off') : t('expenses.switch_on') }}
                                            </Button>
                                            <Button v-if="!row.is_system && can('core.settings.delete_master_data')" size="sm" variant="ghost" class="text-red-600" @click="remove(row)">
                                                {{ t('common.delete') }}
                                            </Button>
                                        </div>
                                    </td>
                                </tr>
                                <tr v-if="items.length === 0">
                                    <td colspan="5" class="px-4 py-8 text-center text-muted-foreground">{{ t('master.empty') }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
            </template>

        </div>
    </AppLayout>
</template>
