<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

defineProps<{
    investors: { id: number; name: string; phone: string | null; email: string | null; is_active: boolean; login: string | null; shares: { building: string | null; percent: string }[] }[];
}>();

const { t } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('investors.title'), href: '#' },
]);
const remove = (id: number) => confirm(t('investors.confirm_delete')) && router.delete(route('core.investors.destroy', id));
</script>

<template>
    <Head :title="t('investors.title')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex flex-wrap items-end justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-semibold">{{ t('investors.title') }}</h1>
                    <p class="text-sm text-muted-foreground">{{ t('investors.subtitle') }}</p>
                </div>
                <Button v-if="can('core.investors.add')" as-child><Link :href="route('core.investors.create')">{{ t('investors.add') }}</Link></Button>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-3 py-2">{{ t('investors.name') }}</th>
                                <th class="px-3 py-2">{{ t('investors.contact') }}</th>
                                <th class="px-3 py-2">{{ t('investors.buildings') }}</th>
                                <th class="px-3 py-2">{{ t('investors.login') }}</th>
                                <th class="px-3 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="!investors.length"><td colspan="5" class="px-3 py-6 text-center text-muted-foreground">{{ t('investors.none') }}</td></tr>
                            <tr v-for="i in investors" :key="i.id" class="border-b align-top last:border-0">
                                <td class="px-3 py-2 font-medium">{{ i.name }}<span v-if="!i.is_active" class="ml-2 rounded bg-muted px-1.5 text-xs text-muted-foreground">{{ t('investors.inactive') }}</span></td>
                                <td class="px-3 py-2">{{ i.phone }}<div class="text-xs text-muted-foreground">{{ i.email }}</div></td>
                                <td class="px-3 py-2"><div v-for="s in i.shares" :key="s.building ?? ''">{{ s.building }}: {{ s.percent }}%</div><span v-if="!i.shares.length" class="text-muted-foreground">-</span></td>
                                <td class="px-3 py-2">{{ i.login ?? '-' }}</td>
                                <td class="whitespace-nowrap px-3 py-2 text-right">
                                    <Button v-if="can('core.investors.statement')" as-child variant="ghost" size="sm"><Link :href="route('core.investors.statement', i.id)">{{ t('investors.statement') }}</Link></Button>
                                    <Button v-if="can('core.investors.edit')" as-child variant="ghost" size="sm"><Link :href="route('core.investors.edit', i.id)">{{ t('common.edit') }}</Link></Button>
                                    <Button v-if="can('core.investors.delete')" variant="ghost" size="sm" class="text-red-700" @click="remove(i.id)">{{ t('common.delete') }}</Button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>