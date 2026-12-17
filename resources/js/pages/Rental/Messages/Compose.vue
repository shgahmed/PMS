<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    buildings: { id: number; name: string }[];
    building_id: number | null;
    who: string;
    recipients: { id: number; name: string; phone: string | null; valid: boolean; opted_out: boolean }[];
    enabled: boolean;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.messages'), href: '/rental/messages' },
    { title: t('messages.compose'), href: '#' },
]);

const form = useForm({ building_id: (props.building_id ? String(props.building_id) : '') as string, who: props.who, text: '' });

// the audience depends on the building and the group, so reload the list when they change
watch(
    () => [form.building_id, form.who],
    () => router.get(route('rental.messages.compose'), { building_id: form.building_id, who: form.who }, { preserveState: true, preserveScroll: true, replace: true, only: ['recipients', 'building_id', 'who'] }),
);

const reachable = computed(() => props.recipients.filter((r) => r.valid && !r.opted_out).length);
// one SMS holds 160 plain characters, or 70 when the text has Bangla
const unicode = computed(() => /[^\x00-\x7F]/.test(form.text));
const parts = computed(() => (form.text ? Math.ceil(form.text.length / (unicode.value ? 67 : 153)) || 1 : 0));

const submit = () => {
    if (!window.confirm(t('messages.confirm_send', { n: reachable.value }))) return;
    form.post(route('rental.messages.send'));
};
</script>

<template>
    <Head :title="t('messages.compose')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">{{ t('messages.compose') }}</h1>
            <p v-if="!enabled" class="rounded-md bg-amber-100 px-3 py-2 text-sm text-amber-900">{{ t('messages.off_hint') }}</p>

            <form class="grid gap-4 lg:grid-cols-3" @submit.prevent="submit">
                <Card class="lg:col-span-2">
                    <CardContent class="grid gap-3 pt-6 md:grid-cols-2">
                        <FormField :label="t('units.building')" for="m_b" :error="form.errors.building_id">
                            <FormSelect id="m_b" v-model="form.building_id" :placeholder="t('common.select')" required>
                                <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('messages.to')" for="m_w" :error="form.errors.who">
                            <FormSelect id="m_w" v-model="form.who">
                                <option value="all">{{ t('messages.who_all') }}</option>
                                <option value="dues">{{ t('messages.who_dues') }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('messages.text')" for="m_t" :error="form.errors.text" class="md:col-span-2">
                            <textarea id="m_t" v-model="form.text" rows="5" maxlength="480" required class="w-full rounded-md border bg-background px-3 py-2 text-sm" />
                            <p class="mt-1 text-xs text-muted-foreground">{{ t('messages.name_hint') }} · {{ form.text.length }} / 480 · {{ t('messages.parts', { n: parts }) }}</p>
                        </FormField>
                    </CardContent>
                </Card>

                <Card class="h-fit">
                    <CardHeader><CardTitle>{{ t('messages.recipients') }} ({{ reachable }} / {{ recipients.length }})</CardTitle></CardHeader>
                    <CardContent class="flex flex-col gap-2 text-sm">
                        <p v-if="!form.building_id" class="text-muted-foreground">{{ t('messages.pick_building') }}</p>
                        <ul class="max-h-72 overflow-y-auto">
                            <li v-for="r in recipients" :key="r.id" class="flex justify-between border-b py-1 last:border-0">
                                <span :class="r.opted_out ? 'text-muted-foreground line-through' : ''">{{ r.name }}</span>
                                <span v-if="r.opted_out" class="text-xs text-amber-700">{{ t('messages.opted_out') }}</span>
                                <span v-else :class="r.valid ? 'text-muted-foreground' : 'text-red-700'">{{ r.phone || t('messages.no_phone') }}</span>
                            </li>
                        </ul>
                        <Button type="submit" :disabled="form.processing || !enabled || reachable === 0 || !form.text">{{ t('messages.send') }}</Button>
                        <Button as-child variant="ghost"><Link :href="route('rental.messages.index')">{{ t('common.cancel') }}</Link></Button>
                    </CardContent>
                </Card>
            </form>
        </div>
    </AppLayout>
</template>
