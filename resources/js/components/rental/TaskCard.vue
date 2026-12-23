<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{ task: Record<string, any> }>();

const { t, locale } = useI18n();
const x = computed(() => props.task);
const title = computed(() => (locale.value === 'bn' && x.value.title_bn ? x.value.title_bn : x.value.title));
const mode = ref<'complete' | 'skip' | 'send_back' | 'verify' | null>(null);

const badge: Record<string, string> = {
    pending: 'bg-amber-100 text-amber-800',
    done: 'bg-blue-100 text-blue-800',
    verified: 'bg-green-100 text-green-800',
    skipped: 'bg-muted text-muted-foreground',
};
const priorityDot: Record<string, string> = { low: 'bg-slate-300', normal: 'bg-sky-400', high: 'bg-red-500' };

// "simple" tasks need no extra input: one tap completes them
const simple = computed(() => x.value.input_type === 'check' && !x.value.photo_required);

const form = useForm({
    value_text: '',
    value_number: '' as string | number,
    pass_fail: null as number | null,
    remark: '',
    photo: null as File | null,
});
const skipForm = useForm({ reason: '' });
const backForm = useForm({ note: '' });
const verifyForm = useForm({ score: 5 as number | null });

const onPhoto = (e: Event) => (form.photo = (e.target as HTMLInputElement).files?.[0] ?? null);
const close = () => (mode.value = null);

const send = () => form.post(route('rental.checklist.complete', x.value.id), { forceFormData: true, preserveScroll: true, onSuccess: () => { close(); form.reset(); } });
const quickDone = () => (simple.value ? form.post(route('rental.checklist.complete', x.value.id), { preserveScroll: true }) : (mode.value = 'complete'));
const skip = () => skipForm.post(route('rental.checklist.skip', x.value.id), { preserveScroll: true, onSuccess: () => { close(); skipForm.reset(); } });
const sendBack = () => backForm.post(route('rental.checklist.send-back', x.value.id), { preserveScroll: true, onSuccess: () => { close(); backForm.reset(); } });
const verify = () => verifyForm.post(route('rental.checklist.verify', x.value.id), { preserveScroll: true, onSuccess: close });
</script>

