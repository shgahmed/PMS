<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can: canPermission } = usePermission();
import FormSelect from '@/components/FormSelect.vue';
import LedgerTabs from '@/components/LedgerTabs.vue';
import Pagination from '@/components/Pagination.vue';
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
    entry_no: string;
    date: string;
    memo: string | null;
    kind: string;
    amount: string;
    cancelled: boolean;
    moved: string | null;
}

const props = defineProps<{
    entries: { data: Row[]; links: { url: string | null; label: string; active: boolean }[] };
    filters: Record<string, string>;
    kinds: string[];
    accounts: { id: number; code: string; name: string; name_bn: string | null }[];
    can: { manage: boolean };
}>();

const { t, locale } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.ledger'), href: '/accounting' },
    { title: t('ledger.tabs.journal'), href: '#' },
]);

const f = reactive({
    search: props.filters.search ?? '',
    kind: props.filters.kind ?? '',
    account_id: props.filters.account_id ?? '',
    from: props.filters.from ?? '',
    to: props.filters.to ?? '',
});
let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
        router.get(route('core.ledger.journal'), query, { preserveState: true, replace: true });
    }, 300);
});

const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
const accName = (a: { name: string; name_bn: string | null }) => (locale.value === 'bn' && a.name_bn ? a.name_bn : a.name);
const tone: Record<string, string> = {
    auto: 'bg-blue-100 text-blue-800',
    manual: 'bg-purple-100 text-purple-800',
    reversal: 'bg-amber-100 text-amber-800',
    opening: 'bg-green-100 text-green-800',
};
</script>

<template>
    <Head :title="t('ledger.tabs.journal')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h1 class="text-2xl font-semibold">{{ t('nav.core.ledger') }}</h1>
                <Button v-if="canPermission('core.ledger.new_entry')" as-child><Link :href="route('core.ledger.create')">{{ t('ledger.new_entry') }}</Link></Button>
            </div>

            <LedgerTabs active="journal" />

            <div class="grid gap-3 md:grid-cols-5">
                <Input v-model="f.search" :placeholder="t('ledger.search')" />
                <FormSelect v-model="f.kind" :placeholder="t('ledger.all_kinds')">
                    <option v-for="k in kinds" :key="k" :value="k">{{ t(`enums.journal_kind.${k}`) }}</option>
                </FormSelect>
                <FormSelect v-model="f.account_id" :placeholder="t('ledger.all_accounts')">
                    <option v-for="a in accounts" :key="a.id" :value="String(a.id)">{{ a.code }} {{ accName(a) }}</option>
                </FormSelect>
                <Input v-model="f.from" type="date" />
                <Input v-model="f.to" type="date" />
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-3 py-2">{{ t('leases.date') }}</th>
                                <th class="px-3 py-2">{{ t('ledger.entry') }}</th>
                                <th class="px-3 py-2">{{ t('ledger.memo') }}</th>
                                <th class="px-3 py-2">{{ t('ledger.kind') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('leases.amount') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="e in entries.data" :key="e.id" class="border-b last:border-0 hover:bg-muted/30" :class="{ 'text-muted-foreground line-through': e.cancelled }">
                                <td class="px-3 py-1.5">
                                    {{ e.date }}
                                    <div v-if="e.moved" class="text-xs no-underline">{{ t('ledger.really', { date: e.moved }) }}</div>
                                </td>
                                <td class="px-3 py-1.5"><Link :href="route('core.ledger.show', e.id)" class="underline">{{ e.entry_no }}</Link></td>
                                <td class="px-3 py-1.5">{{ e.memo }}</td>
                                <td class="px-3 py-1.5"><span class="rounded-full px-2 py-0.5 text-xs" :class="tone[e.kind]">{{ t(`enums.journal_kind.${e.kind}`) }}</span></td>
                                <td class="px-3 py-1.5 text-right">{{ money(e.amount) }}</td>
                            </tr>
                            <tr v-if="entries.data.length === 0"><td colspan="5" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                    <Pagination :links="entries.links" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>