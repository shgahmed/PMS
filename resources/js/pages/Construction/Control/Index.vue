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
        equipment: number; vo_pending: number; rfi_open: number; risks_open: number; funding_gap: number;
    }[];
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('ctl.title'), href: '/construction/control' },
]);
const money = (v: number) => Number(v).toLocaleString(undefined, { maximumFractionDigits: 0 });
</script>

<template>
    <Head :title="t('ctl.title')" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div>
                <h1 class="text-2xl font-semibold">{{ t('ctl.title') }}</h1>
                <p class="text-sm text-muted-foreground">{{ t('ctl.hint') }}</p>
            </div>
            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left"><tr>
                            <th class="px-4 py-2">{{ t('cons.project') }}</th>
                            <th class="px-4 py-2 text-right">{{ t('ctl.equipment') }}</th>
                            <th class="px-4 py-2 text-right">{{ t('ctl.vo_pending') }}</th>
                            <th class="px-4 py-2 text-right">{{ t('ctl.rfi_open') }}</th>
                            <th class="px-4 py-2 text-right">{{ t('ctl.risks_open') }}</th>
                            <th class="px-4 py-2 text-right">{{ t('ctl.funding_gap') }}</th>
                            <th class="px-4 py-2"></th>
                        </tr></thead>
                        <tbody>
                            <tr v-for="p in projects" :key="p.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2"><div class="font-medium">{{ p.name }}</div><div class="text-xs text-muted-foreground">{{ p.code }}</div></td>
                                <td class="px-4 py-2 text-right">{{ p.equipment }}</td>
                                <td class="px-4 py-2 text-right" :class="p.vo_pending ? 'text-amber-600' : ''">{{ p.vo_pending }}</td>
                                <td class="px-4 py-2 text-right" :class="p.rfi_open ? 'text-amber-600' : ''">{{ p.rfi_open }}</td>
                                <td class="px-4 py-2 text-right">{{ p.risks_open }}</td>
                                <td class="px-4 py-2 text-right" :class="p.funding_gap ? 'text-red-600' : ''">{{ money(p.funding_gap) }}</td>
                                <td class="px-4 py-2 text-right"><Button as-child size="sm"><Link :href="route('construction.projects.control', p.id)">{{ t('ctl.open') }}</Link></Button></td>
                            </tr>
                            <tr v-if="projects.length === 0"><td colspan="7" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
