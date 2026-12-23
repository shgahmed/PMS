<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    asset: Record<string, any> | null;
    buildings: { id: number; name: string }[];
    vendors: { id: number; name: string }[];
    categories: string[];
    statuses: string[];
}>();

const { t } = useI18n();
const editing = !!props.asset;
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.assets'), href: '/rental/assets' },
    { title: editing ? t('assets.edit') : t('assets.add'), href: '#' },
]);

const a = props.asset;
const form = useForm({
    building_id: (a?.building_id ?? (props.buildings.length === 1 ? props.buildings[0].id : '')) as number | string,
    code: a?.code ?? '',
    name: a?.name ?? '',
    category: a?.category ?? 'lift',
    location: a?.location ?? '',
    brand: a?.brand ?? '',
    model: a?.model ?? '',
    serial_no: a?.serial_no ?? '',
    installed_on: a?.installed_on ?? '',
    warranty_until: a?.warranty_until ?? '',
    vendor_id: a?.vendor_id ?? '',
    status: a?.status ?? 'active',
    notes: a?.notes ?? '',
});

const submit = () => (editing ? form.put(route('rental.assets.update', a!.id)) : form.post(route('rental.assets.store')));
const remove = () => confirm(t('common.confirm_delete')) && router.delete(route('rental.assets.destroy', a!.id));
</script>

<template>
    <Head :title="editing ? t('assets.edit') : t('assets.add')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">{{ editing ? t('assets.edit') : t('assets.add') }}</h1>
            <Card>
                <CardContent class="pt-6">
                    <form class="grid gap-3 md:grid-cols-3" @submit.prevent="submit">
                        <FormField :label="t('units.building')" for="a_building" :error="form.errors.building_id">
                            <FormSelect id="a_building" v-model="form.building_id" :placeholder="t('common.select')" :disabled="editing" required>
                                <option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('assets.name')" for="a_name" :error="form.errors.name"><Input id="a_name" v-model="form.name" required /></FormField>
                        <FormField :label="t('assets.category')" for="a_cat" :error="form.errors.category">
                            <FormSelect id="a_cat" v-model="form.category"><option v-for="c in categories" :key="c" :value="c">{{ t(`enums.asset_category.${c}`) }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('assets.code')" for="a_code" :error="form.errors.code"><Input id="a_code" v-model="form.code" /></FormField>
                        <FormField :label="t('assets.location')" for="a_loc" :error="form.errors.location"><Input id="a_loc" v-model="form.location" /></FormField>
                        <FormField :label="t('common.status')" for="a_status" :error="form.errors.status">
                            <FormSelect id="a_status" v-model="form.status"><option v-for="s in statuses" :key="s" :value="s">{{ t(`enums.asset_status.${s}`) }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('assets.brand')" for="a_brand" :error="form.errors.brand"><Input id="a_brand" v-model="form.brand" /></FormField>
                        <FormField :label="t('assets.model')" for="a_model" :error="form.errors.model"><Input id="a_model" v-model="form.model" /></FormField>
                        <FormField :label="t('assets.serial_no')" for="a_serial" :error="form.errors.serial_no"><Input id="a_serial" v-model="form.serial_no" /></FormField>
                        <FormField :label="t('assets.installed_on')" for="a_inst" :error="form.errors.installed_on"><Input id="a_inst" type="date" v-model="form.installed_on" /></FormField>
                        <FormField :label="t('assets.warranty_until')" for="a_war" :error="form.errors.warranty_until"><Input id="a_war" type="date" v-model="form.warranty_until" /></FormField>
                        <FormField :label="t('assets.vendor')" for="a_vendor" :error="form.errors.vendor_id">
                            <FormSelect id="a_vendor" v-model="form.vendor_id" :placeholder="t('common.select')"><option v-for="v in vendors" :key="v.id" :value="v.id">{{ v.name }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('common.notes')" for="a_notes" :error="form.errors.notes" class="md:col-span-3"><Input id="a_notes" v-model="form.notes" /></FormField>

                        <div class="flex gap-2 md:col-span-3">
                            <Button type="submit" :disabled="form.processing">{{ t('common.save') }}</Button>
                            <Button as-child variant="ghost"><Link :href="editing ? route('rental.assets.show', a!.id) : route('rental.assets.index')">{{ t('common.cancel') }}</Link></Button>
                            <Button v-if="editing && can('rental.assets.delete')" type="button" variant="ghost" class="ml-auto text-red-600" @click="remove">{{ t('common.delete') }}</Button>
                        </div>
                        <p v-if="editing" class="text-xs text-muted-foreground md:col-span-3">{{ t('assets.retire_hint') }}</p>
                    </form>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
