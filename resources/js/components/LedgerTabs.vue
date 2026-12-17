<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

defineProps<{ active: 'trial' | 'profit' | 'balance' | 'cash' | 'banks' | 'cheques' | 'journal' | 'chart' | 'opening' | 'periods' }>();

const { t } = useI18n();
const { can } = usePermission();

const tabs = [
    { key: 'trial', route: 'core.ledger.trial', permission: 'core.ledger.view' },
    { key: 'profit', route: 'core.ledger.profit', permission: 'core.ledger.view' },
    { key: 'balance', route: 'core.ledger.balance', permission: 'core.ledger.view' },
    { key: 'cash', route: 'core.ledger.cash', permission: 'core.ledger.view' },
    { key: 'banks', route: 'core.ledger.banks', permission: 'core.ledger.manage' },
    { key: 'cheques', route: 'core.ledger.cheques', permission: 'core.ledger.view' },
    { key: 'journal', route: 'core.ledger.journal', permission: 'core.ledger.view' },
    { key: 'chart', route: 'core.ledger.chart', permission: 'core.ledger.manage' },
    { key: 'opening', route: 'core.ledger.opening', permission: 'core.ledger.manage' },
    { key: 'periods', route: 'core.ledger.periods', permission: 'core.ledger.view' },
];
</script>

<template>
    <div class="flex flex-wrap gap-1 border-b">
        <template v-for="tab in tabs" :key="tab.key">
            <Link
                v-if="can(tab.permission)"
                :href="route(tab.route)"
                class="-mb-px border-b-2 px-3 py-2 text-sm"
                :class="active === tab.key ? 'border-primary font-medium' : 'border-transparent text-muted-foreground hover:text-foreground'"
            >
                {{ t(`ledger.tabs.${tab.key}`) }}
            </Link>
        </template>
    </div>
</template>