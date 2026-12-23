<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormSelect from '@/components/FormSelect.vue';
import TaskCard from '@/components/rental/TaskCard.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, reactive, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    groups: { id: number; name: string; percent: number | null; total: number; done: number; overdue: number; tasks: Record<string, any>[] }[];
    summary: { percent: number | null; total: number; overdue: number; to_verify: number };
    date: string;
    filters: Record<string, string>;
    buildings: { id: number; name: string }[];
    canReview: boolean;
    canTemplates: boolean;
}>();

const { t } = useI18n();
const page = usePage();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.checklist'), href: '/rental/checklist' },
]);

const todayStr = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10);
const f = reactive({ date: props.date, building_id: props.filters.building_id ?? '' });
watch(f, () => {
    const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== '' && v !== null));
    router.get(route('rental.checklist.index'), query, { preserveState: true, replace: true });
});

const isToday = computed(() => props.date === todayStr);
const pageErrors = computed(() => Object.values((page.props.errors ?? {}) as Record<string, string>));
const bar = (p: number | null) => (p === null ? 'bg-muted' : p >= 80 ? 'bg-green-500' : p >= 50 ? 'bg-amber-500' : 'bg-red-500');
</script>

<template>
    <Head :title="t('nav.rental.checklist')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ isToday ? t('checklist.today') : t('checklist.day', { date: date }) }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('checklist.hint') }}</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button v-if="canReview && can('rental.checklist.board')" as-child variant="outline"><Link :href="route('rental.checklist.board')">{{ t('checklist.board') }}</Link></Button>
                    <Button v-if="canTemplates" as-child variant="outline"><Link :href="route('rental.checklist.templates.index')">{{ t('checklist.templates') }}</Link></Button>
                </div>
            </div>

            <p v-for="(m, i) in pageErrors" :key="i" class="rounded-md bg-red-100 px-3 py-2 text-sm text-red-800">{{ m }}</p>

            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <Input type="date" :max="todayStr" v-model="f.date" />
                <FormSelect v-model="f.building_id" :placeholder="t('common.all_buildings')">
                    <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                </FormSelect>
            </div>

            <div class="grid gap-3 sm:grid-cols-3">
                <Card>
                    <CardContent class="pt-6">
                        <div class="text-sm text-muted-foreground">{{ t('checklist.completion') }}</div>
                        <div class="text-3xl font-semibold">{{ summary.percent === null ? '—' : summary.percent + '%' }}</div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="pt-6">
                        <div class="text-sm text-muted-foreground">{{ t('checklist.overdue') }}</div>
                        <div class="text-3xl font-semibold" :class="{ 'text-red-600': summary.overdue > 0 }">{{ summary.overdue }}</div>
                    </CardContent>
                </Card>
                <Card v-if="canReview">
                    <CardContent class="pt-6">
                        <div class="text-sm text-muted-foreground">{{ t('checklist.to_verify') }}</div>
                        <div class="text-3xl font-semibold">{{ summary.to_verify }}</div>
                    </CardContent>
                </Card>
            </div>

            <p v-if="groups.length === 0" class="py-8 text-center text-muted-foreground">{{ t('checklist.no_tasks') }}</p>

            <Card v-for="g in groups" :key="g.id">
                <CardContent class="flex flex-col gap-3 pt-6">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 class="text-lg font-semibold">{{ g.name }}</h2>
                        <span class="text-sm text-muted-foreground">
                            {{ t('checklist.progress', { done: g.done, total: g.total }) }}
                            <template v-if="g.overdue"> · <span class="text-red-600">{{ t('checklist.overdue_n', { n: g.overdue }) }}</span></template>
                        </span>
                    </div>
                    <div class="h-2 w-full overflow-hidden rounded bg-muted"><div class="h-full" :class="bar(g.percent)" :style="{ width: (g.percent ?? 0) + '%' }"></div></div>
                    <div class="flex flex-col gap-2">
                        <TaskCard v-for="task in g.tasks" :key="task.id" :task="task" />
                    </div>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
