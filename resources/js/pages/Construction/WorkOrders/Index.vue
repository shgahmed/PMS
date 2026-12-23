<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can: canPermission } = usePermission();
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    projects: { id: number; code: string; name: string }[];
    filter: number | null;
    orders: { id: number; project_id: number; project: string | null; wo_no: string; title: string; type: string; vendor: string | null; status: string; total: string; percent: number; billed: number; paid: number }[];
    can: { manage: boolean };
}>();

const { t } = useI18n();
const project = ref(props.filter ? String(props.filter) : '');
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('wo.title'), href: '/construction/workorders' },
]);
const money = (v: number | string) => Number(v).toLocaleString(undefined, { maximumFractionDigits: 0 });
const tone = (s: string) => (['approved', 'completed'].includes(s) ? 'text-green-700' : ['rejected', 'cancelled'].includes(s) ? 'text-red-600' : s === 'submitted' ? 'text-amber-600' : 'text-muted-foreground');
const apply = () => router.get(route('construction.workorders.index'), project.value ? { project: project.value } : {}, { preserveState: true, replace: true });
</script>

<template>
    <Head :title="t('wo.title')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-end justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('wo.title') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('wo.hint') }}</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <div class="w-56"><FormSelect v-model="project" :placeholder="t('wo.all_projects')" @update:model-value="apply"><option v-for="p in projects" :key="p.id" :value="String(p.id)">{{ p.name }}</option></FormSelect></div>
                    <Button v-if="canPermission('construction.workorders.add') && project" as-child><Link :href="route('construction.projects.workorders.create', project)">{{ t('wo.new') }}</Link></Button>
                    <Button v-if="project && canPermission('construction.workorders.open_ledger')" as-child variant="outline"><Link :href="route('construction.projects.contractors', project)">{{ t('wo.ledger') }}</Link></Button>
                </div>
            </div>
            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left"><tr>
                            <th class="px-4 py-2">{{ t('wo.wo_no') }}</th><th class="px-4 py-2">{{ t('wo.contractor') }}</th><th class="px-4 py-2">{{ t('wo.project') }}</th>
                            <th class="px-4 py-2 text-right">{{ t('wo.total') }}</th><th class="px-4 py-2">{{ t('wo.progress') }}</th><th class="px-4 py-2 text-right">{{ t('wo.billed') }}</th>
                            <th class="px-4 py-2 text-right">{{ t('wo.paid') }}</th><th class="px-4 py-2">{{ t('wo.status_label') }}</th><th class="px-4 py-2"></th>
                        </tr></thead>
                        <tbody>
                            <tr v-for="o in orders" :key="o.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2"><div class="font-medium">{{ o.wo_no }}</div><div class="text-xs text-muted-foreground">{{ o.title }} · {{ t(`wo.type.${o.type}`) }}</div></td>
                                <td class="px-4 py-2">{{ o.vendor }}</td><td class="px-4 py-2">{{ o.project }}</td>
                                <td class="px-4 py-2 text-right">{{ money(o.total) }}</td>
                                <td class="min-w-28 px-4 py-2"><div class="h-2 overflow-hidden rounded-full bg-muted"><div class="h-full rounded-full bg-primary" :style="{ width: Math.min(100, o.percent) + '%' }"></div></div><div class="mt-0.5 text-xs text-muted-foreground">{{ o.percent }}%</div></td>
                                <td class="px-4 py-2 text-right">{{ money(o.billed) }}</td><td class="px-4 py-2 text-right">{{ money(o.paid) }}</td>
                                <td class="px-4 py-2" :class="tone(o.status)">{{ t(`wo.status.${o.status}`) }}</td>
                                <td class="px-4 py-2 text-right"><Button as-child size="sm"><Link :href="route('construction.projects.workorders.show', [o.project_id, o.id])">{{ t('common.view') }}</Link></Button></td>
                            </tr>
                            <tr v-if="orders.length === 0"><td colspan="9" class="px-4 py-8 text-center text-muted-foreground">{{ t('wo.empty') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>