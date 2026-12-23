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
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface Row {
    id: number;
    title: string;
    body: string;
    building_id: number | null;
    building: string | null;
    starts_on: string;
    ends_on: string | null;
    is_pinned: boolean;
    live: boolean;
    by: string | null;
}

const props = defineProps<{
    rows: Row[];
    buildings: { id: number; name: string }[];
    filters: { view: string; building_id: string | number };
    canManage: boolean;
    canAll: boolean;
    today: string;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.notices'), href: '/rental/notices' },
]);

const f = reactive({ view: props.filters.view, building_id: String(props.filters.building_id ?? '') });
watch(f, () => {
    const query: Record<string, string> = { view: f.view };
    if (f.building_id) query.building_id = f.building_id;
    router.get(route('rental.notices.index'), query, { preserveState: true, replace: true });
});

const editing = ref<number | null>(null);
const blank = () => ({ building_id: '' as string, title: '', body: '', starts_on: props.today, ends_on: '', is_pinned: false });
const form = useForm(blank());

const edit = (r: Row) => {
    editing.value = r.id;
    form.defaults({ building_id: r.building_id ? String(r.building_id) : '', title: r.title, body: r.body, starts_on: r.starts_on, ends_on: r.ends_on ?? '', is_pinned: r.is_pinned }).reset();
    window.scrollTo({ top: 0, behavior: 'smooth' });
};
const cancel = () => {
    editing.value = null;
    form.defaults(blank()).reset();
};
const done = () => cancel();
const save = () => {
    const opts = { preserveScroll: true, onSuccess: done };
    editing.value ? form.put(route('rental.notices.update', editing.value), opts) : form.post(route('rental.notices.store'), opts);
};
const remove = (r: Row) => window.confirm(t('notices.confirm_delete')) && router.delete(route('rental.notices.destroy', r.id), { preserveScroll: true });
</script>

<template>
    <Head :title="t('nav.rental.notices')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">{{ t('nav.rental.notices') }}</h1>

            <Card v-if="editing ? can('rental.notices.edit') : can('rental.notices.add')">
                <CardHeader><CardTitle>{{ editing ? t('notices.edit') : t('notices.new') }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="grid gap-3 md:grid-cols-4" @submit.prevent="save">
                        <FormField :label="t('units.building')" for="n_b" :error="form.errors.building_id">
                            <FormSelect id="n_b" v-model="form.building_id" :placeholder="canAll ? t('notices.all_buildings') : t('common.select')" :required="!canAll">
                                <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('notices.title')" for="n_t" :error="form.errors.title" class="md:col-span-3"><Input id="n_t" v-model="form.title" maxlength="150" required /></FormField>
                        <FormField :label="t('notices.body')" for="n_body" :error="form.errors.body" class="md:col-span-4">
                            <textarea id="n_body" v-model="form.body" rows="3" maxlength="2000" required class="w-full rounded-md border bg-background px-3 py-2 text-sm" />
                        </FormField>
                        <FormField :label="t('notices.starts_on')" for="n_s" :error="form.errors.starts_on"><Input id="n_s" type="date" v-model="form.starts_on" required /></FormField>
                        <FormField :label="t('notices.ends_on')" for="n_e" :error="form.errors.ends_on"><Input id="n_e" type="date" :min="form.starts_on" v-model="form.ends_on" /></FormField>
                        <label class="flex items-center gap-2 pt-6 text-sm"><input type="checkbox" v-model="form.is_pinned" /> {{ t('notices.pinned') }}</label>
                        <div class="flex items-end gap-2">
                            <Button v-if="editing ? can('rental.notices.edit') : can('rental.notices.add')" type="submit" :disabled="form.processing">{{ editing ? t('common.save') : t('notices.post') }}</Button>
                            <Button v-if="editing" type="button" variant="ghost" @click="cancel">{{ t('common.cancel') }}</Button>
                        </div>
                    </form>
                </CardContent>
            </Card>

            <div class="grid gap-3 md:grid-cols-4">
                <FormSelect v-model="f.view">
                    <option value="live">{{ t('notices.view_live') }}</option>
                    <option value="all">{{ t('notices.view_all') }}</option>
                </FormSelect>
                <FormSelect v-model="f.building_id" :placeholder="t('common.all_buildings')">
                    <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                </FormSelect>
            </div>

            <div class="grid gap-3 md:grid-cols-2">
                <Card v-for="r in rows" :key="r.id" :class="{ 'opacity-60': !r.live, 'border-amber-400': r.is_pinned }">
                    <CardHeader class="pb-2">
                        <CardTitle class="flex items-start justify-between gap-2 text-base">
                            <span>{{ r.is_pinned ? '📌 ' : '' }}{{ r.title }}</span>
                            <span class="shrink-0 rounded-full bg-muted px-2 py-0.5 text-xs font-normal">{{ r.building ?? t('notices.all_buildings') }}</span>
                        </CardTitle>
                    </CardHeader>
                    <CardContent class="flex flex-col gap-2 text-sm">
                        <p class="whitespace-pre-line">{{ r.body }}</p>
                        <p class="text-xs text-muted-foreground">
                            {{ r.starts_on }}<template v-if="r.ends_on"> → {{ r.ends_on }}</template>
                            <template v-if="!r.live"> · {{ t('notices.not_live') }}</template>
                            <template v-if="r.by"> · {{ r.by }}</template>
                        </p>
                        <div v-if="can('rental.notices.edit') || can('rental.notices.delete')" class="flex gap-2">
                            <Button v-if="can('rental.notices.edit')" size="sm" variant="outline" @click="edit(r)">{{ t('common.edit') }}</Button>
                            <Button v-if="can('rental.notices.delete')" size="sm" variant="ghost" @click="remove(r)">{{ t('common.delete') }}</Button>
                        </div>
                    </CardContent>
                </Card>
                <p v-if="rows.length === 0" class="col-span-2 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</p>
            </div>
        </div>
    </AppLayout>
</template>
