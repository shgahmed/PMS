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
    recurring: Record<string, any> | null;
    buildings: { id: number; name: string }[];
    categories: { id: number; name: string; name_bn: string | null; type: string }[];
    vendors: { id: number; name: string }[];
    methods: string[];
    frequencies: string[];
    seesAll: boolean;
    today: string;
}>();

const { t, locale } = useI18n();
const editing = computed(() => props.recurring !== null);
const started = computed(() => !!props.recurring?.started);
const title = computed(() => (editing.value ? t('recurring.edit') : t('recurring.add')));
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.recurring'), href: '/recurring-expenses' },
    { title: title.value, href: '#' },
]);

const r = props.recurring;
const form = useForm({
    building_id: (r?.building_id ?? (props.seesAll ? '' : (props.buildings[0]?.id ?? ''))) as number | string,
    category_id: (r?.category_id ?? '') as number | string,
    vendor_id: (r?.vendor_id ?? '') as number | string,
    description: r?.description ?? '',
    amount: r?.amount ?? '',
    payment_method: r?.payment_method ?? 'cash',
    frequency: r?.frequency ?? 'monthly',
    day_of_month: r?.day_of_month ?? 1,
    start_on: r?.start_on ?? props.today,
    end_on: r?.end_on ?? '',
    auto_approve: r?.auto_approve ?? false,
    notes: r?.notes ?? '',
});

const catName = (c: { name: string; name_bn: string | null }) => (locale.value === 'bn' && c.name_bn ? c.name_bn : c.name);
const submit = () => {
    if (editing.value) form.put(route('core.recurring.update', props.recurring!.id));
    else form.post(route('core.recurring.store'));
};
</script>

<template>
    <Head :title="title" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <form class="flex flex-col gap-4 p-4" @submit.prevent="submit">
            <h1 class="text-2xl font-semibold">{{ title }}</h1>

            <Card>
                <CardContent class="grid gap-4 pt-6 md:grid-cols-2">
                    <FormField :label="t('expenses.description')" for="description" :error="form.errors.description" class="md:col-span-2"><Input id="description" v-model="form.description" required /></FormField>
                    <FormField :label="t('units.building')" for="building_id" :error="form.errors.building_id">
                        <FormSelect id="building_id" v-model="form.building_id" :placeholder="seesAll ? t('expenses.head_office') : t('common.select')">
                            <option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('expenses.category')" for="category_id" :error="form.errors.category_id">
                        <FormSelect id="category_id" v-model="form.category_id" :placeholder="t('common.select')">
                            <option v-for="c in categories" :key="c.id" :value="c.id">{{ catName(c) }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('expenses.vendor')" for="vendor_id" :error="form.errors.vendor_id">
                        <FormSelect id="vendor_id" v-model="form.vendor_id" :placeholder="t('expenses.no_vendor')">
                            <option v-for="v in vendors" :key="v.id" :value="v.id">{{ v.name }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('leases.amount')" for="amount" :error="form.errors.amount"><Input id="amount" type="number" step="0.01" min="0" v-model="form.amount" required /></FormField>
                    <FormField :label="t('expenses.payment_method')" for="payment_method" :error="form.errors.payment_method">
                        <FormSelect id="payment_method" v-model="form.payment_method">
                            <option v-for="m in methods" :key="m" :value="m">{{ t(`enums.expense_method.${m}`) }}</option>
                        </FormSelect>
                    </FormField>

                    <FormField :label="t('recurring.repeats')" for="frequency" :error="form.errors.frequency">
                        <FormSelect id="frequency" v-model="form.frequency">
                            <option v-for="f in frequencies" :key="f" :value="f">{{ t(`enums.recurring_frequency.${f}`) }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('recurring.day')" for="day_of_month" :error="form.errors.day_of_month">
                        <Input id="day_of_month" type="number" min="1" max="31" v-model="form.day_of_month" required />
                        <p class="text-xs text-muted-foreground">{{ t('recurring.day_hint') }}</p>
                    </FormField>
                    <FormField :label="t('recurring.start')" for="start_on" :error="form.errors.start_on">
                        <Input id="start_on" type="date" :min="started ? undefined : today" v-model="form.start_on" :disabled="started" required />
                    </FormField>
                    <FormField :label="t('recurring.end')" for="end_on" :error="form.errors.end_on">
                        <Input id="end_on" type="date" v-model="form.end_on" />
                        <p class="text-xs text-muted-foreground">{{ t('recurring.end_hint') }}</p>
                    </FormField>

                    <label class="flex items-start gap-2 text-sm md:col-span-2">
                        <input type="checkbox" v-model="form.auto_approve" class="mt-1" />
                        <span>
                            {{ t('recurring.auto_approve') }}
                            <span class="block text-xs text-muted-foreground">{{ t('recurring.auto_approve_hint') }}</span>
                        </span>
                    </label>

                    <FormField :label="t('common.notes')" for="notes" :error="form.errors.notes" class="md:col-span-2"><Input id="notes" v-model="form.notes" /></FormField>
                </CardContent>
            </Card>

            <div class="flex gap-2">
                <Button type="submit" :disabled="form.processing">{{ t('common.save') }}</Button>
                <Button as-child variant="outline"><Link :href="route('core.recurring.index')">{{ t('common.cancel') }}</Link></Button>
            </div>
        </form>
    </AppLayout>
</template>
