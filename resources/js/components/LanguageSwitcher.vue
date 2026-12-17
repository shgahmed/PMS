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
        class="flex items-center gap-1 rounded-md p-0.5 text-xs"
        :class="variant === 'sidebar' ? 'border border-white/15 bg-white/5' : 'border border-input'"
    >
        <Languages class="ml-1 size-3.5" :class="variant === 'sidebar' ? 'text-sidebar-foreground/70' : 'text-muted-foreground'" />
        <button
            v-for="[code, label] in locales"
            :key="code"
            type="button"
            class="rounded px-2 py-1 font-medium transition-colors"
            :class="
                code === current
                    ? variant === 'sidebar'
                        ? 'bg-sidebar-primary text-sidebar-primary-foreground'
                        : 'bg-primary text-primary-foreground'
                    : variant === 'sidebar'
                      ? 'text-sidebar-foreground/70 hover:bg-white/10 hover:text-white'
                      : 'text-muted-foreground hover:bg-accent'
            "
            @click="switchTo(code)"
        >
            {{ label }}
        </button>
    </div>
</template>
