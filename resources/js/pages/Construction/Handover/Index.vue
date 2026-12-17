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
        id: number; code: string; name: string; status: string; building?: string;
        snag_percent: number; ready: boolean; handed_over_at?: string | null;
        dlp_ends_on?: string | null; cost: number;
    }[];
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('ho.title'), href: '/construction/handover' },
]);
const money = (v: number) => Number(v ?? 0).toLocaleString(undefined, { maximumFractionDigits: 0 });
</script>

<template>
    <Head :title="t('ho.title')" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div>
                <h1 class="text-2xl font-semibold">{{ t('ho.title') }}</h1>
                <p class="text-sm text-muted-foreground">{{ t('ho.hint') }}</p>
            </div>
            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left"><tr>
                            <th class="px-4 py-2">{{ t('cons.project') }}</th>
                            <th class="px-4 py-2">{{ t('ho.status') }}</th>
                            <th class="px-4 py-2 text-right">{{ t('ho.snags') }}</th>
                            <th class="px-4 py-2 text-right">{{ t('ho.cost') }}</th>
                            <th class="px-4 py-2">{{ t('ho.dlp') }}</th>
                            <th class="px-4 py-2"></th>
                        </tr></thead>
                        <tbody>
                            <tr v-for="p in projects" :key="p.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2">
                                    <div class="font-medium">{{ p.name }}</div>
                                    <div class="text-xs text-muted-foreground">{{ p.code }} · {{ p.building }}</div>
                                </td>
                                <td class="px-4 py-2">{{ t(`cons.status.${p.status}`, p.status) }}</td>
                                <td class="px-4 py-2 text-right" :class="p.snag_percent >= 100 ? 'text-green-700' : 'text-amber-600'">{{ p.snag_percent }}%</td>
                                <td class="px-4 py-2 text-right">{{ money(p.cost) }}</td>
                                <td class="px-4 py-2">{{ p.dlp_ends_on || '—' }}</td>
                                <td class="px-4 py-2 text-right">
                                    <Button as-child size="sm" :variant="p.ready ? 'default' : 'outline'">
                                        <Link :href="route('construction.projects.handover', p.id)">{{ p.status === 'handed_over' ? t('ho.view') : t('ho.open') }}</Link>
                                    </Button>
                                </td>
                            </tr>
                            <tr v-if="projects.length === 0"><td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ t('ho.empty') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
