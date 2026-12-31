<script setup lang="ts">
import DocumentQuickActions, { type QuickDocument } from '@/components/DocumentQuickActions.vue';
import FormSelect from '@/components/FormSelect.vue';
import { usePermission } from '@/composables/usePermission';
import ImportExportButtons from '@/components/ImportExportButtons.vue';
import Pagination from '@/components/Pagination.vue';
import WhatsAppButton from '@/components/WhatsAppButton.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, watch } from 'vue';
import { useI18n } from 'vue-i18n';

interface Row {
    id: number;
    name: string;
    category: string;
    business_name: string | null;
    phone: string;
    nid: string | null;
    type: string;
    police_verification_status: string;
    blacklisted: boolean;
    sms_opt_out: boolean;
    wa: string | null;
    pending_docs: number;
    documents: QuickDocument[];
    documents_zip_url: string | null;
}

const props = defineProps<{
    tenants: { data: Row[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    filters: { search?: string; type?: string; category?: string };
    categories: string[];
    types: string[];
    canManage: boolean;
    canImport?: boolean;
    canExport?: boolean;
}>();

const { t } = useI18n();
const { can } = usePermission();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.tenants'), href: '/rental/tenants' },
]);

const f = reactive({ search: props.filters.search ?? '', type: props.filters.type ?? '', category: props.filters.category ?? '' });

let timer: ReturnType<typeof setTimeout>;
watch(f, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
        router.get(route('rental.tenants.index'), query, { preserveState: true, replace: true });
    }, 300);
});

const canDownload = computed(
    () => can('rental.tenants.document_download') || (can('rental.tenants.kyc_documents') && can('rental.tenants.kyc_download')),
);
const showPending = (r: Row) => r.pending_docs > 0 && can('rental.tenants.kyc_documents');
</script>

<template>
    <Head :title="t('nav.rental.tenants')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <div class="flex items-center justify-between">
                <h1 class="text-2xl font-semibold">{{ t('nav.rental.tenants') }} <span class="text-sm text-muted-foreground">({{ tenants.total }})</span></h1>
                <div class="flex flex-wrap gap-2">
                    <ImportExportButtons type="tenants" :can-import="canImport" :can-export="canExport" />
                    <Button v-if="can('rental.tenants.add')" as-child><Link :href="route('rental.tenants.create')">{{ t('tenants.add') }}</Link></Button>
                </div>
            </div>

            <div class="flex flex-wrap gap-1 border-b">
                <button
                    v-for="c in ['', ...categories]"
                    :key="c"
                    type="button"
                    class="-mb-px border-b-2 px-3 py-2 text-sm"
                    :class="f.category === c ? 'border-primary font-medium' : 'border-transparent text-muted-foreground hover:text-foreground'"
                    @click="f.category = c"
                >
                    {{ c === '' ? t('category.all') : t(`enums.building_type.${c}`) }}
                </button>
            </div>

            <div class="grid gap-3 md:grid-cols-3">
                <Input v-model="f.search" :placeholder="t('tenants.search')" class="md:col-span-2" />
                <FormSelect v-model="f.type" :placeholder="t('common.all_types')">
                    <option v-for="o in types" :key="o" :value="o">{{ t(`enums.tenant_type.${o}`) }}</option>
                </FormSelect>
            </div>

            <Card>
                <CardContent class="overflow-x-auto p-0">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/50 text-left">
                            <tr>
                                <th class="px-4 py-2">{{ t('common.name') }}</th>
                                <th class="px-4 py-2">{{ t('common.phone') }}</th>
                                <th class="px-4 py-2">{{ t('tenants.nid') }}</th>
                                <th class="px-4 py-2">{{ t('category.label') }}</th>
                                <th class="px-4 py-2">{{ t('tenants.type') }}</th>
                                <th class="px-4 py-2">{{ t('props.documents') }}</th>
                                <th class="px-4 py-2">{{ t('tenants.police') }}</th>
                                <th class="px-4 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in tenants.data" :key="r.id" class="border-b last:border-0 hover:bg-muted/30">
                                <td class="px-4 py-2 font-medium">
                                    <Link :href="route('rental.tenants.show', r.id)" class="hover:underline">{{ r.name }}</Link>
                                    <span v-if="r.business_name" class="block text-xs font-normal text-muted-foreground">{{ r.business_name }}</span>
                                    <span v-if="r.blacklisted" class="ml-1 rounded bg-red-100 px-1.5 py-0.5 text-xs text-red-800">{{ t('tenants.blacklisted') }}</span>
                                    <span v-if="r.sms_opt_out" class="ml-1 rounded bg-amber-100 px-1.5 py-0.5 text-xs text-amber-800" :title="t('tenants.sms_opt_out')">{{ t('tenants.no_sms') }}</span>
                                </td>
                                <td class="px-4 py-2">{{ r.phone }}</td>
                                <td class="px-4 py-2">{{ r.nid }}</td>
                                <td class="px-4 py-2">
                                    <span class="rounded px-1.5 py-0.5 text-xs" :class="{ 'bg-sky-100 text-sky-800': r.category === 'residential', 'bg-violet-100 text-violet-800': r.category === 'commercial', 'bg-teal-100 text-teal-800': r.category === 'mixed' }">{{ t(`enums.building_type.${r.category}`) }}</span>
                                </td>
                                <td class="px-4 py-2">{{ t(`enums.tenant_type.${r.type}`) }}</td>
                                <td class="px-4 py-2">
                                    <div class="flex items-center gap-1.5">
                                        <DocumentQuickActions
                                            v-if="r.documents?.length || !showPending(r)"
                                            :title="r.name"
                                            :documents="r.documents"
                                            :zip-url="r.documents_zip_url"
                                            :can-download="canDownload"
                                        />
                                        <Link
                                            v-if="showPending(r)"
                                            :href="route('rental.tenants.documents.index', r.id)"
                                            class="whitespace-nowrap rounded-full bg-amber-500 px-2 py-0.5 text-xs text-white hover:bg-amber-600"
                                            :title="t('tenants.hub_docs')"
                                        >
                                            {{ t('saved_list.pending_docs', { n: r.pending_docs }) }}
                                        </Link>
                                    </div>
                                </td>
                                <td class="px-4 py-2">{{ t(`enums.police.${r.police_verification_status}`) }}</td>
                                <td class="px-4 py-2">
                                  <div class="flex justify-end gap-1">
                                    <WhatsAppButton v-if="can('rental.tenants.whatsapp')" :href="r.wa" compact />
                                  </div>
                                </td>
                            </tr>
                            <tr v-if="tenants.data.length === 0">
                                <td colspan="8" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <Pagination :links="tenants.links" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
