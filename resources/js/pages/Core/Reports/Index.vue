<script setup lang="ts">
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

defineProps<{
    groups: { group: string; reports: { key: string; title: string; desc: string }[] }[];
    incomeExpense: boolean;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('reportcenter.title'), href: '#' },
]);
</script>

<template>
    <Head :title="t('reportcenter.title')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div>
                <h1 class="text-2xl font-semibold">{{ t('reportcenter.title') }}</h1>
                <p class="text-sm text-muted-foreground">{{ t('reportcenter.subtitle') }}</p>
            </div>

            <Card v-for="g in groups" :key="g.group">
                <CardHeader class="pb-2"><CardTitle class="text-base">{{ t(`reportcenter.groups.${g.group}`) }}</CardTitle></CardHeader>
                <CardContent class="grid gap-3 md:grid-cols-2 lg:grid-cols-3">
                    <Link v-for="r in g.reports" :key="r.key" :href="route('core.reports.show', r.key)" class="rounded-md border p-3 hover:bg-muted/50">
                        <div class="font-medium">{{ r.title }}</div>
                        <div class="mt-1 text-xs text-muted-foreground">{{ r.desc }}</div>
                    </Link>
                    <Link v-if="g.group === 'financial' && incomeExpense" href="/rental/reports" class="rounded-md border p-3 hover:bg-muted/50">
                        <div class="font-medium">{{ t('reportcenter.income_expense') }}</div>
                        <div class="mt-1 text-xs text-muted-foreground">{{ t('reportcenter.income_expense_desc') }}</div>
                    </Link>
                </CardContent>
            </Card>

            <p v-if="!groups.length" class="text-sm text-muted-foreground">{{ t('reportcenter.none') }}</p>
        </div>
    </AppLayout>
</template>