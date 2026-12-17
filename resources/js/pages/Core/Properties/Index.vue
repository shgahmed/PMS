<script setup lang="ts">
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
    code: string;
    name: string;
    kind: string;
    lifecycle_status: string;
    is_active: boolean;
    area: string | null;
    building_id: number | null;
    summary: string | null;
}

const props = defineProps<{
    properties: Row[];
    counts: Record<string, number>;
    filters: { kind: string; q: string };
    canManage: boolean;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('props.title'), href: '/properties' },
]);

const f = reactive({ kind: props.filters.kind, q: props.filters.q });
let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
        router.get(route('core.properties.index'), query, { preserveState: true, replace: true });
    }, 300);
});

const kinds = ['', 'building', 'land', 'vehicle', 'other'] as const;
const hrefFor = (r: Row) => (r.kind === 'building' && r.building_id ? route('rental.buildings.show', r.building_id) : route('core.properties.show', r.id));
</script>

<template>
    <Head :title="t('props.title')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('props.title') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('props.hint') }}</p>
                </div>
                <div v-if="canManage" class="flex flex-wrap gap-2">
                    <Button as-child variant="outline"><Link :href="route('rental.buildings.create')">{{ t('props.add_building') }}</Link></Button>
                    <Button as-child variant="outline"><Link :href="route('core.properties.create', { kind: 'land' })">{{ t('props.add_land') }}</Link></Button>
                    <Button as-child><Link :href="route('core.properties.create', { kind: 'vehicle' })">{{ t('props.add_vehicle') }}</Link></Button>
                </div>
            </div>

            <div class="flex flex-wrap gap-2">
                <Button v-for="k in kinds" :key="k || 'all'" size="sm" :variant="f.kind === k ? 'default' : 'outline'" @click="f.kind = k">
                    {{ k ? t(`props.kind.${k}`) : t('props.all') }}
                    <span v-if="k && counts[k]" class="ml-1.5 rounded-full bg-muted px-1.5 text-xs">{{ counts[k] }}</span>
                </Button>
            </div>

            <Input v-model="f.q" class="max-w-md" :placeholder="t('props.search')" />

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('props.property') }}</th>
                                <th class="px-4 py-2">{{ t('props.kind_label') }}</th>
                                <th class="px-4 py-2">{{ t('props.detail') }}</th>
                                <th class="px-4 py-2">{{ t('common.status') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in properties" :key="r.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2">
                                    <Link :href="hrefFor(r)" class="font-medium hover:underline">{{ r.name }}</Link>
                                    <div class="text-xs text-muted-foreground">{{ r.code }}<span v-if="r.area"> · {{ r.area }}</span></div>
                                </td>
                                <td class="px-4 py-2">{{ t(`props.kind.${r.kind}`) }}</td>
                                <td class="px-4 py-2 text-muted-foreground">{{ r.summary || '—' }}</td>
                                <td class="px-4 py-2">
                                    <span class="text-xs">{{ t(`enums.lifecycle.${r.lifecycle_status}`, r.lifecycle_status) }}</span>
                                    <span v-if="!r.is_active" class="ml-1 text-xs text-muted-foreground">({{ t('common.inactive') }})</span>
                                </td>
                                <td class="px-4 py-2 text-right">
                                    <Button as-child size="sm" variant="outline"><Link :href="hrefFor(r)">{{ t('common.view') }}</Link></Button>
                                </td>
                            </tr>
                            <tr v-if="properties.length === 0"><td colspan="5" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
