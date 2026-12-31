<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormSelect from '@/components/FormSelect.vue';
import ChecklistSheetRow from '@/components/rental/ChecklistSheetRow.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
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

const externalPoint = /roof|terrace|drain|outside|outdoor|parking|guard|visitor|boundary|night round|main gate|ছাদ|ড্রেন|পার্কিং|গার্ড|টহল|গেট|ভিজিটর|বাউন্ডারি/i;

const isExternal = (task: Record<string, any>) => externalPoint.test(`${task.title ?? ''} ${task.title_bn ?? ''}`);

const sheetRows = (tasks: Record<string, any>[]) => {
    const internal = tasks.filter((task) => !isExternal(task));
    const external = tasks.filter((task) => isExternal(task));
    const rows: { task: Record<string, any>; sl: number; areaSpan: number; areaLabel: string }[] = [];
    let sl = 1;
    const push = (list: Record<string, any>[], areaLabel: string) => {
        list.forEach((task, i) => {
            rows.push({ task, sl: sl++, areaSpan: i === 0 ? list.length : 0, areaLabel });
        });
    };
    push(internal, t('checklist.internal_points'));
    push(external, t('checklist.external_points'));
    return rows;
};

type Draft = { choice: 'ok' | 'not_ok' | null; note: string; action: string; photo: File | null };
const drafts = reactive<Record<number, Draft>>({});
const rowErrors = reactive<Record<number, string>>({});
const sheetError = ref('');
const saving = ref(false);

const choiceOf = (task: Record<string, any>): Draft['choice'] => {
    if (task.status !== 'done' && task.status !== 'verified') return null;
    return task.pass_fail === false ? 'not_ok' : 'ok';
};

const resetDrafts = () => {
    for (const key of Object.keys(drafts)) delete drafts[Number(key)];
    for (const key of Object.keys(rowErrors)) delete rowErrors[Number(key)];
    sheetError.value = '';
    for (const group of props.groups) {
        for (const task of group.tasks) {
            drafts[task.id] = { choice: choiceOf(task), note: task.remark ?? '', action: task.action_note ?? '', photo: null };
        }
    }
};
watch(() => props.groups, resetDrafts, { immediate: true });

const editable = (task: Record<string, any>) => can('rental.checklist.fill') && (task.can_work || task.can_update);

const setChoice = (task: Record<string, any>, choice: 'ok' | 'not_ok') => {
    const draft = drafts[task.id];
    if (!draft) return;
    draft.choice = draft.choice === choice ? null : choice;
    rowErrors[task.id] = '';
};

const collect = (tasks: Record<string, any>[], mode: 'save' | 'update') => {
    const items: { task: Record<string, any>; draft: Draft }[] = [];
    sheetError.value = '';
    for (const task of tasks) {
        const draft = drafts[task.id];
        rowErrors[task.id] = '';
        if (!draft || !editable(task)) continue;
        if (mode === 'save' && !task.can_work) continue;
        if (mode === 'update' && !task.can_update) continue;
        if (!draft.choice) continue;
        if (draft.choice === 'not_ok' && !draft.note.trim()) {
            rowErrors[task.id] = t('checklist.note_required');
            return null;
        }
        items.push({ task, draft });
    }
    if (items.length === 0) {
        sheetError.value = mode === 'save' ? t('checklist.nothing_to_save') : t('checklist.nothing_to_update');
        return null;
    }
    return items;
};

const submit = (tasks: Record<string, any>[], mode: 'save' | 'update') => {
    const items = collect(tasks, mode);
    if (!items) return;
    const body = new FormData();
    items.forEach(({ task, draft }, i) => {
        body.append(`items[${i}][id]`, String(task.id));
        body.append(`items[${i}][pass_fail]`, draft.choice === 'ok' ? '1' : '0');
        body.append(`items[${i}][remark]`, draft.note.trim());
        body.append(`items[${i}][action_note]`, draft.action.trim());
        if (draft.choice === 'not_ok' && draft.photo) body.append(`items[${i}][photo]`, draft.photo);
    });
    saving.value = true;
    router.post(route(mode === 'save' ? 'rental.checklist.save' : 'rental.checklist.update'), body, {
        forceFormData: true,
        preserveScroll: true,
        onFinish: () => (saving.value = false),
    });
};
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
                    <div class="overflow-x-auto">
                        <table class="w-full min-w-[860px] border-collapse border border-neutral-500 text-sm">
                            <thead>
                                <tr class="bg-neutral-200 text-left">
                                    <th class="w-12 border border-neutral-500 px-2 py-2 text-center font-semibold">{{ t('checklist.sl') }}</th>
                                    <th class="w-14 border border-neutral-500 px-2 py-2 text-center font-semibold">{{ t('checklist.area') }}</th>
                                    <th class="border border-neutral-500 px-3 py-2 font-semibold">{{ t('checklist.inspection_points') }}</th>
                                    <th class="w-16 border border-neutral-500 px-2 py-2 text-center font-semibold">{{ t('checklist.ok') }}</th>
                                    <th class="w-20 border border-neutral-500 px-2 py-2 text-center font-semibold">{{ t('checklist.not_ok') }}</th>
                                    <th class="border border-neutral-500 px-3 py-2 font-semibold">{{ t('checklist.note_problem') }}</th>
                                    <th class="border border-neutral-500 px-3 py-2 font-semibold">{{ t('checklist.action') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <ChecklistSheetRow
                                    v-for="row in sheetRows(g.tasks)"
                                    :key="row.task.id"
                                    :task="row.task"
                                    :sl="row.sl"
                                    :area-span="row.areaSpan"
                                    :area-label="row.areaLabel"
                                    :choice="drafts[row.task.id]?.choice ?? null"
                                    :note="drafts[row.task.id]?.note ?? ''"
                                    :action="drafts[row.task.id]?.action ?? ''"
                                    :editable="editable(row.task)"
                                    :error="rowErrors[row.task.id]"
                                    @tick="setChoice(row.task, $event)"
                                    @note="drafts[row.task.id].note = $event"
                                    @action="drafts[row.task.id].action = $event"
                                    @photo="drafts[row.task.id].photo = $event"
                                />
                            </tbody>
                        </table>
                    </div>
                    <p v-if="sheetError" class="text-sm text-red-600">{{ sheetError }}</p>
                    <div v-if="can('rental.checklist.fill')" class="flex flex-wrap gap-2">
                        <Button :disabled="saving" @click="submit(g.tasks, 'save')">{{ t('common.save') }}</Button>
                        <Button variant="outline" :disabled="saving" @click="submit(g.tasks, 'update')">{{ t('checklist.update') }}</Button>
                    </div>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
