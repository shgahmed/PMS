<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

interface TaskRow {
    id: number;
    title: string;
    weight: string;
    progress: number;
    state: 'not_started' | 'in_progress' | 'done';
    late: boolean;
    blocked: boolean;
    planned_start: string | null;
    planned_end: string | null;
    actual_start: string | null;
    actual_end: string | null;
    assigned_to: number | null;
    assignee: string | null;
    notes: string | null;
    depends_on: number[];
}
interface PhaseRow {
    id: number;
    name: string;
    name_en: string;
    name_bn: string | null;
    weight: string;
    planned_start: string | null;
    planned_end: string | null;
    actual_start: string | null;
    actual_end: string | null;
    progress: number;
    has_tasks: boolean;
    late: boolean;
    tasks: TaskRow[];
}

const props = defineProps<{
    project: { id: number; code: string; name: string; status: string; open: boolean; planned_start: string | null; planned_end: string | null; progress: number; planned_progress: number | null };
    phases: PhaseRow[];
    users: { id: number; name: string }[];
    today: string;
    canManage: boolean;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('cons.title'), href: '/construction/projects' },
    { title: props.project.name, href: route('construction.projects.show', props.project.id) },
    { title: t('cons.schedule'), href: '#' },
]);
const editable = computed(() => props.project.open);

// ───────── Gantt ─────────
const DAY = 86400000;
const ts = (d: string) => new Date(d + 'T00:00:00').getTime();

const range = computed(() => {
    const all: number[] = [];
    const add = (d: string | null) => d && all.push(ts(d));
    add(props.project.planned_start);
    add(props.project.planned_end);
    add(props.today);
    props.phases.forEach((p) => {
        add(p.planned_start);
        add(p.planned_end);
        p.tasks.forEach((k) => {
            add(k.planned_start);
            add(k.planned_end);
        });
    });
    if (all.length < 2) return null;
    const min = Math.min(...all);
    const max = Math.max(...all);
    return { min, span: Math.max(DAY, max - min + DAY) };
});

const pos = (start: string | null, end: string | null) => {
    const r = range.value;
    if (!r || !(start || end)) return null;
    const s = ts((start ?? end)!);
    const e = ts((end ?? start)!) + DAY;
    return { left: ((s - r.min) / r.span) * 100, width: Math.max(0.6, ((e - s) / r.span) * 100) };
};
const style = (start: string | null, end: string | null) => {
    const p = pos(start, end);
    return p ? { left: p.left + '%', width: p.width + '%' } : { display: 'none' };
};
const todayLeft = computed(() => (range.value ? ((ts(props.today) - range.value.min) / range.value.span) * 100 : 0));

const months = computed(() => {
    const r = range.value;
    if (!r) return [];
    const out: { label: string; left: number }[] = [];
    const d = new Date(r.min);
    d.setDate(1);
    d.setHours(0, 0, 0, 0);
    while (d.getTime() < r.min + r.span) {
        const left = ((d.getTime() - r.min) / r.span) * 100;
        if (left >= 0) out.push({ label: d.toLocaleDateString(undefined, { month: 'short', year: '2-digit' }), left });
        d.setMonth(d.getMonth() + 1);
    }
    // a long project: one label every few months so they do not overlap
    const every = Math.max(1, Math.ceil(out.length / 14));
    return out.filter((_, i) => i % every === 0);
});

const barColor = (late: boolean, done: boolean) => (done ? 'bg-emerald-500' : late ? 'bg-red-500' : 'bg-primary');

// ───────── edit ─────────
const mode = ref<null | { kind: 'phase'; id: number | null } | { kind: 'task'; phaseId: number; id: number | null }>(null);
const pf = useForm({ name: '', name_bn: '', weight: '1', planned_start: '', planned_end: '', progress: '0' as string | number });
const tf = useForm({ title: '', weight: '1', planned_start: '', planned_end: '', progress: 0 as number | string, assigned_to: '' as string | number, notes: '', depends_on: [] as number[] });

const allTasks = computed(() => props.phases.flatMap((p) => p.tasks.map((k) => ({ id: k.id, label: `${p.name} › ${k.title}` }))));

