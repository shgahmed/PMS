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
    template: Record<string, any> | null;
    buildings: { id: number; name: string }[];
    seesAll: boolean;
    frequencies: string[];
    inputTypes: string[];
    priorities: string[];
    roles: string[];
}>();

const { t } = useI18n();
const editing = computed(() => props.template !== null);
const title = computed(() => (editing.value ? t('common.edit') : t('checklist.add_template')));
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.checklist'), href: '/rental/checklist' },
    { title: t('checklist.templates'), href: '/rental/checklist/templates' },
    { title: title.value, href: '#' },
]);

const x = props.template;
const form = useForm({
    building_id: (x?.building_id ?? (props.seesAll || props.buildings.length !== 1 ? '' : props.buildings[0].id)) as number | string,
    title: x?.title ?? '',
    title_bn: x?.title_bn ?? '',
    description: x?.description ?? '',
    frequency: x?.frequency ?? 'daily',
    weekday: x?.weekday ?? 6,
    day_of_month: x?.day_of_month ?? 1,
    start_time: x?.start_time ?? '',
    end_time: x?.end_time ?? '',
    role: x?.role ?? 'caretaker',
    input_type: x?.input_type ?? 'check',
    input_label: x?.input_label ?? '',
    photo_required: x?.photo_required ?? false,
    priority: x?.priority ?? 'normal',
    sort_order: x?.sort_order ?? 0,
    is_active: x?.is_active ?? true,
});

const submit = () => (editing.value ? form.put(route('rental.checklist.templates.update', props.template!.id)) : form.post(route('rental.checklist.templates.store')));
</script>

<template>
    <Head :title="title" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <form class="flex flex-col gap-4 p-4" @submit.prevent="submit">
            <h1 class="text-2xl font-semibold">{{ title }}</h1>

            <Card>
                <CardContent class="grid gap-4 pt-6 md:grid-cols-2">
                    <FormField :label="t('units.building')" for="building_id" :error="form.errors.building_id">
                        <FormSelect id="building_id" v-model="form.building_id" :placeholder="seesAll ? t('common.all_buildings') : t('common.select')">
                            <option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('checklist.priority')" for="priority" :error="form.errors.priority">
                        <FormSelect id="priority" v-model="form.priority">
                            <option v-for="o in priorities" :key="o" :value="o">{{ t(`enums.task_priority.${o}`) }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('checklist.title_en')" for="title" :error="form.errors.title"><Input id="title" v-model="form.title" required /></FormField>
                    <FormField :label="t('checklist.title_bn')" for="title_bn" :error="form.errors.title_bn"><Input id="title_bn" v-model="form.title_bn" /></FormField>
                    <FormField :label="t('checklist.description')" for="description" :error="form.errors.description" class="md:col-span-2"><Input id="description" v-model="form.description" /></FormField>

                    <FormField :label="t('checklist.frequency')" for="frequency" :error="form.errors.frequency">
                        <FormSelect id="frequency" v-model="form.frequency">
                            <option v-for="o in frequencies" :key="o" :value="o">{{ t(`enums.task_frequency.${o}`) }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField v-if="form.frequency === 'weekly'" :label="t('checklist.weekday')" for="weekday" :error="form.errors.weekday">
                        <FormSelect id="weekday" v-model="form.weekday">
                            <option v-for="d in [0, 1, 2, 3, 4, 5, 6]" :key="d" :value="d">{{ t(`enums.weekday.${d}`) }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField v-if="form.frequency === 'monthly'" :label="t('checklist.day_of_month')" for="day_of_month" :error="form.errors.day_of_month">
                        <Input id="day_of_month" type="number" min="1" max="31" v-model="form.day_of_month" />
                    </FormField>

                    <FormField :label="t('checklist.start_time')" for="start_time" :error="form.errors.start_time"><Input id="start_time" type="time" v-model="form.start_time" /></FormField>
                    <FormField :label="t('checklist.end_time')" for="end_time" :error="form.errors.end_time"><Input id="end_time" type="time" v-model="form.end_time" /></FormField>

                    <FormField :label="t('checklist.role')" for="role" :error="form.errors.role">
                        <FormSelect id="role" v-model="form.role">
                            <option v-for="o in roles" :key="o" :value="o">{{ t(`enums.task_role.${o}`) }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('checklist.sort_order')" for="sort_order" :error="form.errors.sort_order"><Input id="sort_order" type="number" min="0" v-model="form.sort_order" /></FormField>

                    <FormField :label="t('checklist.input')" for="input_type" :error="form.errors.input_type">
                        <FormSelect id="input_type" v-model="form.input_type">
                            <option v-for="o in inputTypes" :key="o" :value="o">{{ t(`enums.task_input.${o}`) }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField v-if="form.input_type !== 'check'" :label="t('checklist.input_label')" for="input_label" :error="form.errors.input_label"><Input id="input_label" v-model="form.input_label" /></FormField>

                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="form.photo_required" /> {{ t('checklist.photo_required') }}</label>
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="form.is_active" /> {{ t('common.active') }}</label>
                </CardContent>
            </Card>

            <div class="flex gap-2">
                <Button type="submit" :disabled="form.processing">{{ t('common.save') }}</Button>
                <Button as-child variant="outline"><Link :href="route('rental.checklist.templates.index')">{{ t('common.cancel') }}</Link></Button>
            </div>
        </form>
    </AppLayout>
</template>
