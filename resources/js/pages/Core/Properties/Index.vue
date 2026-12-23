<script setup lang="ts">
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { usePermission } from '@/composables/usePermission';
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

interface Category {
    code: string;
    name: string;
    name_bn: string | null;
    label: string;
}

const props = defineProps<{
    properties: Row[];
    categories: Category[];
    counts: Record<string, number>;
    filters: { kind: string; q: string };
    canManage: boolean;
    canAdd: { building: boolean; land: boolean; vehicle: boolean; other: boolean };
    canUnits: boolean;
}>();

const canAddKind = (code: string) => {
    if (code === 'building') return props.canAdd?.building ?? false;
    if (code === 'land') return props.canAdd?.land ?? false;
    if (code === 'vehicle') return props.canAdd?.vehicle ?? false;
    return props.canAdd?.other ?? false;
};

const { t } = useI18n();
const { hasModule, can } = usePermission();
const showUnits = computed(() => hasModule('rental') && props.canUnits);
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

const kindLabel = (code: string) => props.categories.find((c) => c.code === code)?.label ?? t(`props.kind.${code}`, code);
const hrefFor = (r: Row) => (r.kind === 'building' && r.building_id ? route('rental.buildings.show', r.building_id) : route('core.properties.show', r.id));

const preferredOrder = ['building', 'land', 'vehicle', 'other'];
const createButtons = computed(() => {
    const sorted = [...props.categories].sort((a, b) => {
        const ai = preferredOrder.indexOf(a.code);
        const bi = preferredOrder.indexOf(b.code);
        return (ai === -1 ? 99 : ai) - (bi === -1 ? 99 : bi) || a.label.localeCompare(b.label);
    });

    return sorted.map((c) => {
        const key = `props.add_${c.code}`;
        const translated = t(key);

        return {
            key: c.code,
            href:
                c.code === 'building'
                    ? route('rental.buildings.create')
                    : route('core.properties.create', { kind: c.code }),
            label: translated === key ? `${t('props.add')} — ${c.label}` : translated,
        };
    });
});
</script>

<template>
    <Head :title="t('props.title')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('props.title') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('props.hint') }}</p>
                </div>
                <div class="flex flex-wrap items-start justify-end gap-2">
                    <template v-for="b in createButtons" :key="b.key">
                        <div v-if="b.key === 'building' && (canAddKind('building') || showUnits)" class="flex flex-col gap-2">
                            <Button v-if="canAddKind('building')" as-child variant="outline">
                                <Link :href="b.href">{{ b.label }}</Link>
                            </Button>
                            <Button v-if="showUnits" as-child variant="outline">
                                <Link :href="route('rental.units.index')">{{ t('nav.rental.units') }}</Link>
                            </Button>
                        </div>
                        <Button v-else-if="b.key !== 'building' && canAddKind(b.key)" as-child variant="outline">
                            <Link :href="b.href">{{ b.label }}</Link>
                        </Button>
                    </template>
                    <Button v-if="showUnits && !createButtons.some((b) => b.key === 'building')" as-child variant="outline">
                        <Link :href="route('rental.units.index')">{{ t('nav.rental.units') }}</Link>
                    </Button>
                </div>
            </div>

            <div class="flex flex-wrap items-end gap-3">
                <div class="w-full max-w-xs">
                    <label class="mb-1 block text-sm font-semibold text-slate-800 dark:text-foreground">{{ t('master.types.property_category') }}</label>
                    <FormSelect v-model="f.kind" :placeholder="t('props.all')">
                        <option v-for="c in categories" :key="c.code" :value="c.code">
                            {{ c.label }}<template v-if="counts[c.code]"> ({{ counts[c.code] }})</template>
                        </option>
                    </FormSelect>
                </div>
                <Input v-model="f.q" class="max-w-md" :placeholder="t('props.search')" />
            </div>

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
                                <td class="px-4 py-2">{{ kindLabel(r.kind) }}</td>
                                <td class="px-4 py-2 text-muted-foreground">{{ r.summary || '—' }}</td>
                                <td class="px-4 py-2">
                                    <span class="text-xs">{{ t(`enums.lifecycle.${r.lifecycle_status}`, r.lifecycle_status) }}</span>
                                    <span v-if="!r.is_active" class="ml-1 text-xs text-muted-foreground">({{ t('common.inactive') }})</span>
                                </td>
                                <td class="px-4 py-2 text-right">
                                    <Button v-if="can('core.properties.edit') && r.kind !== 'building'" as-child size="sm" variant="outline">
                                        <Link :href="route('core.properties.edit', r.id)">{{ t('common.edit') }}</Link>
                                    </Button>
                                </td>
                            </tr>
                            <tr v-if="properties.length === 0">
                                <td colspan="5" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
