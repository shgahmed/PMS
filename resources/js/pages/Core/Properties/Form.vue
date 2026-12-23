<script setup lang="ts">
import DocumentUploadFields from '@/components/DocumentUploadFields.vue';
import ImportExportButtons from '@/components/ImportExportButtons.vue';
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
    property: Record<string, any> | null;
    kind: string;
    options: {
        kinds: { code: string; label: string }[] | string[];
        ownership: string[];
        lifecycle: string[];
        land_units: string[];
        fuels: string[];
        document_types?: { code: string; label: string }[];
    };
    documents?: { id: number; document_type: string; original_name: string; url: string }[];
    transfer?: Record<string, { import: boolean; export: boolean }>;
}>();

const transferType = computed(() => (['land', 'vehicle', 'machine'].includes(form.kind) ? form.kind as 'land' | 'vehicle' | 'machine' : null));
const canImport = computed(() => (transferType.value ? props.transfer?.[transferType.value]?.import ?? false : false));
const canExport = computed(() => (transferType.value ? props.transfer?.[transferType.value]?.export ?? false : false));

const { t } = useI18n();
const editing = computed(() => props.property !== null);
const kindOptions = computed(() =>
    (props.options.kinds ?? []).map((k) => (typeof k === 'string' ? { code: k, label: t(`props.kind.${k}`, k) } : k)),
);

const land = props.property?.land ?? {};
const vehicle = props.property?.vehicle ?? {};

const form = useForm({
    kind: props.property?.kind ?? props.kind,
    code: props.property?.code ?? '',
    name: props.property?.name ?? '',
    address: props.property?.address ?? '',
    area: props.property?.area ?? '',
    ownership_type: props.property?.ownership_type ?? 'own',
    lifecycle_status: props.property?.lifecycle_status ?? 'operational',
    notes: props.property?.notes ?? '',
    is_active: props.property?.is_active ?? true,
    total_investment_cost: props.property?.total_investment_cost ?? '',
    land_area: land.land_area ?? '',
    land_unit: land.land_unit ?? 'katha',
    plot_no: land.plot_no ?? '',
    dag_no: land.dag_no ?? '',
    khatian_no: land.khatian_no ?? '',
    mouza: land.mouza ?? '',
    mutation_no: land.mutation_no ?? '',
    mutation_on: land.mutation_on ?? '',
    holding_no: land.holding_no ?? '',
    reg_no: vehicle.reg_no ?? '',
    make: vehicle.make ?? '',
    model: vehicle.model ?? '',
    year: vehicle.year ?? '',
    vin: vehicle.vin ?? '',
    color: vehicle.color ?? '',
    fuel_type: vehicle.fuel_type ?? '',
    fitness_expires_on: vehicle.fitness_expires_on ?? '',
    tax_token_expires_on: vehicle.tax_token_expires_on ?? '',
    insurance_expires_on: vehicle.insurance_expires_on ?? '',
    documents: [{ type: '', file: null as File | null }],
});

const kind = computed(() => form.kind);

const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('props.title'), href: '/properties' },
    { title: editing.value ? t('common.edit') : t('props.add'), href: '#' },
]);

const submit = () => {
    const options = { forceFormData: true };
    if (props.property) form.put(route('core.properties.update', props.property.id), options);
    else form.post(route('core.properties.store'), options);
};
</script>

