<script setup lang="ts">
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import Pagination from '@/components/Pagination.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import PortalLayout from '@/layouts/PortalLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    complaints: {
        data: { id: number; ticket_no: string; title: string; category: string; status: string; place: string | null; created: string; resolution_note: string | null }[];
        links: { url: string | null; label: string; active: boolean }[];
    };
    units: { id: number; label: string }[];
    categories: string[];
}>();

const { t } = useI18n();
const form = useForm({
    unit_id: (props.units.length === 1 ? String(props.units[0].id) : '') as string,
    category: '',
    title: '',
    description: '',
    photo: null as File | null,
});
const open = ref(false);
const submit = () => form.post(route('portal.complaints.store'), { forceFormData: true, onSuccess: () => { form.reset('category', 'title', 'description', 'photo'); open.value = false; } });
const tone = (s: string) => ({ resolved: 'bg-green-100 text-green-800', closed: 'bg-green-100 text-green-800', cancelled: 'bg-muted', in_progress: 'bg-blue-100 text-blue-800' })[s] ?? 'bg-amber-100 text-amber-800';
</script>

<template>
    <Head :title="t('portal.nav.complaints')" />

    <PortalLayout>
        <div class="flex items-center justify-between">
            <h1 class="text-xl font-semibold">{{ t('portal.nav.complaints') }}</h1>
            <Button v-if="units.length" @click="open = !open">{{ t('portal.report_problem') }}</Button>
        </div>

        <Card v-if="open && units.length">
            <CardHeader class="pb-2"><CardTitle class="text-base">{{ t('portal.report_problem') }}</CardTitle></CardHeader>
            <CardContent>
                <form class="grid gap-3 md:grid-cols-2" @submit.prevent="submit">
                    <FormField :label="t('portal.flat')" for="c_unit" :error="form.errors.unit_id">
                        <FormSelect id="c_unit" v-model="form.unit_id" :placeholder="t('common.select')" required>
                            <option v-for="u in units" :key="u.id" :value="String(u.id)">{{ u.label }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('portal.category')" for="c_cat" :error="form.errors.category">
                        <FormSelect id="c_cat" v-model="form.category" :placeholder="t('common.select')" required>
                            <option v-for="c in categories" :key="c" :value="c">{{ t(`enums.complaint_category.${c}`) }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('portal.what_happened')" for="c_title" :error="form.errors.title" class="md:col-span-2"><Input id="c_title" v-model="form.title" maxlength="200" required /></FormField>
                    <FormField :label="t('portal.details')" for="c_desc" :error="form.errors.description" class="md:col-span-2">
                        <textarea id="c_desc" v-model="form.description" rows="3" maxlength="2000" class="w-full rounded-md border bg-background px-3 py-2 text-sm" />
                    </FormField>
                    <FormField :label="t('portal.photo')" for="c_photo" :error="form.errors.photo" class="md:col-span-2">
                        <input id="c_photo" type="file" accept="image/*" class="text-sm" @change="form.photo = ($event.target as HTMLInputElement).files?.[0] ?? null" />
                    </FormField>
                    <div class="md:col-span-2"><Button type="submit" :disabled="form.processing">{{ t('portal.submit') }}</Button></div>
                </form>
            </CardContent>
        </Card>
        <p v-else-if="!units.length" class="rounded-md bg-muted px-3 py-2 text-sm text-muted-foreground">{{ t('portal.no_flat') }}</p>

        <Card>
            <CardContent class="p-0">
                <div v-for="c in complaints.data" :key="c.id" class="border-b px-4 py-3 last:border-0">
                    <div class="flex items-start justify-between gap-2">
                        <div>
                            <div class="font-medium">{{ c.title }}</div>
                            <div class="text-xs text-muted-foreground">{{ c.ticket_no }} · {{ t(`enums.complaint_category.${c.category}`) }} · {{ c.place }} · {{ c.created }}</div>
                        </div>
                        <span class="shrink-0 rounded-full px-2 py-0.5 text-xs" :class="tone(c.status)">{{ t(`enums.complaint_status.${c.status}`) }}</span>
                    </div>
                    <p v-if="c.resolution_note" class="mt-1 text-sm text-muted-foreground">{{ c.resolution_note }}</p>
                </div>
                <p v-if="complaints.data.length === 0" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</p>
                <Pagination :links="complaints.links" />
            </CardContent>
        </Card>
    </PortalLayout>
</template>
