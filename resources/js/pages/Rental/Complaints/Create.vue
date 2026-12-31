<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const { can: canPermission } = usePermission();

const props = defineProps<{
    buildings: { id: number; name: string }[];
    floors: { id: number; building_id: number; name: string; level_no: number }[];
    units: { id: number; building_id: number; floor_id: number; unit_no: string }[];
    tenants: { id: number; name: string; unit_id: number }[];
    assignees: { id: number; name: string; building_ids: number[] }[];
    categories: string[];
    priorities: string[];
    slaHours: Record<string, number>;
    canAssign: boolean;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.complaints'), href: '/rental/complaints' },
    { title: t('complaints.add'), href: '#' },
]);

const form = useForm({
    building_id: (props.buildings.length === 1 ? props.buildings[0].id : '') as number | string,
    floor_id: '' as number | string,
    unit_id: '' as number | string,
    tenant_id: '' as number | string,
    category: 'plumbing',
    priority: 'normal',
    title: '',
    description: '',
    assigned_to: '' as number | string,
    photo: null as File | null,
});

const floorsHere = computed(() => props.floors.filter((f) => f.building_id === Number(form.building_id)));
const unitsHere = computed(() => props.units.filter((u) => u.floor_id === Number(form.floor_id)));
const tenantsHere = computed(() => props.tenants.filter((tenant) => tenant.unit_id === Number(form.unit_id)));
const peopleHere = computed(() => props.assignees.filter((a) => a.building_ids.includes(Number(form.building_id))));
watch(
    () => form.building_id,
    () => {
        form.floor_id = '';
        form.unit_id = '';
        form.tenant_id = '';
        form.assigned_to = '';
    },
);
watch(
    () => form.floor_id,
    () => {
        form.unit_id = '';
        form.tenant_id = '';
    },
);
watch(
    () => form.unit_id,
    () => {
        const matches = tenantsHere.value;
        form.tenant_id = matches.length === 1 ? matches[0].id : '';
    },
);

const onPhoto = (e: Event) => (form.photo = (e.target as HTMLInputElement).files?.[0] ?? null);
const submit = () => form.post(route('rental.complaints.store'), { forceFormData: true });
</script>

<template>
    <Head :title="t('complaints.add')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <form class="flex flex-col gap-4 p-4" @submit.prevent="submit">
            <h1 class="text-2xl font-semibold">{{ t('complaints.add') }}</h1>

            <Card>
                <CardContent class="grid gap-4 pt-6 md:grid-cols-2">
                    <FormField :label="t('units.building')" for="building_id" :error="form.errors.building_id">
                        <FormSelect id="building_id" v-model="form.building_id" :placeholder="t('common.select')">
                            <option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('units.floor')" for="floor_id" :error="form.errors.floor_id">
                        <FormSelect id="floor_id" v-model="form.floor_id" :placeholder="t('common.select')" :disabled="!form.building_id">
                            <option v-for="f in floorsHere" :key="f.id" :value="f.id">{{ f.name }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('units.unit_no')" for="unit_id" :error="form.errors.unit_id">
                        <FormSelect id="unit_id" v-model="form.unit_id" :placeholder="t('complaints.common_area')" :disabled="!form.floor_id">
                            <option v-for="u in unitsHere" :key="u.id" :value="u.id">{{ u.unit_no }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('complaints.tenant')" for="tenant_id" :error="form.errors.tenant_id">
                        <FormSelect id="tenant_id" v-model="form.tenant_id" :placeholder="t('common.select')" :disabled="!form.unit_id">
                            <option v-for="tenant in tenantsHere" :key="tenant.id" :value="tenant.id">{{ tenant.name }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('complaints.category')" for="category" :error="form.errors.category">
                        <FormSelect id="category" v-model="form.category">
                            <option v-for="c in categories" :key="c" :value="c">{{ t(`enums.complaint_category.${c}`) }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('complaints.priority')" for="priority" :error="form.errors.priority">
                        <FormSelect id="priority" v-model="form.priority">
                            <option v-for="p in priorities" :key="p" :value="p">{{ t(`enums.complaint_priority.${p}`) }} ({{ t('complaints.within_hours', { n: slaHours[p] }) }})</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('complaints.title')" for="title" :error="form.errors.title" class="md:col-span-2"><Input id="title" v-model="form.title" required /></FormField>
                    <FormField :label="t('complaints.description')" for="description" :error="form.errors.description" class="md:col-span-2"><Input id="description" v-model="form.description" /></FormField>
                    <FormField v-if="canAssign" :label="t('complaints.assignee')" for="assigned_to" :error="form.errors.assigned_to">
                        <FormSelect id="assigned_to" v-model="form.assigned_to" :placeholder="t('complaints.assign_later')">
                            <option v-for="a in peopleHere" :key="a.id" :value="a.id">{{ a.name }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('checklist.photo')" for="photo" :error="form.errors.photo">
                        <input id="photo" type="file" accept="image/*" capture="environment" class="text-sm" @change="onPhoto" />
                    </FormField>
                </CardContent>
            </Card>

            <div class="flex gap-2">
                <Button type="submit" :disabled="form.processing">{{ t('common.save') }}</Button>
                <Button v-if="canPermission('rental.complaints.close')" as-child variant="outline"><Link :href="route('rental.complaints.index')">{{ t('common.close') }}</Link></Button>
                <Button v-else as-child variant="outline"><Link :href="route('rental.complaints.index')">{{ t('common.cancel') }}</Link></Button>
            </div>
        </form>
    </AppLayout>
</template>
