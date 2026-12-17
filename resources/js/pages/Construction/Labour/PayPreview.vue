<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    project: { id: number; code: string; name: string };
    from: string;
    to: string;
    lines: { labour_id: number; name: string; skill: string; team: string | null; daily_rate: number; days_present: number; days_half: number; overtime_hours: number; amount: number }[];
    total: number;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('lab.title'), href: '/construction/labour' },
    { title: props.project.name, href: route('construction.projects.labour', props.project.id) },
    { title: t('lab.preview'), href: '#' },
]);
const money = (v: number) => Number(v).toLocaleString(undefined, { maximumFractionDigits: 2 });
const form = useForm({ period_from: props.from, period_to: props.to, notes: '' });
const create = () => form.post(route('construction.projects.labour.payments.store', props.project.id));
</script>

<template>
    <Head :title="t('lab.preview')" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">{{ t('lab.preview') }}<span class="ml-2 text-base font-normal text-muted-foreground">{{ from }} → {{ to }}</span></h1>
            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left"><tr>
                            <th class="px-4 py-2">{{ t('lab.name') }}</th><th class="px-4 py-2">{{ t('lab.skill') }}</th>
                            <th class="px-4 py-2 text-right">{{ t('lab.daily_rate') }}</th><th class="px-4 py-2 text-right">{{ t('lab.days_present') }}</th>
                            <th class="px-4 py-2 text-right">{{ t('lab.days_half') }}</th><th class="px-4 py-2 text-right">{{ t('lab.ot') }}</th>
                            <th class="px-4 py-2 text-right">{{ t('lab.amount') }}</th>
                        </tr></thead>
                        <tbody>
                            <tr v-for="l in lines" :key="l.labour_id" class="border-b last:border-0">
                                <td class="px-4 py-2 font-medium">{{ l.name }}</td><td class="px-4 py-2">{{ t(`lab.skills.${l.skill}`) }}</td>
                                <td class="px-4 py-2 text-right">{{ money(l.daily_rate) }}</td><td class="px-4 py-2 text-right">{{ l.days_present }}</td>
                                <td class="px-4 py-2 text-right">{{ l.days_half }}</td><td class="px-4 py-2 text-right">{{ l.overtime_hours }}</td>
                                <td class="px-4 py-2 text-right font-medium">{{ money(l.amount) }}</td>
                            </tr>
                        </tbody>
                        <tfoot class="border-t font-medium"><tr><td class="px-4 py-2" colspan="6">{{ t('lab.total') }}</td><td class="px-4 py-2 text-right">{{ money(total) }}</td></tr></tfoot>
                    </table>
                </CardContent>
            </Card>
            <div class="flex gap-2">
                <Button :disabled="form.processing || lines.length === 0" @click="create">{{ t('lab.create_sheet') }}</Button>
                <Button as-child variant="outline"><Link :href="route('construction.projects.labour', project.id)">{{ t('common.cancel') }}</Link></Button>
            </div>
        </div>
    </AppLayout>
</template>