const openPhase = (p: PhaseRow | null) => {
    pf.clearErrors();
    mode.value = { kind: 'phase', id: p?.id ?? null };
    pf.name = p?.name_en ?? '';
    pf.name_bn = p?.name_bn ?? '';
    pf.weight = p?.weight ?? '1';
    pf.planned_start = p?.planned_start ?? '';
    pf.planned_end = p?.planned_end ?? '';
    pf.progress = p?.progress ?? 0;
};
const openTask = (phase: PhaseRow, k: TaskRow | null) => {
    tf.clearErrors();
    mode.value = { kind: 'task', phaseId: phase.id, id: k?.id ?? null };
    tf.title = k?.title ?? '';
    tf.weight = k?.weight ?? '1';
    tf.planned_start = k?.planned_start ?? phase.planned_start ?? '';
    tf.planned_end = k?.planned_end ?? phase.planned_end ?? '';
    tf.progress = k?.progress ?? 0;
    tf.assigned_to = k?.assigned_to ?? '';
    tf.notes = k?.notes ?? '';
    tf.depends_on = [...(k?.depends_on ?? [])];
};
const done = { preserveScroll: true, onSuccess: () => (mode.value = null) };
const save = () => {
    const m = mode.value;
    if (!m) return;
    const id = props.project.id;
    if (m.kind === 'phase') {
        m.id ? pf.put(route('construction.projects.phases.update', [id, m.id]), done) : pf.post(route('construction.projects.phases.store', id), done);
    } else {
        m.id ? tf.put(route('construction.projects.tasks.update', [id, m.id]), done) : tf.post(route('construction.projects.tasks.store', [id, m.phaseId]), done);
    }
};
const removePhase = (p: PhaseRow) => confirm(t('common.confirm_delete')) && router.delete(route('construction.projects.phases.destroy', [props.project.id, p.id]), { preserveScroll: true });
const removeTask = (k: TaskRow) => confirm(t('common.confirm_delete')) && router.delete(route('construction.projects.tasks.destroy', [props.project.id, k.id]), { preserveScroll: true });

/** Quick progress change from the list. */
const setProgress = (k: TaskRow, value: string) => {
    const v = Math.max(0, Math.min(100, Number(value)));
    if (Number.isNaN(v) || v === k.progress) return;
    router.put(
        route('construction.projects.tasks.update', [props.project.id, k.id]),
        { title: k.title, weight: k.weight, planned_start: k.planned_start, planned_end: k.planned_end, assigned_to: k.assigned_to, notes: k.notes, depends_on: k.depends_on, progress: v },
        { preserveScroll: true },
    );
};
const toggleDep = (id: number) => {
    const i = tf.depends_on.indexOf(id);
    i >= 0 ? tf.depends_on.splice(i, 1) : tf.depends_on.push(id);
};
const otherTasks = computed(() => allTasks.value.filter((k) => !(mode.value?.kind === 'task' && mode.value.id === k.id)));
</script>

