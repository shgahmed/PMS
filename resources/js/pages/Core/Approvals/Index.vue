<script setup lang="ts">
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
    title: string;
    amount: number;
    building: string | null;
    requester: string | null;
    requested_at: string | null;
    status: string;
    decider: string | null;
    decided_at: string | null;
    note: string | null;
    own: boolean;
    href: string | null;
}

defineProps<{
    approvals: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    view: string;
    isOwner: boolean;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('approvals.title'), href: '/approvals' },
]);

const errors = computed(() => Object.values((usePage().props.errors ?? {}) as Record<string, string>));
const money = (v: number) => v.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });

const approve = (r: Row) => router.post(route('core.approvals.decide', r.id), { approve: true }, { preserveScroll: true });
const reject = (r: Row) => {
    const note = prompt(t('approvals.reject_reason'));
    if (note === null) return;
    router.post(route('core.approvals.decide', r.id), { approve: false, note }, { preserveScroll: true });
};
</script>

<template>
    <Head :title="t('approvals.title')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div>
                <h1 class="text-2xl font-semibold">{{ t('approvals.title') }}</h1>
                <p class="text-sm text-muted-foreground">{{ t('approvals.hint') }}</p>
            </div>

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
                                    <div class="text-xs text-muted-foreground">{{ t(`enums.approval_type.${r.type}`) }}</div>
                                </td>
                                <td class="px-4 py-2">{{ r.building ?? t('inventory.head_office') }}</td>
                                <td class="px-4 py-2 text-right">{{ money(r.amount) }}</td>
                                <td class="px-4 py-2">{{ r.requester }}<div class="text-xs text-muted-foreground">{{ r.requested_at }}</div></td>
                                <td class="px-4 py-2">
                                    <template v-if="r.status === 'pending'">
                                        <span v-if="r.own && !isOwner" class="text-xs text-muted-foreground">{{ t('approvals.own') }}</span>
                                        <div v-else class="flex gap-2">
                                            <Button size="sm" @click="approve(r)">{{ t('approvals.approve') }}</Button>
                                            <Button size="sm" variant="outline" @click="reject(r)">{{ t('approvals.reject') }}</Button>
                                        </div>
                                    </template>
                                    <template v-else>
                                        <span class="rounded-full px-2 py-0.5 text-xs" :class="r.status === 'approved' ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'">{{ t(`approvals.status.${r.status}`) }}</span>
                                        <div class="mt-0.5 text-xs text-muted-foreground">{{ r.decider }} · {{ r.decided_at }}</div>
                                        <div v-if="r.note" class="text-xs text-muted-foreground">“{{ r.note }}”</div>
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
