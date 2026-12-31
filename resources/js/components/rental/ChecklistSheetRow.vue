<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    task: Record<string, any>;
    sl: number;
    areaSpan: number;
    areaLabel: string;
    choice: 'ok' | 'not_ok' | null;
    note: string;
    action: string;
    editable: boolean;
    error?: string;
}>();

const emit = defineEmits<{
    tick: [choice: 'ok' | 'not_ok'];
    note: [value: string];
    action: [value: string];
    photo: [file: File | null];
}>();

const { t, locale } = useI18n();
const title = computed(() => (locale.value === 'bn' && props.task.title_bn ? props.task.title_bn : props.task.title));
const saved = computed(() => props.task.status === 'done' || props.task.status === 'verified');
const noteLocked = computed(() => saved.value && !!props.task.remark);
const noteOpen = computed(() => props.editable && !noteLocked.value && (props.choice === 'not_ok' || props.task.can_work));
const actionOpen = computed(() => props.editable && saved.value && props.choice === 'not_ok');

const onPhoto = (e: Event) => emit('photo', (e.target as HTMLInputElement).files?.[0] ?? null);
</script>

<template>
    <tr>
        <td class="border border-neutral-400 px-2 py-2 text-center align-middle">{{ sl }}</td>
        <td
            v-if="areaSpan"
            :rowspan="areaSpan"
            class="border border-neutral-400 bg-neutral-50 px-1 py-2 text-center align-middle"
        >
            <span class="inline-block text-xs font-semibold uppercase tracking-wide text-neutral-700 [writing-mode:vertical-rl] rotate-180">
                {{ areaLabel }}
            </span>
        </td>
        <td class="border border-neutral-400 px-3 py-2 align-middle">
            <div class="font-medium">{{ title }}</div>
        </td>
        <td class="border border-neutral-400 px-2 py-2 text-center align-middle">
            <button
                v-if="editable"
                type="button"
                class="inline-flex h-5 w-5 items-center justify-center border border-neutral-700 bg-white text-sm leading-none text-neutral-900"
                :aria-label="t('checklist.ok')"
                @click="emit('tick', 'ok')"
            >{{ choice === 'ok' ? '✓' : '' }}</button>
            <span v-else class="inline-flex h-5 w-5 items-center justify-center border border-neutral-700 bg-white text-sm leading-none text-neutral-900">{{ choice === 'ok' ? '✓' : '' }}</span>
        </td>
        <td class="border border-neutral-400 px-2 py-2 text-center align-middle">
            <button
                v-if="editable"
                type="button"
                class="inline-flex h-5 w-5 items-center justify-center border border-neutral-700 bg-white text-sm leading-none text-neutral-900"
                :aria-label="t('checklist.not_ok')"
                @click="emit('tick', 'not_ok')"
            >{{ choice === 'not_ok' ? '✓' : '' }}</button>
            <span v-else class="inline-flex h-5 w-5 items-center justify-center border border-neutral-700 bg-white text-sm leading-none text-neutral-900">{{ choice === 'not_ok' ? '✓' : '' }}</span>
        </td>
        <td class="border border-neutral-400 px-2 py-2 align-middle">
            <input
                v-if="noteOpen"
                :value="note"
                type="text"
                class="h-8 w-full rounded border border-neutral-300 px-2 text-sm"
                :placeholder="t('checklist.note_problem_short')"
                @input="emit('note', ($event.target as HTMLInputElement).value)"
            />
            <span v-else class="text-sm">{{ note }}</span>
            <div v-if="editable && choice === 'not_ok' && !saved" class="mt-2">
                <input type="file" accept="image/*" class="text-xs" @change="onPhoto" />
            </div>
            <p v-if="error" class="mt-1 text-xs text-red-600">{{ error }}</p>
            <a v-if="task.has_photo" :href="route('rental.checklist.photo', task.id)" target="_blank" rel="noopener" class="mt-1 inline-block text-xs underline">{{ t('checklist.photo') }}</a>
        </td>
        <td class="border border-neutral-400 px-2 py-2 align-middle">
            <input
                v-if="actionOpen"
                :value="action"
                type="text"
                class="h-8 w-full rounded border border-neutral-300 px-2 text-sm"
                :placeholder="t('checklist.action_placeholder')"
                @input="emit('action', ($event.target as HTMLInputElement).value)"
            />
            <span v-else class="text-sm">{{ saved && choice === 'not_ok' ? action : '' }}</span>
        </td>
    </tr>
</template>
