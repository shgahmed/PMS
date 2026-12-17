<script setup lang="ts">
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface Row {
    entry_id: number;
    entry_no: string;
    date: string;
    kind: string;
    memo: string | null;
    debit: string | null;
    credit: string | null;
    balance: string;
}

const props = defineProps<{
    account: { id: number; code: string; name: string; name_bn: string | null; type: string; group: string | null };
    ledger: { opening: string; closing: string; debit: string; credit: string; rows: Row[]; total: number };
    page: number;
    pages: number;
    filters: { from: string; to: string; building_id: string };
    buildings: { id: number; name: string }[];
    seesAll: boolean;
}>();

const { t, locale } = useI18n();
const title = computed(() => (locale.value === 'bn' && props.account.name_bn ? props.account.name_bn : props.account.name));
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.ledger'), href: '/accounting' },
    { title: `${props.account.code} ${title.value}`, href: '#' },
]);

const f = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
        router.get(route('core.ledger.account', props.account.id), query, { preserveState: true, replace: true });
    }, 300);
});

const go = (page: number) => {
    const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
    router.get(route('core.ledger.account', props.account.id), { ...query, page }, { preserveState: true });
};
const money = (v: string | number | null) => (v === null ? '' : Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 }));
</script>

<template>
    <Head :title="`${account.code} ${title}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ account.code }} · {{ title }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t(`enums.account_type.${account.type}`) }}<span v-if="account.group"> · {{ account.group }}</span></p>
                </div>
                <Button variant="outline" as-child><Link :href="route('core.ledger.trial')">{{ t('ledger.back') }}</Link></Button>
            </div>

            <div class="grid gap-3 md:grid-cols-3">
                <Input v-model="f.from" type="date" />
                <Input v-model="f.to" type="date" />
                <FormSelect v-model="f.building_id" :placeholder="t('common.all_buildings')">
                    <option v-if="seesAll" value="head_office">{{ t('expenses.head_office') }}</option>
                    <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                </FormSelect>
            </div>

            <div class="grid gap-3 md:grid-cols-4">
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('ledger.opening') }}</div><div class="text-lg font-semibold">{{ money(ledger.opening) }}</div></CardContent></Card>
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('ledger.debit') }}</div><div class="text-lg font-semibold">{{ money(ledger.debit) }}</div></CardContent></Card>
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('ledger.credit') }}</div><div class="text-lg font-semibold">{{ money(ledger.credit) }}</div></CardContent></Card>
                <Card><CardContent class="pt-4"><div class="text-xs text-muted-foreground">{{ t('ledger.closing') }}</div><div class="text-lg font-semibold">{{ money(ledger.closing) }}</div></CardContent></Card>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-3 py-2">{{ t('leases.date') }}</th>
                                <th class="px-3 py-2">{{ t('ledger.entry') }}</th>
                                <th class="px-3 py-2">{{ t('ledger.memo') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('ledger.debit') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('ledger.credit') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('ledger.balance') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(r, i) in ledger.rows" :key="i" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-3 py-1.5">{{ r.date }}</td>
                                <td class="px-3 py-1.5"><Link :href="route('core.ledger.show', r.entry_id)" class="underline">{{ r.entry_no }}</Link></td>
                                <td class="px-3 py-1.5">{{ r.memo }}</td>
                                <td class="px-3 py-1.5 text-right">{{ money(r.debit) }}</td>
                                <td class="px-3 py-1.5 text-right">{{ money(r.credit) }}</td>
                                <td class="px-3 py-1.5 text-right font-medium">{{ money(r.balance) }}</td>
                            </tr>
                            <tr v-if="ledger.rows.length === 0"><td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>

            <div v-if="pages > 1" class="flex items-center justify-center gap-2 text-sm">
                <Button variant="outline" size="sm" :disabled="page <= 1" @click="go(page - 1)">‹</Button>
                <span>{{ page }} / {{ pages }}</span>
                <Button variant="outline" size="sm" :disabled="page >= pages" @click="go(page + 1)">›</Button>
            </div>
        </div>
    </AppLayout>
</template>