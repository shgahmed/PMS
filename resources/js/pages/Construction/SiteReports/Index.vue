<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

defineProps<{
    today: string;
    projects: {
        id: number; code: string; name: string; status: string; today_status: string | null; today_id: number | null;
        waiting: number; month: { missing: number; submitted: number; reviewed: number; returned: number };
    }[];
    canFill: boolean;
    canReview: boolean;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('sr.title'), href: '/construction/site-reports' },
]);
</script>

<template>
    <Head :title="t('sr.title')" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div>
                <h1 class="text-2xl font-semibold">{{ t('sr.title') }}</h1>
                <p class="text-sm text-muted-foreground">{{ t('sr.hint') }} · {{ today }}</p>
            </div>
            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left"><tr>
                            <th class="px-4 py-2">{{ t('cons.project') }}</th>
                            <th class="px-4 py-2">{{ t('sr.today') }}</th>
                            <th class="px-4 py-2 text-right">{{ t('sr.waiting') }}</th>
                            <th class="px-4 py-2 text-right">{{ t('sr.missing') }}</th>
                            <th class="px-4 py-2"></th>
                        </tr></thead>
                        <tbody>
                            <tr v-for="p in projects" :key="p.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2"><div class="font-medium">{{ p.name }}</div><div class="text-xs text-muted-foreground">{{ p.code }}</div></td>
                                <td class="px-4 py-2">
                                    <span v-if="p.today_status" :class="p.today_status === 'reviewed' ? 'text-green-700' : 'text-amber-600'">{{ t(`sr.status.${p.today_status}`) }}</span>
                                    <span v-else class="text-amber-600">{{ t('sr.none_today') }}</span>
                                </td>
                                <td class="px-4 py-2 text-right" :class="p.waiting ? 'font-medium text-amber-600' : ''">{{ p.waiting }}</td>
                                <td class="px-4 py-2 text-right">{{ p.month.missing }}</td>
                                <td class="px-4 py-2 text-right">
                                    <div class="flex justify-end gap-1">
                                        <Button v-if="canFill && !p.today_id && can('construction.sitereport.add')" as-child size="sm"><Link :href="route('construction.projects.site-reports.create', p.id)">{{ t('sr.new') }}</Link></Button>
                                        <Button v-else-if="p.today_id" as-child size="sm" variant="outline"><Link :href="route('construction.projects.site-reports.show', [p.id, p.today_id])">{{ t('common.view') }}</Link></Button>
                                        <Button as-child size="sm" variant="outline"><Link :href="route('construction.projects.site-reports', p.id)">{{ t('sr.open') }}</Link></Button>
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="projects.length === 0"><td colspan="5" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
