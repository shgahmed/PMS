<script setup lang="ts">
import AttachedDocuments from '@/components/AttachedDocuments.vue';
import { usePermission } from '@/composables/usePermission';
import WhatsAppButton from '@/components/WhatsAppButton.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    tenant: {
        id: number;
        name: string;
        category: string;
        business_name: string | null;
        phone: string;
        alt_phone: string | null;
        whatsapp: string | null;
        email: string | null;
        nid: string | null;
        type: string;
        police_verification_status: string;
        blacklisted: boolean;
        sms_opt_out: boolean;
        notes: string | null;
        wa: string | null;
    };
    leases: {
        id: number;
        lease_no: string;
        status: string;
        building: string | null;
        unit_no: string | null;
        start_date: string;
        end_date: string;
        rent: number;
    }[];
    stats: { open_bills: number; due: number; open_complaints: number; pending_docs: number };
    canManage: boolean;
    documents?: { id: number; document_type: string; original_name: string; url: string }[];
    documentTypes?: { code: string; label: string }[];
    canUploadDocuments?: boolean;
}>();

const { t } = useI18n();
const { can } = usePermission();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.tenants'), href: '/rental/tenants' },
    { title: props.tenant.name, href: '#' },
]);
const money = (v: number) => v.toLocaleString(undefined, { minimumFractionDigits: 2 });
</script>

<template>
    <Head :title="tenant.name" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">
                        {{ tenant.name }}
                        <span v-if="tenant.blacklisted" class="ml-2 rounded bg-red-100 px-2 py-0.5 text-sm font-normal text-red-800">{{ t('tenants.blacklisted') }}</span>
                    </h1>
                    <p class="text-sm text-muted-foreground">
                        {{ t(`enums.building_type.${tenant.category}`) }} · {{ t(`enums.tenant_type.${tenant.type}`) }}
                        <template v-if="tenant.business_name"> · {{ tenant.business_name }}</template>
                    </p>
                    <p class="text-sm">{{ tenant.phone }}<template v-if="tenant.email"> · {{ tenant.email }}</template></p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <WhatsAppButton v-if="can('rental.tenants.whatsapp')" :href="tenant.wa" />
                    <Button v-if="can('rental.tenants.kyc_documents')" as-child variant="outline"><Link :href="route('rental.tenants.documents.index', tenant.id)">{{ t('docs.button') }}</Link></Button>
                    <Button v-if="can('rental.tenants.due')" as-child><Link :href="route('rental.tenants.ledger', tenant.id)">{{ t('due.statement') }}</Link></Button>
                    <Button v-if="can('rental.tenants.edit')" as-child variant="outline"><Link :href="route('rental.tenants.edit', tenant.id)">{{ t('common.edit') }}</Link></Button>
                    <Button as-child variant="outline"><Link :href="route('rental.tenants.index')">{{ t('common.back') }}</Link></Button>
                </div>
            </div>

            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">{{ t('tenants.hub_due') }}</div><div class="text-xl font-semibold">৳ {{ money(stats.due) }}</div></CardContent></Card>
                <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">{{ t('tenants.hub_bills') }}</div><div class="text-xl font-semibold">{{ stats.open_bills }}</div></CardContent></Card>
                <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">{{ t('tenants.hub_complaints') }}</div><div class="text-xl font-semibold">{{ stats.open_complaints }}</div></CardContent></Card>
                <Card><CardContent class="pt-6"><div class="text-xs text-muted-foreground">{{ t('tenants.hub_docs') }}</div><div class="text-xl font-semibold">{{ stats.pending_docs }}</div></CardContent></Card>
            </div>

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
                            <div class="font-medium">{{ l.lease_no }} · {{ l.building }} / {{ l.unit_no }}</div>
                            <div class="text-xs text-muted-foreground">{{ l.start_date }} → {{ l.end_date }} · {{ t(`enums.lease_status.${l.status}`) }}</div>
                        </div>
                        <b>৳ {{ money(l.rent) }}</b>
                    </Link>
                    <p v-if="leases.length === 0" class="px-4 py-6 text-center text-sm text-muted-foreground">{{ t('common.no_data') }}</p>
                </CardContent>
            </Card>

            <AttachedDocuments
                owner="tenant"
                :owner-id="tenant.id"
                :documents="documents"
                :document-types="documentTypes"
                :can-upload="canUploadDocuments"
            />

            <div class="flex flex-wrap gap-2">
                <Button v-if="can('rental.tenants.due')" as-child variant="outline" size="sm"><Link :href="route('rental.tenants.ledger', tenant.id)">{{ t('due.statement') }}</Link></Button>
                <Button v-if="can('rental.tenants.complaints')" as-child variant="outline" size="sm"><Link :href="route('rental.complaints.index', { tenant_id: tenant.id })">{{ t('nav.rental.complaints') }}</Link></Button>
            </div>
        </div>
    </AppLayout>
</template>
