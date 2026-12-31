<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import DocumentQuickActions, { type QuickDocument } from '@/components/DocumentQuickActions.vue';
import ImportExportButtons from '@/components/ImportExportButtons.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

interface Row {
    id: number;
    code: string;
    name: string;
    area: string | null;
    type: string;
    floors_count: number | null;
    lifecycle_status: string;
    is_active: boolean;
    units_total: number;
    units_occupied: number;
    units_vacant: number;
    documents: QuickDocument[];
    documents_zip_url: string | null;
}

defineProps<{ buildings: Row[]; canManage: boolean; canImport?: boolean; canExport?: boolean }>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.buildings'), href: '/rental/buildings' },
]);
</script>

<template>
    <Head :title="t('nav.rental.buildings')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex items-center justify-between">
                <h1 class="text-2xl font-semibold">{{ t('nav.rental.buildings') }}</h1>
                <div class="flex flex-wrap gap-2">
                    <ImportExportButtons type="buildings" :can-import="canImport" :can-export="canExport" />
                    <Button v-if="can('rental.buildings.add')" as-child>
                        <Link :href="route('rental.buildings.create')">{{ t('buildings.add') }}</Link>
                    </Button>
                </div>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('buildings.code') }}</th>
                                <th class="px-4 py-2">{{ t('common.name') }}</th>
                                <th class="px-4 py-2">{{ t('buildings.area') }}</th>
                                <th class="px-4 py-2">{{ t('buildings.type') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('buildings.units') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('buildings.occupied') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('buildings.vacant') }}</th>
                                <th class="px-4 py-2">{{ t('props.documents') }}</th>
                                <th class="px-4 py-2">{{ t('common.status') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="b in buildings" :key="b.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2 font-mono text-xs">{{ b.code }}</td>
                                <td class="px-4 py-2 font-medium">
                                    <Link :href="route('rental.buildings.show', b.id)" class="hover:underline">{{ b.name }}</Link>
                                </td>
                                <td class="px-4 py-2">{{ b.area }}</td>
                                <td class="px-4 py-2">{{ t(`enums.building_type.${b.type}`) }}</td>
                                <td class="px-4 py-2 text-right">{{ b.units_total }}</td>
                                <td class="px-4 py-2 text-right">{{ b.units_occupied }}</td>
                                <td class="px-4 py-2 text-right">{{ b.units_vacant }}</td>
                                <td class="px-4 py-2">
                                    <DocumentQuickActions
                                        :title="b.name"
                                        :documents="b.documents"
                                        :zip-url="b.documents_zip_url"
                                        :can-download="can('rental.buildings.document_download')"
                                    />
                                </td>
                                <td class="px-4 py-2">{{ t(`enums.lifecycle.${b.lifecycle_status}`) }}</td>
                            </tr>
                            <tr v-if="buildings.length === 0">
                                <td colspan="9" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
