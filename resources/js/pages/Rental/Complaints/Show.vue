<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can: canPermission } = usePermission();
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    complaint: Record<string, any>;
    can: Record<string, boolean>;
    assignees: { id: number; name: string }[];
    costOptions: { categories: { id: number; name: string; name_bn: string | null }[]; methods: string[]; pettyAccounts: { id: number; holder: string | null; balance: string }[] } | null;
}>();

const { t, locale } = useI18n();
const page = usePage();
const c = computed(() => props.complaint);
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.complaints'), href: '/rental/complaints' },
    { title: c.value.ticket_no, href: '#' },
]);

const prio: Record<string, string> = { low: 'bg-slate-100 text-slate-700', normal: 'bg-sky-100 text-sky-800', high: 'bg-amber-100 text-amber-800', urgent: 'bg-red-100 text-red-800' };
const stat: Record<string, string> = {
    open: 'bg-amber-100 text-amber-800',
    assigned: 'bg-blue-100 text-blue-800',
    in_progress: 'bg-indigo-100 text-indigo-800',
    resolved: 'bg-green-100 text-green-800',
    closed: 'bg-muted text-muted-foreground',
    cancelled: 'bg-muted text-muted-foreground',
};
const money = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2 });
const catName = (x: { name: string; name_bn: string | null }) => (locale.value === 'bn' && x.name_bn ? x.name_bn : x.name);
const pageErrors = computed(() => Object.entries((page.props.errors ?? {}) as Record<string, string>).filter(([k]) => ['status', 'assigned_to'].includes(k)).map(([, m]) => m));

const mode = ref<'assign' | 'resolve' | 'reopen' | 'cancel' | null>(null);
const close = () => (mode.value = null);

const assignForm = useForm({ assigned_to: '' as number | string });
const assign = () => assignForm.post(route('rental.complaints.assign', c.value.id), { preserveScroll: true, onSuccess: () => { close(); assignForm.reset(); } });

const start = () => router.post(route('rental.complaints.start', c.value.id), {}, { preserveScroll: true });
const closeTicket = () => router.post(route('rental.complaints.close', c.value.id), {}, { preserveScroll: true });

const resolveForm = useForm({
    note: '',
    cost: '' as string | number,
    category_id: '' as number | string,
    payment_method: 'cash',
    petty_cash_account_id: '' as number | string,
    photo: null as File | null,
});
const resolve = () => resolveForm.post(route('rental.complaints.resolve', c.value.id), { forceFormData: true, preserveScroll: true, onSuccess: () => { close(); resolveForm.reset(); } });
const hasCost = computed(() => Number(resolveForm.cost) > 0);

const reasonForm = useForm({ reason: '' });
const submitReason = () =>
    reasonForm.post(route(mode.value === 'reopen' ? 'rental.complaints.reopen' : 'rental.complaints.cancel', c.value.id), {
        preserveScroll: true,
        onSuccess: () => { close(); reasonForm.reset(); },
    });

const commentForm = useForm({ note: '' });
const comment = () => commentForm.post(route('rental.complaints.comment', c.value.id), { preserveScroll: true, onSuccess: () => commentForm.reset() });
</script>

