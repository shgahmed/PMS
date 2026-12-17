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
    project: {
        id: number;
        code: string;
        name: string;
        land_area: string | null;
        land_unit: string;
        plot_no: string | null;
        dag_no: string | null;
        mouza: string | null;
        floors_planned: number | null;
        basements: number;
        units_planned: number | null;
        area_sqft_planned: string | null;
        project_manager_id: number | null;
        planned_start: string | null;
        planned_end: string | null;
        budget_total: string;
        notes: string | null;
    } | null;
    landUnits: string[];
    managers: { id: number; name: string }[];
    buildings: { id: number; name: string }[];
}>();

const { t } = useI18n();
const p = props.project;
const editing = computed(() => p !== null);
const title = computed(() => (editing.value ? t('cons.edit') : t('cons.add')));
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('cons.title'), href: '/construction/projects' },
    { title: title.value, href: '#' },
]);

const form = useForm({
    name: p?.name ?? '',
    building_id: '',
    address: '',
    area: '',
    type: 'residential',
    land_area: p?.land_area ?? '',
    land_unit: p?.land_unit ?? 'katha',
    plot_no: p?.plot_no ?? '',
    dag_no: p?.dag_no ?? '',
    mouza: p?.mouza ?? '',
    floors_planned: p?.floors_planned ?? '',
    basements: p?.basements ?? 0,
    units_planned: p?.units_planned ?? '',
    area_sqft_planned: p?.area_sqft_planned ?? '',
    project_manager_id: p?.project_manager_id ? String(p.project_manager_id) : '',
    planned_start: p?.planned_start ?? '',
    planned_end: p?.planned_end ?? '',
    budget_total: p?.budget_total ?? '',
    notes: p?.notes ?? '',
});

const submit = () => {
    if (p) {
        // the building facts are only given when the project is made
        form.transform(({ building_id, address, area, type, ...rest }) => rest).put(route('construction.projects.update', p.id));
    } else {
        form.post(route('construction.projects.store'));
    }
};
</script>

<template>
    <Head :title="title" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">{{ title }}<span v-if="p" class="ml-2 text-base font-normal text-muted-foreground">{{ p.code }}</span></h1>

            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <Card>
                    <CardContent class="grid gap-4 pt-6 md:grid-cols-2">
                        <FormField :label="t('cons.name')" for="p_name" :error="form.errors.name" class="md:col-span-2"><Input id="p_name" v-model="form.name" maxlength="150" required /></FormField>

                        <template v-if="!editing">
                            <FormField :label="t('cons.existing_building')" for="p_building" :error="form.errors.building_id" class="md:col-span-2">
                                <FormSelect id="p_building" v-model="form.building_id" :placeholder="t('cons.new_building')">
                                    <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                                </FormSelect>
                            </FormField>
                            <template v-if="!form.building_id">
                                <FormField :label="t('cons.address')" for="p_addr" :error="form.errors.address"><Input id="p_addr" v-model="form.address" maxlength="255" /></FormField>
                                <FormField :label="t('cons.area')" for="p_area" :error="form.errors.area"><Input id="p_area" v-model="form.area" maxlength="100" /></FormField>
                                <FormField :label="t('cons.type')" for="p_type" :error="form.errors.type">
                                    <FormSelect id="p_type" v-model="form.type">
                                        <option value="residential">{{ t('enums.building_type.residential') }}</option>
                                        <option value="commercial">{{ t('enums.building_type.commercial') }}</option>
                                        <option value="mixed">{{ t('enums.building_type.mixed') }}</option>
                                    </FormSelect>
                                </FormField>
                            </template>
                        </template>

                        <FormField :label="t('cons.manager')" for="p_pm" :error="form.errors.project_manager_id">
                            <FormSelect id="p_pm" v-model="form.project_manager_id" :placeholder="t('common.select')">
                                <option v-for="u in managers" :key="u.id" :value="String(u.id)">{{ u.name }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('cons.budget')" for="p_budget" :error="form.errors.budget_total"><Input id="p_budget" type="number" min="0" step="0.01" v-model="form.budget_total" /></FormField>
                        <FormField :label="t('cons.planned_start')" for="p_start" :error="form.errors.planned_start"><Input id="p_start" type="date" v-model="form.planned_start" /></FormField>
                        <FormField :label="t('cons.planned_end')" for="p_end" :error="form.errors.planned_end"><Input id="p_end" type="date" v-model="form.planned_end" /></FormField>
                    </CardContent>
                </Card>

                <Card>
                    <CardContent class="grid gap-4 pt-6 md:grid-cols-3">
                        <h2 class="font-medium md:col-span-3">{{ t('cons.land') }}</h2>
                        <FormField :label="t('cons.land_area')" for="p_land" :error="form.errors.land_area"><Input id="p_land" type="number" min="0" step="0.01" v-model="form.land_area" /></FormField>
                        <FormField :label="t('cons.land_unit')" for="p_unit" :error="form.errors.land_unit">
                            <FormSelect id="p_unit" v-model="form.land_unit"><option v-for="u in landUnits" :key="u" :value="u">{{ t(`cons.unit.${u}`) }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('cons.mouza')" for="p_mouza" :error="form.errors.mouza"><Input id="p_mouza" v-model="form.mouza" maxlength="100" /></FormField>
                        <FormField :label="t('cons.plot_no')" for="p_plot" :error="form.errors.plot_no"><Input id="p_plot" v-model="form.plot_no" maxlength="60" /></FormField>
                        <FormField :label="t('cons.dag_no')" for="p_dag" :error="form.errors.dag_no"><Input id="p_dag" v-model="form.dag_no" maxlength="60" /></FormField>
                    </CardContent>
                </Card>

                <Card>
                    <CardContent class="grid gap-4 pt-6 md:grid-cols-4">
                        <h2 class="font-medium md:col-span-4">{{ t('cons.building_plan') }}</h2>
                        <FormField :label="t('cons.floors_planned')" for="p_floors" :error="form.errors.floors_planned"><Input id="p_floors" type="number" min="1" max="200" v-model="form.floors_planned" /></FormField>
                        <FormField :label="t('cons.basements')" for="p_base" :error="form.errors.basements"><Input id="p_base" type="number" min="0" max="10" v-model="form.basements" /></FormField>
                        <FormField :label="t('cons.units_planned')" for="p_units" :error="form.errors.units_planned"><Input id="p_units" type="number" min="1" v-model="form.units_planned" /></FormField>
                        <FormField :label="t('cons.area_planned')" for="p_sqft" :error="form.errors.area_sqft_planned"><Input id="p_sqft" type="number" min="0" step="0.01" v-model="form.area_sqft_planned" /></FormField>
                        <FormField :label="t('common.notes')" for="p_notes" :error="form.errors.notes" class="md:col-span-4"><Input id="p_notes" v-model="form.notes" maxlength="2000" /></FormField>
                    </CardContent>
                </Card>

                <p v-if="!editing" class="text-sm text-muted-foreground">{{ t('cons.template_hint') }}</p>

                <div class="flex gap-2">
                    <Button type="submit" :disabled="form.processing">{{ t('common.save') }}</Button>
                    <Button as-child variant="outline"><Link :href="p ? route('construction.projects.show', p.id) : route('construction.projects.index')">{{ t('common.cancel') }}</Link></Button>
                </div>
            </form>
        </div>
    </AppLayout>
</template>
