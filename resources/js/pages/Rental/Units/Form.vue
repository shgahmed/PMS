<script setup lang="ts">
import CategoryPicker from '@/components/CategoryPicker.vue';
import DocumentUploadFields from '@/components/DocumentUploadFields.vue';
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import SavedRecordsList from '@/components/SavedRecordsList.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface Unit {
    id: number;
    building_id: number;
    floor_id: number;
    unit_no: string;
    category: string;
    type: string;
    business_use: string | null;
    frontage_ft: string | null;
    power_load_kw: string | null;
    size_sqft: string | null;
    bedrooms: number | null;
    bathrooms: number | null;
    balconies: number | null;
    facing: string | null;
    base_rent: string;
    service_charge: string;
    furnishing: string;
    status: string;
    notes: string | null;
}

const props = defineProps<{
    unit: Unit | null;
    buildings: { id: number; code: string; name: string; type: string; floors: { id: number; name: string }[] }[];
    options: { categories: string[]; typesByCategory: Record<string, string[]>; types: string[]; typeLabels?: Record<string, string>; statuses: string[]; furnishing: string[] };
    defaultBuildingId: number | null;
    documentTypes?: { code: string; label: string }[];
    documents?: { id: number; document_type: string; original_name: string; url: string }[];
    saved?: { id: number; unit_no: string; building: string | null; floor: string | null; type: string; base_rent: string; status: string }[] | null;
    returnTo?: string | null;
}>();

const { t } = useI18n();
const editing = computed(() => props.unit !== null);

const form = useForm({
    building_id: (props.unit?.building_id ?? props.defaultBuildingId ?? '') as number | string,
    floor_id: (props.unit?.floor_id ?? '') as number | string,
    unit_no: props.unit?.unit_no ?? '',
    category: props.unit?.category ?? 'residential',
    type: props.unit?.type ?? 'flat',
    business_use: props.unit?.business_use ?? '',
    frontage_ft: props.unit?.frontage_ft ?? '',
    power_load_kw: props.unit?.power_load_kw ?? '',
    size_sqft: props.unit?.size_sqft ?? '',
    bedrooms: props.unit?.bedrooms ?? '',
    bathrooms: props.unit?.bathrooms ?? '',
    balconies: props.unit?.balconies ?? '',
    facing: props.unit?.facing ?? '',
    base_rent: props.unit?.base_rent ?? '0',
    service_charge: props.unit?.service_charge ?? '0',
    furnishing: props.unit?.furnishing ?? 'unfurnished',
    status: props.unit?.status ?? 'vacant',
    notes: props.unit?.notes ?? '',
    documents: [{ type: '', file: null as File | null }],
});

const floors = computed(() => props.buildings.find((b) => b.id === Number(form.building_id))?.floors ?? []);
const types = computed(() => props.options.typesByCategory[form.category] ?? props.options.types);
const typeLabel = (code: string) => props.options.typeLabels?.[code] || t(`enums.unit_type.${code}`);
const showResidential = computed(() => form.category !== 'commercial');
const showCommercial = computed(() => form.category !== 'residential');

watch(
    () => form.building_id,
    () => {
        if (!floors.value.some((f) => f.id === Number(form.floor_id))) form.floor_id = '';
        // a new unit starts in the kind of its building (a mixed building can hold both: stay as chosen)
        const type = props.buildings.find((b) => b.id === Number(form.building_id))?.type;
        if (!editing.value && (type === 'residential' || type === 'commercial')) form.category = type;
    },
    { immediate: !editing.value && props.defaultBuildingId !== null },
);

// Keep the unit type in line with the category.
watch(
    () => form.category,
    () => {
        if (!types.value.includes(form.type)) form.type = types.value[0];
    },
);

const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.units'), href: '/rental/units' },
    { title: editing.value ? t('common.edit') : t('units.add'), href: '#' },
]);

