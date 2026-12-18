<script setup lang="ts">
import { setI18nLocale } from '@/i18n';
import type { SharedData } from '@/types';
import { router, usePage } from '@inertiajs/vue3';
import { Languages } from 'lucide-vue-next';
import { computed } from 'vue';

withDefaults(defineProps<{ variant?: 'default' | 'sidebar' }>(), { variant: 'default' });

const page = usePage<SharedData>();
const current = computed(() => page.props.locale);
const locales = computed(() => Object.entries(page.props.locales ?? {}));

function switchTo(locale: string) {
    if (locale === current.value) return;

    router.post(
        '/locale',
        { locale },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => setI18nLocale(locale),
        },
    );
}
</script>

<template>
    <div
        class="flex items-center gap-1 rounded-md p-0.5 text-sm"
        :class="variant === 'sidebar' ? 'border border-white/25 bg-white/10' : 'border border-input'"
    >
        <Languages class="ml-1 size-3.5 shrink-0" :class="variant === 'sidebar' ? 'text-white' : 'text-slate-700'" />
        <button
            v-for="[code, label] in locales"
            :key="code"
            type="button"
            class="rounded px-2.5 py-1 font-semibold transition-colors"
            :class="
                code === current
                    ? variant === 'sidebar'
                        ? 'bg-[#9b1c2e] text-white shadow-sm'
                        : 'bg-primary text-primary-foreground'
                    : variant === 'sidebar'
                      ? 'text-white hover:bg-white/15'
                      : 'text-slate-800 hover:bg-accent'
            "
            @click="switchTo(code)"
        >
            {{ label }}
        </button>
    </div>
</template>
