<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    project: { id: number; code: string; name: string };
    report: null;
    date: string;
    weather: string[];
    minPhotos: number;
    today: string;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('sr.title'), href: '/construction/site-reports' },
    { title: props.project.name, href: route('construction.projects.site-reports', props.project.id) },
    { title: t('sr.fill'), href: '#' },
]);
const form = useForm({
    report_date: props.date,
    weather: '',
    work_done: '',
    labour_count: '' as string | number,
    labour_note: '',
    material_note: '',
    issues: '',
    tomorrow_plan: '',
    send: false,
});
const submit = (send: boolean) => {
    form.send = send;
    form.post(route('construction.projects.site-reports.store', props.project.id));
};
</script>

<template>
    <Head :title="t('sr.fill')" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">{{ t('sr.fill') }}<span class="ml-2 text-base font-normal text-muted-foreground">{{ project.name }}</span></h1>
            <p class="text-sm text-muted-foreground">{{ t('sr.min_photos', { n: minPhotos }) }}</p>
            <form class="flex flex-col gap-4" @submit.prevent="submit(false)">
                <Card>
                    <CardContent class="grid gap-4 pt-6 md:grid-cols-3">
                        <FormField :label="t('sr.date')" for="d" :error="form.errors.report_date"><Input id="d" type="date" :max="today" v-model="form.report_date" /></FormField>
                        <FormField :label="t('sr.weather')" for="w" :error="form.errors.weather">
                            <FormSelect id="w" v-model="form.weather" :placeholder="t('common.select')"><option v-for="k in weather" :key="k" :value="k">{{ t(`sr.weathers.${k}`) }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('sr.labour_count')" for="lc" :error="form.errors.labour_count"><Input id="lc" type="number" min="0" v-model="form.labour_count" /></FormField>
                        <FormField :label="t('sr.work_done')" for="wd" :error="form.errors.work_done" class="md:col-span-3"><textarea id="wd" v-model="form.work_done" rows="4" class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm" /></FormField>
                        <FormField :label="t('sr.labour_note')" for="ln" class="md:col-span-3"><Input id="ln" v-model="form.labour_note" maxlength="250" /></FormField>
                        <FormField :label="t('sr.material_note')" for="mn" class="md:col-span-3"><textarea id="mn" v-model="form.material_note" rows="2" class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm" /></FormField>
                        <FormField :label="t('sr.issues')" for="is" class="md:col-span-3"><textarea id="is" v-model="form.issues" rows="2" class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm" /></FormField>
                        <FormField :label="t('sr.tomorrow_plan')" for="tp" class="md:col-span-3"><textarea id="tp" v-model="form.tomorrow_plan" rows="2" class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm" /></FormField>
                    </CardContent>
                </Card>
                <div class="flex gap-2">
                    <Button type="submit" variant="outline" :disabled="form.processing">{{ t('sr.save') }}</Button>
                    <Button type="button" :disabled="form.processing" @click="submit(true)">{{ t('sr.send') }}</Button>
                    <Button as-child variant="outline"><Link :href="route('construction.projects.site-reports', project.id)">{{ t('common.cancel') }}</Link></Button>
                </div>
            </form>
        </div>
    </AppLayout>
</template>
