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
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

interface Cat {
    id: number;
    name: string;
    name_bn: string | null;
    type: string;
    module: string;
    is_active: boolean;
    expenses_count: number;
}

defineProps<{ categories: Cat[]; types: string[] }>();

const { t, locale } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.expenses'), href: '/expenses' },
    { title: t('expenses.categories'), href: '#' },
]);

const form = useForm({ name: '', name_bn: '', type: 'operating' });
const add = () => form.post(route('core.expenses.categories.store'), { preserveScroll: true, onSuccess: () => form.reset('name', 'name_bn') });

const toggle = (c: Cat) => router.put(route('core.expenses.categories.update', c.id), { name: c.name, name_bn: c.name_bn, is_active: !c.is_active }, { preserveScroll: true });
const label = (c: Cat) => (locale.value === 'bn' && c.name_bn ? c.name_bn : c.name);
</script>

<template>
    <Head :title="t('expenses.categories')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex items-center justify-between">
                <h1 class="text-2xl font-semibold">{{ t('expenses.categories') }}</h1>
                <Button as-child variant="outline"><Link :href="route('core.expenses.index')">{{ t('common.back') }}</Link></Button>
            </div>

            <Card>
                <CardHeader><CardTitle>{{ t('expenses.add_category') }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="grid items-end gap-3 md:grid-cols-4" @submit.prevent="add">
                        <FormField :label="t('common.name')" for="c_name" :error="form.errors.name"><Input id="c_name" v-model="form.name" required /></FormField>
                        <FormField :label="t('expenses.name_bn')" for="c_bn" :error="form.errors.name_bn"><Input id="c_bn" v-model="form.name_bn" /></FormField>
                        <FormField :label="t('expenses.category_kind')" for="c_type" :error="form.errors.type">
                            <FormSelect id="c_type" v-model="form.type">
                                <option v-for="o in types" :key="o" :value="o">{{ t(`enums.category_type.${o}`) }}</option>
                            </FormSelect>
                        </FormField>
                        <Button v-if="can('core.expenses.add_category')" type="submit" :disabled="form.processing">{{ t('common.add') }}</Button>
                    </form>
                    <p class="mt-2 text-xs text-muted-foreground">{{ t('expenses.capital_hint') }}</p>
                </CardContent>
            </Card>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('common.name') }}</th>
                                <th class="px-4 py-2">{{ t('expenses.category_kind') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('nav.core.expenses') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="c in categories" :key="c.id" class="border-b last:border-0" :class="{ 'text-muted-foreground': !c.is_active }">
                                <td class="px-4 py-2">{{ label(c) }}</td>
                                <td class="px-4 py-2">{{ t(`enums.category_type.${c.type}`) }}</td>
                                <td class="px-4 py-2 text-right">{{ c.expenses_count }}</td>
                                <td class="px-4 py-2 text-right">
                                    <Button v-if="can('core.expenses.toggle_category')" size="sm" variant="outline" @click="toggle(c)">{{ c.is_active ? t('expenses.switch_off') : t('expenses.switch_on') }}</Button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
