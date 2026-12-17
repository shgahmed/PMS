<script setup lang="ts">
import Pagination from '@/components/Pagination.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

interface Alert {
    id: string;
    kind: string;
    level: 'warn' | 'critical';
    params: Record<string, string | number>;
    url: string | null;
    read: boolean;
    at: string;
}

const props = defineProps<{
    alerts: { data: Alert[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    unread: number;
    filters: { unread: boolean };
}>();

const { t, te } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.alerts'), href: '/alerts' },
]);

const text = (a: Alert) => (te(`alerts.kind.${a.kind}.${a.level}`) ? t(`alerts.kind.${a.kind}.${a.level}`, a.params) : a.kind);
const toggle = () => router.get(route('core.alerts.index'), props.filters.unread ? {} : { unread: 1 }, { preserveState: true, replace: true });
const readAll = () => router.post(route('core.alerts.read-all'), {}, { preserveScroll: true });
</script>

<template>
    <Head :title="t('nav.alerts')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('nav.alerts') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('alerts.subtitle') }}</p>
                </div>
                <div class="flex gap-2">
                    <Button variant="outline" @click="toggle">{{ filters.unread ? t('alerts.show_all') : t('alerts.only_unread', { n: unread }) }}</Button>
                    <Button v-if="unread > 0" variant="outline" @click="readAll">{{ t('alerts.mark_all') }}</Button>
                </div>
            </div>

            <Card>
                <CardContent class="p-0">
                    <p v-if="!alerts.data.length" class="p-6 text-center text-sm text-muted-foreground">{{ t('alerts.none') }}</p>
                    <Link
                        v-for="a in alerts.data"
                        :key="a.id"
                        :href="route('core.alerts.open', a.id)"
                        class="flex items-start gap-3 border-b px-4 py-3 last:border-0 hover:bg-muted/50"
                        :class="a.read ? 'opacity-60' : ''"
                    >
                        <span class="mt-1 size-2.5 shrink-0 rounded-full" :class="a.level === 'critical' ? 'bg-red-500' : 'bg-amber-500'" />
                        <div class="flex-1">
                            <div class="text-sm" :class="a.read ? '' : 'font-medium'">{{ text(a) }}</div>
                            <div class="text-xs text-muted-foreground">
                                {{ t(`alerts.level.${a.level}`) }} · {{ a.at }}
                            </div>
                        </div>
                    </Link>
                </CardContent>
            </Card>

            <Pagination :links="alerts.links" />
        </div>
    </AppLayout>
</template>
