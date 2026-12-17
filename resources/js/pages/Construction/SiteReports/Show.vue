<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    project: { id: number; code: string; name: string; open: boolean };
    report: {
        id: number; date: string; status: string; weather: string | null; work_done: string | null; labour_count: number; labour_note: string | null;
        material_note: string | null; issues: string | null; tomorrow_plan: string | null; by: string | null; submitted_at: string | null;
        reviewed_by: string | null; reviewed_at: string | null; review_note: string | null; editable: boolean;
    };
    photos: { id: number; caption: string | null; floor: string | null; lat: string | null; lng: string | null; taken_at: string | null }[];
    weather: string[];
    minPhotos: number;
    canFill: boolean;
    canReview: boolean;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('sr.title'), href: '/construction/site-reports' },
    { title: props.project.name, href: route('construction.projects.site-reports', props.project.id) },
    { title: props.report.date, href: '#' },
]);
const tone = (s: string) => (s === 'reviewed' ? 'text-green-700' : ['submitted', 'returned', 'draft'].includes(s) ? 'text-amber-600' : '');

const form = useForm({
    weather: props.report.weather ?? '',
    work_done: props.report.work_done ?? '',
    labour_count: props.report.labour_count,
    labour_note: props.report.labour_note ?? '',
    material_note: props.report.material_note ?? '',
    issues: props.report.issues ?? '',
    tomorrow_plan: props.report.tomorrow_plan ?? '',
    send: false,
});
const save = (send: boolean) => {
    form.send = send;
    form.put(route('construction.projects.site-reports.update', [props.project.id, props.report.id]), { preserveScroll: true });
};
const submit = () => router.post(route('construction.projects.site-reports.submit', [props.project.id, props.report.id]), {}, { preserveScroll: true });

const photo = useForm({ photo: null as File | null, caption: '', floor: '', lat: '' as string | number, lng: '' as string | number });
const addPhoto = () => {
    if (!photo.photo) return;
    photo.post(route('construction.projects.site-reports.photos.store', [props.project.id, props.report.id]), {
        forceFormData: true, preserveScroll: true, onSuccess: () => photo.reset(),
    });
};
const delPhoto = (id: number) => confirm(t('common.confirm_delete')) && router.delete(route('construction.projects.site-reports.photos.destroy', [props.project.id, props.report.id, id]), { preserveScroll: true });

const returning = ref(false);
const note = ref('');
const review = (decision: 'ok' | 'return') => router.post(route('construction.projects.site-reports.review', [props.project.id, props.report.id]), { decision, note: note.value }, { preserveScroll: true, onSuccess: () => (returning.value = false) });

const grabGeo = () => {
    if (!navigator.geolocation) return;
    navigator.geolocation.getCurrentPosition((pos) => {
        photo.lat = Number(pos.coords.latitude.toFixed(7));
        photo.lng = Number(pos.coords.longitude.toFixed(7));
    });
};
</script>

