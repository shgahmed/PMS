<script setup lang="ts">
import DocumentQuickActions, { type QuickDocument } from '@/components/DocumentQuickActions.vue';
import FormSelect from '@/components/FormSelect.vue';
import ImportExportButtons from '@/components/ImportExportButtons.vue';
import { Button } from '@/components/ui/button';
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
    documents: QuickDocument[];
    documents_zip_url: string | null;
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
    landTransfer?: { import: boolean; export: boolean };
}>();

const canAddKind = (code: string) => {
    if (code === 'land') return props.canAdd?.land ?? false;
    if (code === 'vehicle') return props.canAdd?.vehicle ?? false;
    return props.canAdd?.other ?? false;
};

const { t } = useI18n();
const { can } = usePermission();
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

    return sorted
        .filter((c) => c.code !== 'building')
        .map((c) => {
            const key = `props.add_${c.code}`;
            const translated = t(key);

            return {
                key: c.code,
                href: route('core.properties.create', { kind: c.code }),
                label: translated === key ? `${t('props.add')} — ${c.label}` : translated,
            };
        });
});
const visibleCreateButtons = computed(() => createButtons.value.filter((b) => canAddKind(b.key)));

const canDownload = computed(() => can('core.properties.document_download'));

// Land is edited from the list on the add land page, for everyone who can open that page.
const landEditedElsewhere = computed(() => visibleCreateButtons.value.some((b) => b.key === 'land'));
const canEditRow = (r: Row) => can('core.properties.edit') && r.kind !== 'building' && !(r.kind === 'land' && landEditedElsewhere.value);

const card = 'rounded-[22px] bg-white shadow-[0_18px_50px_rgba(0,0,0,0.28)]';
</script>

