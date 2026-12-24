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
    units: { id: number; building_id: number; unit_no: string }[];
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
    unit_id: '' as number | string,
    category: 'plumbing',
    priority: 'normal',
    title: '',
    description: '',
    assigned_to: '' as number | string,
    photo: null as File | null,
});

const unitsHere = computed(() => props.units.filter((u) => u.building_id === Number(form.building_id)));
const peopleHere = computed(() => props.assignees.filter((a) => a.building_ids.includes(Number(form.building_id))));
watch(
    () => form.building_id,
    () => {
        form.unit_id = '';
        form.assigned_to = '';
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
                    <FormField :label="t('complaints.where')" for="unit_id" :error="form.errors.unit_id">
                        <FormSelect id="unit_id" v-model="form.unit_id" :placeholder="t('complaints.common_area')">
                            <option v-for="u in unitsHere" :key="u.id" :value="u.id">{{ u.unit_no }}</option>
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