<template>
    <Head :title="c.ticket_no" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">
                        {{ c.ticket_no }}
                        <span class="ml-2 rounded-full px-2 py-0.5 text-sm font-normal" :class="stat[c.status]">{{ t(`enums.complaint_status.${c.status}`) }}</span>
                        <span class="ml-1 rounded-full px-2 py-0.5 text-sm font-normal" :class="prio[c.priority]">{{ t(`enums.complaint_priority.${c.priority}`) }}</span>
                        <span v-if="c.is_repeat" class="ml-1 rounded-full bg-purple-100 px-2 py-0.5 text-sm font-normal text-purple-800">{{ t('complaints.repeat') }}</span>
                    </h1>
                    <p class="text-lg">{{ c.title }}</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button as-child variant="outline"><Link :href="route('rental.complaints.index')">{{ t('common.back') }}</Link></Button>
                    <Button v-if="can.start && canPermission('rental.complaints.start')" @click="start">{{ t('complaints.start') }}</Button>
                    <Button v-if="can.resolve && canPermission('rental.complaints.resolve')" @click="mode = 'resolve'">{{ t('complaints.resolve') }}</Button>
                    <Button v-if="can.assign && canPermission('rental.complaints.assign')" variant="outline" @click="mode = 'assign'">{{ c.assignee ? t('complaints.reassign') : t('complaints.assign') }}</Button>
                    <Button v-if="can.close && canPermission('rental.complaints.close')" @click="closeTicket">{{ t('complaints.close') }}</Button>
                    <Button v-if="can.reopen && canPermission('rental.complaints.reopen')" variant="outline" @click="mode = 'reopen'">{{ t('complaints.reopen') }}</Button>
                    <Button v-if="can.cancel && canPermission('rental.complaints.cancel')" variant="destructive" @click="mode = 'cancel'">{{ t('complaints.cancel') }}</Button>
                </div>
            </div>

            <p v-for="(m, i) in pageErrors" :key="i" class="rounded-md bg-red-100 px-3 py-2 text-sm text-red-800">{{ m }}</p>

            <!-- assign -->
            <Card v-if="mode === 'assign'"><CardContent class="pt-6">
                <form class="flex flex-wrap items-end gap-3" @submit.prevent="assign">
                    <FormField :label="t('complaints.assignee')" for="assigned_to" :error="assignForm.errors.assigned_to" class="min-w-64">
                        <FormSelect id="assigned_to" v-model="assignForm.assigned_to" :placeholder="t('common.select')">
                            <option v-for="a in assignees" :key="a.id" :value="a.id">{{ a.name }}</option>
                        </FormSelect>
                    </FormField>
                    <Button type="submit" :disabled="assignForm.processing || !assignForm.assigned_to">{{ t('complaints.assign') }}</Button>
                    <Button type="button" variant="ghost" @click="close">{{ t('common.cancel') }}</Button>
                </form>
            </CardContent></Card>

            <!-- resolve -->
            <Card v-if="mode === 'resolve'">
                <CardHeader><CardTitle>{{ t('complaints.resolve') }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="grid gap-3 md:grid-cols-2" @submit.prevent="resolve">
                        <FormField :label="t('complaints.what_done')" for="note" :error="resolveForm.errors.note" class="md:col-span-2"><Input id="note" v-model="resolveForm.note" required /></FormField>
                        <FormField :label="t('checklist.photo')" for="r_photo" :error="resolveForm.errors.photo"><input id="r_photo" type="file" accept="image/*" capture="environment" class="text-sm" @change="resolveForm.photo = ($event.target as HTMLInputElement).files?.[0] ?? null" /></FormField>
                        <template v-if="can.cost && costOptions">
                            <FormField :label="t('complaints.cost')" for="cost" :error="resolveForm.errors.cost"><Input id="cost" type="number" min="0" step="0.01" v-model="resolveForm.cost" /></FormField>
                            <template v-if="hasCost">
                                <FormField :label="t('expenses.category')" for="category_id" :error="resolveForm.errors.category_id">
                                    <FormSelect id="category_id" v-model="resolveForm.category_id" :placeholder="t('common.select')">
                                        <option v-for="k in costOptions.categories" :key="k.id" :value="k.id">{{ catName(k) }}</option>
                                    </FormSelect>
                                </FormField>
                                <FormField :label="t('expenses.payment_method')" for="payment_method" :error="resolveForm.errors.payment_method">
                                    <FormSelect id="payment_method" v-model="resolveForm.payment_method">
                                        <option v-for="m in costOptions.methods" :key="m" :value="m">{{ t(`enums.expense_method.${m}`) }}</option>
                                    </FormSelect>
                                </FormField>
                                <FormField v-if="resolveForm.payment_method === 'petty_cash'" :label="t('pettycash.holder')" for="petty" :error="resolveForm.errors.petty_cash_account_id">
                                    <FormSelect id="petty" v-model="resolveForm.petty_cash_account_id" :placeholder="t('common.select')">
                                        <option v-for="a in costOptions.pettyAccounts" :key="a.id" :value="a.id">{{ a.holder }} ({{ money(a.balance) }})</option>
                                    </FormSelect>
                                </FormField>
                            </template>
                            <p v-if="hasCost" class="text-xs text-muted-foreground md:col-span-2">{{ t('complaints.cost_hint') }}</p>
                        </template>
                        <div class="flex gap-2 md:col-span-2">
                            <Button type="submit" :disabled="resolveForm.processing">{{ t('complaints.resolve') }}</Button>
                            <Button type="button" variant="ghost" @click="close">{{ t('common.cancel') }}</Button>
                        </div>
                    </form>
                </CardContent>
            </Card>

            <!-- reopen / cancel -->
            <Card v-if="mode === 'reopen' || mode === 'cancel'"><CardContent class="pt-6">
                <form class="flex flex-wrap items-end gap-3" @submit.prevent="submitReason">
                    <FormField :label="t('leases.reason')" for="reason" :error="reasonForm.errors.reason" class="min-w-64 flex-1"><Input id="reason" v-model="reasonForm.reason" required /></FormField>
                    <Button type="submit" :variant="mode === 'cancel' ? 'destructive' : 'default'" :disabled="reasonForm.processing">{{ mode === 'cancel' ? t('complaints.cancel') : t('complaints.reopen') }}</Button>
                    <Button type="button" variant="ghost" @click="close">{{ t('common.back') }}</Button>
                </form>
            </CardContent></Card>

            <div class="grid gap-4 lg:grid-cols-3">
                <Card class="lg:col-span-2">
                    <CardContent class="grid gap-x-8 gap-y-2 pt-6 text-sm md:grid-cols-2">
                        <div class="flex justify-between border-b py-1"><span class="text-muted-foreground">{{ t('units.building') }}</span><span>{{ c.building }}<template v-if="c.unit"> / {{ c.unit }}</template><template v-else> / {{ t('complaints.common_area') }}</template></span></div>
                        <div class="flex justify-between border-b py-1"><span class="text-muted-foreground">{{ t('complaints.category') }}</span><span>{{ t(`enums.complaint_category.${c.category}`) }}</span></div>
                        <div class="flex justify-between border-b py-1"><span class="text-muted-foreground">{{ t('complaints.tenant') }}</span><span>{{ c.tenant ? `${c.tenant.name} (${c.tenant.phone})` : '—' }}</span></div>
                        <div class="flex justify-between border-b py-1"><span class="text-muted-foreground">{{ t('complaints.assignee') }}</span><span>{{ c.assignee ?? '—' }}</span></div>
                        <div class="flex justify-between border-b py-1"><span class="text-muted-foreground">{{ t('complaints.vendor') }}</span><span>{{ c.vendor?.name ?? '—' }}</span></div>
                        <div class="flex justify-between border-b py-1"><span class="text-muted-foreground">{{ t('complaints.reported') }}</span><span>{{ c.reporter }} · {{ c.created_at }}</span></div>
                        <div class="flex justify-between border-b py-1"><span class="text-muted-foreground">{{ t('complaints.due') }}</span><span :class="{ 'font-medium text-red-600': c.overdue }">{{ c.due_at ?? '—' }}<template v-if="c.overdue"> ({{ t('complaints.overdue') }})</template></span></div>
                        <p v-if="c.description" class="md:col-span-2">{{ c.description }}</p>
                        <template v-if="c.resolved_at">
                            <div class="flex justify-between border-b py-1 md:col-span-2"><span class="text-muted-foreground">{{ t('complaints.resolved_by') }}</span><span>{{ c.resolver }} · {{ c.resolved_at }}</span></div>
                            <p v-if="c.resolution_note" class="md:col-span-2">{{ c.resolution_note }}</p>
                        </template>
                        <div v-if="c.cost" class="flex justify-between border-b py-1 md:col-span-2">
                            <span class="text-muted-foreground">{{ t('complaints.cost') }}</span>
                            <span><b>{{ money(c.cost) }}</b><template v-if="c.expense"> · <Link :href="route('core.expenses.show', c.expense.id)" class="underline">{{ c.expense.voucher_no }}</Link> ({{ t(`enums.expense_status.${c.expense.status}`) }})</template></span>
                        </div>
                        <p v-if="c.reopen_count" class="text-xs text-muted-foreground md:col-span-2">{{ t('complaints.reopened_n', { n: c.reopen_count }) }}</p>
                    </CardContent>
                </Card>

                <Card v-if="c.has_photo || c.has_resolved_photo">
                    <CardContent class="flex flex-col gap-3 pt-6">
                        <a v-if="c.has_photo" :href="route('rental.complaints.photo', [c.id, 'before'])" target="_blank" rel="noopener">
                            <div class="mb-1 text-xs text-muted-foreground">{{ t('complaints.photo_before') }}</div>
                            <img :src="route('rental.complaints.photo', [c.id, 'before'])" alt="" class="max-h-56 rounded border" />
                        </a>
                        <a v-if="c.has_resolved_photo" :href="route('rental.complaints.photo', [c.id, 'after'])" target="_blank" rel="noopener">
                            <div class="mb-1 text-xs text-muted-foreground">{{ t('complaints.photo_after') }}</div>
                            <img :src="route('rental.complaints.photo', [c.id, 'after'])" alt="" class="max-h-56 rounded border" />
                        </a>
                    </CardContent>
                </Card>
            </div>

            <Card>
                <CardHeader><CardTitle>{{ t('complaints.history') }}</CardTitle></CardHeader>
                <CardContent class="flex flex-col gap-3 text-sm">
                    <div v-for="e in c.events" :key="e.id" class="flex gap-3 border-b pb-2 last:border-0">
                        <span class="w-32 shrink-0 text-xs text-muted-foreground">{{ e.at }}</span>
                        <div>
                            <b>{{ e.user ?? '—' }}</b>
                            <span v-if="e.type === 'created'"> · {{ t('complaints.ev_created') }}</span>
                            <span v-else-if="e.type === 'status'"> · {{ t(`enums.complaint_status.${e.from}`) }} → <b>{{ t(`enums.complaint_status.${e.to}`) }}</b></span>
                            <span v-else-if="e.type === 'assigned'"> · {{ t('complaints.ev_assigned') }}</span>
                            <div v-if="e.note" class="text-muted-foreground">{{ e.note }}</div>
                        </div>
                    </div>
                    <form v-if="can.comment && canPermission('rental.complaints.comment')" class="flex flex-wrap items-end gap-2 pt-2" @submit.prevent="comment">
                        <FormField :label="t('complaints.add_comment')" for="comment" :error="commentForm.errors.note" class="min-w-64 flex-1"><Input id="comment" v-model="commentForm.note" /></FormField>
                        <Button type="submit" variant="outline" :disabled="commentForm.processing || !commentForm.note">{{ t('common.add') }}</Button>
                    </form>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
