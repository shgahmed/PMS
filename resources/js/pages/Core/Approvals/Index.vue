<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import Pagination from '@/components/Pagination.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

interface Row {
    id: number;
    type: string;
    level: string | null;
    level_label: string | null;
    step: number;
    title: string;
    amount: number;
    building: string | null;
    requester: string | null;
    assignee: string | null;
    requested_at: string | null;
    status: string;
    decider: string | null;
    decided_at: string | null;
    note: string | null;
    own: boolean;
    can_decide: boolean;
    can_unapprove: boolean;
    href: string | null;
    chain_total: number;
}

interface ChainStep {
    key: string;
    label: string;
    user_id: number;
}

const props = defineProps<{
    approvals: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    view: string;
    isOwner: boolean;
    chain: ChainStep[];
    canManageChain: boolean;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('approvals.title'), href: '/approvals' },
]);

const errors = computed(() => Object.values((usePage().props.errors ?? {}) as Record<string, string>));
const money = (v: number) => v.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });

const stepLabel = (r: Row) => {
    if (r.level_label) return r.level_label;
    if (r.level) return t(`enums.approval_level.${r.level}`, r.level);
    return null;
};

const approve = (r: Row) => router.post(route('core.approvals.decide', r.id), { approve: true }, { preserveScroll: true });
const reject = (r: Row) => {
    const note = prompt(t('approvals.reject_reason'));
    if (note === null) return;
    router.post(route('core.approvals.decide', r.id), { approve: false, note }, { preserveScroll: true });
};
const unapprove = (r: Row) => {
    if (!confirm(t('approvals.unapprove_confirm'))) return;
    const note = prompt(t('approvals.unapprove_reason')) ?? '';
    router.post(route('core.approvals.unapprove', r.id), { note }, { preserveScroll: true });
};
</script>

<template>
    <Head :title="t('approvals.title')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('approvals.title') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('approvals.hint') }}</p>
                </div>
                <Button v-if="canManageChain" as-child variant="outline" size="sm">
                    <Link :href="route('admin.organization.index')">{{ t('approvals.configure_chain') }}</Link>
                </Button>
            </div>

            <div v-if="chain.length" class="rounded-md border bg-muted/30 px-4 py-3 text-sm">
                <div class="mb-1 font-medium">{{ t('approvals.chain_title') }}</div>
                <div class="flex flex-wrap items-center gap-1 text-muted-foreground">
                    <template v-for="(step, i) in chain" :key="step.key">
                        <span v-if="i > 0" class="px-1">→</span>
                        <span>{{ step.label }}</span>
                    </template>
                    <span class="mx-2">·</span>
                    <span>{{ t('approvals.chain_reverse') }}</span>
                </div>
            </div>
            <div v-else-if="canManageChain" class="rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                {{ t('approvals.chain_empty') }}
                <Link :href="route('admin.organization.index')" class="ml-1 font-medium underline">{{ t('approvals.configure_chain') }}</Link>
            </div>

            <p class="text-sm text-muted-foreground">{{ t('approvals.wo_ra_note') }}</p>

            <div class="flex gap-2">
                <Button as-child size="sm" :variant="view === 'pending' ? 'default' : 'outline'"><Link :href="route('core.approvals.index')">{{ t('approvals.waiting') }}</Link></Button>
                <Button as-child size="sm" :variant="view === 'done' ? 'default' : 'outline'"><Link :href="route('core.approvals.index', { view: 'done' })">{{ t('approvals.decided') }}</Link></Button>
            </div>

            <div v-if="errors.length" class="rounded-md border border-red-300 bg-red-50 px-4 py-2 text-sm text-red-700">{{ errors.join(' ') }}</div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('approvals.request') }}</th>
                                <th class="px-4 py-2">{{ t('units.building') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('contracts.amount') }}</th>
                                <th class="px-4 py-2">{{ t('approvals.requested_by') }}</th>
                                <th class="px-4 py-2">{{ view === 'pending' ? t('common.actions') : t('common.status') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in approvals.data" :key="r.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2">
                                    <Link v-if="r.href" :href="r.href" class="font-medium hover:underline">{{ r.title }}</Link>
                                    <span v-else class="font-medium">{{ r.title }}</span>
                                    <div class="text-xs text-muted-foreground">
                                        {{ t(`enums.approval_type.${r.type}`) }}
                                        <span v-if="stepLabel(r)"> · {{ stepLabel(r) }}</span>
                                        <span v-if="r.chain_total > 1"> · {{ t('approvals.step_of', { step: r.step, total: r.chain_total }) }}</span>
                                        <span v-if="r.assignee"> · {{ r.assignee }}</span>
                                    </div>
                                </td>
                                <td class="px-4 py-2">{{ r.building ?? t('inventory.head_office') }}</td>
                                <td class="px-4 py-2 text-right">{{ money(r.amount) }}</td>
                                <td class="px-4 py-2">{{ r.requester }}<div class="text-xs text-muted-foreground">{{ r.requested_at }}</div></td>
                                <td class="px-4 py-2">
                                    <template v-if="r.status === 'pending'">
                                        <span v-if="r.own && !isOwner" class="text-xs text-muted-foreground">{{ t('approvals.own') }}</span>
                                        <div v-else-if="r.can_decide" class="flex flex-wrap gap-2">
                                            <Button v-if="can('core.approvals.approve')" size="sm" @click="approve(r)">{{ t('approvals.approve') }}</Button>
                                            <Button v-if="can('core.approvals.reject')" size="sm" variant="outline" @click="reject(r)">{{ t('approvals.reject') }}</Button>
                                        </div>
                                        <span v-else class="text-xs text-muted-foreground">{{ t('approvals.waiting') }}</span>
                                        <div v-if="r.can_unapprove" class="mt-1">
                                            <Button v-if="can('core.approvals.unapprove')" size="sm" variant="ghost" class="h-7 px-2 text-xs" @click="unapprove(r)">{{ t('approvals.unapprove') }}</Button>
                                        </div>
                                    </template>
                                    <template v-else>
                                        <span class="rounded-full px-2 py-0.5 text-xs" :class="r.status === 'approved' ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'">{{ t(`approvals.status.${r.status}`) }}</span>
                                        <div class="mt-0.5 text-xs text-muted-foreground">{{ r.decider }} · {{ r.decided_at }}</div>
                                        <div v-if="r.note" class="text-xs text-muted-foreground">“{{ r.note }}”</div>
                                        <div v-if="r.can_unapprove" class="mt-1">
                                            <Button v-if="can('core.approvals.unapprove')" size="sm" variant="ghost" class="h-7 px-2 text-xs" @click="unapprove(r)">{{ t('approvals.unapprove') }}</Button>
                                        </div>
                                    </template>
                                </td>
                            </tr>
                            <tr v-if="approvals.data.length === 0"><td colspan="5" class="px-4 py-8 text-center text-muted-foreground">{{ t('approvals.none') }}</td></tr>
                        </tbody>
                    </table>
                    <Pagination :links="approvals.links" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