<template>
    <Head :title="editing ? t('common.edit') : t('props.add')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h1 class="text-2xl font-semibold">{{ editing ? t('common.edit') : t(`props.add_${kind}`, t('props.add')) }}</h1>
                <div v-if="!editing && transferType" class="flex flex-wrap gap-2">
                    <ImportExportButtons :type="transferType" :can-import="canImport" :can-export="canExport" />
                </div>
            </div>

            <Card>
                <CardContent class="pt-6">
                    <form class="grid gap-4 md:grid-cols-2" @submit.prevent="submit">
                        <FormField v-if="!editing" :label="t('master.types.property_category')" for="p_kind" :error="form.errors.kind">
                            <FormSelect id="p_kind" v-model="form.kind" required>
                                <option v-for="k in kindOptions" :key="k.code" :value="k.code">{{ k.label }}</option>
                            </FormSelect>
                        </FormField>
                        <input v-else type="hidden" v-model="form.kind" />
                        <FormField :label="t('props.code')" for="p_code" :error="form.errors.code"><Input id="p_code" v-model="form.code" maxlength="20" required /></FormField>
                        <FormField :label="t('props.name')" for="p_name" :error="form.errors.name"><Input id="p_name" v-model="form.name" maxlength="150" required /></FormField>
                        <FormField :label="t('props.address')" for="p_addr" :error="form.errors.address" class="md:col-span-2"><Input id="p_addr" v-model="form.address" /></FormField>
                        <FormField :label="t('props.area_label')" for="p_area" :error="form.errors.area"><Input id="p_area" v-model="form.area" /></FormField>
                        <FormField :label="t('props.investment')" for="p_inv" :error="form.errors.total_investment_cost"><Input id="p_inv" type="number" min="0" step="0.01" v-model="form.total_investment_cost" /></FormField>
                        <FormField :label="t('props.ownership')" for="p_own" :error="form.errors.ownership_type">
                            <FormSelect id="p_own" v-model="form.ownership_type" required>
                                <option v-for="o in options.ownership" :key="o" :value="o">{{ t(`enums.ownership.${o}`, o) }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('props.lifecycle')" for="p_life" :error="form.errors.lifecycle_status">
                            <FormSelect id="p_life" v-model="form.lifecycle_status" required>
                                <option v-for="l in options.lifecycle" :key="l" :value="l">{{ t(`enums.lifecycle.${l}`, l) }}</option>
                            </FormSelect>
                        </FormField>

                        <template v-if="kind === 'land'">
                            <div class="md:col-span-2 border-t pt-2 text-sm font-medium">{{ t('props.land_details') }}</div>
                            <FormField :label="t('props.land_area')" for="l_area" :error="form.errors.land_area"><Input id="l_area" type="number" min="0" step="0.0001" v-model="form.land_area" /></FormField>
                            <FormField :label="t('props.land_unit')" for="l_unit" :error="form.errors.land_unit">
                                <FormSelect id="l_unit" v-model="form.land_unit">
                                    <option v-for="u in options.land_units" :key="u" :value="u">{{ t(`props.land_units.${u}`, u) }}</option>
                                </FormSelect>
                            </FormField>
                            <FormField :label="t('props.plot_no')" for="l_plot" :error="form.errors.plot_no"><Input id="l_plot" v-model="form.plot_no" /></FormField>
                            <FormField :label="t('props.dag_no')" for="l_dag" :error="form.errors.dag_no"><Input id="l_dag" v-model="form.dag_no" /></FormField>
                            <FormField :label="t('props.khatian_no')" for="l_kha" :error="form.errors.khatian_no"><Input id="l_kha" v-model="form.khatian_no" /></FormField>
                            <FormField :label="t('props.mouza')" for="l_mouza" :error="form.errors.mouza"><Input id="l_mouza" v-model="form.mouza" /></FormField>
                            <FormField :label="t('props.mutation_no')" for="l_mut" :error="form.errors.mutation_no"><Input id="l_mut" v-model="form.mutation_no" /></FormField>
                            <FormField :label="t('props.mutation_on')" for="l_mut_on" :error="form.errors.mutation_on"><Input id="l_mut_on" type="date" v-model="form.mutation_on" /></FormField>
                            <FormField :label="t('props.holding_no')" for="l_hold" :error="form.errors.holding_no"><Input id="l_hold" v-model="form.holding_no" /></FormField>
                        </template>

                        <template v-if="kind === 'vehicle'">
                            <div class="md:col-span-2 border-t pt-2 text-sm font-medium">{{ t('props.vehicle_details') }}</div>
                            <FormField :label="t('props.reg_no')" for="v_reg" :error="form.errors.reg_no"><Input id="v_reg" v-model="form.reg_no" /></FormField>
                            <FormField :label="t('props.make')" for="v_make" :error="form.errors.make"><Input id="v_make" v-model="form.make" /></FormField>
                            <FormField :label="t('props.model')" for="v_model" :error="form.errors.model"><Input id="v_model" v-model="form.model" /></FormField>
                            <FormField :label="t('props.year')" for="v_year" :error="form.errors.year"><Input id="v_year" type="number" min="1950" max="2100" v-model="form.year" /></FormField>
                            <FormField :label="t('props.vin')" for="v_vin" :error="form.errors.vin"><Input id="v_vin" v-model="form.vin" /></FormField>
                            <FormField :label="t('props.color')" for="v_color" :error="form.errors.color"><Input id="v_color" v-model="form.color" /></FormField>
                            <FormField :label="t('props.fuel')" for="v_fuel" :error="form.errors.fuel_type">
                                <FormSelect id="v_fuel" v-model="form.fuel_type" :placeholder="t('common.select')">
                                    <option v-for="f in options.fuels" :key="f" :value="f">{{ t(`props.fuels.${f}`, f) }}</option>
                                </FormSelect>
                            </FormField>
                            <FormField :label="t('props.fitness')" for="v_fit" :error="form.errors.fitness_expires_on"><Input id="v_fit" type="date" v-model="form.fitness_expires_on" /></FormField>
                            <FormField :label="t('props.tax_token')" for="v_tax" :error="form.errors.tax_token_expires_on"><Input id="v_tax" type="date" v-model="form.tax_token_expires_on" /></FormField>
                            <FormField :label="t('props.insurance')" for="v_ins" :error="form.errors.insurance_expires_on"><Input id="v_ins" type="date" v-model="form.insurance_expires_on" /></FormField>
                        </template>

                        <div class="md:col-span-2 border-t pt-3">
                            <DocumentUploadFields
                                v-model="form.documents"
                                :types="options.document_types"
                                :saved="documents"
                                :errors="form.errors as Record<string, string | undefined>"
                            />
                        </div>

                        <FormField :label="t('vault.notes')" for="p_notes" :error="form.errors.notes" class="md:col-span-2"><Input id="p_notes" v-model="form.notes" /></FormField>
                        <label class="flex items-center gap-2 text-sm md:col-span-2"><input type="checkbox" v-model="form.is_active" /> {{ t('common.active') }}</label>

                        <div class="flex gap-2 md:col-span-2">
                            <Button type="submit" :disabled="form.processing">{{ t('common.save') }}</Button>
                            <Button as-child variant="outline"><Link :href="editing ? route('core.properties.show', property!.id) : route('core.properties.index')">{{ t('common.cancel') }}</Link></Button>
                        </div>
                    </form>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
