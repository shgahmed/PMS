<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    bill: Record<string, any> | null;
    vendor_id: number | null;
    vendors: { id: number; name: string }[];
    buildings: { id: number; name: string }[];
    seesAll: boolean;
    today: string;
}>();

const { t } = useI18n();
const page = usePage();
const editing = computed(() => props.bill !== null);
const locked = computed(() => !!props.bill?.locked);
const title = computed(() => (editing.value ? t('payables.edit') : t('payables.add')));
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.payables'), href: '/payables' },
    { title: title.value, href: '#' },
]);

const b = props.bill;
const form = useForm({
    vendor_id: (b?.vendor_id ?? props.vendor_id ?? '') as number | string,
    building_id: (b ? (b.building_id ?? '') : props.seesAll ? '' : (props.buildings[0]?.id ?? '')) as number | string,
    bill_no: b?.bill_no ?? '',
    bill_date: b?.bill_date ?? props.today,
    due_date: b?.due_date ?? '',
    amount: b?.amount ?? '',
    description: b?.description ?? '',
    notes: b?.notes ?? '',
});

const pageErrors = computed(() => Object.entries((page.props.errors ?? {}) as Record<string, string>).filter(([k]) => k === 'status').map(([, m]) => m));
const submit = () => {
    if (editing.value) form.put(route('core.payables.update', props.bill!.id));
    else form.post(route('core.payables.store'));
};
</script>

<template>
    <Head :title="title" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <form class="flex flex-col gap-4 p-4" @submit.prevent="submit">
            <h1 class="text-2xl font-semibold">{{ title }}</h1>
            <p class="text-sm text-muted-foreground">{{ t('payables.form_hint') }}</p>
            <p v-if="locked" class="rounded-md bg-amber-100 px-3 py-2 text-sm text-amber-900">{{ t('payables.locked') }}</p>
            <p v-for="(m, i) in pageErrors" :key="i" class="rounded-md bg-red-100 px-3 py-2 text-sm text-red-800">{{ m }}</p>

            <Card>
                <CardContent class="grid gap-4 pt-6 md:grid-cols-2">
                    <FormField :label="t('expenses.vendor')" for="vendor_id" :error="form.errors.vendor_id">
                        <FormSelect id="vendor_id" v-model="form.vendor_id" :disabled="locked" :placeholder="t('common.select')">
                            <option v-for="v in vendors" :key="v.id" :value="v.id">{{ v.name }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('units.building')" for="building_id" :error="form.errors.building_id">
                        <FormSelect id="building_id" v-model="form.building_id" :disabled="locked" :placeholder="seesAll ? t('expenses.head_office') : t('common.select')">
                            <option v-for="x in buildings" :key="x.id" :value="x.id">{{ x.name }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('payables.bill_no')" for="bill_no" :error="form.errors.bill_no"><Input id="bill_no" v-model="form.bill_no" /></FormField>
                    <FormField :label="t('leases.amount')" for="amount" :error="form.errors.amount"><Input id="amount" type="number" step="0.01" min="0" v-model="form.amount" required /></FormField>
                    <FormField :label="t('leases.date')" for="bill_date" :error="form.errors.bill_date"><Input id="bill_date" type="date" :max="today" v-model="form.bill_date" required /></FormField>
                    <FormField :label="t('payables.due_date')" for="due_date" :error="form.errors.due_date"><Input id="due_date" type="date" :min="form.bill_date" v-model="form.due_date" /></FormField>
                    <FormField :label="t('expenses.description')" for="description" :error="form.errors.description" class="md:col-span-2"><Input id="description" v-model="form.description" /></FormField>
                    <FormField :label="t('common.notes')" for="notes" :error="form.errors.notes" class="md:col-span-2"><Input id="notes" v-model="form.notes" /></FormField>
                </CardContent>
            </Card>

            <div class="flex gap-2">
                <Button type="submit" :disabled="form.processing">{{ t('common.save') }}</Button>
                <Button as-child variant="outline"><Link :href="editing ? route('core.payables.show', bill!.id) : route('core.payables.index')">{{ t('common.cancel') }}</Link></Button>
            </div>
        </form>
    </AppLayout>
</template>
