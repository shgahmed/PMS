<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { Lock } from 'lucide-vue-next';
import { computed, reactive, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface Row {
    id: number;
    title: string;
    category: string;
    reference_no: string | null;
    building_id: number | null;
    building: string | null;
    issued_on: string | null;
    expires_on: string | null;
    days_left: number | null;
    state: 'none' | 'valid' | 'expiring' | 'expired';
    confidential: boolean;
    renewal_fee: number | null;
    version_no: number | null;
}

const props = defineProps<{
    documents: Row[];
    counts: { expired: number; expiring: number; valid: number; none: number };
    filters: { building_id: string; category: string; group: string; state: string; q: string };
    categories: ({ code: string; label: string } | string)[];
    groups: string[];
    buildings: { id: number; name: string }[];
    headOffice: boolean;
    canManage: boolean;
}>();

const { t } = useI18n();
const categoryOptions = computed(() =>
    props.categories.map((c) => (typeof c === 'string' ? { code: c, label: t(`vault.cat.${c}`, c) } : c)),
);
const catLabel = (code: string) => categoryOptions.value.find((c) => c.code === code)?.label ?? t(`vault.cat.${code}`, code);
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('docs.title'), href: '/documents' },
    { title: t('vault.title'), href: '/vault' },
]);

const f = reactive({
    building_id: props.filters.building_id,
    category: props.filters.category,
    group: props.filters.group,
    state: props.filters.state,
    q: props.filters.q,
});
let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
        router.get(route('core.vault.index'), query, { preserveState: true, replace: true });
    }, 300);
});

const views = computed(() => [
    { key: '', label: t('vault.all') },
    { key: 'attention', label: t('vault.attention'), n: props.counts.expired + props.counts.expiring },
    { key: 'expired', label: t('vault.state.expired') },
    { key: 'expiring', label: t('vault.state.expiring') },
    { key: 'valid', label: t('vault.state.valid') },
    { key: 'none', label: t('vault.state.none') },
]);

const badge = (s: Row['state']) => ({ none: 'bg-muted text-muted-foreground', valid: 'bg-green-100 text-green-800', expiring: 'bg-amber-100 text-amber-800', expired: 'bg-red-100 text-red-800' })[s];
const left = (r: Row) => (r.days_left === null ? '' : r.days_left < 0 ? t('vault.expired_ago', { n: -r.days_left }) : t('vault.days_left', { n: r.days_left }));
</script>

<template>
    <Head :title="t('vault.title')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('vault.title') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('vault.hint') }}</p>
                </div>
                <Button v-if="can('core.vault.add')" as-child><Link :href="route('core.vault.create')">{{ t('vault.add') }}</Link></Button>
            </div>

            <div class="flex flex-wrap gap-2">
                <Button v-for="v in views" :key="v.key" size="sm" :variant="f.state === v.key ? 'default' : 'outline'" @click="f.state = v.key">
                    {{ v.label }}<span v-if="v.n" class="ml-1.5 rounded-full bg-red-600 px-1.5 text-xs text-white">{{ v.n }}</span>
                </Button>
            </div>

            <div class="grid gap-3 md:grid-cols-4">
                <Input v-model="f.q" :placeholder="t('vault.search')" />
                <FormSelect v-model="f.building_id" :placeholder="t('common.all_buildings')">
                    <option v-if="headOffice" value="head_office">{{ t('inventory.head_office') }}</option>
                    <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                </FormSelect>
                <FormSelect v-model="f.group" :placeholder="t('vault.group')">
                    <option v-for="g in groups" :key="g" :value="g">{{ t(`docs.group.${g}`) }}</option>
                </FormSelect>
                <FormSelect v-model="f.category" :placeholder="t('common.all_types')">
                    <option v-for="c in categoryOptions" :key="c.code" :value="c.code">{{ c.label }}</option>
                </FormSelect>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('vault.document') }}</th>
                                <th class="px-4 py-2">{{ t('units.building') }}</th>
                                <th class="px-4 py-2">{{ t('vault.issued') }}</th>
                                <th class="px-4 py-2">{{ t('vault.expires') }}</th>
                                <th class="px-4 py-2">{{ t('vault.renewal_fee') }}</th>
                                <th class="px-4 py-2">{{ t('common.status') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in documents" :key="r.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2">
                                    <Link :href="route('core.vault.show', r.id)" class="inline-flex items-center gap-1.5 font-medium hover:underline">
                                        <Lock v-if="r.confidential" class="size-3.5 text-muted-foreground" :title="t('vault.confidential')" />{{ r.title }}
                                    </Link>
                                    <div class="text-xs text-muted-foreground">{{ [catLabel(r.category), r.reference_no].filter(Boolean).join(' · ') }} · v{{ r.version_no }}</div>
                                </td>
                                <td class="px-4 py-2">{{ r.building ?? t('inventory.head_office') }}</td>
                                <td class="px-4 py-2">{{ r.issued_on ?? '—' }}</td>
                                <td class="px-4 py-2">{{ r.expires_on ?? '—' }}</td>
                                <td class="px-4 py-2">{{ r.renewal_fee != null ? r.renewal_fee.toLocaleString() : '—' }}</td>
                                <td class="px-4 py-2">
                                    <span class="rounded-full px-2 py-0.5 text-xs" :class="badge(r.state)">{{ t(`vault.state.${r.state}`) }}</span>
                                    <div v-if="r.days_left !== null" class="mt-0.5 text-xs text-muted-foreground">{{ left(r) }}</div>
                                </td>
                                <td class="whitespace-nowrap px-4 py-2 text-right">
                                    <Button as-child size="sm" variant="outline"><Link :href="route('core.vault.show', r.id)">{{ t('common.view') }}</Link></Button>
                                </td>
                            </tr>
                            <tr v-if="documents.length === 0"><td colspan="7" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
