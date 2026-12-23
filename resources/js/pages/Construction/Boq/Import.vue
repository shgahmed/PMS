<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { usePermission } from '@/composables/usePermission';
import { computed } from 'vue';

const { can } = usePermission();
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    project: { id: number; code: string; name: string };
    columns: { name: string; required: boolean; example: string }[];
    preview: {
        token: string;
        missing: string[];
        unknown: string[];
        ok: number;
        bad: number;
        total: number;
        rows: { line: number; errors: string[]; data: Record<string, string | number | null> }[];
    } | null;
    problem: string | null;
    maxRows: number;
    editable: boolean;
    hasItems: boolean;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('boq.title'), href: '/construction/boq' },
    { title: props.project.name, href: route('construction.projects.boq', props.project.id) },
    { title: t('boq.import'), href: '#' },
]);
const money = (v: string | number | null) => Number(v ?? 0).toLocaleString(undefined, { maximumFractionDigits: 2 });

const upload = useForm({ file: null as File | null });
const send = () => upload.post(route('construction.projects.boq.import.preview', props.project.id), { forceFormData: true });

const commit = useForm({ token: '', replace: false });
const run = () =>
    commit.transform((d) => ({ ...d, token: props.preview?.token ?? '' })).post(route('construction.projects.boq.import.commit', props.project.id));
const again = () => router.get(route('construction.projects.boq.import', props.project.id));
</script>

<template>
    <Head :title="t('boq.import')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('boq.import') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ project.code }} · {{ project.name }} — {{ t('boq.import_hint', { n: maxRows }) }}</p>
                </div>
                <Button as-child variant="outline" size="sm"><Link :href="route('construction.projects.boq', project.id)">{{ t('common.back') }}</Link></Button>
            </div>

            <p v-if="!editable" class="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">{{ t('boq.frozen_short') }}</p>
            <p v-if="problem" class="rounded-md border border-red-300 bg-red-50 p-3 text-sm text-red-800">{{ problem }}</p>
            <p v-if="commit.errors.file" class="rounded-md border border-red-300 bg-red-50 p-3 text-sm text-red-800">{{ commit.errors.file }}</p>

            <Card v-if="!preview && editable">
                <CardHeader><CardTitle class="text-base">{{ t('boq.step_file') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3">
                    <form class="flex flex-wrap items-center gap-3" @submit.prevent="send">
                        <input type="file" accept=".csv,.txt" required class="text-sm" @change="upload.file = ($event.target as HTMLInputElement).files?.[0] ?? null" />
                        <Button type="submit" :disabled="upload.processing">{{ t('boq.check_file') }}</Button>
                        <Button v-if="can('construction.boq.template')" as-child variant="outline"><a :href="route('construction.projects.boq.template', project.id)">{{ t('boq.template') }}</a></Button>
                    </form>
                    <p v-if="upload.errors.file" class="text-sm text-red-600">{{ upload.errors.file }}</p>
                    <div class="overflow-x-auto">
                        <table class="text-sm">
                            <thead><tr class="text-left"><th class="pr-6">{{ t('boq.column') }}</th><th class="pr-6">{{ t('boq.required') }}</th><th>{{ t('boq.example') }}</th></tr></thead>
                            <tbody>
                                <tr v-for="c in columns" :key="c.name"><td class="pr-6 font-mono text-xs">{{ c.name }}</td><td class="pr-6">{{ c.required ? t('boq.yes') : '' }}</td><td class="text-muted-foreground">{{ c.example }}</td></tr>
                            </tbody>
                        </table>
                    </div>
                </CardContent>
            </Card>

            <template v-if="preview">
                <p v-if="preview.missing.length" class="rounded-md border border-red-300 bg-red-50 p-3 text-sm text-red-800">{{ t('boq.missing', { cols: preview.missing.join(', ') }) }}</p>
                <p v-if="preview.unknown.length" class="text-sm text-muted-foreground">{{ t('boq.unknown', { cols: preview.unknown.join(', ') }) }}</p>

                <Card v-if="!preview.missing.length">
                    <CardHeader><CardTitle class="text-base">{{ t('boq.step_check') }}</CardTitle></CardHeader>
                    <CardContent class="space-y-3">
                        <div class="flex flex-wrap items-center gap-4 text-sm">
                            <span class="text-green-700">{{ t('boq.rows_ok', { n: preview.ok }) }}</span>
                            <span :class="preview.bad ? 'text-red-600' : 'text-muted-foreground'">{{ t('boq.rows_bad', { n: preview.bad }) }}</span>
                            <span>{{ t('boq.total') }}: <strong>{{ money(preview.total) }}</strong></span>
                        </div>
                        <div class="max-h-96 overflow-auto rounded-md border">
                            <table class="w-full text-sm">
                                <thead class="sticky top-0 border-b bg-muted text-left"><tr><th class="px-2 py-1">#</th><th class="px-2 py-1">{{ t('boq.description') }}</th><th class="px-2 py-1">{{ t('boq.unit') }}</th><th class="px-2 py-1 text-right">{{ t('boq.qty') }}</th><th class="px-2 py-1 text-right">{{ t('boq.rate') }}</th><th class="px-2 py-1 text-right">{{ t('boq.amount') }}</th><th class="px-2 py-1"></th></tr></thead>
                                <tbody>
                                    <tr v-for="r in preview.rows" :key="r.line" class="border-b last:border-0" :class="r.errors.length ? 'bg-red-50' : ''">
                                        <td class="px-2 py-1 text-muted-foreground">{{ r.line }}</td>
                                        <td class="px-2 py-1">{{ r.data.description }}</td>
                                        <td class="px-2 py-1">{{ r.data.unit }}</td>
                                        <td class="px-2 py-1 text-right">{{ money(r.data.qty) }}</td>
                                        <td class="px-2 py-1 text-right">{{ money(r.data.rate) }}</td>
                                        <td class="px-2 py-1 text-right">{{ money(r.data.amount) }}</td>
                                        <td class="px-2 py-1 text-xs text-red-700">{{ r.errors.join('; ') }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <form v-if="editable" class="flex flex-wrap items-center gap-3" @submit.prevent="run">
                            <label v-if="hasItems" class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="commit.replace" /> {{ t('boq.replace') }}</label>
                            <Button type="submit" :disabled="commit.processing || preview.ok === 0">{{ t('boq.import_n', { n: preview.ok }) }}</Button>
                            <Button type="button" variant="outline" @click="again">{{ t('common.cancel') }}</Button>
                        </form>
                    </CardContent>
                </Card>
                <Button v-else variant="outline" class="w-fit" @click="again">{{ t('common.back') }}</Button>
            </template>
        </div>
    </AppLayout>
</template>
