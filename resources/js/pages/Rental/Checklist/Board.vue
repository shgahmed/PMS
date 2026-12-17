<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

defineProps<{
    days: number;
    dates: string[];
    rows: { id: number; name: string; cells: (number | null)[]; average: number | null }[];
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.checklist'), href: '/rental/checklist' },
    { title: t('checklist.board'), href: '#' },
]);

const cell = (p: number | null) => (p === null ? 'bg-muted text-muted-foreground' : p >= 80 ? 'bg-green-500 text-white' : p >= 50 ? 'bg-amber-400 text-black' : 'bg-red-500 text-white');
</script>

<template>
    <Head :title="t('checklist.board')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('checklist.board') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('checklist.board_hint') }}</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button v-for="d in [7, 14, 30]" :key="d" as-child :variant="d === days ? 'default' : 'outline'" size="sm">
                        <Link :href="route('rental.checklist.board', { days: d })">{{ t('checklist.days_n', { n: d }) }}</Link>
                    </Button>
                    <Button as-child variant="outline" size="sm"><Link :href="route('rental.checklist.index')">{{ t('checklist.today_short') }}</Link></Button>
                </div>
            </div>

            <Card>
                <CardContent class="overflow-x-auto pt-6">
                    <table class="w-full border-separate border-spacing-1 text-xs">
                        <thead>
                            <tr>
                                <th class="px-2 py-1 text-left text-sm">{{ t('units.building') }}</th>
                                <th v-for="d in dates" :key="d" class="px-1 py-1 font-normal text-muted-foreground">{{ d.slice(8) }}<br />{{ d.slice(5, 7) }}</th>
                                <th class="px-2 py-1 text-sm">{{ t('checklist.average') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in rows" :key="r.id">
                                <td class="whitespace-nowrap px-2 py-1 text-sm font-medium">{{ r.name }}</td>
                                <td v-for="(p, i) in r.cells" :key="i" class="min-w-9 rounded px-1 py-2 text-center" :class="cell(p)" :title="`${dates[i]} · ${p ?? '—'}%`">
                                    <Link :href="route('rental.checklist.index', { date: dates[i], building_id: r.id })" class="block">{{ p ?? '·' }}</Link>
                                </td>
                                <td class="rounded px-2 py-2 text-center text-sm font-semibold" :class="cell(r.average)">{{ r.average === null ? '—' : r.average + '%' }}</td>
                            </tr>
                            <tr v-if="rows.length === 0"><td :colspan="dates.length + 2" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                    <div class="mt-4 flex flex-wrap gap-3 text-xs">
                        <span class="rounded bg-green-500 px-2 py-0.5 text-white">≥ 80%</span>
                        <span class="rounded bg-amber-400 px-2 py-0.5">50–79%</span>
                        <span class="rounded bg-red-500 px-2 py-0.5 text-white">&lt; 50%</span>
                        <span class="rounded bg-muted px-2 py-0.5 text-muted-foreground">{{ t('checklist.no_tasks_day') }}</span>
                    </div>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
