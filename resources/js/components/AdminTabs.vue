<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

defineProps<{ active: 'users' | 'roles' }>();

const { t } = useI18n();
const { can } = usePermission();

const tabs = [
    { key: 'users', route: 'admin.users.index', permission: 'core.users.manage' },
    { key: 'roles', route: 'admin.roles.index', permission: 'core.roles.manage' },
];
</script>

<template>
    <div class="flex flex-wrap gap-1 border-b">
        <template v-for="tab in tabs" :key="tab.key">
            <Link
                v-if="can(tab.permission)"
                :href="route(tab.route)"
                class="-mb-px border-b-2 px-3 py-2 text-sm"
                :class="active === tab.key ? 'border-primary font-semibold text-foreground' : 'border-transparent text-muted-foreground hover:text-foreground'"
            >
                {{ t(`admin_tabs.${tab.key}`) }}
            </Link>
        </template>
    </div>
</template>
