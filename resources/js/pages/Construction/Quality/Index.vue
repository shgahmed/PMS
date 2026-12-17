<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

defineProps<{
    projects: {
        id: number; code: string; name: string; status: string;
        inspections_open: number; tests_due: number; ncr_open: number; snags_open: number; snag_percent: number;
    }[];
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('qc.title'), href: '/construction/quality' },
]);
</script>

<template>
    <Head :title="t('qc.title')" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div>
                <h1 class="text-2xl font-semibold">{{ t('qc.title') }}</h1>
                <p class="text-sm text-muted-foreground">{{ t('qc.hint') }}</p>
            </div>
            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left"><tr>
                            <th class="px-4 py-2">{{ t('cons.project') }}</th>
                            <th class="px-4 py-2 text-right">{{ t('qc.open_inspections') }}</th>
                            <th class="px-4 py-2 text-right">{{ t('qc.tests_due') }}</th>
                            <th class="px-4 py-2 text-right">{{ t('qc.open_ncr') }}</th>
                            <th class="px-4 py-2 text-right">{{ t('qc.open_snags') }}</th>
                            <th class="px-4 py-2 text-right">{{ t('qc.snag_percent') }}</th>
                            <th class="px-4 py-2"></th>
                        </tr></thead>
                        <tbody>
                            <tr v-for="p in projects" :key="p.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2"><div class="font-medium">{{ p.name }}</div><div class="text-xs text-muted-foreground">{{ p.code }}</div></td>
                                <td class="px-4 py-2 text-right" :class="p.inspections_open ? 'text-amber-600' : ''">{{ p.inspections_open }}</td>
                                <td class="px-4 py-2 text-right" :class="p.tests_due ? 'text-amber-600' : ''">{{ p.tests_due }}</td>
                                <td class="px-4 py-2 text-right" :class="p.ncr_open ? 'font-medium text-red-600' : ''">{{ p.ncr_open }}</td>
                                <td class="px-4 py-2 text-right">{{ p.snags_open }}</td>
                                <td class="px-4 py-2 text-right">{{ p.snag_percent }}%</td>
                                <td class="px-4 py-2 text-right"><Button as-child size="sm"><Link :href="route('construction.projects.quality', p.id)">{{ t('qc.open') }}</Link></Button></td>
                            </tr>
                            <tr v-if="projects.length === 0"><td colspan="7" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