const savedCount = ref(0);
const savedColumns = computed(() => [
    { label: t('units.unit_no') },
    { label: t('units.building') },
    { label: t('units.floor') },
    { label: t('units.type') },
    { label: t('units.base_rent'), right: true },
    { label: t('common.status') },
]);
const savedRows = computed(() =>
    (props.saved ?? []).map((u) => ({
        id: u.id,
        cells: [u.unit_no, u.building, u.floor, typeLabel(u.type), Number(u.base_rent).toLocaleString(), t(`enums.unit_status.${u.status}`)],
    })),
);

const submit = () => {
    const options = { forceFormData: true };
    if (props.unit) {
        form.transform((data) => ({ ...data, _method: 'put', ...(props.returnTo ? { return_to: props.returnTo } : {}) })).post(route('rental.units.update', props.unit.id), { ...options, preserveState: 'errors' });
    } else if (props.saved) {
        form.transform((data) => ({ ...data, return_to: 'create' })).post(route('rental.units.store'), {
            ...options,
            onSuccess: () => {
                // The next unit is usually in the same building and on the same floor.
                const { building_id, floor_id, category, type } = form;
                form.reset();
                Object.assign(form, { building_id, floor_id, category, type });
                form.documents = [{ type: '', file: null }];
                savedCount.value++;
            },
        });
    } else form.post(route('rental.units.store'), options);
};
</script>

