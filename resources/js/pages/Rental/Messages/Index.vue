<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormSelect from '@/components/FormSelect.vue';
import Pagination from '@/components/Pagination.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface Row {
    id: number;
    event: string;
    status: string;
    recipient_name: string | null;
    recipient_phone: string | null;
    body: string;
    error: string | null;
    provider: string | null;
    building: string | null;
    at: string;
}

const props = defineProps<{
    messages: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    filters: { status?: string; event?: string; building_id?: string; search?: string };
    buildings: { id: number; name: string }[];
    statuses: string[];
    events: string[];
    enabled: boolean;
    driver: string;
    canSend: boolean;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.messages'), href: '/rental/messages' },
]);

const f = reactive({
    status: props.filters.status ?? '',
    event: props.filters.event ?? '',
    building_id: props.filters.building_id ?? '',
    search: props.filters.search ?? '',
});
let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query: Record<string, string> = {};
        Object.entries(f).forEach(([k, v]) => v && (query[k] = String(v)));
        router.get(route('rental.messages.index'), query, { preserveState: true, replace: true });
    }, 300);
});

const tone = (s: string) => ({ sent: 'bg-green-100 text-green-800', failed: 'bg-red-100 text-red-800', skipped: 'bg-amber-100 text-amber-800' })[s] ?? 'bg-muted';
const retry = (id: number) => router.post(route('rental.messages.retry', id), {}, { preserveScroll: true });
</script>

<template>
    <Head :title="t('nav.rental.messages')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex items-center justify-between">
                <h1 class="text-2xl font-semibold">{{ t('nav.rental.messages') }} <span class="text-sm text-muted-foreground">({{ messages.total }})</span></h1>
                <Button v-if="canSend && can('rental.messages.compose')" as-child>
                    <Link :href="route('rental.messages.compose')">{{ t('messages.compose') }}</Link>
                </Button>
            </div>

            <p v-if="!enabled" class="rounded-md bg-amber-100 px-3 py-2 text-sm text-amber-900">{{ t('messages.off_hint') }}</p>
            <p v-else-if="driver === 'log'" class="rounded-md bg-blue-100 px-3 py-2 text-sm text-blue-900">{{ t('messages.log_hint') }}</p>

            <div class="grid gap-3 md:grid-cols-4">
                <Input v-model="f.search" :placeholder="t('messages.search')" />
                <FormSelect v-model="f.building_id" :placeholder="t('common.all_buildings')">
                    <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                </FormSelect>
                <FormSelect v-model="f.status" :placeholder="t('common.all_statuses')">
                    <option v-for="s in statuses" :key="s" :value="s">{{ t(`enums.message_status.${s}`) }}</option>
                </FormSelect>
                <FormSelect v-model="f.event" :placeholder="t('messages.all_events')">
                    <option v-for="e in events" :key="e" :value="e">{{ t(`enums.message_event.${e}`) }}</option>
                </FormSelect>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('messages.when') }}</th>
                                <th class="px-4 py-2">{{ t('messages.to') }}</th>
                                <th class="px-4 py-2">{{ t('messages.text') }}</th>
                                <th class="px-4 py-2">{{ t('common.status') }}</th>
                                <th v-if="canSend" class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="m in messages.data" :key="m.id" class="border-b align-top last:border-0">
                                <td class="whitespace-nowrap px-4 py-2 text-xs">
                                    {{ m.at }}
                                    <div class="text-muted-foreground">{{ t(`enums.message_event.${m.event}`) }}</div>
                                </td>
                                <td class="px-4 py-2">
                                    <div class="font-medium">{{ m.recipient_name }}</div>
                                    <div class="text-xs text-muted-foreground">{{ m.recipient_phone }} · {{ m.building }}</div>
                                </td>
                                <td class="max-w-md px-4 py-2 text-xs">{{ m.body }}</td>
                                <td class="px-4 py-2">
                                    <span class="rounded-full px-2 py-0.5 text-xs" :class="tone(m.status)">{{ t(`enums.message_status.${m.status}`) }}</span>
                                    <div v-if="m.error" class="mt-1 max-w-48 text-xs text-red-700">{{ m.error }}</div>
                                </td>
                                <td v-if="canSend" class="px-4 py-2 text-right">
                                    <Button v-if="m.status === 'failed' && can('rental.messages.retry')" size="sm" variant="outline" @click="retry(m.id)">{{ t('messages.retry') }}</Button>
                                </td>
                            </tr>
                            <tr v-if="messages.data.length === 0">
                                <td colspan="5" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <Pagination :links="messages.links" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
