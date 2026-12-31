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
    buildings: { id: number; name: string }[];
    tenants: { id: number; name: string; building_id: number }[];
    defaultMonth: string;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.bills'), href: '/rental/bills' },
    { title: t('bills.generate'), href: '#' },
]);

const form = useForm({ building_id: '' as number | string, tenant_id: '' as number | string, month: props.defaultMonth });
const tenants = computed(() => props.tenants.filter((tenant) => String(tenant.building_id) === String(form.building_id)));

watch(
    () => form.building_id,
    () => {
        form.tenant_id = '';
    },
);

const submit = () => form.post(route('rental.bills.store'));
</script>

<template>
    <Head :title="t('bills.generate')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">{{ t('bills.generate') }}</h1>
            <p class="max-w-2xl text-sm text-muted-foreground">{{ t('bills.generate_hint') }}</p>

            <Card class="max-w-2xl">
                <CardContent class="pt-6">
                    <form class="grid gap-4 md:grid-cols-2" @submit.prevent="submit">
                        <FormField :label="t('units.building')" for="building_id" :error="form.errors.building_id">
                            <FormSelect id="building_id" v-model="form.building_id" :placeholder="t('common.select')">
                                <option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('leases.tenant')" for="tenant_id" :error="form.errors.tenant_id">
                            <FormSelect id="tenant_id" v-model="form.tenant_id" :placeholder="t('common.select')" :disabled="!form.building_id">
                                <option v-for="tenant in tenants" :key="tenant.id" :value="tenant.id">{{ tenant.name }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('bills.month')" for="month" :error="form.errors.month">
                            <Input id="month" type="month" v-model="form.month" required />
                        </FormField>
                        <div class="flex gap-2 md:col-span-2">
                            <Button type="submit" :disabled="form.processing || !form.building_id || !form.tenant_id">{{ t('bills.generate_bill') }}</Button>
                            <Button as-child variant="outline"><Link :href="route('rental.bills.index')">{{ t('common.cancel') }}</Link></Button>
                        </div>
                    </form>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
