<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link } from '@inertiajs/vue3';
import { FileSignature, Users } from 'lucide-vue-next';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

defineProps<{
    contracts: { total: number; attention: number } | null;
    tenantPending: number | null;
    canContracts: boolean;
    canTenants: boolean;
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.groups.documents'), href: '/documents' },
]);
</script>

<template>
    <Head :title="t('nav.groups.documents')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-6 p-4">
            <h1 class="text-2xl font-semibold">{{ t('nav.groups.documents') }}</h1>

            <p v-if="!(canContracts && contracts) && !canTenants" class="text-sm text-muted-foreground">{{ t('common.no_data') }}</p>

            <div class="grid gap-3 sm:grid-cols-2">
                <Card v-if="canContracts && contracts">
                    <CardContent class="flex items-start justify-between gap-3 pt-6">
                        <div>
                            <div class="flex items-center gap-2 text-sm font-medium"><FileSignature class="size-4" />{{ t('docs_hub.vendor_contracts') }}</div>
                            <p class="mt-1 text-xs text-muted-foreground">{{ t('docs_hub.vendor_contracts_hint') }}</p>
                            <p class="mt-2 text-sm">{{ contracts.total }} <span v-if="contracts.attention" class="text-amber-700">· {{ contracts.attention }} {{ t('docs_hub.attention_short') }}</span></p>
                        </div>
                        <Button as-child size="sm" variant="outline"><Link href="/contracts">{{ t('common.open') }}</Link></Button>
                    </CardContent>
                </Card>
                <Card v-if="canTenants">
                    <CardContent class="flex items-start justify-between gap-3 pt-6">
                        <div>
                            <div class="flex items-center gap-2 text-sm font-medium"><Users class="size-4" />{{ t('docs_hub.tenant_kyc') }}</div>
                            <p class="mt-1 text-xs text-muted-foreground">{{ t('docs_hub.tenant_kyc_hint') }}</p>
                            <p v-if="tenantPending !== null" class="mt-2 text-sm">
                                <span v-if="tenantPending > 0" class="text-amber-700">{{ t('docs_hub.tenant_pending', { n: tenantPending }) }}</span>
                                <span v-else>{{ t('docs_hub.tenant_pending_none') }}</span>
                            </p>
                        </div>
                        <Button as-child size="sm" variant="outline"><Link href="/rental/tenants">{{ t('common.open') }}</Link></Button>
                    </CardContent>
                </Card>
            </div>
        </div>
    </AppLayout>
</template>
