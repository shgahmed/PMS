<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import LedgerTabs from '@/components/LedgerTabs.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

defineProps<{
    closedThrough: string | null;
    log: { id: number; closed_through: string | null; note: string | null; by: string | null; at: string | null }[];
    can: { close: boolean; reopen: boolean };
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.ledger'), href: '/accounting' },
    { title: t('ledger.tabs.periods'), href: '#' },
]);

const today = new Date().toISOString().slice(0, 10);
const close = useForm({ closed_through: '', note: '' });
const reopen = useForm({ closed_through: '', note: '' });

const doClose = () => confirm(t('ledger.close_confirm', { date: close.closed_through })) && close.post(route('core.ledger.periods.close'), { onSuccess: () => close.reset() });
const doReopen = () => confirm(t('ledger.reopen_confirm')) && reopen.post(route('core.ledger.periods.reopen'), { onSuccess: () => reopen.reset() });
</script>

<template>
    <Head :title="t('ledger.tabs.periods')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">{{ t('nav.core.ledger') }}</h1>
            <LedgerTabs active="periods" />

            <Card>
                <CardContent class="pt-6">
                    <div class="text-sm text-muted-foreground">{{ t('ledger.periods_help') }}</div>
                    <div class="mt-2 text-lg font-semibold">
                        {{ closedThrough ? t('ledger.closed_through', { date: closedThrough }) : t('ledger.nothing_closed') }}
                    </div>
                </CardContent>
            </Card>

            <div class="grid gap-4 md:grid-cols-2">
                <Card v-if="can.close">
                    <CardContent class="pt-6">
                        <form class="grid gap-3" @submit.prevent="doClose">
                            <div class="text-sm font-medium">{{ t('ledger.close_books') }}</div>
                            <FormField :label="t('ledger.close_through')" for="c_through" :error="close.errors.closed_through"><Input id="c_through" type="date" v-model="close.closed_through" :max="today" :min="closedThrough ?? undefined" required /></FormField>
                            <FormField :label="t('common.notes')" for="c_note" :error="close.errors.note"><Input id="c_note" v-model="close.note" maxlength="250" /></FormField>
                            <div><Button type="submit" :disabled="close.processing">{{ t('ledger.close_books') }}</Button></div>
                        </form>
                    </CardContent>
                </Card>

                <Card v-if="can.reopen && closedThrough">
                    <CardContent class="pt-6">
                        <form class="grid gap-3" @submit.prevent="doReopen">
                            <div class="text-sm font-medium">{{ t('ledger.reopen_books') }}</div>
                            <p class="text-xs text-muted-foreground">{{ t('ledger.reopen_help') }}</p>
                            <FormField :label="t('ledger.open_from_after')" for="r_through" :error="reopen.errors.closed_through"><Input id="r_through" type="date" v-model="reopen.closed_through" :max="closedThrough" /></FormField>
                            <FormField :label="t('ledger.reason')" for="r_note" :error="reopen.errors.note"><Input id="r_note" v-model="reopen.note" maxlength="250" required /></FormField>
                            <div><Button type="submit" variant="destructive" :disabled="reopen.processing">{{ t('ledger.reopen_books') }}</Button></div>
                        </form>
                    </CardContent>
                </Card>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <div class="border-b bg-muted/50 px-3 py-2 text-sm font-medium">{{ t('ledger.decisions') }}</div>
                    <table class="w-full text-sm">
                        <tbody>
                            <tr v-for="l in log" :key="l.id" class="border-b last:border-0">
                                <td class="px-3 py-1.5">{{ l.at }}</td>
                                <td class="px-3 py-1.5">{{ l.closed_through ? t('ledger.closed_through', { date: l.closed_through }) : t('ledger.all_open') }}</td>
                                <td class="px-3 py-1.5">{{ l.note }}</td>
                                <td class="px-3 py-1.5 text-muted-foreground">{{ l.by }}</td>
                            </tr>
                            <tr v-if="log.length === 0"><td class="px-4 py-6 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>