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

interface Notice {
    id: number;
    title: string;
    body: string;
    building_id: number | null;
    starts_on: string;
    ends_on: string | null;
    is_pinned: boolean;
}

const props = defineProps<{
    notice: Notice | null;
    buildings: { id: number; name: string }[];
    canAll: boolean;
    today: string;
}>();

const { t } = useI18n();
const editing = computed(() => props.notice !== null);

const form = useForm({
    building_id: props.notice?.building_id ? String(props.notice.building_id) : '',
    title: props.notice?.title ?? '',
    body: props.notice?.body ?? '',
    starts_on: props.notice?.starts_on ?? props.today,
    ends_on: props.notice?.ends_on ?? '',
    is_pinned: props.notice?.is_pinned ?? false,
});

const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.notices'), href: '/rental/notices' },
    { title: editing.value ? t('notices.edit') : t('notices.add'), href: '#' },
]);

const submit = () => {
    if (props.notice) form.put(route('rental.notices.update', props.notice.id));
    else form.post(route('rental.notices.store'));
};
</script>

<template>
    <Head :title="editing ? t('notices.edit') : t('notices.add')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <form class="flex flex-col gap-4 p-4" @submit.prevent="submit">
            <h1 class="text-2xl font-semibold">{{ editing ? t('notices.edit') : t('notices.add') }}</h1>

            <Card>
                <CardContent class="grid gap-4 pt-6 md:grid-cols-2">
                    <FormField :label="t('units.building')" for="building_id" :error="form.errors.building_id">
                        <FormSelect id="building_id" v-model="form.building_id" :placeholder="canAll ? t('notices.all_buildings') : t('common.select')" :required="!canAll">
                            <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('notices.title')" for="title" :error="form.errors.title">
                        <Input id="title" v-model="form.title" maxlength="150" required />
                    </FormField>
                    <FormField :label="t('notices.body')" for="body" :error="form.errors.body" class="md:col-span-2">
                        <textarea id="body" v-model="form.body" rows="5" maxlength="2000" required class="w-full rounded-md border bg-background px-3 py-2 text-sm" />
                    </FormField>
                    <FormField :label="t('notices.starts_on')" for="starts_on" :error="form.errors.starts_on">
                        <Input id="starts_on" type="date" v-model="form.starts_on" required />
                    </FormField>
                    <FormField :label="t('notices.ends_on')" for="ends_on" :error="form.errors.ends_on">
                        <Input id="ends_on" type="date" :min="form.starts_on" v-model="form.ends_on" />
                    </FormField>
                    <label class="flex items-center gap-2 text-sm md:col-span-2">
                        <input type="checkbox" v-model="form.is_pinned" />
                        {{ t('notices.pinned') }}
                    </label>
                </CardContent>
            </Card>

            <div class="flex gap-2">
                <Button type="submit" :disabled="form.processing">{{ editing ? t('common.save') : t('notices.post') }}</Button>
                <Button as-child variant="outline"><Link :href="route('rental.notices.index')">{{ t('common.close') }}</Link></Button>
            </div>
        </form>
    </AppLayout>
</template>
