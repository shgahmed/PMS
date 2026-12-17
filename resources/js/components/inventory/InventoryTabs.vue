<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

defineProps<{ active: 'stock' | 'documents' | 'items' | 'stores' | 'count' | 'purchasing' }>();

const { t } = useI18n();
const tabs = [
    { key: 'stock', route: 'core.inventory.index', label: 'inventory.stock' },
    { key: 'purchasing', route: 'core.purchasing.index', label: 'inventory.purchasing' },
    { key: 'documents', route: 'core.inventory.documents.index', label: 'inventory.documents' },
    { key: 'items', route: 'core.inventory.items.index', label: 'inventory.items' },
    { key: 'stores', route: 'core.inventory.stores.index', label: 'inventory.stores' },
    { key: 'count', route: 'core.inventory.count.create', label: 'inventory.count' },
] as const;
</script>

<template>
    <nav class="flex flex-wrap gap-1 border-b">
        <Link
            v-for="tab in tabs"
            :key="tab.key"
            :href="route(tab.route)"
            class="-mb-px border-b-2 px-3 py-2 text-sm"
            :class="active === tab.key ? 'border-primary font-medium text-foreground' : 'border-transparent text-muted-foreground hover:text-foreground'"
        >
            {{ t(tab.label) }}
        </Link>
    </nav>
</template>
