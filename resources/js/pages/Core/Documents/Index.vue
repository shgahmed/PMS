<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { usePermission } from '@/composables/usePermission';
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link } from '@inertiajs/vue3';
import { Archive, Building2, CalendarClock, FileSignature, ScrollText, ShieldCheck, Stamp, Users } from 'lucide-vue-next';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    attention: { expired: number; expiring: number };
    byGroup: Record<string, { total: number; attention: number; fees: number }>;
    contracts: { total: number; attention: number } | null;
    tenantPending: number | null;
    canVault: boolean;
    canManage: boolean;
    canContracts: boolean;
    canTenants: boolean;
    warnDays: number;
}>();

const { t } = useI18n();
const { can } = usePermission();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('docs.title'), href: '/documents' },
]);

const need = computed(() => props.attention.expired + props.attention.expiring);

const groups = computed(() =>
    (['property', 'government', 'amc', 'agreements'] as const)
        .filter((g) => props.byGroup[g])
        .map((g) => ({
            key: g,
            href: `/vault?group=${g}`,
            icon: { property: Building2, government: Stamp, amc: ShieldCheck, agreements: ScrollText }[g],
            ...props.byGroup[g],
        })),
);
</script>

<template>
    <Head :title="t('docs.title')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-6 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('docs.title') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('docs.hint', { n: warnDays }) }}</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button v-if="canVault" as-child variant="outline"><Link :href="route('core.vault.index')">{{ t('docs.open_vault') }}</Link></Button>
                    <Button v-if="can('core.vault.add')" as-child><Link :href="route('core.vault.create')">{{ t('vault.add') }}</Link></Button>
                </div>
            </div>

            <div v-if="canVault" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <Link :href="route('core.vault.index', { state: 'attention' })" class="block rounded-lg border p-4 transition hover:bg-muted/40">
                    <div class="flex items-center gap-2 text-sm font-medium"><CalendarClock class="size-4" />{{ t('docs.need_renewal') }}</div>
                    <div class="mt-2 text-3xl font-semibold tabular-nums">{{ need }}</div>
                    <p class="mt-1 text-xs text-muted-foreground">{{ t('docs.need_renewal_hint', { expired: attention.expired, expiring: attention.expiring }) }}</p>
                </Link>
                <Link :href="route('core.vault.index')" class="block rounded-lg border p-4 transition hover:bg-muted/40">
                    <div class="flex items-center gap-2 text-sm font-medium"><Archive class="size-4" />{{ t('docs.all_papers') }}</div>
                    <p class="mt-2 text-sm text-muted-foreground">{{ t('docs.all_papers_hint') }}</p>
                </Link>
                <div class="rounded-lg border border-dashed p-4 text-sm text-muted-foreground">
                    {{ t('docs.weekly_note', { n: warnDays }) }}
                </div>
            </div>

            <div v-if="groups.length">
                <h2 class="mb-2 text-sm font-medium text-muted-foreground">{{ t('docs.by_type') }}</h2>
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <Link v-for="g in groups" :key="g.key" :href="g.href" class="block rounded-lg border p-4 transition hover:bg-muted/40">
                        <div class="flex items-center gap-2 text-sm font-medium">
                            <component :is="g.icon" class="size-4" />{{ t(`docs.group.${g.key}`) }}
                        </div>
                        <div class="mt-2 flex items-baseline gap-2">
                            <span class="text-2xl font-semibold tabular-nums">{{ g.total }}</span>
                            <span v-if="g.attention" class="rounded-full bg-amber-100 px-2 py-0.5 text-xs text-amber-900">{{ g.attention }}</span>
                        </div>
                        <p v-if="g.fees > 0" class="mt-1 text-xs text-muted-foreground">{{ t('docs.fees_sum', { amount: g.fees.toLocaleString() }) }}</p>
                    </Link>
                </div>
            </div>

            <div class="grid gap-3 sm:grid-cols-2">
                <Card v-if="canContracts && contracts">
                    <CardContent class="flex items-start justify-between gap-3 pt-6">
                        <div>
                            <div class="flex items-center gap-2 text-sm font-medium"><FileSignature class="size-4" />{{ t('docs.vendor_contracts') }}</div>
                            <p class="mt-1 text-xs text-muted-foreground">{{ t('docs.vendor_contracts_hint') }}</p>
                            <p class="mt-2 text-sm">{{ contracts.total }} <span v-if="contracts.attention" class="text-amber-700">· {{ contracts.attention }} {{ t('docs.attention_short') }}</span></p>
                        </div>
                        <Button as-child size="sm" variant="outline"><Link href="/contracts">{{ t('common.open') }}</Link></Button>
                    </CardContent>
                </Card>
                <Card v-if="canTenants">
                    <CardContent class="flex items-start justify-between gap-3 pt-6">
                        <div>
                            <div class="flex items-center gap-2 text-sm font-medium"><Users class="size-4" />{{ t('docs.tenant_kyc') }}</div>
                            <p class="mt-1 text-xs text-muted-foreground">{{ t('docs.tenant_kyc_hint') }}</p>
                            <p v-if="tenantPending !== null" class="mt-2 text-sm">
                                <span v-if="tenantPending > 0" class="text-amber-700">{{ t('docs.tenant_pending', { n: tenantPending }) }}</span>
                                <span v-else>{{ t('docs.tenant_pending_none') }}</span>
                            </p>
                        </div>
                        <Button as-child size="sm" variant="outline"><Link href="/rental/tenants">{{ t('common.open') }}</Link></Button>
                    </CardContent>
                </Card>
            </div>
        </div>
    </AppLayout>
</template>