<template>
    <Head :title="`${t('sr.title')} ${report.date}`" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ report.date }} <span class="text-base" :class="tone(report.status)">{{ t(`sr.status.${report.status}`) }}</span></h1>
                    <p class="text-sm text-muted-foreground">{{ project.name }} · {{ report.by }}</p>
                    <p v-if="report.reviewed_by" class="text-sm text-muted-foreground">{{ t('sr.reviewed_by') }}: {{ report.reviewed_by }} · {{ report.reviewed_at }}<span v-if="report.review_note"> — {{ report.review_note }}</span></p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button v-if="canFill && report.editable" :disabled="form.processing" variant="outline" @click="save(false)">{{ t('sr.save') }}</Button>
                    <Button v-if="canFill && report.editable" :disabled="form.processing || photos.length < minPhotos" @click="report.status === 'draft' || report.status === 'returned' ? save(true) : submit()">{{ t('sr.send') }}</Button>
                    <Button v-if="canReview && report.status === 'submitted'" @click="review('ok')">{{ t('sr.review_ok') }}</Button>
                    <Button v-if="canReview && report.status === 'submitted'" variant="outline" @click="returning = !returning">{{ t('sr.review_return') }}</Button>
                    <Button as-child variant="outline"><Link :href="route('construction.projects.site-reports', project.id)">{{ t('sr.back') }}</Link></Button>
                </div>
            </div>

            <Card v-if="returning">
                <CardContent class="flex flex-wrap items-end gap-2 pt-6">
                    <FormField :label="t('sr.return_reason')" for="rn" class="min-w-64 flex-1"><Input id="rn" v-model="note" maxlength="250" /></FormField>
                    <Button :disabled="!note.trim()" @click="review('return')">{{ t('sr.review_return') }}</Button>
                </CardContent>
            </Card>

            <Card>
                <CardContent class="grid gap-4 pt-6 md:grid-cols-3">
                    <template v-if="report.editable && canFill">
                        <FormField :label="t('sr.weather')" for="w">
                            <FormSelect id="w" v-model="form.weather" :placeholder="t('common.select')"><option v-for="k in weather" :key="k" :value="k">{{ t(`sr.weathers.${k}`) }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('sr.labour_count')" for="lc"><Input id="lc" type="number" min="0" v-model="form.labour_count" /></FormField>
                        <FormField :label="t('sr.work_done')" for="wd" :error="form.errors.work_done" class="md:col-span-3"><textarea id="wd" v-model="form.work_done" rows="4" class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm" /></FormField>
                        <FormField :label="t('sr.labour_note')" for="ln" class="md:col-span-3"><Input id="ln" v-model="form.labour_note" /></FormField>
                        <FormField :label="t('sr.material_note')" for="mn" class="md:col-span-3"><textarea id="mn" v-model="form.material_note" rows="2" class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm" /></FormField>
                        <FormField :label="t('sr.issues')" for="is" class="md:col-span-3"><textarea id="is" v-model="form.issues" rows="2" class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm" /></FormField>
                        <FormField :label="t('sr.tomorrow_plan')" for="tp" class="md:col-span-3"><textarea id="tp" v-model="form.tomorrow_plan" rows="2" class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm" /></FormField>
                    </template>
                    <template v-else>
                        <div class="text-sm"><span class="text-muted-foreground">{{ t('sr.weather') }}:</span> {{ report.weather ? t(`sr.weathers.${report.weather}`) : '-' }}</div>
                        <div class="text-sm"><span class="text-muted-foreground">{{ t('sr.labour_count') }}:</span> {{ report.labour_count }}</div>
                        <div class="md:col-span-3 whitespace-pre-wrap text-sm"><div class="text-muted-foreground">{{ t('sr.work_done') }}</div>{{ report.work_done }}</div>
                        <div v-if="report.labour_note" class="md:col-span-3 text-sm"><div class="text-muted-foreground">{{ t('sr.labour_note') }}</div>{{ report.labour_note }}</div>
                        <div v-if="report.material_note" class="md:col-span-3 whitespace-pre-wrap text-sm"><div class="text-muted-foreground">{{ t('sr.material_note') }}</div>{{ report.material_note }}</div>
                        <div v-if="report.issues" class="md:col-span-3 whitespace-pre-wrap text-sm"><div class="text-muted-foreground">{{ t('sr.issues') }}</div>{{ report.issues }}</div>
                        <div v-if="report.tomorrow_plan" class="md:col-span-3 whitespace-pre-wrap text-sm"><div class="text-muted-foreground">{{ t('sr.tomorrow_plan') }}</div>{{ report.tomorrow_plan }}</div>
                    </template>
                </CardContent>
            </Card>

            <div>
                <h2 class="mb-2 text-lg font-medium">{{ t('sr.photos') }} <span class="text-sm font-normal text-muted-foreground">({{ photos.length }}/{{ minPhotos }})</span></h2>
                <p v-if="form.errors.photos || photo.errors.photos" class="mb-2 text-sm text-red-600">{{ form.errors.photos || photo.errors.photos }}</p>
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    <a v-for="p in photos" :key="p.id" :href="route('construction.projects.site-reports.photos.show', [project.id, report.id, p.id])" target="_blank" class="relative overflow-hidden rounded-md border">
                        <img :src="route('construction.projects.site-reports.photos.show', [project.id, report.id, p.id])" :alt="p.caption ?? ''" class="aspect-video w-full object-cover" />
                        <div class="p-2 text-xs">{{ p.caption || p.floor || p.taken_at }}</div>
                        <Button v-if="report.editable && canFill" type="button" size="sm" variant="outline" class="absolute right-2 top-2" @click.prevent="delPhoto(p.id)">×</Button>
                    </a>
                </div>
                <Card v-if="report.editable && canFill" class="mt-3">
                    <CardContent class="grid gap-3 pt-6 md:grid-cols-4">
                        <FormField :label="t('sr.add_photo')" for="ph" :error="photo.errors.photo" class="md:col-span-2"><Input id="ph" type="file" accept="image/*" @input="photo.photo = ($event.target as HTMLInputElement).files?.[0] ?? null" /></FormField>
                        <FormField :label="t('sr.caption')" for="cap"><Input id="cap" v-model="photo.caption" maxlength="120" /></FormField>
                        <FormField :label="t('sr.floor')" for="fl"><Input id="fl" v-model="photo.floor" maxlength="40" /></FormField>
                        <div class="flex items-end gap-2 md:col-span-4">
                            <Button type="button" variant="outline" size="sm" @click="grabGeo">{{ t('sr.geo') }}</Button>
                            <span v-if="photo.lat" class="text-xs text-muted-foreground">{{ photo.lat }}, {{ photo.lng }}</span>
                            <Button :disabled="photo.processing || !photo.photo" @click="addPhoto">{{ t('sr.add_photo') }}</Button>
                        </div>
                    </CardContent>
                </Card>
            </div>
        </div>
    </AppLayout>
</template>