<template>
    <Head :title="editing ? t('common.edit') : t('units.add')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <form class="flex flex-col gap-4 p-4" @submit.prevent="submit">
            <h1 class="text-2xl font-semibold">{{ editing ? t('common.edit') : t('units.add') }}</h1>

            <Card>
                <CardHeader><CardTitle>{{ t('category.label') }}</CardTitle></CardHeader>
                <CardContent class="grid gap-2">
                    <CategoryPicker v-model="form.category" :categories="options.categories" kind="unit" />
                    <p v-if="form.errors.category" class="text-sm text-destructive">{{ form.errors.category }}</p>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle>{{ t('units.section_basic') }}</CardTitle></CardHeader>
                <CardContent class="grid gap-4 md:grid-cols-3">
                    <FormField :label="t('units.building')" for="building_id" :error="form.errors.building_id">
                        <FormSelect id="building_id" v-model="form.building_id" :placeholder="t('common.select')" :disabled="editing">
                            <option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('units.floor')" for="floor_id" :error="form.errors.floor_id">
                        <FormSelect id="floor_id" v-model="form.floor_id" :placeholder="t('common.select')">
                            <option v-for="f in floors" :key="f.id" :value="f.id">{{ f.name }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('units.unit_no')" for="unit_no" :error="form.errors.unit_no">
                        <Input id="unit_no" v-model="form.unit_no" required />
                    </FormField>
                    <FormField :label="t('units.type')" for="type" :error="form.errors.type">
                        <FormSelect id="type" v-model="form.type">
                            <option v-for="o in types" :key="o" :value="o">{{ typeLabel(o) }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('common.status')" for="status" :error="form.errors.status">
                        <FormSelect id="status" v-model="form.status">
                            <option v-for="o in options.statuses" :key="o" :value="o">{{ t(`enums.unit_status.${o}`) }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('units.size')" for="size" :error="form.errors.size_sqft">
                        <Input id="size" type="number" step="0.01" min="0" v-model="form.size_sqft" />
                    </FormField>
                </CardContent>
            </Card>

            <Card v-if="showResidential">
                <CardHeader><CardTitle>{{ t('units.section_residential') }}</CardTitle></CardHeader>
                <CardContent class="grid gap-4 md:grid-cols-3">
                    <FormField :label="t('units.bedrooms')" for="bedrooms" :error="form.errors.bedrooms">
                        <Input id="bedrooms" type="number" min="0" v-model="form.bedrooms" />
                    </FormField>
                    <FormField :label="t('units.bathrooms')" for="bathrooms" :error="form.errors.bathrooms">
                        <Input id="bathrooms" type="number" min="0" v-model="form.bathrooms" />
                    </FormField>
                    <FormField :label="t('units.balconies')" for="balconies" :error="form.errors.balconies">
                        <Input id="balconies" type="number" min="0" v-model="form.balconies" />
                    </FormField>
                    <FormField :label="t('units.facing')" for="facing" :error="form.errors.facing">
                        <Input id="facing" v-model="form.facing" />
                    </FormField>
                    <FormField :label="t('units.furnishing')" for="furnishing" :error="form.errors.furnishing">
                        <FormSelect id="furnishing" v-model="form.furnishing">
                            <option v-for="o in options.furnishing" :key="o" :value="o">{{ t(`enums.furnishing.${o}`) }}</option>
                        </FormSelect>
                    </FormField>
                </CardContent>
            </Card>

            <Card v-if="showCommercial">
                <CardHeader><CardTitle>{{ t('units.section_commercial') }}</CardTitle></CardHeader>
                <CardContent class="grid gap-4 md:grid-cols-3">
                    <FormField :label="t('units.business_use')" for="business_use" :error="form.errors.business_use">
                        <Input id="business_use" v-model="form.business_use" :placeholder="t('units.business_use_hint')" />
                    </FormField>
                    <FormField :label="t('units.frontage')" for="frontage_ft" :error="form.errors.frontage_ft">
                        <Input id="frontage_ft" type="number" step="0.01" min="0" v-model="form.frontage_ft" />
                    </FormField>
                    <FormField :label="t('units.power_load')" for="power_load_kw" :error="form.errors.power_load_kw">
                        <Input id="power_load_kw" type="number" step="0.01" min="0" v-model="form.power_load_kw" />
                    </FormField>
                    <template v-if="!showResidential">
                        <FormField :label="t('units.washrooms')" for="bathrooms_c" :error="form.errors.bathrooms">
                            <Input id="bathrooms_c" type="number" min="0" v-model="form.bathrooms" />
                        </FormField>
                        <FormField :label="t('units.facing')" for="facing_c" :error="form.errors.facing">
                            <Input id="facing_c" v-model="form.facing" />
                        </FormField>
                        <FormField :label="t('units.furnishing')" for="furnishing_c" :error="form.errors.furnishing">
                            <FormSelect id="furnishing_c" v-model="form.furnishing">
                                <option v-for="o in options.furnishing" :key="o" :value="o">{{ t(`enums.furnishing.${o}`) }}</option>
                            </FormSelect>
                        </FormField>
                    </template>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle>{{ t('units.section_rent') }}</CardTitle></CardHeader>
                <CardContent class="grid gap-4 md:grid-cols-3">
                    <FormField :label="t('units.base_rent')" for="base_rent" :error="form.errors.base_rent">
                        <Input id="base_rent" type="number" step="0.01" min="0" v-model="form.base_rent" required />
                    </FormField>
                    <FormField :label="t('units.service_charge')" for="service_charge" :error="form.errors.service_charge">
                        <Input id="service_charge" type="number" step="0.01" min="0" v-model="form.service_charge" required />
                    </FormField>
                    <FormField :label="t('common.notes')" for="notes" :error="form.errors.notes">
                        <Input id="notes" v-model="form.notes" />
                    </FormField>
                </CardContent>
            </Card>

            <Card>
                <CardContent class="pt-6">
                    <DocumentUploadFields
                        :key="savedCount"
                        v-model="form.documents"
                        :types="documentTypes"
                        :saved="documents"
                        :errors="form.errors as Record<string, string | undefined>"
                    />
                </CardContent>
            </Card>

            <div class="flex gap-2">
                <Button type="submit" :disabled="form.processing">{{ t('common.save') }}</Button>
                <Button as-child variant="outline">
                    <Link :href="route(returnTo === 'create' ? 'rental.units.create' : 'rental.units.index')">{{ t('common.cancel') }}</Link>
                </Button>
            </div>
        </form>

        <SavedRecordsList
            v-if="saved"
            resource="rental.units"
            :title="t('saved_list.units')"
            :placeholder="t('saved_list.units_search')"
            :columns="savedColumns"
            :rows="savedRows"
        />
    </AppLayout>
</template>
