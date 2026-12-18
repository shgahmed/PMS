<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

defineProps<{ active?: 'items' | 'stores' | null }>();

const { t } = useI18n();
const buttons = [
    { key: 'items' as const, route: 'core.inventory.items.index', label: 'inventory.items' },
    { key: 'stores' as const, route: 'core.inventory.stores.index', label: 'inventory.stores' },
];
</script>

<template>
    <div class="flex flex-wrap items-center gap-2">
        <Link
            :href="route('admin.master-data.index')"
            class="rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-sm font-semibold text-slate-800 transition hover:border-primary/40 hover:bg-primary/5 hover:text-primary dark:border-border dark:bg-card dark:text-foreground"
        >
            {{ t('nav.admin.master_data') }}
        </Link>
        <Link
            v-for="b in buttons"
            :key="b.key"
            :href="route(b.route)"
            class="rounded-lg border px-3.5 py-2 text-sm font-semibold transition"
            :class="
                active === b.key
                    ? 'border-primary bg-primary text-white shadow-sm'
                    : 'border-slate-300 bg-white text-slate-800 hover:border-primary/40 hover:bg-primary/5 hover:text-primary dark:border-border dark:bg-card dark:text-foreground'
            "
        >
            {{ t(b.label) }}
        </Link>
    </div>
</template>
