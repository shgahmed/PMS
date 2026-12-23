<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import InventoryMasterButtons from '@/components/inventory/InventoryMasterButtons.vue';
import Pagination from '@/components/Pagination.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface Row {
    id: number;
    code: string | null;
    name: string;
    category: string | null;
    unit: string;
    min_stock: number;
    unit_cost: number;
    on_hand: number;
    is_active: boolean;
    notes: string | null;
}

const props = defineProps<{
    items: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    filters: { search?: string; category?: string };
    units: string[];
    categories: string[];
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.admin.master_data'), href: '/admin/master-data' },
    { title: t('inventory.items'), href: '#' },
]);

const editingId = ref<number | null>(null);
const blank = () => ({ code: '', name: '', category: '', unit: 'pcs', min_stock: 0 as number | string, unit_cost: 0 as number | string, is_active: true, notes: '' });
const form = useForm(blank());

const edit = (r: Row) => {
    editingId.value = r.id;
    form.defaults({ code: r.code ?? '', name: r.name, category: r.category ?? '', unit: r.unit, min_stock: r.min_stock, unit_cost: r.unit_cost, is_active: r.is_active, notes: r.notes ?? '' }).reset();
    window.scrollTo({ top: 0, behavior: 'smooth' });
};
const reset = () => {
    editingId.value = null;
    form.defaults(blank()).reset();
};
const submit = () => {
    const opts = { preserveScroll: true, onSuccess: reset };
    editingId.value ? form.put(route('core.inventory.items.update', editingId.value), opts) : form.post(route('core.inventory.items.store'), opts);
};
const remove = (id: number) => confirm(t('common.confirm_delete')) && router.delete(route('core.inventory.items.destroy', id), { preserveScroll: true });

const f = reactive({ search: props.filters.search ?? '', category: props.filters.category ?? '' });
let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
        router.get(route('core.inventory.items.index'), query, { preserveState: true, replace: true });
    }, 300);
});

const num = (v: number) => v.toLocaleString(undefined, { maximumFractionDigits: 3 });
const money = (v: number) => v.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 4 });
</script>

<template>
    <Head :title="t('inventory.items')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h1 class="text-2xl font-semibold">{{ t('nav.core.inventory') }}</h1>
                <Button as-child variant="outline"><Link :href="route('core.inventory.index')">{{ t('inventory.stock') }}</Link></Button>
            </div>
            <InventoryMasterButtons active="items" />

            <Card>
                <CardHeader><CardTitle>{{ editingId ? t('common.edit') : t('inventory.add_item') }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="grid gap-3 md:grid-cols-4" @submit.prevent="submit">
                        <FormField :label="t('common.name')" for="i_name" :error="form.errors.name" class="md:col-span-2"><Input id="i_name" v-model="form.name" required /></FormField>
                        <FormField :label="t('inventory.code')" for="i_code" :error="form.errors.code"><Input id="i_code" v-model="form.code" /></FormField>
                        <FormField :label="t('inventory.category')" for="i_cat" :error="form.errors.category">
                            <Input id="i_cat" v-model="form.category" list="item-categories" />
                            <datalist id="item-categories"><option v-for="c in categories" :key="c" :value="c" /></datalist>
                        </FormField>
                        <FormField :label="t('inventory.unit')" for="i_unit" :error="form.errors.unit">
                            <FormSelect id="i_unit" v-model="form.unit"><option v-for="u in units" :key="u" :value="u">{{ u }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('inventory.min_stock')" for="i_min" :error="form.errors.min_stock"><Input id="i_min" type="number" step="0.001" min="0" v-model="form.min_stock" required /></FormField>
                        <FormField :label="t('inventory.unit_cost')" for="i_cost" :error="form.errors.unit_cost"><Input id="i_cost" type="number" step="0.01" min="0" v-model="form.unit_cost" required /></FormField>
                        <FormField :label="t('common.notes')" for="i_notes" :error="form.errors.notes"><Input id="i_notes" v-model="form.notes" /></FormField>
                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="form.is_active" /> {{ t('common.active') }}</label>
                        <div class="flex gap-2 md:col-span-4">
                            <Button v-if="editingId ? can('core.inventory.edit') : can('core.inventory.add_item')" type="submit" :disabled="form.processing">{{ t('common.save') }}</Button>
                            <Button v-if="editingId" type="button" variant="ghost" @click="reset">{{ t('common.cancel') }}</Button>
                        </div>
                    </form>
                </CardContent>
            </Card>

            <div class="grid gap-3 md:grid-cols-3">
                <Input v-model="f.search" :placeholder="t('inventory.search')" class="md:col-span-2" />
                <FormSelect v-model="f.category" :placeholder="t('inventory.all_categories')">
                    <option v-for="c in categories" :key="c" :value="c">{{ c }}</option>
                </FormSelect>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('common.name') }}</th>
                                <th class="px-4 py-2">{{ t('inventory.category') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('inventory.on_hand') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('inventory.min_stock') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('inventory.unit_cost') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in items.data" :key="r.id" class="border-b last:border-0 hover:bg-muted/30" :class="{ 'text-muted-foreground': !r.is_active }">
                                <td class="px-4 py-2">
                                    <div class="font-medium">{{ r.name }} <span v-if="!r.is_active" class="ml-1 rounded bg-muted px-1.5 py-0.5 text-xs">{{ t('common.inactive') }}</span></div>
                                    <div class="text-xs text-muted-foreground">{{ r.code }}</div>
                                </td>
                                <td class="px-4 py-2">{{ r.category }}</td>
                                <td class="px-4 py-2 text-right">{{ num(r.on_hand) }} {{ r.unit }}</td>
                                <td class="px-4 py-2 text-right">{{ r.min_stock ? num(r.min_stock) : '' }}</td>
                                <td class="px-4 py-2 text-right">{{ money(r.unit_cost) }}</td>
                                <td class="whitespace-nowrap px-4 py-2 text-right">
                                    <Button v-if="can('core.inventory.card')" as-child size="sm" variant="ghost"><Link :href="route('core.inventory.items.card', r.id)">{{ t('inventory.card') }}</Link></Button>
                                    <Button v-if="can('core.inventory.edit')" size="sm" variant="ghost" @click="edit(r)">{{ t('common.edit') }}</Button>
                                    <Button v-if="can('core.inventory.delete')" size="sm" variant="ghost" @click="remove(r.id)">{{ t('common.delete') }}</Button>
                                </td>
                            </tr>
                            <tr v-if="items.data.length === 0"><td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                    <Pagination :links="items.links" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
