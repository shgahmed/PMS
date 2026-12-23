<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormField from '@/components/FormField.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

interface Line {
    account_id: number;
    code: string;
    account: string;
    account_bn: string | null;
    building: string | null;
    memo: string | null;
    debit: string | null;
    credit: string | null;
}

const props = defineProps<{
    entry: {
        id: number;
        entry_no: string;
        date: string;
        memo: string | null;
        kind: string;
        moved: string | null;
        by: string | null;
        reverses: { id: number; entry_no: string } | null;
        reversed_by: { id: number; entry_no: string } | null;
        source: string | null;
    };
    lines: Line[];
    partial: boolean;
    canReverse: boolean;
}>();

const { t, locale } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.ledger'), href: '/accounting' },
    { title: t('ledger.tabs.journal'), href: '/accounting/journal' },
    { title: props.entry.entry_no, href: '#' },
]);

const form = useForm({ reason: '' });
const reverse = () => {
    if (confirm(t('ledger.reverse_confirm'))) form.post(route('core.ledger.reverse', props.entry.id));
};
const money = (v: string | null) => (v === null ? '' : Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 }));
const name = (l: Line) => (locale.value === 'bn' && l.account_bn ? l.account_bn : l.account);
const total = (side: 'debit' | 'credit') => props.lines.reduce((s, l) => s + Number(l[side] ?? 0), 0);
</script>

<template>
    <Head :title="entry.entry_no" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ entry.entry_no }}</h1>
                    <p class="text-sm text-muted-foreground">
                        {{ entry.date }} · {{ t(`enums.journal_kind.${entry.kind}`) }}<span v-if="entry.by"> · {{ entry.by }}</span>
                    </p>
                </div>
                <Button variant="outline" as-child><Link :href="route('core.ledger.journal')">{{ t('ledger.back') }}</Link></Button>
            </div>

            <p v-if="entry.memo" class="text-sm">{{ entry.memo }}</p>
            <p v-if="entry.moved" class="rounded-md bg-amber-100 px-3 py-2 text-sm text-amber-900">{{ t('ledger.moved_note', { date: entry.moved }) }}</p>
            <p v-if="entry.reversed_by" class="rounded-md bg-amber-100 px-3 py-2 text-sm text-amber-900">
                {{ t('ledger.cancelled_by') }}
                <Link :href="route('core.ledger.show', entry.reversed_by.id)" class="underline">{{ entry.reversed_by.entry_no }}</Link>
            </p>
            <p v-if="entry.reverses" class="rounded-md bg-muted px-3 py-2 text-sm">
                {{ t('ledger.mirror_of') }}
                <Link :href="route('core.ledger.show', entry.reverses.id)" class="underline">{{ entry.reverses.entry_no }}</Link>
            </p>
            <p v-if="partial" class="rounded-md bg-muted px-3 py-2 text-sm">{{ t('ledger.partial_view') }}</p>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-3 py-2">{{ t('ledger.account') }}</th>
                                <th class="px-3 py-2">{{ t('units.building') }}</th>
                                <th class="px-3 py-2">{{ t('ledger.memo') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('ledger.debit') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('ledger.credit') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(l, i) in lines" :key="i" class="border-b last:border-0">
                                <td class="px-3 py-1.5"><Link :href="route('core.ledger.account', l.account_id)" class="underline">{{ l.code }} {{ name(l) }}</Link></td>
                                <td class="px-3 py-1.5">{{ l.building ?? t('expenses.head_office') }}</td>
                                <td class="px-3 py-1.5">{{ l.memo }}</td>
                                <td class="px-3 py-1.5 text-right">{{ money(l.debit) }}</td>
                                <td class="px-3 py-1.5 text-right">{{ money(l.credit) }}</td>
                            </tr>
                        </tbody>
                        <tfoot class="border-t-2 bg-muted/40 font-semibold">
                            <tr>
                                <td class="px-3 py-2" colspan="3">{{ t('ledger.total') }}</td>
                                <td class="px-3 py-2 text-right">{{ money(String(total('debit'))) }}</td>
                                <td class="px-3 py-2 text-right">{{ money(String(total('credit'))) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </CardContent>
            </Card>

            <Card v-if="canReverse">
                <CardContent class="pt-6">
                    <form class="flex flex-wrap items-end gap-3" @submit.prevent="reverse">
                        <FormField :label="t('ledger.reason')" for="reason" :error="form.errors.reason" class="min-w-64 flex-1">
                            <Input id="reason" v-model="form.reason" required maxlength="200" />
                        </FormField>
                        <Button v-if="can('core.ledger.reverse')" type="submit" variant="destructive" :disabled="form.processing">{{ t('ledger.reverse') }}</Button>
                    </form>
                    <p class="mt-2 text-xs text-muted-foreground">{{ t('ledger.reverse_help') }}</p>
                </CardContent>
            </Card>
            <p v-else-if="entry.kind === 'auto' && !entry.reversed_by" class="text-xs text-muted-foreground">{{ t('ledger.auto_help') }}</p>
        </div>
    </AppLayout>
</template>