<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

defineProps<{
    projects: { id: number; code: string; name: string; status: string; progress: number; budget_total: number }[];
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('crep.title'), href: '/construction/reports' },
]);
const money = (v: number) => Number(v).toLocaleString(undefined, { maximumFractionDigits: 0 });
</script>

<template>
    <Head :title="t('crep.title')" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div>
                <h1 class="text-2xl font-semibold">{{ t('crep.title') }}</h1>
                <p class="text-sm text-muted-foreground">{{ t('crep.hint') }}</p>
            </div>
            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('cons.project') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('crep.progress') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('crep.budget') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="p in projects" :key="p.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2">
                                    <div class="font-medium">{{ p.name }}</div>
                                    <div class="text-xs text-muted-foreground">{{ p.code }} · {{ t(`cons.status.${p.status}`) }}</div>
                                </td>
                                <td class="px-4 py-2 text-right">{{ p.progress }}%</td>
                                <td class="px-4 py-2 text-right">{{ money(p.budget_total) }}</td>
                                <td class="px-4 py-2 text-right">
                                    <Button as-child size="sm">
                                        <Link :href="route('construction.projects.reports', p.id)">{{ t('crep.open') }}</Link>
                                    </Button>
                                </td>
                            </tr>
                            <tr v-if="!projects.length">
                                <td colspan="4" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
