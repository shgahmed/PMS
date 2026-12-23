<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

defineProps<{ templates: Record<string, any>[] }>();

const { t, locale } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.checklist'), href: '/rental/checklist' },
    { title: t('checklist.templates'), href: '#' },
]);

const name = (x: Record<string, any>) => (locale.value === 'bn' && x.title_bn ? x.title_bn : x.title);
const when = (x: Record<string, any>) => {
    if (x.frequency === 'weekly') return `${t('enums.task_frequency.weekly')} · ${t(`enums.weekday.${x.frequency_meta?.weekday ?? 0}`)}`;
    if (x.frequency === 'monthly') return `${t('enums.task_frequency.monthly')} · ${x.frequency_meta?.day_of_month ?? 1}`;
    return t('enums.task_frequency.daily');
};
const remove = (id: number) => confirm(t('common.confirm_delete')) && router.delete(route('rental.checklist.templates.destroy', id), { preserveScroll: true });
</script>

<template>
    <Head :title="t('checklist.templates')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('checklist.templates') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('checklist.templates_hint') }}</p>
                </div>
                <div class="flex gap-2">
                    <Button as-child variant="outline"><Link :href="route('rental.checklist.index')">{{ t('checklist.today_short') }}</Link></Button>
                    <Button v-if="can('rental.checklist.add_template')" as-child><Link :href="route('rental.checklist.templates.create')">{{ t('checklist.add_template') }}</Link></Button>
                </div>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('checklist.task') }}</th>
                                <th class="px-4 py-2">{{ t('units.building') }}</th>
                                <th class="px-4 py-2">{{ t('checklist.frequency') }}</th>
                                <th class="px-4 py-2">{{ t('checklist.role') }}</th>
                                <th class="px-4 py-2">{{ t('checklist.deadline') }}</th>
                                <th class="px-4 py-2">{{ t('checklist.input') }}</th>
                                <th class="px-4 py-2">{{ t('common.status') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="x in templates" :key="x.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2 font-medium">{{ name(x) }}<span v-if="x.priority === 'high'" class="ml-2 rounded-full bg-red-100 px-2 py-0.5 text-xs font-normal text-red-800">{{ t('enums.task_priority.high') }}</span></td>
                                <td class="px-4 py-2">{{ x.building ?? t('common.all_buildings') }}</td>
                                <td class="px-4 py-2">{{ when(x) }}</td>
                                <td class="px-4 py-2">{{ t(`enums.task_role.${x.role}`) }}</td>
                                <td class="px-4 py-2">{{ x.end_time ?? '—' }}</td>
                                <td class="px-4 py-2">{{ t(`enums.task_input.${x.input_type}`) }}<span v-if="x.photo_required"> + {{ t('checklist.photo') }}</span></td>
                                <td class="px-4 py-2">
                                    <span class="rounded-full px-2 py-0.5 text-xs" :class="x.is_active ? 'bg-green-100 text-green-800' : 'bg-muted text-muted-foreground'">{{ x.is_active ? t('common.active') : t('common.inactive') }}</span>
                                </td>
                                <td class="whitespace-nowrap px-4 py-2 text-right">
                                    <Button v-if="can('rental.checklist.edit_template')" as-child size="sm" variant="ghost"><Link :href="route('rental.checklist.templates.edit', x.id)">{{ t('common.edit') }}</Link></Button>
                                    <Button v-if="can('rental.checklist.delete_template')" size="sm" variant="ghost" @click="remove(x.id)">{{ t('common.delete') }}</Button>
                                </td>
                            </tr>
                            <tr v-if="templates.length === 0"><td colspan="8" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
