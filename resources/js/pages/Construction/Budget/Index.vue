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
        id: number;
        code: string;
        name: string;
        status: string;
        budget_status: string | null;
        budget: number;
        committed: number;
        actual: number;
        remaining: number;
        percent: number;
        state: 'ok' | 'warn' | 'over';
    }[];
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('budgetc.title'), href: '/construction/budget' },
]);
const money = (v: number) => Number(v).toLocaleString(undefined, { maximumFractionDigits: 0 });
const bar = (s: string) => ({ ok: 'bg-primary', warn: 'bg-amber-500', over: 'bg-red-500' })[s] ?? 'bg-primary';
</script>

<template>
    <Head :title="t('budgetc.title')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div>
                <h1 class="text-2xl font-semibold">{{ t('budgetc.title') }}</h1>
                <p class="text-sm text-muted-foreground">{{ t('budgetc.hint') }}</p>
            </div>
            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('cons.project') }}</th>
                                <th class="px-4 py-2">{{ t('common.status') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('budgetc.budget') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('budgetc.committed') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('budgetc.actual') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('budgetc.remaining') }}</th>
                                <th class="min-w-36 px-4 py-2">{{ t('budgetc.used') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="p in projects" :key="p.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2"><div class="font-medium">{{ p.name }}</div><div class="text-xs text-muted-foreground">{{ p.code }} · {{ t(`cons.status.${p.status}`) }}</div></td>
                                <td class="px-4 py-2">{{ p.budget_status ? t(`budgetc.status.${p.budget_status}`) : t('budgetc.none') }}</td>
                                <td class="px-4 py-2 text-right">{{ money(p.budget) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(p.committed) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(p.actual) }}</td>
                                <td class="px-4 py-2 text-right" :class="p.remaining < 0 ? 'text-red-600' : ''">{{ money(p.remaining) }}</td>
                                <td class="px-4 py-2">
                                    <div class="h-2 overflow-hidden rounded-full bg-muted"><div class="h-full rounded-full" :class="bar(p.state)" :style="{ width: Math.min(100, p.percent) + '%' }"></div></div>
                                    <div class="mt-0.5 text-xs text-muted-foreground">{{ p.percent }}%</div>
                                </td>
                                <td class="px-4 py-2 text-right"><Button as-child size="sm"><Link :href="route('construction.projects.budget', p.id)">{{ t('common.view') }}</Link></Button></td>
                            </tr>
                            <tr v-if="projects.length === 0"><td colspan="8" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