<template>
    <div class="rounded-lg border p-3" :class="{ 'border-red-300 bg-red-50/40': x.overdue }">
        <div class="flex items-start gap-3">
            <span class="mt-1.5 h-2.5 w-2.5 shrink-0 rounded-full" :class="priorityDot[x.priority]" :title="t(`enums.task_priority.${x.priority}`)"></span>
            <div class="min-w-0 flex-1">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-medium" :class="{ 'line-through opacity-60': x.status === 'skipped' }">{{ title }}</span>
                    <span class="rounded-full px-2 py-0.5 text-xs" :class="badge[x.status]">{{ t(`enums.task_status.${x.status}`) }}</span>
                    <span v-if="x.overdue" class="rounded-full bg-red-100 px-2 py-0.5 text-xs text-red-800">{{ t('checklist.overdue') }}</span>
                </div>
                <p v-if="x.description" class="text-xs text-muted-foreground">{{ x.description }}</p>
                <p class="mt-0.5 text-xs text-muted-foreground">
                    <template v-if="x.due_time">{{ t('checklist.due_by', { time: x.due_time }) }} · </template>
                    {{ t(`enums.task_role.${x.role}`) }}
                    <template v-if="x.photo_required"> · {{ t('checklist.photo_required') }}</template>
                </p>

                <!-- what was recorded -->
                <p v-if="x.status === 'done' || x.status === 'verified'" class="mt-1 text-sm">
                    <span v-if="x.value_number !== null">{{ x.input_label ?? t('checklist.value') }}: <b>{{ Number(x.value_number) }}</b> · </span>
                    <span v-if="x.value_text">{{ x.input_label ?? t('checklist.value') }}: <b>{{ x.value_text }}</b> · </span>
                    <span v-if="x.pass_fail !== null" :class="x.pass_fail ? 'text-green-700' : 'text-red-700'"><b>{{ x.pass_fail ? t('checklist.pass') : t('checklist.fail') }}</b> · </span>
                    <span v-if="x.remark">{{ x.remark }} · </span>
                    <span class="text-xs text-muted-foreground">{{ x.completed_by }} {{ x.completed_at }}</span>
                    <a v-if="x.has_photo" :href="route('rental.checklist.photo', x.id)" target="_blank" rel="noopener" class="ml-2 text-xs underline">{{ t('checklist.photo') }}</a>
                </p>
                <p v-if="x.status === 'verified'" class="text-xs text-green-700">
                    {{ t('checklist.verified_by', { name: x.verified_by ?? '' }) }}<template v-if="x.score"> · {{ '★'.repeat(x.score) }}</template>
                </p>
                <p v-if="x.status === 'skipped'" class="text-xs text-muted-foreground">{{ t('checklist.skip_reason') }}: {{ x.skip_reason }}</p>
                <p v-if="x.status === 'pending' && x.review_note" class="text-xs text-red-700">{{ t('checklist.sent_back_note') }}: {{ x.review_note }}</p>
            </div>

            <div class="flex shrink-0 flex-col gap-1 sm:flex-row">
                <template v-if="x.can_work && !mode">
                    <Button v-if="can('rental.checklist.complete')" size="sm" :disabled="form.processing" @click="quickDone">{{ t('checklist.mark_done') }}</Button>
                    <Button v-if="can('rental.checklist.skip')" size="sm" variant="ghost" @click="mode = 'skip'">{{ t('checklist.skip') }}</Button>
                </template>
                <template v-if="x.can_review && !mode">
                    <Button v-if="can('rental.checklist.verify')" size="sm" @click="mode = 'verify'">{{ t('checklist.verify') }}</Button>
                    <Button v-if="can('rental.checklist.send_back')" size="sm" variant="outline" @click="mode = 'send_back'">{{ t('checklist.send_back') }}</Button>
                </template>
            </div>
        </div>

        <!-- complete -->
        <form v-if="mode === 'complete'" class="mt-3 grid gap-2 border-t pt-3 md:grid-cols-2" @submit.prevent="send">
            <label v-if="x.input_type === 'number'" class="flex flex-col gap-1 text-sm">{{ x.input_label ?? t('checklist.value') }}
                <Input type="number" step="any" inputmode="decimal" v-model="form.value_number" required />
            </label>
            <label v-if="x.input_type === 'text'" class="flex flex-col gap-1 text-sm">{{ x.input_label ?? t('checklist.value') }}
                <Input v-model="form.value_text" required />
            </label>
            <div v-if="x.input_type === 'pass_fail'" class="flex items-center gap-4 text-sm">
                <label class="flex items-center gap-1"><input type="radio" :value="1" v-model="form.pass_fail" required /> {{ t('checklist.pass') }}</label>
                <label class="flex items-center gap-1"><input type="radio" :value="0" v-model="form.pass_fail" /> {{ t('checklist.fail') }}</label>
            </div>
            <label v-if="x.photo_required" class="flex flex-col gap-1 text-sm">{{ t('checklist.photo') }} *
                <input type="file" accept="image/*" capture="environment" required class="text-sm" @change="onPhoto" />
            </label>
            <label class="flex flex-col gap-1 text-sm md:col-span-2">{{ t('checklist.remark') }}
                <Input v-model="form.remark" />
            </label>
            <p v-for="(m, k) in form.errors" :key="k" class="text-sm text-red-600 md:col-span-2">{{ m }}</p>
            <div class="flex gap-2 md:col-span-2">
                <Button type="submit" size="sm" :disabled="form.processing">{{ t('checklist.mark_done') }}</Button>
                <Button type="button" size="sm" variant="ghost" @click="close">{{ t('common.cancel') }}</Button>
            </div>
        </form>

        <!-- skip -->
        <form v-if="mode === 'skip'" class="mt-3 flex flex-wrap items-end gap-2 border-t pt-3" @submit.prevent="skip">
            <label class="flex min-w-56 flex-1 flex-col gap-1 text-sm">{{ t('checklist.skip_reason') }} *
                <Input v-model="skipForm.reason" required />
            </label>
            <Button type="submit" size="sm" :disabled="skipForm.processing">{{ t('checklist.skip') }}</Button>
            <Button type="button" size="sm" variant="ghost" @click="close">{{ t('common.cancel') }}</Button>
            <p v-if="skipForm.errors.reason" class="w-full text-sm text-red-600">{{ skipForm.errors.reason }}</p>
        </form>

        <!-- verify -->
        <form v-if="mode === 'verify'" class="mt-3 flex flex-wrap items-end gap-2 border-t pt-3" @submit.prevent="verify">
            <label class="flex flex-col gap-1 text-sm">{{ t('checklist.score') }}
                <select v-model.number="verifyForm.score" class="h-9 rounded-md border bg-background px-2">
                    <option v-for="s in [5, 4, 3, 2, 1]" :key="s" :value="s">{{ '★'.repeat(s) }}</option>
                </select>
            </label>
            <Button type="submit" size="sm" :disabled="verifyForm.processing">{{ t('checklist.verify') }}</Button>
            <Button type="button" size="sm" variant="ghost" @click="close">{{ t('common.cancel') }}</Button>
        </form>

        <!-- send back -->
        <form v-if="mode === 'send_back'" class="mt-3 flex flex-wrap items-end gap-2 border-t pt-3" @submit.prevent="sendBack">
            <label class="flex min-w-56 flex-1 flex-col gap-1 text-sm">{{ t('checklist.send_back_note') }} *
                <Input v-model="backForm.note" required />
            </label>
            <Button type="submit" size="sm" variant="destructive" :disabled="backForm.processing">{{ t('checklist.send_back') }}</Button>
            <Button type="button" size="sm" variant="ghost" @click="close">{{ t('common.cancel') }}</Button>
            <p v-if="backForm.errors.note" class="w-full text-sm text-red-600">{{ backForm.errors.note }}</p>
        </form>

        <template v-if="!mode">
            <p v-for="(m, k) in form.errors" :key="k" class="mt-2 text-sm text-red-600">{{ m }}</p>
        </template>
    </div>
</template>
