<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

interface PreviewRow {
    line: number;
    errors: string[];
    data: Record<string, string | number | null>;
}

const props = defineProps<{
    type: 'units' | 'tenants' | 'buildings' | 'land' | 'vehicle' | 'machine' | 'assets' | 'staff';
    routePrefix: 'rental.import' | 'core.import' | 'rental.assets.import' | 'core.staff.import';
    columns: { name: string; required: boolean; example: string }[];
    preview: { token: string; missing: string[]; unknown: string[]; ok: number; bad: number; rows: PreviewRow[] } | null;
    problem: string | null;
    maxRows: number;
}>();

const { t } = useI18n();
const page = usePage();
const listRoute = computed(() => {
    if (props.type === 'units') return 'rental.units.index';
    if (props.type === 'tenants') return 'rental.tenants.index';
    if (props.type === 'buildings') return 'rental.buildings.index';
    if (props.type === 'assets') return 'rental.assets.index';
    if (props.type === 'staff') return 'core.staff.create';
    return 'core.properties.index';
});
const excelFile = computed(() => props.type === 'assets' || props.type === 'staff');
const backHref = computed(() => {
    if (['vehicle', 'machine'].includes(props.type)) return route('core.properties.create', { kind: props.type });
    return route(listRoute.value);
});
const importRoute = (name: string, params: Record<string, string> = {}) =>
    excelFile.value ? route(`${props.routePrefix}.${name}`, params) : route(`${props.routePrefix}.${name}`, { type: props.type, ...params });
const title = computed(() => t(`import.title_${props.type}`));
const backLabel = computed(() => {
    if (props.type === 'buildings') return t('nav.rental.buildings');
    if (props.type === 'assets') return t('nav.rental.assets');
    if (props.type === 'staff') return t('nav.core.staff');
    if (['land', 'vehicle', 'machine'].includes(props.type)) return t('props.title');
    return t(`nav.rental.${props.type}`);
});
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: backLabel.value, href: backHref.value },
    { title: title.value, href: '#' },
]);

const errors = computed(() => Object.values((page.props.errors ?? {}) as Record<string, string>));
const shownColumns = computed(() => (props.preview?.rows[0] ? Object.keys(props.preview.rows[0].data) : []));

const form = useForm<{ file: File | null }>({ file: null });
const upload = () => form.post(importRoute('preview'), { forceFormData: true });

const commitForm = useForm({ token: props.preview?.token ?? '' });
const commit = () => {
    if (!props.preview) return;
    commitForm.token = props.preview.token;
    if (confirm(t('import.confirm', { n: props.preview.ok }))) commitForm.post(importRoute('commit'));
};
const startOver = () => router.get(importRoute('show'));
</script>

<template>
    <Head :title="title" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ title }}</h1>
                    <p class="text-sm text-muted-foreground">{{ excelFile ? t('import.subtitle_excel', { max: maxRows }) : t('import.subtitle', { max: maxRows }) }}</p>
                </div>
                <Button as-child variant="outline"><Link :href="backHref">{{ t('common.back') }}</Link></Button>
            </div>

            <p v-if="problem" class="rounded-md bg-red-100 px-3 py-2 text-sm text-red-800">{{ problem }}</p>
            <p v-for="(m, i) in errors" :key="i" class="rounded-md bg-red-100 px-3 py-2 text-sm text-red-800">{{ m }}</p>

            <!-- step 1: the file -->
            <Card v-if="!preview">
                <CardHeader class="pb-2"><CardTitle class="text-base">{{ t('import.step1') }}</CardTitle></CardHeader>
                <CardContent class="flex flex-col gap-4">
                    <ol class="list-decimal space-y-1 pl-5 text-sm">
                        <li>
                            <a :href="importRoute('template')" class="underline">{{ t('import.download') }}</a>
                            {{ t('import.fill_hint') }}
                        </li>
                        <li>{{ excelFile ? t('import.save_hint_excel') : t('import.save_hint') }}</li>
                        <li>{{ t('import.upload_hint') }}</li>
                    </ol>

                    <form class="flex flex-wrap items-center gap-3" @submit.prevent="upload">
                        <input type="file" :accept="excelFile ? '.xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv' : '.csv,text/csv,text/plain'" class="text-sm" @change="form.file = ($event.target as HTMLInputElement).files?.[0] ?? null" />
                        <Button type="submit" :disabled="!form.file || form.processing">{{ t('import.check') }}</Button>
                    </form>

                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left">
                                <tr>
                                    <th class="px-3 py-2">{{ t('import.column') }}</th>
                                    <th class="px-3 py-2">{{ t('import.required') }}</th>
                                    <th class="px-3 py-2">{{ t('import.example') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="c in columns" :key="c.name" class="border-b last:border-0">
                                    <td class="px-3 py-1.5 font-mono text-xs">{{ c.name }}</td>
                                    <td class="px-3 py-1.5">{{ c.required ? t('import.yes') : '' }}</td>
                                    <td class="px-3 py-1.5 text-muted-foreground">{{ c.example }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p class="text-xs text-muted-foreground">{{ t(`import.notes_${type}`, t('import.notes_records')) }}</p>
                </CardContent>
            </Card>

            <!-- step 2: what we found -->
            <template v-else>
                <p v-if="preview.missing.length" class="rounded-md bg-red-100 px-3 py-2 text-sm text-red-800">{{ t('import.missing', { cols: preview.missing.join(', ') }) }}</p>
                <p v-if="preview.unknown.length" class="rounded-md bg-amber-100 px-3 py-2 text-sm text-amber-900">{{ t('import.unknown', { cols: preview.unknown.join(', ') }) }}</p>

                <div class="grid gap-3 md:grid-cols-3">
                    <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('import.rows_ok') }}</div><div class="text-xl font-semibold text-green-700">{{ preview.ok }}</div></CardContent></Card>
                    <Card :class="{ 'border-red-400': preview.bad > 0 }"><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('import.rows_bad') }}</div><div class="text-xl font-semibold" :class="preview.bad ? 'text-red-700' : ''">{{ preview.bad }}</div></CardContent></Card>
                </div>

                <div class="flex flex-wrap gap-2">
                    <Button :disabled="preview.ok === 0 || commitForm.processing || preview.missing.length > 0" @click="commit">{{ t('import.do_import', { n: preview.ok }) }}</Button>
                    <Button variant="outline" @click="startOver">{{ t('import.other_file') }}</Button>
                </div>
                <p v-if="preview.bad > 0 && preview.ok > 0" class="text-xs text-muted-foreground">{{ t('import.skip_hint') }}</p>

                <Card>
                    <CardContent class="overflow-x-auto p-0">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/50 text-left">
                                <tr>
                                    <th class="px-3 py-2">{{ t('import.line') }}</th>
                                    <th v-for="k in shownColumns" :key="k" class="px-3 py-2">{{ k }}</th>
                                    <th class="px-3 py-2">{{ t('common.status') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="r in preview.rows" :key="r.line" class="border-b last:border-0" :class="r.errors.length ? 'bg-red-50' : ''">
                                    <td class="px-3 py-1.5">{{ r.line }}</td>
                                    <td v-for="k in shownColumns" :key="k" class="px-3 py-1.5">{{ r.data[k] }}</td>
                                    <td class="px-3 py-1.5">
                                        <span v-if="!r.errors.length" class="text-green-700">{{ t('import.ok') }}</span>
                                        <ul v-else class="list-disc pl-4 text-red-700">
                                            <li v-for="(e, i) in r.errors" :key="i">{{ e }}</li>
                                        </ul>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </CardContent>
                </Card>
            </template>
        </div>
    </AppLayout>
</template>
