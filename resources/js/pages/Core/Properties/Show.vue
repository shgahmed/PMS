<script setup lang="ts">
import AttachedDocuments from '@/components/AttachedDocuments.vue';
import { usePermission } from '@/composables/usePermission';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    property: Record<string, any>;
    canManage: boolean;
    documentTypes?: { code: string; label: string }[];
    canUploadDocuments?: boolean;
}>();

const { t } = useI18n();
const { can } = usePermission();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('props.title'), href: '/properties' },
    { title: props.property.name, href: '#' },
]);

const remove = () => confirm(t('props.confirm_delete')) && router.delete(route('core.properties.destroy', props.property.id));
</script>

<template>
    <Head :title="property.name" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ property.name }}</h1>
                    <p class="text-sm text-muted-foreground">{{ property.code }} · {{ t(`props.kind.${property.kind}`) }}</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button as-child variant="outline"><Link :href="route('core.properties.index')">{{ t('common.back') }}</Link></Button>
                    <Button v-if="can('core.properties.edit')" as-child variant="outline"><Link :href="route('core.properties.edit', property.id)">{{ t('common.edit') }}</Link></Button>
                    <Button v-if="can('core.properties.delete')" variant="outline" @click="remove">{{ t('common.delete') }}</Button>
                    <Button v-if="property.building?.id && can('core.properties.open_building')" as-child><Link :href="route('rental.buildings.show', property.building.id)">{{ t('props.open_building') }}</Link></Button>
                </div>
            </div>

            <Card>
                <CardContent class="grid gap-4 pt-6 text-sm md:grid-cols-3">
                    <div><div class="text-xs text-muted-foreground">{{ t('props.address') }}</div>{{ property.address || '—' }}</div>
                    <div><div class="text-xs text-muted-foreground">{{ t('props.area_label') }}</div>{{ property.area || '—' }}</div>
                    <div><div class="text-xs text-muted-foreground">{{ t('props.investment') }}</div>{{ property.total_investment_cost?.toLocaleString?.() ?? property.total_investment_cost }}</div>
                    <div><div class="text-xs text-muted-foreground">{{ t('props.ownership') }}</div>{{ t(`enums.ownership.${property.ownership_type}`, property.ownership_type) }}</div>
                    <div><div class="text-xs text-muted-foreground">{{ t('props.lifecycle') }}</div>{{ t(`enums.lifecycle.${property.lifecycle_status}`, property.lifecycle_status) }}</div>
                    <div v-if="property.notes" class="md:col-span-3"><div class="text-xs text-muted-foreground">{{ t('vault.notes') }}</div>{{ property.notes }}</div>
                </CardContent>
            </Card>

            <Card v-if="property.kind === 'land' && property.land">
                <CardContent class="grid gap-4 pt-6 text-sm md:grid-cols-3">
                    <div><div class="text-xs text-muted-foreground">{{ t('props.land_area') }}</div>{{ property.land.land_area ?? '—' }} {{ property.land.land_unit }}</div>
                    <div><div class="text-xs text-muted-foreground">{{ t('props.plot_no') }}</div>{{ property.land.plot_no || '—' }}</div>
                    <div><div class="text-xs text-muted-foreground">{{ t('props.dag_no') }}</div>{{ property.land.dag_no || '—' }}</div>
                    <div><div class="text-xs text-muted-foreground">{{ t('props.khatian_no') }}</div>{{ property.land.khatian_no || '—' }}</div>
                    <div><div class="text-xs text-muted-foreground">{{ t('props.mouza') }}</div>{{ property.land.mouza || '—' }}</div>
                    <div><div class="text-xs text-muted-foreground">{{ t('props.mutation_no') }}</div>{{ property.land.mutation_no || '—' }}</div>
                    <div><div class="text-xs text-muted-foreground">{{ t('props.mutation_on') }}</div>{{ property.land.mutation_on || '—' }}</div>
                    <div><div class="text-xs text-muted-foreground">{{ t('props.holding_no') }}</div>{{ property.land.holding_no || '—' }}</div>
                </CardContent>
            </Card>

            <AttachedDocuments
                owner="property"
                :owner-id="property.id"
                :documents="property.documents"
                :document-types="documentTypes"
                :can-upload="canUploadDocuments"
            />

            <Card v-if="property.kind === 'vehicle' && property.vehicle">
                <CardContent class="grid gap-4 pt-6 text-sm md:grid-cols-3">
                    <div><div class="text-xs text-muted-foreground">{{ t('props.reg_no') }}</div>{{ property.vehicle.reg_no || '—' }}</div>
                    <div><div class="text-xs text-muted-foreground">{{ t('props.make') }}</div>{{ property.vehicle.make || '—' }}</div>
                    <div><div class="text-xs text-muted-foreground">{{ t('props.model') }}</div>{{ property.vehicle.model || '—' }}</div>
                    <div><div class="text-xs text-muted-foreground">{{ t('props.year') }}</div>{{ property.vehicle.year || '—' }}</div>
                    <div><div class="text-xs text-muted-foreground">{{ t('props.vin') }}</div>{{ property.vehicle.vin || '—' }}</div>
                    <div><div class="text-xs text-muted-foreground">{{ t('props.color') }}</div>{{ property.vehicle.color || '—' }}</div>
                    <div><div class="text-xs text-muted-foreground">{{ t('props.fuel') }}</div>{{ property.vehicle.fuel_type ? t(`props.fuels.${property.vehicle.fuel_type}`, property.vehicle.fuel_type) : '—' }}</div>
                    <div><div class="text-xs text-muted-foreground">{{ t('props.fitness') }}</div>{{ property.vehicle.fitness_expires_on || '—' }}</div>
                    <div><div class="text-xs text-muted-foreground">{{ t('props.tax_token') }}</div>{{ property.vehicle.tax_token_expires_on || '—' }}</div>
                    <div><div class="text-xs text-muted-foreground">{{ t('props.insurance') }}</div>{{ property.vehicle.insurance_expires_on || '—' }}</div>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
