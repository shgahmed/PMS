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

const props = defineProps<{ vendor: Record<string, any> | null; types: string[] }>();

const { t } = useI18n();
const editing = computed(() => props.vendor !== null);
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.vendors'), href: '/vendors' },
    { title: editing.value ? t('common.edit') : t('vendors.add'), href: '#' },
]);

const v = props.vendor;
const form = useForm({
    name: v?.name ?? '',
    type: v?.type ?? 'supplier',
    contact_person: v?.contact_person ?? '',
    phone: v?.phone ?? '',
    email: v?.email ?? '',
    address: v?.address ?? '',
    tin: v?.tin ?? '',
    bin: v?.bin ?? '',
    trade_license: v?.trade_license ?? '',
    nid: v?.nid ?? '',
    is_active: v?.is_active ?? true,
    notes: v?.notes ?? '',
});

const submit = () => (editing.value ? form.put(route('core.vendors.update', props.vendor!.id)) : form.post(route('core.vendors.store')));
</script>

<template>
    <Head :title="editing ? t('common.edit') : t('vendors.add')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <form class="flex flex-col gap-4 p-4" @submit.prevent="submit">
            <h1 class="text-2xl font-semibold">{{ editing ? t('common.edit') : t('vendors.add') }}</h1>

            <Card>
                <CardContent class="grid gap-4 pt-6 md:grid-cols-2">
                    <FormField :label="t('common.name')" for="name" :error="form.errors.name"><Input id="name" v-model="form.name" required /></FormField>
                    <FormField :label="t('vendors.type')" for="type" :error="form.errors.type">
                        <FormSelect id="type" v-model="form.type">
                            <option v-for="o in types" :key="o" :value="o">{{ t(`enums.vendor_type.${o}`) }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('vendors.contact_person')" for="contact_person" :error="form.errors.contact_person"><Input id="contact_person" v-model="form.contact_person" /></FormField>
                    <FormField :label="t('common.phone')" for="phone" :error="form.errors.phone"><Input id="phone" v-model="form.phone" /></FormField>
                    <FormField :label="t('common.email')" for="email" :error="form.errors.email"><Input id="email" type="email" v-model="form.email" /></FormField>
                    <FormField :label="t('vendors.address')" for="address" :error="form.errors.address"><Input id="address" v-model="form.address" /></FormField>
                    <FormField label="TIN" for="tin" :error="form.errors.tin"><Input id="tin" v-model="form.tin" /></FormField>
                    <FormField label="BIN" for="bin" :error="form.errors.bin"><Input id="bin" v-model="form.bin" /></FormField>
                    <FormField :label="t('vendors.trade_license')" for="trade_license" :error="form.errors.trade_license"><Input id="trade_license" v-model="form.trade_license" /></FormField>
                    <FormField label="NID" for="nid" :error="form.errors.nid"><Input id="nid" v-model="form.nid" /></FormField>
                    <FormField :label="t('common.notes')" for="notes" :error="form.errors.notes" class="md:col-span-2"><Input id="notes" v-model="form.notes" /></FormField>
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="form.is_active" /> {{ t('common.active') }}</label>
                </CardContent>
            </Card>

            <div class="flex gap-2">
                <Button type="submit" :disabled="form.processing">{{ t('common.save') }}</Button>
                <Button as-child variant="outline"><Link :href="route('core.vendors.index')">{{ t('common.cancel') }}</Link></Button>
            </div>
        </form>
    </AppLayout>
</template>
