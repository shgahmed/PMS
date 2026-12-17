<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

defineProps<{
    projects: { id: number; code: string; name: string; status: string; waiting: number; to_buy: number; coming: number; stock_value: number; low: number }[];
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('mat.title'), href: '/construction/materials' },
]);
const money = (v: number) => Number(v).toLocaleString(undefined, { maximumFractionDigits: 0 });
</script>

<template>
    <Head :title="t('mat.title')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div>
                <h1 class="text-2xl font-semibold">{{ t('mat.title') }}</h1>
                <p class="text-sm text-muted-foreground">{{ t('mat.hint') }}</p>
            </div>
            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('mat.project') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('mat.waiting') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('mat.to_buy') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('mat.coming') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('mat.stock_value') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('mat.low_stock') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="p in projects" :key="p.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2"><div class="font-medium">{{ p.name }}</div><div class="text-xs text-muted-foreground">{{ p.code }} · {{ t(`cons.status.${p.status}`) }}</div></td>
                                <td class="px-4 py-2 text-right" :class="p.waiting ? 'font-medium text-amber-600' : ''">{{ p.waiting }}</td>
                                <td class="px-4 py-2 text-right">{{ p.to_buy }}</td>
                                <td class="px-4 py-2 text-right">{{ p.coming }}</td>
                                <td class="px-4 py-2 text-right">{{ money(p.stock_value) }}</td>
                                <td class="px-4 py-2 text-right" :class="p.low ? 'font-medium text-red-600' : ''">{{ p.low }}</td>
                                <td class="px-4 py-2 text-right"><Button as-child size="sm"><Link :href="route('construction.projects.materials', p.id)">{{ t('mat.open') }}</Link></Button></td>
                            </tr>
                            <tr v-if="projects.length === 0"><td colspan="7" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>