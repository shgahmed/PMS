<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

defineProps<{ active: 'stock' | 'purchasing' | 'receive' | 'issue' | 'count' | 'documents' }>();

const { t } = useI18n();
const { can } = usePermission();

const manage = computed(() => can('core.inventory.manage'));

const tabs = computed(() =>
    [
        { key: 'stock' as const, route: 'core.inventory.index', label: 'inventory.stock', show: manage.value },
        { key: 'purchasing' as const, route: 'core.purchasing.index', label: 'inventory.requisition', show: can('core.purchasing.manage') || manage.value || can('core.inventory.receive') },
        { key: 'receive' as const, route: 'core.inventory.receive.index', label: 'inventory.receive', show: can('core.inventory.receive') || manage.value },
        { key: 'issue' as const, route: 'core.inventory.issue.index', label: 'inventory.issue', show: can('core.inventory.issue') || manage.value },
        { key: 'count' as const, route: 'core.inventory.count.create', label: 'inventory.count', show: can('core.inventory.count') || manage.value },
    ].filter((tab) => tab.show),
);
</script>

<template>
    <nav v-if="tabs.length" class="flex flex-wrap gap-1 border-b">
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
