<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

interface Row {
    id: number;
    description: string;
    amount: string;
    frequency: string;
    day_of_month: number;
    building: string | null;
    category: { name: string; name_bn: string | null } | null;
    vendor: string | null;
    payment_method: string;
    auto_approve: boolean;
    is_active: boolean;
    next_run_on: string | null;
    last_generated_on: string | null;
    end_on: string | null;
    generated: number;
    due_now: boolean;
}

defineProps<{ rows: Row[] }>();

const { t, locale } = useI18n();
const page = usePage();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.recurring'), href: '/recurring-expenses' },
]);

const errors = computed(() => Object.values((page.props.errors ?? {}) as Record<string, string>));
const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
const cat = (c: Row['category']) => (c ? (locale.value === 'bn' && c.name_bn ? c.name_bn : c.name) : '');
const toggle = (id: number) => router.post(route('core.recurring.toggle', id), {}, { preserveScroll: true });
const run = (id: number) => router.post(route('core.recurring.run', id), {}, { preserveScroll: true });
const remove = (id: number) => confirm(t('recurring.confirm_delete')) && router.delete(route('core.recurring.destroy', id), { preserveScroll: true });
</script>

<template>
    <Head :title="t('nav.core.recurring')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('nav.core.recurring') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('recurring.subtitle') }}</p>
                </div>
                <Button v-if="can('core.recurring.add')" as-child><Link :href="route('core.recurring.create')">{{ t('recurring.add') }}</Link></Button>
            </div>

            <p v-for="(m, i) in errors" :key="i" class="rounded-md bg-red-100 px-3 py-2 text-sm text-red-800">{{ m }}</p>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('expenses.description') }}</th>
                                <th class="px-4 py-2">{{ t('units.building') }}</th>
                                <th class="px-4 py-2">{{ t('expenses.category') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('leases.amount') }}</th>
                                <th class="px-4 py-2">{{ t('recurring.repeats') }}</th>
                                <th class="px-4 py-2">{{ t('recurring.next_run') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('recurring.made') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in rows" :key="r.id" class="border-b last:border-0 hover:bg-muted/30" :class="{ 'text-muted-foreground': !r.is_active }">
                                <td class="px-4 py-2 font-medium">
                                    {{ r.description }}
                                    <span v-if="!r.is_active" class="ml-1 rounded bg-muted px-1.5 py-0.5 text-xs">{{ t('recurring.paused') }}</span>
                                    <div v-if="r.vendor" class="text-xs font-normal text-muted-foreground">{{ r.vendor }}</div>
                                </td>
                                <td class="px-4 py-2">{{ r.building ?? t('expenses.head_office') }}</td>
                                <td class="px-4 py-2">{{ cat(r.category) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(r.amount) }}</td>
                                <td class="px-4 py-2">
                                    {{ t(`enums.recurring_frequency.${r.frequency}`) }}, {{ t('recurring.day_n', { n: r.day_of_month }) }}
                                    <div class="text-xs text-muted-foreground">{{ r.auto_approve ? t('recurring.auto_approved') : t('recurring.needs_approval') }}</div>
                                </td>
                                <td class="px-4 py-2">
                                    <template v-if="r.next_run_on">
                                        {{ r.next_run_on }}
                                        <span v-if="r.due_now" class="ml-1 rounded bg-amber-100 px-1.5 py-0.5 text-xs text-amber-800">{{ t('recurring.due') }}</span>
                                    </template>
                                    <span v-else class="text-muted-foreground">{{ t('recurring.finished') }}</span>
                                    <div v-if="r.end_on" class="text-xs text-muted-foreground">{{ t('recurring.until', { date: r.end_on }) }}</div>
                                </td>
                                <td class="px-4 py-2 text-right">{{ r.generated }}</td>
                                <td class="flex flex-wrap justify-end gap-1 px-4 py-2">
                                    <Button v-if="r.due_now && can('core.recurring.run')" size="sm" @click="run(r.id)">{{ t('recurring.make_now') }}</Button>
                                    <Button v-if="can('core.recurring.edit')" as-child size="sm" variant="outline"><Link :href="route('core.recurring.edit', r.id)">{{ t('common.edit') }}</Link></Button>
                                    <Button v-if="(r.is_active || r.next_run_on) && can('core.recurring.pause')" size="sm" variant="outline" @click="toggle(r.id)">{{ r.is_active ? t('recurring.pause') : t('recurring.resume') }}</Button>
                                    <Button v-if="can('core.recurring.delete')" size="sm" variant="ghost" @click="remove(r.id)">{{ t('common.delete') }}</Button>
                                </td>
                            </tr>
                            <tr v-if="rows.length === 0"><td colspan="8" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
