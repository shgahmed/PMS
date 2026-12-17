<script setup lang="ts">
import FormSelect from '@/components/FormSelect.vue';
import Pagination from '@/components/Pagination.vue';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/vue3';
import { computed, reactive, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface Row {
    id: number;
    at: string;
    who: string;
    event: string;
    type: string;
    subject_id: number;
    label: string | null;
    building: string | null;
    old: Record<string, unknown>;
    new: Record<string, unknown>;
    ip: string | null;
}

const props = defineProps<{
    logs: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    filters: Record<string, string>;
    events: string[];
    types: string[];
    buildings: { id: number; name: string }[];
    users: { id: number; name: string }[];
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.admin.audit'), href: '/audit' },
]);

const f = reactive({
    search: props.filters.search ?? '',
    event: props.filters.event ?? '',
    type: props.filters.type ?? '',
    user_id: props.filters.user_id ?? '',
    building_id: props.filters.building_id ?? '',
    from: props.filters.from ?? '',
    to: props.filters.to ?? '',
});
let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query: Record<string, string> = {};
        Object.entries(f).forEach(([k, v]) => v && (query[k] = String(v)));
        router.get(route('core.audit.index'), query, { preserveState: true, replace: true });
    }, 300);
});

const tone = (e: string) => ({ created: 'bg-green-100 text-green-800', updated: 'bg-blue-100 text-blue-800', deleted: 'bg-red-100 text-red-800', restored: 'bg-amber-100 text-amber-800' })[e] ?? 'bg-muted';
const keys = (r: Row) => Array.from(new Set([...Object.keys(r.old ?? {}), ...Object.keys(r.new ?? {})]));
const show = (v: unknown) => (v === null || v === undefined ? '∅' : typeof v === 'object' ? JSON.stringify(v) : String(v));
</script>

<template>
    <Head :title="t('nav.admin.audit')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div>
                <h1 class="text-2xl font-semibold">{{ t('nav.admin.audit') }} <span class="text-sm text-muted-foreground">({{ logs.total }})</span></h1>
                <p class="text-sm text-muted-foreground">{{ t('audit.hint') }}</p>
            </div>

            <div class="grid gap-3 md:grid-cols-4">
                <Input v-model="f.search" :placeholder="t('audit.search')" />
                <FormSelect v-model="f.type" :placeholder="t('audit.all_types')">
                    <option v-for="x in types" :key="x" :value="x">{{ x }}</option>
                </FormSelect>
                <FormSelect v-model="f.event" :placeholder="t('audit.all_events')">
                    <option v-for="e in events" :key="e" :value="e">{{ t(`enums.audit_event.${e}`) }}</option>
                </FormSelect>
                <FormSelect v-model="f.user_id" :placeholder="t('audit.all_users')">
                    <option v-for="u in users" :key="u.id" :value="String(u.id)">{{ u.name }}</option>
                </FormSelect>
                <FormSelect v-model="f.building_id" :placeholder="t('common.all_buildings')">
                    <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                </FormSelect>
                <Input type="date" v-model="f.from" />
                <Input type="date" v-model="f.to" />
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('messages.when') }}</th>
                                <th class="px-4 py-2">{{ t('audit.who') }}</th>
                                <th class="px-4 py-2">{{ t('audit.record') }}</th>
                                <th class="px-4 py-2">{{ t('audit.changes') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in logs.data" :key="r.id" class="border-b align-top last:border-0">
                                <td class="whitespace-nowrap px-4 py-2 text-xs">{{ r.at }}<div v-if="r.ip" class="text-muted-foreground">{{ r.ip }}</div></td>
                                <td class="px-4 py-2">{{ r.who }}</td>
                                <td class="px-4 py-2">
                                    <span class="mr-1 rounded-full px-2 py-0.5 text-xs" :class="tone(r.event)">{{ t(`enums.audit_event.${r.event}`) }}</span>
                                    <b>{{ r.type }}</b> #{{ r.subject_id }}
                                    <div class="text-xs text-muted-foreground">{{ r.label }}<template v-if="r.building"> · {{ r.building }}</template></div>
                                </td>
                                <td class="px-4 py-2">
                                    <details v-if="keys(r).length">
                                        <summary class="cursor-pointer text-xs text-muted-foreground">{{ t('audit.n_fields', { n: keys(r).length }) }}: {{ keys(r).slice(0, 4).join(', ') }}<template v-if="keys(r).length > 4">…</template></summary>
                                        <table class="mt-1 text-xs">
                                            <tr v-for="k in keys(r)" :key="k">
                                                <td class="pr-3 font-mono text-muted-foreground">{{ k }}</td>
                                                <td v-if="r.event !== 'created'" class="pr-2 text-red-700 line-through">{{ show(r.old[k]) }}</td>
                                                <td v-if="r.event !== 'deleted'" class="text-green-700">{{ show(r.new[k]) }}</td>
                                            </tr>
                                        </table>
                                    </details>
                                </td>
                            </tr>
                            <tr v-if="logs.data.length === 0">
                                <td colspan="4" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <Pagination :links="logs.links" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
