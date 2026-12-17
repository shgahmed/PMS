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
    contract: Record<string, any> | null;
    vendors: { id: number; name: string }[];
    buildings: { id: number; name: string }[];
    seesAll: boolean;
    types: string[];
    cycles: string[];
}>();

const { t } = useI18n();
const c = props.contract;
const editing = !!c;
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('contracts.title'), href: '/contracts' },
    { title: editing ? t('contracts.edit') : t('contracts.add'), href: '#' },
]);

const form = useForm({
    vendor_id: (c?.vendor_id ?? '') as number | string,
    building_id: (c?.building_id ?? (props.seesAll || props.buildings.length !== 1 ? '' : props.buildings[0].id)) as number | string,
    type: c?.type ?? 'amc',
    title: c?.title ?? '',
    contract_no: c?.contract_no ?? '',
    start_on: c?.start_on ?? new Date().toISOString().slice(0, 10),
    end_on: c?.end_on ?? '',
    amount: c?.amount ?? ('' as number | string),
    billing_cycle: c?.billing_cycle ?? 'yearly',
    remind_days: c?.remind_days ?? 30,
    notes: c?.notes ?? '',
    file: null as File | null,
    remove_file: false,
});

const submit = () => {
    const opts = { forceFormData: true };
    editing
        ? form.transform((d) => ({ ...d, _method: 'put' })).post(route('core.contracts.update', c!.id), opts)
        : form.post(route('core.contracts.store'), opts);
};
</script>

<template>
    <Head :title="editing ? t('contracts.edit') : t('contracts.add')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">{{ editing ? t('contracts.edit') : t('contracts.add') }}</h1>
            <Card>
                <CardContent class="pt-6">
                    <form class="grid gap-3 md:grid-cols-3" @submit.prevent="submit">
                        <FormField :label="t('contracts.vendor')" for="c_vendor" :error="form.errors.vendor_id">
                            <FormSelect id="c_vendor" v-model="form.vendor_id" :placeholder="t('common.select')" required><option v-for="v in vendors" :key="v.id" :value="v.id">{{ v.name }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('units.building')" for="c_building" :error="form.errors.building_id">
                            <FormSelect id="c_building" v-model="form.building_id" :placeholder="seesAll ? t('inventory.head_office') : t('common.select')" :required="!seesAll">
                                <option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('vendors.type')" for="c_type" :error="form.errors.type">
                            <FormSelect id="c_type" v-model="form.type"><option v-for="x in types" :key="x" :value="x">{{ t(`enums.contract_type.${x}`) }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('contracts.name')" for="c_title" :error="form.errors.title" class="md:col-span-2"><Input id="c_title" v-model="form.title" required /></FormField>
                        <FormField :label="t('contracts.contract_no')" for="c_no" :error="form.errors.contract_no"><Input id="c_no" v-model="form.contract_no" /></FormField>
                        <FormField :label="t('contracts.start_on')" for="c_start" :error="form.errors.start_on"><Input id="c_start" type="date" v-model="form.start_on" required /></FormField>
                        <FormField :label="t('contracts.end_on')" for="c_end" :error="form.errors.end_on"><Input id="c_end" type="date" v-model="form.end_on" /></FormField>
                        <FormField :label="t('contracts.remind_days')" for="c_rem" :error="form.errors.remind_days"><Input id="c_rem" type="number" min="0" max="365" v-model="form.remind_days" required /></FormField>
                        <FormField :label="t('contracts.amount')" for="c_amt" :error="form.errors.amount"><Input id="c_amt" type="number" min="0" step="0.01" v-model="form.amount" /></FormField>
                        <FormField :label="t('contracts.billing_cycle')" for="c_cycle" :error="form.errors.billing_cycle">
                            <FormSelect id="c_cycle" v-model="form.billing_cycle"><option v-for="x in cycles" :key="x" :value="x">{{ t(`enums.billing_cycle.${x}`) }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('contracts.attachment')" for="c_file" :error="form.errors.file">
                            <input id="c_file" type="file" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx" class="block w-full text-sm" @input="form.file = ($event.target as HTMLInputElement).files?.[0] ?? null" />
                            <label v-if="editing && c?.has_file" class="mt-1 flex items-center gap-2 text-xs text-muted-foreground"><input type="checkbox" v-model="form.remove_file" /> {{ t('contracts.remove_file') }}</label>
                        </FormField>
                        <FormField :label="t('common.notes')" for="c_notes" :error="form.errors.notes" class="md:col-span-3"><Input id="c_notes" v-model="form.notes" /></FormField>

                        <div class="flex gap-2 md:col-span-3">
                            <Button type="submit" :disabled="form.processing">{{ t('common.save') }}</Button>
                            <Button as-child variant="ghost"><Link :href="route('core.contracts.index')">{{ t('common.cancel') }}</Link></Button>
                        </div>
                    </form>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
