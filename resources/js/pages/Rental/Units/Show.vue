<script setup lang="ts">
import AttachedDocuments from '@/components/AttachedDocuments.vue';
import { usePermission } from '@/composables/usePermission';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    unit: {
        id: number;
        unit_no: string;
        building_id: number;
        building: string | null;
        building_code: string | null;
        floor: string | null;
        category: string;
        type: string;
        type_label?: string;
        business_use: string | null;
        size_sqft: string | number | null;
        bedrooms: number | null;
        bathrooms: number | null;
        base_rent: number;
        service_charge: number;
        furnishing: string;
        status: string;
        notes: string | null;
    };
    leases: {
        id: number;
        lease_no: string;
        status: string;
        tenant: string | null;
        phone: string | null;
        start_date: string;
        end_date: string;
        rent: number;
    }[];
    canManage: boolean;
    documents?: { id: number; document_type: string; original_name: string; url: string }[];
    documentTypes?: { code: string; label: string }[];
    canUploadDocuments?: boolean;
}>();

const { t } = useI18n();
const { can } = usePermission();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.units'), href: '/rental/units' },
    { title: props.unit.unit_no, href: '#' },
]);
const money = (v: number) => v.toLocaleString(undefined, { minimumFractionDigits: 2 });
</script>

<template>
    <Head :title="`${unit.building} · ${unit.unit_no}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ unit.unit_no }} <span class="text-base font-normal text-muted-foreground">· {{ unit.building }}</span></h1>
                    <p class="text-sm text-muted-foreground">
                        {{ unit.floor ?? '—' }} · {{ t(`enums.building_type.${unit.category}`) }} · {{ unit.type_label || t(`enums.unit_type.${unit.type}`) }} · {{ t(`enums.unit_status.${unit.status}`) }}
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button v-if="can('rental.units.building')" as-child variant="outline"><Link :href="route('rental.buildings.show', unit.building_id)">{{ t('nav.rental.buildings') }}</Link></Button>
                    <Button v-if="can('rental.units.edit')" as-child variant="outline"><Link :href="route('rental.units.edit', unit.id)">{{ t('common.edit') }}</Link></Button>
                    <Button as-child variant="outline"><Link :href="route('rental.units.index')">{{ t('common.back') }}</Link></Button>
                </div>
            </div>

            <Card>
                <CardContent class="grid gap-2 pt-6 text-sm sm:grid-cols-2">
                    <div class="flex justify-between border-b py-1"><span class="text-muted-foreground">{{ t('units.base_rent') }}</span><b>৳ {{ money(unit.base_rent) }}</b></div>
                    <div class="flex justify-between border-b py-1"><span class="text-muted-foreground">{{ t('units.service_charge') }}</span><b>৳ {{ money(unit.service_charge) }}</b></div>
                    <div class="flex justify-between border-b py-1"><span class="text-muted-foreground">{{ t('units.size') }}</span><span>{{ unit.size_sqft ?? '—' }}</span></div>
                    <div class="flex justify-between border-b py-1"><span class="text-muted-foreground">{{ t('units.furnishing') }}</span><span>{{ t(`enums.furnishing.${unit.furnishing}`) }}</span></div>
                    <div v-if="unit.bedrooms != null" class="flex justify-between border-b py-1"><span class="text-muted-foreground">{{ t('units.bedrooms') }}</span><span>{{ unit.bedrooms }}</span></div>
                    <div v-if="unit.business_use" class="flex justify-between border-b py-1 sm:col-span-2"><span class="text-muted-foreground">{{ t('units.business_use') }}</span><span>{{ unit.business_use }}</span></div>
                    <p v-if="unit.notes" class="text-muted-foreground sm:col-span-2">{{ unit.notes }}</p>
                </CardContent>
            </Card>

            <Card>
                <CardHeader class="pb-2"><CardTitle class="text-base">{{ t('nav.rental.leases') }}</CardTitle></CardHeader>
                <CardContent class="p-0">
                    <Link
                        v-for="l in leases"
                        :key="l.id"
                        :href="route('rental.leases.show', l.id)"
                        class="flex items-center justify-between gap-3 border-t px-4 py-3 text-sm hover:bg-muted/40"
                    >
                        <div>
                            <div class="font-medium">{{ l.lease_no }} · {{ l.tenant ?? '—' }}</div>
                            <div class="text-xs text-muted-foreground">{{ l.start_date }} → {{ l.end_date }} · {{ t(`enums.lease_status.${l.status}`) }}</div>
                        </div>
                        <b>৳ {{ money(l.rent) }}</b>
                    </Link>
                    <p v-if="leases.length === 0" class="px-4 py-6 text-center text-sm text-muted-foreground">{{ t('common.no_data') }}</p>
                </CardContent>
            </Card>

            <AttachedDocuments
                owner="unit"
                :owner-id="unit.id"
                :documents="documents"
                :document-types="documentTypes"
                :can-upload="canUploadDocuments"
            />
        </div>
    </AppLayout>
</template>
