<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { usePermission } from '@/composables/usePermission';
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

defineProps<{
    active?: 'purchasing' | 'receive' | 'issue' | 'count' | null;
}>();

const { t } = useI18n();
const { can } = usePermission();

const manage = computed(() => can('core.inventory.manage'));
const canRequisition = computed(() => can('core.purchasing.manage'));
const canReceive = computed(() => can('core.inventory.receive') || manage.value);
const canIssue = computed(() => can('core.inventory.issue') || manage.value);
const canCount = computed(() => can('core.inventory.count') || manage.value);

const actions = computed(() =>
    [
        {
            key: 'purchasing' as const,
            href: route('core.purchasing.create'),
            label: 'po.add',
            show: canRequisition.value,
        },
        {
            key: 'receive' as const,
            href: route('core.inventory.receive.index'),
            label: 'inventory.receive',
            show: canReceive.value,
        },
        {
            key: 'issue' as const,
            href: route('core.inventory.documents.create', 'issue'),
            label: 'inventory.new_issue',
            show: canIssue.value,
        },
        {
            key: 'count' as const,
            href: route('core.inventory.count.create'),
            label: 'inventory.count',
            show: canCount.value,
        },
    ].filter((a) => a.show),
);
</script>

<template>
    <div v-if="actions.length" class="flex flex-wrap gap-2">
        <Button v-for="a in actions" :key="a.key" as-child :variant="active === a.key ? 'default' : 'outline'">
            <Link :href="a.href">{{ t(a.label) }}</Link>
        </Button>
    </div>
</template>
