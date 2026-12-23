<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import InventoryMasterButtons from '@/components/inventory/InventoryMasterButtons.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

interface Row {
    id: number;
    name: string;
    building_id: number | null;
    building: string | null;
    keeper_id: number | null;
    keeper: string | null;
    is_active: boolean;
    notes: string | null;
    value: number;
    items: number;
}

const props = defineProps<{
    stores: Row[];
    buildings: { id: number; name: string }[];
    users: { id: number; name: string }[];
    canHeadOffice: boolean;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.admin.master_data'), href: '/admin/master-data' },
    { title: t('inventory.stores'), href: '#' },
]);

const editingId = ref<number | null>(null);
const blank = () => ({
    name: '',
    building_id: (props.canHeadOffice || props.buildings.length !== 1 ? '' : props.buildings[0].id) as number | string,
    keeper_id: '' as number | string,
    is_active: true,
    notes: '',
});
const form = useForm(blank());
// the server keeps the building of a store whose stock has moved; show it as fixed
const locked = computed(() => editingId.value !== null && (props.stores.find((s) => s.id === editingId.value)?.items ?? 0) > 0);

const edit = (r: Row) => {
    editingId.value = r.id;
    form.defaults({ name: r.name, building_id: r.building_id ?? '', keeper_id: r.keeper_id ?? '', is_active: r.is_active, notes: r.notes ?? '' }).reset();
    window.scrollTo({ top: 0, behavior: 'smooth' });
};
const reset = () => {
    editingId.value = null;
    form.defaults(blank()).reset();
};
const submit = () => {
    const opts = { preserveScroll: true, onSuccess: reset };
    editingId.value ? form.put(route('core.inventory.stores.update', editingId.value), opts) : form.post(route('core.inventory.stores.store'), opts);
};

const money = (v: number) => v.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
</script>

<template>
    <Head :title="t('inventory.stores')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h1 class="text-2xl font-semibold">{{ t('nav.core.inventory') }}</h1>
                <Button as-child variant="outline"><Link :href="route('core.inventory.index')">{{ t('inventory.stock') }}</Link></Button>
            </div>
            <InventoryMasterButtons active="stores" />

            <Card>
                <CardHeader><CardTitle>{{ editingId ? t('common.edit') : t('inventory.add_store') }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="grid gap-3 md:grid-cols-3" @submit.prevent="submit">
                        <FormField :label="t('common.name')" for="st_name" :error="form.errors.name"><Input id="st_name" v-model="form.name" required /></FormField>
                        <FormField :label="t('units.building')" for="st_building" :error="form.errors.building_id">
                            <FormSelect id="st_building" v-model="form.building_id" :placeholder="canHeadOffice ? t('inventory.head_office') : t('common.select')" :disabled="locked">
                                <option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('inventory.keeper')" for="st_keeper" :error="form.errors.keeper_id">
                            <FormSelect id="st_keeper" v-model="form.keeper_id" :placeholder="t('common.select')">
                                <option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('common.notes')" for="st_notes" :error="form.errors.notes" class="md:col-span-2"><Input id="st_notes" v-model="form.notes" /></FormField>
                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="form.is_active" /> {{ t('common.active') }}</label>
                        <div class="flex gap-2 md:col-span-3">
                            <Button v-if="editingId ? can('core.inventory.edit_store') : can('core.inventory.add_store')" type="submit" :disabled="form.processing">{{ t('common.save') }}</Button>
                            <Button v-if="editingId" type="button" variant="ghost" @click="reset">{{ t('common.cancel') }}</Button>
                        </div>
                    </form>
                </CardContent>
            </Card>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('common.name') }}</th>
                                <th class="px-4 py-2">{{ t('units.building') }}</th>
                                <th class="px-4 py-2">{{ t('inventory.keeper') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('inventory.items_in_stock') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('inventory.value') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in stores" :key="r.id" class="border-b last:border-0 hover:bg-muted/30" :class="{ 'text-muted-foreground': !r.is_active }">
                                <td class="px-4 py-2 font-medium">{{ r.name }} <span v-if="!r.is_active" class="ml-1 rounded bg-muted px-1.5 py-0.5 text-xs">{{ t('common.inactive') }}</span></td>
                                <td class="px-4 py-2">{{ r.building ?? t('inventory.head_office') }}</td>
                                <td class="px-4 py-2">{{ r.keeper }}</td>
                                <td class="px-4 py-2 text-right">{{ r.items }}</td>
                                <td class="px-4 py-2 text-right">{{ money(r.value) }}</td>
                                <td class="whitespace-nowrap px-4 py-2 text-right">
                                    <Button as-child size="sm" variant="ghost"><Link :href="route('core.inventory.index', { store_id: r.id })">{{ t('inventory.stock') }}</Link></Button>
                                    <Button v-if="can('core.inventory.edit_store')" size="sm" variant="ghost" @click="edit(r)">{{ t('common.edit') }}</Button>
                                </td>
                            </tr>
                            <tr v-if="stores.length === 0"><td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
