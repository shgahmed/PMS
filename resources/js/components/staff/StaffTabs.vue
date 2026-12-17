<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

defineProps<{ active: 'staff' | 'attendance' | 'summary' | 'payroll' | 'advances' }>();

const { t } = useI18n();
const { can } = usePermission();

const tabs = computed(() =>
    [
        { key: 'staff', route: 'core.staff.index', label: 'staff.people', show: true },
        { key: 'attendance', route: 'core.staff.attendance', label: 'staff.attendance', show: true },
        { key: 'summary', route: 'core.staff.attendance.summary', label: 'staff.summary', show: true },
        { key: 'payroll', route: 'core.staff.payroll.index', label: 'staff.payroll', show: can('core.payroll.manage') },
        { key: 'advances', route: 'core.staff.advances.index', label: 'staff.advances', show: can('core.payroll.manage') },
    ].filter((x) => x.show),
);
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
