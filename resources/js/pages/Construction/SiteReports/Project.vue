<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    project: { id: number; code: string; name: string; open: boolean };
    month: string;
    stats: { missing: number; submitted: number; reviewed: number; returned: number };
    reports: { id: number; date: string; status: string; weather: string | null; labour_count: number; by: string | null; photos: number }[];
    canFill: boolean;
    canReview: boolean;
    today: string;
}>();

const { t } = useI18n();
const month = ref(props.month);
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('sr.title'), href: '/construction/site-reports' },
    { title: props.project.name, href: '#' },
]);
const changeMonth = () => router.get(route('construction.projects.site-reports', props.project.id), { month: month.value }, { preserveState: true, replace: true });
</script>

<template>
    <Head :title="`${t('sr.title')} - ${project.name}`" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ project.name }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('sr.title') }}</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <Input type="month" v-model="month" class="w-40" @change="changeMonth" />
                    <Button v-if="canFill && can('construction.sitereport.add')" as-child><Link :href="route('construction.projects.site-reports.create', project.id)">{{ t('sr.new') }}</Link></Button>
                </div>
            </div>
            <div class="grid gap-3 sm:grid-cols-4">
                <Card><CardContent class="pt-6 text-sm">{{ t('sr.missing') }}: <span class="font-medium">{{ stats.missing }}</span></CardContent></Card>
                <Card><CardContent class="pt-6 text-sm">{{ t('sr.status.submitted') }}: <span class="font-medium">{{ stats.submitted }}</span></CardContent></Card>
                <Card><CardContent class="pt-6 text-sm">{{ t('sr.status.reviewed') }}: <span class="font-medium">{{ stats.reviewed }}</span></CardContent></Card>
                <Card><CardContent class="pt-6 text-sm">{{ t('sr.status.returned') }}: <span class="font-medium">{{ stats.returned }}</span></CardContent></Card>
            </div>
            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left"><tr>
                            <th class="px-4 py-2">{{ t('sr.date') }}</th><th class="px-4 py-2">{{ t('sr.weather') }}</th>
                            <th class="px-4 py-2 text-right">{{ t('sr.labour_count') }}</th><th class="px-4 py-2 text-right">{{ t('sr.photos') }}</th>
                            <th class="px-4 py-2">{{ t('common.status') }}</th><th class="px-4 py-2"></th>
                        </tr></thead>
                        <tbody>
                            <tr v-for="r in reports" :key="r.id" class="border-b last:border-0">
                                <td class="px-4 py-2 font-medium">{{ r.date }}</td>
                                <td class="px-4 py-2">{{ r.weather ? t(`sr.weathers.${r.weather}`) : '-' }}</td>
                                <td class="px-4 py-2 text-right">{{ r.labour_count }}</td>
                                <td class="px-4 py-2 text-right">{{ r.photos }}</td>
                                <td class="px-4 py-2">{{ t(`sr.status.${r.status}`) }}</td>
                                <td class="px-4 py-2 text-right"><Button as-child size="sm" variant="outline"><Link :href="route('construction.projects.site-reports.show', [project.id, r.id])">{{ t('common.view') }}</Link></Button></td>
                            </tr>
                            <tr v-if="reports.length === 0"><td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ t('sr.empty') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
