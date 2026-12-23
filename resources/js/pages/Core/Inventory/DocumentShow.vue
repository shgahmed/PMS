<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    doc: {
        id: number;
        doc_no: string;
        type: string;
        date: string;
        store: string | null;
        to_store: string | null;
        vendor: string | null;
        building: string | null;
        reference: string | null;
        purpose: string | null;
        notes: string | null;
        total: number;
        by: string | null;
        created_at: string | null;
        lines: { id: number; item_id: number; item: string | null; code: string | null; unit: string | null; qty: number; unit_cost: number; value: number }[];
    };
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.inventory'), href: '/inventory' },
    { title: t('inventory.documents'), href: '/inventory/documents' },
    { title: props.doc.doc_no, href: '#' },
]);

const print = () => window.print();
const money = (v: number) => v.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 4 });
const num = (v: number) => v.toLocaleString(undefined, { maximumFractionDigits: 3 });
const details = computed(
    () =>
        [
            [t('inventory.date'), props.doc.date],
            [t('inventory.store'), props.doc.store],
            [t('inventory.to_store'), props.doc.to_store],
            [t('inventory.vendor'), props.doc.vendor],
            [t('inventory.used_in'), props.doc.building],
            [t('inventory.reference'), props.doc.reference],
            [t('inventory.purpose'), props.doc.purpose],
            [t('inventory.entered_by'), props.doc.by ? `${props.doc.by} · ${props.doc.created_at}` : null],
            [t('common.notes'), props.doc.notes],
        ].filter(([, v]) => v) as [string, string][],
);
</script>

<template>
    <Head :title="doc.doc_no" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h1 class="text-2xl font-semibold">{{ doc.doc_no }} <span class="text-base font-normal text-muted-foreground">{{ t(`enums.stock_doc.${doc.type}`) }}</span></h1>
                <div class="flex gap-2">
                    <Button v-if="can('core.inventory.print')" variant="outline" @click="print">{{ t('common.print') }}</Button>
                    <Button as-child variant="outline"><Link :href="route('core.inventory.documents.index')">{{ t('common.back') }}</Link></Button>
                </div>
            </div>

            <Card>
                <CardContent class="grid gap-3 pt-6 md:grid-cols-3">
                    <div v-for="[label, value] in details" :key="label">
                        <div class="text-xs text-muted-foreground">{{ label }}</div>
                        <div>{{ value }}</div>
                    </div>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle>{{ t('inventory.lines') }}</CardTitle></CardHeader>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('inventory.item') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('inventory.qty') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('inventory.unit_cost') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('inventory.value') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="l in doc.lines" :key="l.id" class="border-b last:border-0">
                                <td class="px-4 py-2">
                                    <Link :href="route('core.inventory.items.card', l.item_id)" class="font-medium hover:underline">{{ l.item }}</Link>
                                    <span v-if="l.code" class="ml-2 text-xs text-muted-foreground">{{ l.code }}</span>
                                </td>
                                <td class="px-4 py-2 text-right" :class="doc.type === 'adjustment' ? (l.qty < 0 ? 'text-red-600' : 'text-green-700') : ''">
                                    {{ doc.type === 'adjustment' && l.qty > 0 ? '+' : '' }}{{ num(l.qty) }} {{ l.unit }}
                                </td>
                                <td class="px-4 py-2 text-right">{{ money(l.unit_cost) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(l.value) }}</td>
                            </tr>
                        </tbody>
                        <tfoot>
                            <tr class="border-t font-semibold">
                                <td class="px-4 py-2" colspan="3">{{ t('inventory.total') }}</td>
                                <td class="px-4 py-2 text-right">{{ money(doc.total) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