<template>
    <Head :title="`${project.name} — ${t('cons.schedule')}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('cons.schedule') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ project.code }} · {{ project.name }} · {{ project.progress }}%<span v-if="project.planned_progress !== null"> ({{ t('cons.planned_progress') }}: {{ project.planned_progress }}%)</span></p>
                </div>
                <div class="flex gap-2">
                    <Button v-if="editable && can('construction.schedule.add_phase')" size="sm" @click="openPhase(null)">{{ t('cons.add_phase') }}</Button>
                    <Button as-child size="sm" variant="outline"><Link :href="route('construction.projects.show', project.id)">{{ t('common.back') }}</Link></Button>
                </div>
            </div>
            <p v-if="!project.open" class="rounded-md border bg-muted/50 p-2 text-sm">{{ t('cons.frozen') }}</p>

            <!-- editor -->
            <Card v-if="mode">
                <CardHeader><CardTitle class="text-base">{{ mode.kind === 'phase' ? (mode.id ? t('cons.edit_phase') : t('cons.add_phase')) : mode.id ? t('cons.edit_task') : t('cons.add_task') }}</CardTitle></CardHeader>
                <CardContent>
                    <form v-if="mode.kind === 'phase'" class="grid gap-3 md:grid-cols-3" @submit.prevent="save">
                        <FormField :label="t('cons.phase_name')" for="ph_name" :error="pf.errors.name"><Input id="ph_name" v-model="pf.name" maxlength="150" required /></FormField>
                        <FormField :label="t('cons.phase_name_bn')" for="ph_bn" :error="pf.errors.name_bn"><Input id="ph_bn" v-model="pf.name_bn" maxlength="150" /></FormField>
                        <FormField :label="t('cons.weight')" for="ph_w" :error="pf.errors.weight"><Input id="ph_w" type="number" min="0" step="0.01" v-model="pf.weight" required /></FormField>
                        <FormField :label="t('cons.planned_start')" for="ph_s" :error="pf.errors.planned_start"><Input id="ph_s" type="date" v-model="pf.planned_start" /></FormField>
                        <FormField :label="t('cons.planned_end')" for="ph_e" :error="pf.errors.planned_end"><Input id="ph_e" type="date" v-model="pf.planned_end" /></FormField>
                        <FormField v-if="mode.id" :label="t('cons.progress')" for="ph_p" :error="pf.errors.progress">
                            <Input id="ph_p" type="number" min="0" max="100" step="1" v-model="pf.progress" :disabled="phases.find((p) => p.id === (mode as any).id)?.has_tasks" />
                        </FormField>
                        <div class="flex gap-2 md:col-span-3">
                            <Button type="submit" size="sm" :disabled="pf.processing">{{ t('common.save') }}</Button>
                            <Button type="button" size="sm" variant="outline" @click="mode = null">{{ t('common.cancel') }}</Button>
                        </div>
                    </form>

                    <form v-else class="grid gap-3 md:grid-cols-3" @submit.prevent="save">
                        <FormField :label="t('cons.task_title')" for="tk_t" :error="tf.errors.title" class="md:col-span-2"><Input id="tk_t" v-model="tf.title" maxlength="200" required /></FormField>
                        <FormField :label="t('cons.weight')" for="tk_w" :error="tf.errors.weight"><Input id="tk_w" type="number" min="0" step="0.01" v-model="tf.weight" required /></FormField>
                        <FormField :label="t('cons.planned_start')" for="tk_s" :error="tf.errors.planned_start"><Input id="tk_s" type="date" v-model="tf.planned_start" /></FormField>
                        <FormField :label="t('cons.planned_end')" for="tk_e" :error="tf.errors.planned_end"><Input id="tk_e" type="date" v-model="tf.planned_end" /></FormField>
                        <FormField :label="t('cons.progress')" for="tk_p" :error="tf.errors.progress"><Input id="tk_p" type="number" min="0" max="100" step="1" v-model="tf.progress" required /></FormField>
                        <FormField :label="t('cons.assignee')" for="tk_a" :error="tf.errors.assigned_to">
                            <FormSelect id="tk_a" v-model="tf.assigned_to" :placeholder="t('common.select')"><option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('common.notes')" for="tk_n" :error="tf.errors.notes" class="md:col-span-2"><Input id="tk_n" v-model="tf.notes" maxlength="500" /></FormField>
                        <FormField :label="t('cons.depends_on')" :error="tf.errors.depends_on" class="md:col-span-3">
                            <div class="max-h-36 overflow-y-auto rounded-md border p-2 text-sm">
                                <label v-for="k in otherTasks" :key="k.id" class="flex items-center gap-2 py-0.5"><input type="checkbox" :checked="tf.depends_on.includes(k.id)" @change="toggleDep(k.id)" /> {{ k.label }}</label>
                                <span v-if="otherTasks.length === 0" class="text-muted-foreground">{{ t('common.no_data') }}</span>
                            </div>
                        </FormField>
                        <div class="flex gap-2 md:col-span-3">
                            <Button type="submit" size="sm" :disabled="tf.processing">{{ t('common.save') }}</Button>
                            <Button type="button" size="sm" variant="outline" @click="mode = null">{{ t('common.cancel') }}</Button>
                        </div>
                    </form>
                    <p v-if="(mode.kind === 'phase' ? pf : tf).errors.project" class="mt-2 text-sm text-red-600">{{ (mode.kind === 'phase' ? pf : tf).errors.project }}</p>
                </CardContent>
            </Card>

            <!-- Gantt -->
            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('cons.gantt') }}</CardTitle></CardHeader>
                <CardContent class="overflow-x-auto">
                    <p v-if="!range" class="text-sm text-muted-foreground">{{ t('cons.gantt_empty') }}</p>
                    <div v-else class="min-w-[900px] text-xs">
                        <div class="flex">
                            <div class="w-56 shrink-0"></div>
                            <div class="relative h-5 flex-1 border-b">
                                <span v-for="m in months" :key="m.left" class="absolute -translate-x-0 whitespace-nowrap text-muted-foreground" :style="{ left: m.left + '%' }">{{ m.label }}</span>
                            </div>
                        </div>
                        <template v-for="p in phases" :key="p.id">
                            <div class="flex items-center border-b bg-muted/30">
                                <div class="w-56 shrink-0 truncate py-1 pr-2 font-medium" :title="p.name">{{ p.name }}</div>
                                <div class="relative h-6 flex-1">
                                    <div class="absolute top-1.5 h-3 rounded bg-primary/25" :style="style(p.planned_start, p.planned_end)">
                                        <div class="h-full rounded" :class="barColor(p.late, p.progress >= 100)" :style="{ width: p.progress + '%' }"></div>
                                    </div>
                                    <div class="absolute inset-y-0 w-px bg-red-500" :style="{ left: todayLeft + '%' }"></div>
                                </div>
                            </div>
                            <div v-for="k in p.tasks" :key="k.id" class="flex items-center border-b">
                                <div class="w-56 shrink-0 truncate py-0.5 pl-4 pr-2 text-muted-foreground" :title="k.title">{{ k.title }}</div>
                                <div class="relative h-5 flex-1">
                                    <div class="absolute top-1 h-3 rounded bg-primary/20" :style="style(k.planned_start, k.planned_end)">
                                        <div class="h-full rounded" :class="barColor(k.late, k.state === 'done')" :style="{ width: k.progress + '%' }"></div>
                                    </div>
                                    <div class="absolute inset-y-0 w-px bg-red-500" :style="{ left: todayLeft + '%' }"></div>
                                </div>
                            </div>
                        </template>
                    </div>
                    <p class="mt-2 text-xs text-muted-foreground">{{ t('cons.gantt_legend') }}</p>
                </CardContent>
            </Card>

            <!-- phases and tasks -->
            <Card v-for="p in phases" :key="p.id">
                <CardHeader class="flex-row flex-wrap items-center justify-between gap-2">
                    <div>
                        <CardTitle class="text-base">{{ p.name }}<span v-if="p.late" class="ml-2 rounded-full bg-red-100 px-2 py-0.5 text-xs font-normal text-red-800">{{ t('cons.late') }}</span></CardTitle>
                        <p class="text-xs text-muted-foreground">{{ p.planned_start ?? '—' }} → {{ p.planned_end ?? '—' }} · {{ t('cons.weight') }} {{ p.weight }} · {{ p.progress }}%</p>
                    </div>
                    <div v-if="project.open && (can('construction.schedule.add_task') || can('construction.schedule.edit') || can('construction.schedule.delete'))" class="flex gap-1">
                        <Button v-if="can('construction.schedule.add_task')" size="sm" variant="outline" @click="openTask(p, null)">{{ t('cons.add_task') }}</Button>
                        <Button v-if="can('construction.schedule.edit')" size="sm" variant="outline" @click="openPhase(p)">{{ t('common.edit') }}</Button>
                        <Button v-if="can('construction.schedule.delete')" size="sm" variant="ghost" class="text-red-600" @click="removePhase(p)">{{ t('common.delete') }}</Button>
                    </div>
                </CardHeader>
                <CardContent class="pt-0">
                    <div class="mb-3 h-1.5 overflow-hidden rounded-full bg-muted"><div class="h-full rounded-full" :class="barColor(p.late, p.progress >= 100)" :style="{ width: p.progress + '%' }"></div></div>
                    <table v-if="p.tasks.length" class="w-full text-sm">
                        <tbody>
                            <tr v-for="k in p.tasks" :key="k.id" class="border-b last:border-0">
                                <td class="py-2 pr-3">
                                    <div class="font-medium">{{ k.title }}
                                        <span v-if="k.late" class="ml-1 rounded-full bg-red-100 px-1.5 py-0.5 text-xs font-normal text-red-800">{{ t('cons.late') }}</span>
                                        <span v-if="k.blocked" class="ml-1 rounded-full bg-amber-100 px-1.5 py-0.5 text-xs font-normal text-amber-800">{{ t('cons.blocked') }}</span>
                                    </div>
                                    <div class="text-xs text-muted-foreground">{{ [k.assignee, k.notes].filter(Boolean).join(' · ') }}</div>
                                </td>
                                <td class="whitespace-nowrap px-3 py-2 text-xs text-muted-foreground">{{ k.planned_start ?? '—' }} → {{ k.planned_end ?? '—' }}</td>
                                <td class="px-3 py-2">
                                    <input v-if="editable && can('construction.schedule.edit')" type="number" min="0" max="100" :value="k.progress" class="w-16 rounded border bg-background px-1 py-0.5 text-right text-sm" @change="setProgress(k, ($event.target as HTMLInputElement).value)" />
                                    <span v-else>{{ k.progress }}</span> %
                                </td>
                                <td v-if="project.open" class="whitespace-nowrap py-2 pl-3 text-right">
                                    <Button v-if="can('construction.schedule.edit')" size="sm" variant="outline" @click="openTask(p, k)">{{ t('common.edit') }}</Button>
                                    <Button v-if="can('construction.schedule.delete')" size="sm" variant="ghost" class="text-red-600" @click="removeTask(k)">{{ t('common.delete') }}</Button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <p v-else class="text-sm text-muted-foreground">{{ t('cons.no_tasks') }}</p>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
