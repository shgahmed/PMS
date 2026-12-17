<script setup lang="ts">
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

const props = defineProps<{
    meter: Record<string, any> | null;
    buildings: { id: number; name: string }[];
    units: { id: number; building_id: number; unit_no: string }[];
    types: string[];
}>();

const { t } = useI18n();
const editing = computed(() => props.meter !== null);
const frozen = computed(() => !!props.meter?.has_readings);
const title = computed(() => (editing.value ? t('common.edit') : t('meters.add')));
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.meters'), href: '/rental/meters' },
    { title: t('meters.setup'), href: '/rental/meters/setup' },
    { title: title.value, href: '#' },
]);

const m = props.meter;
const form = useForm({
    building_id: (m?.building_id ?? (props.buildings.length === 1 ? props.buildings[0].id : '')) as number | string,
    unit_id: (m?.unit_id ?? '') as number | string,
    type: m?.type ?? 'electricity',
    name: m?.name ?? '',
    meter_no: m?.meter_no ?? '',
    role: m ? (m.is_main ? 'main' : m.unit_id ? 'unit' : 'common') : 'unit',
    multiplier: m?.multiplier ?? 1,
    digits: m?.digits ?? 6,
    initial_reading: m?.initial_reading ?? 0,
    installed_on: m?.installed_on ?? '',
    is_active: m?.is_active ?? true,
    notes: m?.notes ?? '',
});

const unitsHere = computed(() => props.units.filter((u) => u.building_id === Number(form.building_id)));
watch(() => form.building_id, () => !editing.value && (form.unit_id = ''));

const submit = () => {
    const data = form.transform((d) => {
        const { role, ...rest } = d;
        return { ...rest, unit_id: role === 'unit' ? rest.unit_id || null : null, is_main: role === 'main', is_billable: role === 'unit' };
    });
    editing.value ? data.put(route('rental.meters.setup.update', props.meter!.id)) : data.post(route('rental.meters.setup.store'));
};
</script>

<template>
    <Head :title="title" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <form class="flex flex-col gap-4 p-4" @submit.prevent="submit">
            <h1 class="text-2xl font-semibold">{{ title }}</h1>
            <p v-if="frozen" class="rounded-md bg-amber-100 px-3 py-2 text-sm text-amber-900">{{ t('meters.frozen') }}</p>

            <Card>
                <CardContent class="grid gap-4 pt-6 md:grid-cols-2">
                    <FormField :label="t('units.building')" for="building_id" :error="form.errors.building_id">
                        <FormSelect id="building_id" v-model="form.building_id" :placeholder="t('common.select')" :disabled="frozen">
                            <option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('meters.type')" for="type" :error="form.errors.type">
                        <FormSelect id="type" v-model="form.type" :disabled="frozen">
                            <option v-for="x in types" :key="x" :value="x">{{ t(`enums.meter_type.${x}`) }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('meters.meter_no')" for="meter_no" :error="form.errors.meter_no"><Input id="meter_no" v-model="form.meter_no" required /></FormField>
                    <FormField :label="t('meters.name')" for="name" :error="form.errors.name"><Input id="name" v-model="form.name" /></FormField>

                    <FormField :label="t('meters.feeds')" for="role" :error="form.errors.is_main" class="md:col-span-2">
                        <FormSelect id="role" v-model="form.role">
                            <option value="unit">{{ t('meters.role_unit') }}</option>
                            <option value="common">{{ t('meters.role_common') }}</option>
                            <option value="main">{{ t('meters.role_main') }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField v-if="form.role === 'unit'" :label="t('meters.flat')" for="unit_id" :error="form.errors.unit_id">
                        <FormSelect id="unit_id" v-model="form.unit_id" :placeholder="t('common.select')">
                            <option v-for="u in unitsHere" :key="u.id" :value="u.id">{{ u.unit_no }}</option>
                        </FormSelect>
                    </FormField>

                    <FormField :label="t('meters.initial_reading')" for="initial_reading" :error="form.errors.initial_reading"><Input id="initial_reading" type="number" step="any" min="0" v-model="form.initial_reading" :disabled="frozen" required /></FormField>
                    <FormField :label="t('meters.digits')" for="digits" :error="form.errors.digits"><Input id="digits" type="number" min="3" max="10" v-model="form.digits" :disabled="frozen" required /></FormField>
                    <FormField :label="t('meters.multiplier')" for="multiplier" :error="form.errors.multiplier"><Input id="multiplier" type="number" step="any" min="0" v-model="form.multiplier" :disabled="frozen" required /></FormField>
                    <FormField :label="t('meters.installed_on')" for="installed_on" :error="form.errors.installed_on"><Input id="installed_on" type="date" v-model="form.installed_on" /></FormField>
                    <FormField :label="t('common.notes')" for="notes" :error="form.errors.notes" class="md:col-span-2"><Input id="notes" v-model="form.notes" /></FormField>
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="form.is_active" /> {{ t('common.active') }}</label>
                </CardContent>
            </Card>

            <div class="flex gap-2">
                <Button type="submit" :disabled="form.processing">{{ t('common.save') }}</Button>
                <Button as-child variant="outline"><Link :href="route('rental.meters.setup.index')">{{ t('common.cancel') }}</Link></Button>
            </div>
        </form>
    </AppLayout>
</template>