<template>
    <Head :title="t('props.title')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="ep-login relative min-h-full w-full flex-1 overflow-x-hidden">
            <div class="pointer-events-none absolute inset-0 overflow-hidden" aria-hidden="true">
                <div class="absolute inset-0 bg-[radial-gradient(125%_95%_at_88%_42%,#8a1630_0%,#4a0d1a_38%,#1a070e_72%,#090308_100%)]" />
                <svg class="absolute inset-0 h-full w-full opacity-[0.28]" viewBox="0 0 1440 900" preserveAspectRatio="xMidYMid slice" fill="none">
                    <path d="M-100 180C260 40 520 90 780 220C1040 350 1220 330 1540 180" stroke="white" stroke-width="1.15" />
                    <path d="M-120 280C240 120 500 160 780 300C1060 440 1260 410 1560 250" stroke="white" stroke-width="1" opacity="0.75" />
                    <path d="M-80 520C220 360 480 390 760 520C1040 650 1240 620 1520 460" stroke="white" stroke-width="1.05" opacity="0.65" />
                    <path d="M-60 640C260 480 520 500 800 630C1080 760 1280 730 1560 560" stroke="white" stroke-width="0.9" opacity="0.45" />
                    <path d="M-40 760C280 600 560 610 840 740C1120 870 1320 840 1580 680" stroke="white" stroke-width="0.8" opacity="0.3" />
                </svg>
                <div class="absolute inset-0 bg-[radial-gradient(circle_at_18%_18%,rgba(255,255,255,0.07),transparent_40%)]" />
            </div>

            <div class="relative z-10 mx-auto flex w-full max-w-[1600px] flex-col gap-5 p-4 md:p-6">
                <header class="rounded-[22px] bg-white px-5 py-5 shadow-[0_28px_80px_rgba(0,0,0,0.35)] md:px-7">
                    <div class="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
                        <div class="flex items-center gap-4">
                            <div class="h-[64px] w-[64px] shrink-0 overflow-hidden rounded-[14px] shadow-md ring-1 ring-black/5">
                                <img src="/images/logo-ep.jpg" alt="Elegant Property" class="h-full w-full object-cover" />
                            </div>
                            <div>
                                <h1 class="ep-login-title text-[26px] leading-tight tracking-[-0.01em] text-[#2f2f2f] md:text-[30px]">
                                    Property Management
                                </h1>
                                <p class="mt-1 text-[13.5px] leading-snug text-[#8a8a8a]">{{ t('props.title') }}</p>
                                <p class="mt-0.5 text-sm text-[#6a6a6a]">{{ t('props.hint') }}</p>
                            </div>
                        </div>
                        <div class="flex flex-wrap items-center justify-end gap-2">
                            <!-- Add land is always the first create button, so these sit right before it. -->
                            <ImportExportButtons
                                type="land"
                                :can-import="landTransfer?.import"
                                :can-export="landTransfer?.export"
                                button-class="rounded-xl border-[#9b1c2e]/30 bg-white text-[#9b1c2e] hover:bg-[#9b1c2e]/5 hover:text-[#9b1c2e] dark:border-[#9b1c2e]/30 dark:bg-white dark:text-[#9b1c2e] dark:hover:bg-[#9b1c2e]/5 dark:hover:text-[#9b1c2e]"
                            />
                            <Button
                                v-for="b in visibleCreateButtons"
                                :key="b.key"
                                as-child
                                class="rounded-xl bg-[#9b1c2e] text-white shadow-md shadow-[#9b1c2e]/30 hover:bg-[#861828]"
                            >
                                <Link :href="b.href">{{ b.label }}</Link>
                            </Button>
                        </div>
                    </div>
                    <div class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-end">
                        <div class="w-full sm:w-64">
                            <label class="mb-1.5 block text-[13px] font-semibold text-[#3a3a3a]" for="property-category">{{ t('master.types.property_category') }}</label>
                            <FormSelect id="property-category" v-model="f.kind" :placeholder="t('props.all')" class="ep-login-input h-11 rounded-xl border-[#e3e3e3]">
                                <option v-for="c in categories" :key="c.code" :value="c.code">
                                    {{ c.label }}<template v-if="counts[c.code]"> ({{ counts[c.code] }})</template>
                                </option>
                            </FormSelect>
                        </div>
                        <Input
                            v-model="f.q"
                            class="ep-login-input h-11 w-full rounded-xl border-[#e3e3e3] bg-white text-sm text-[#2f2f2f] placeholder:text-[#b0b0b0] focus-visible:border-[#9b1c2e]/60 focus-visible:ring-[#9b1c2e]/15 sm:max-w-md"
                            :placeholder="t('props.search')"
                            :aria-label="t('props.search')"
                        />
                    </div>
                </header>

                <section :class="[card, 'overflow-hidden']">
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="border-b border-[#f0e6e8] bg-[#faf7f8] text-left text-[#6a6a6a]">
                                <tr>
                                    <th class="px-5 py-3 font-semibold">{{ t('props.property') }}</th>
                                    <th class="px-5 py-3 font-semibold">{{ t('props.kind_label') }}</th>
                                    <th class="px-5 py-3 font-semibold">{{ t('props.detail') }}</th>
                                    <th class="px-5 py-3 font-semibold">{{ t('props.documents') }}</th>
                                    <th class="px-5 py-3 font-semibold">{{ t('common.status') }}</th>
                                    <th class="px-5 py-3"></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="r in properties" :key="r.id" class="border-b border-[#f3ecee] last:border-0 hover:bg-[#faf7f8]">
                                    <td class="px-5 py-3">
                                        <Link :href="hrefFor(r)" class="font-medium text-[#2f2f2f] hover:text-[#9b1c2e] hover:underline">{{ r.name }}</Link>
                                        <div class="text-xs text-[#8a8a8a]">{{ r.code }}<span v-if="r.area && r.kind !== 'building'"> · {{ r.area }}</span></div>
                                    </td>
                                    <td class="px-5 py-3 text-[#3a3a3a]">{{ kindLabel(r.kind) }}</td>
                                    <td class="px-5 py-3 text-[#6a6a6a]">{{ r.summary || '—' }}</td>
                                    <td class="px-5 py-3">
                                        <DocumentQuickActions :title="r.name" :documents="r.documents" :zip-url="r.documents_zip_url" :can-download="canDownload" />
                                    </td>
                                    <td class="px-5 py-3">
                                        <span class="text-xs text-[#3a3a3a]">{{ t(`enums.lifecycle.${r.lifecycle_status}`, r.lifecycle_status) }}</span>
                                        <span v-if="!r.is_active" class="ml-1 text-xs text-[#8a8a8a]">({{ t('common.inactive') }})</span>
                                    </td>
                                    <td class="px-5 py-3 text-right">
                                        <Button
                                            v-if="canEditRow(r)"
                                            as-child
                                            size="sm"
                                            variant="outline"
                                            class="rounded-xl border-[#9b1c2e]/30 text-[#9b1c2e] hover:bg-[#9b1c2e]/5"
                                        >
                                            <Link :href="route('core.properties.edit', r.id)">{{ t('common.edit') }}</Link>
                                        </Button>
                                    </td>
                                </tr>
                                <tr v-if="properties.length === 0">
                                    <td colspan="6" class="px-5 py-10 text-center text-[#8a8a8a]">{{ t('common.no_data') }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>
        </div>
    </AppLayout>
</template>

<style scoped>
.ep-login-title {
    font-family: 'Libre Baskerville', Georgia, 'Times New Roman', serif;
}
</style>
