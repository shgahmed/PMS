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

type Share = { building_id: number | string; share_percent: number | string };

const props = defineProps<{
    investor: { id: number; name: string; phone: string | null; email: string | null; user_id: number | null; email_statements: boolean; is_active: boolean; note: string | null; shares: Share[] } | null;
    buildings: { id: number; name: string }[];
    users: { id: number; name: string; email: string }[];
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('investors.title'), href: route('core.investors.index') },
    { title: props.investor ? props.investor.name : t('investors.add'), href: '#' },
]);

const blank = (): Share => ({ building_id: '', share_percent: '' });
const form = useForm({
    name: props.investor?.name ?? '',
    phone: props.investor?.phone ?? '',
    email: props.investor?.email ?? '',
    user_id: (props.investor?.user_id ?? '') as number | string,
    email_statements: props.investor?.email_statements ?? true,
    is_active: props.investor?.is_active ?? true,
    note: props.investor?.note ?? '',
    shares: props.investor?.shares?.length ? props.investor.shares.map((s) => ({ ...s })) : [blank()],
});

const err = (k: string) => (form.errors as Record<string, string>)[k];
const submit = () => (props.investor ? form.put(route('core.investors.update', props.investor.id)) : form.post(route('core.investors.store')));
const total = computed(() => form.shares.reduce((s, r) => s + Number(r.share_percent || 0), 0));
</script>

<template>
    <Head :title="investor ? investor.name : t('investors.add')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <form class="flex max-w-4xl flex-col gap-4 p-4" @submit.prevent="submit">
            <h1 class="text-2xl font-semibold">{{ investor ? investor.name : t('investors.add') }}</h1>

            <Card>
                <CardContent class="grid gap-4 pt-6 md:grid-cols-2">
                    <FormField :label="t('investors.name')" for="name" :error="form.errors.name"><Input id="name" v-model="form.name" required maxlength="150" /></FormField>
                    <FormField :label="t('investors.phone')" for="phone" :error="form.errors.phone"><Input id="phone" v-model="form.phone" maxlength="30" /></FormField>
                    <FormField :label="t('investors.email')" for="email" :error="form.errors.email"><Input id="email" v-model="form.email" type="email" maxlength="150" /></FormField>
                    <FormField :label="t('investors.login_user')" for="user_id" :error="form.errors.user_id">
                        <FormSelect v-model="form.user_id" :placeholder="t('investors.no_login')">
                            <option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }} ({{ u.email }})</option>
                            <option v-if="investor?.user_id && !users.some((u) => u.id === investor?.user_id)" :value="investor.user_id">#{{ investor.user_id }}</option>
                        </FormSelect>
                        <p class="mt-1 text-xs text-muted-foreground">{{ t('investors.login_hint') }}</p>
                    </FormField>
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="form.email_statements" /> {{ t('investors.email_statements') }}</label>
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="form.is_active" /> {{ t('investors.active') }}</label>
                    <FormField :label="t('investors.note')" for="note" :error="form.errors.note" class="md:col-span-2"><Input id="note" v-model="form.note" maxlength="250" /></FormField>
                </CardContent>
            </Card>

            <Card>
                <CardContent class="pt-6">
                    <h2 class="mb-2 font-medium">{{ t('investors.buildings') }}</h2>
                    <p v-if="err('shares')" class="mb-2 rounded-md bg-red-100 px-3 py-2 text-sm text-red-800">{{ err('shares') }}</p>
                    <div v-for="(s, i) in form.shares" :key="i" class="mb-2 flex flex-wrap items-start gap-2">
                        <div class="min-w-56">
                            <FormSelect v-model="s.building_id" :placeholder="t('common.select')">
                                <option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option>
                            </FormSelect>
                            <div v-if="err(`shares.${i}.building_id`)" class="text-xs text-red-600">{{ err(`shares.${i}.building_id`) }}</div>
                        </div>
                        <div>
                            <div class="flex items-center gap-1"><Input v-model="s.share_percent" type="number" step="0.01" min="0" max="100" class="w-28 text-right" /> %</div>
                            <div v-if="err(`shares.${i}.share_percent`)" class="text-xs text-red-600">{{ err(`shares.${i}.share_percent`) }}</div>
                        </div>
                        <Button type="button" variant="ghost" size="sm" @click="form.shares.splice(i, 1)">✕</Button>
                    </div>
                    <div class="mt-2 flex items-center gap-3">
                        <Button type="button" variant="outline" size="sm" @click="form.shares.push(blank())">+ {{ t('investors.add_building') }}</Button>
                        <span class="text-sm text-muted-foreground">{{ t('investors.total_share') }}: {{ total.toFixed(2) }}%</span>
                    </div>
                </CardContent>
            </Card>

            <div class="flex gap-2">
                <Button type="submit" :disabled="form.processing">{{ t('common.save') }}</Button>
                <Button as-child variant="outline"><Link :href="route('core.investors.index')">{{ t('common.cancel') }}</Link></Button>
            </div>
        </form>
    </AppLayout>
</template>