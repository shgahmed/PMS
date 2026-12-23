<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import Pagination from '@/components/Pagination.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, reactive, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface Row {
    id: number;
    date: string;
    building: string | null;
    source: string;
    amount: string;
    note: string | null;
    creator: string | null;
}

const props = defineProps<{
    incomes: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    total: string;
    filters: Record<string, string>;
    buildings: { id: number; name: string }[];
    sources: ({ code: string; label: string } | string)[];
    canManage: boolean;
    today: string;
}>();

const { t } = useI18n();
const sourceOptions = computed(() =>
    props.sources.map((s) => (typeof s === 'string' ? { code: s, label: t(`enums.income_source.${s}`, s) } : s)),
);
const sourceLabel = (code: string) => sourceOptions.value.find((s) => s.code === code)?.label ?? t(`enums.income_source.${code}`, code);
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.income'), href: '/rental/income' },
]);

const f = reactive({ building_id: props.filters.building_id ?? '', source: props.filters.source ?? '', from: props.filters.from ?? '', to: props.filters.to ?? '' });
watch(f, () => {
    const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
    router.get(route('rental.income.index'), query, { preserveState: true, replace: true });
});

const form = useForm({
    building_id: (props.buildings.length === 1 ? props.buildings[0].id : '') as number | string,
    source: (typeof props.sources[0] === 'string' ? props.sources[0] : props.sources[0]?.code) || 'parking',
    amount: '',
    date: props.today,
    note: '',
});
const add = () => form.post(route('rental.income.store'), { preserveScroll: true, onSuccess: () => form.reset('amount', 'note') });
const remove = (id: number) => confirm(t('common.confirm_delete')) && router.delete(route('rental.income.destroy', id), { preserveScroll: true });
const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
</script>

<template>
    <Head :title="t('nav.rental.income')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">{{ t('nav.rental.income') }}</h1>
            <p class="text-sm text-muted-foreground">{{ t('income.hint') }}</p>

            <Card v-if="can('rental.income.add')">
                <CardHeader><CardTitle>{{ t('income.add') }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="grid items-end gap-3 md:grid-cols-6" @submit.prevent="add">
                        <FormField :label="t('units.building')" for="i_building" :error="form.errors.building_id">
                            <FormSelect id="i_building" v-model="form.building_id" :placeholder="t('common.select')">
                                <option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('income.source')" for="i_source" :error="form.errors.source">
                            <FormSelect id="i_source" v-model="form.source">
                                <option v-for="s in sourceOptions" :key="s.code" :value="s.code">{{ s.label }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('leases.amount')" for="i_amount" :error="form.errors.amount"><Input id="i_amount" type="number" step="0.01" min="0" v-model="form.amount" required /></FormField>
                        <FormField :label="t('leases.date')" for="i_date" :error="form.errors.date"><Input id="i_date" type="date" :max="today" v-model="form.date" required /></FormField>
                        <FormField :label="t('common.notes')" for="i_note" :error="form.errors.note"><Input id="i_note" v-model="form.note" /></FormField>
                        <Button v-if="can('rental.income.add')" type="submit" :disabled="form.processing">{{ t('common.add') }}</Button>
                    </form>
                </CardContent>
            </Card>

            <div class="grid gap-3 md:grid-cols-5">
                <FormSelect v-model="f.building_id" :placeholder="t('common.all_buildings')">
                    <option v-for="b in buildings" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                </FormSelect>
                <FormSelect v-model="f.source" :placeholder="t('income.all_sources')">
                    <option v-for="s in sourceOptions" :key="s.code" :value="s.code">{{ s.label }}</option>
                </FormSelect>
                <Input type="date" v-model="f.from" />
                <Input type="date" v-model="f.to" />
                <div class="flex items-center justify-end text-sm">{{ t('due.total') }}:&nbsp;<b>{{ money(total) }}</b></div>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('leases.date') }}</th>
                                <th class="px-4 py-2">{{ t('units.building') }}</th>
                                <th class="px-4 py-2">{{ t('income.source') }}</th>
                                <th class="px-4 py-2">{{ t('common.notes') }}</th>
                                <th class="px-4 py-2 text-right">{{ t('leases.amount') }}</th>
                                <th v-if="can('rental.income.delete')" class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in incomes.data" :key="r.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2">{{ r.date }}</td>
                                <td class="px-4 py-2">{{ r.building }}</td>
                                <td class="px-4 py-2">{{ sourceLabel(r.source) }}</td>
                                <td class="px-4 py-2">{{ r.note }}</td>
                                <td class="px-4 py-2 text-right">{{ money(r.amount) }}</td>
                                <td v-if="can('rental.income.delete')" class="px-4 py-2 text-right"><Button size="sm" variant="ghost" @click="remove(r.id)">{{ t('common.delete') }}</Button></td>
                            </tr>
                            <tr v-if="incomes.data.length === 0"><td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td></tr>
                        </tbody>
                    </table>
                    <Pagination :links="incomes.links" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
