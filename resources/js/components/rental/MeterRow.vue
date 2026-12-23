<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { usePermission } from '@/composables/usePermission';
import { Input } from '@/components/ui/input';
import { useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{ row: Record<string, any>; month: string; today: string }>();

const { t } = useI18n();
const { can } = usePermission();
const r = computed(() => props.row);
const editing = ref(false);
const locked = computed(() => r.value.billed || r.value.closed);
const open = computed(() => !locked.value && (r.value.reading === null || editing.value));

const num = (v: string | number | null) => (v === null || v === undefined ? '—' : Number(v).toLocaleString(undefined, { maximumFractionDigits: 3 }));

const form = useForm({
    meter_id: props.row.meter_id as number,
    month: props.month,
    reading: (props.row.reading?.value ?? '') as string | number,
    reading_date: (props.row.reading?.date ?? props.today) as string,
    special: (props.row.reading?.special ?? '') as string,
    note: (props.row.reading?.note ?? '') as string,
    photo: null as File | null,
});

const save = () =>
    form.post(route('rental.meters.readings.store'), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            editing.value = false;
            form.reset('photo');
        },
    });

const flagCls: Record<string, string> = { high: 'bg-red-100 text-red-800', zero: 'bg-amber-100 text-amber-800' };
</script>

<template>
    <div class="rounded-lg border p-3" :class="{ 'border-amber-300': r.reading?.flag }">
        <div class="flex flex-wrap items-start justify-between gap-2">
            <div>
                <div class="font-medium">
                    {{ t(`enums.meter_type.${r.type}`) }} · {{ r.meter_no }}
                    <span v-if="r.is_main" class="ml-1 rounded-full bg-blue-100 px-2 py-0.5 text-xs font-normal text-blue-800">{{ t('meters.main') }}</span>
                    <span v-else-if="!r.unit" class="ml-1 rounded-full bg-muted px-2 py-0.5 text-xs font-normal text-muted-foreground">{{ r.name ?? t('meters.common') }}</span>
                </div>
                <div class="text-sm text-muted-foreground">
                    <template v-if="r.unit">{{ t('meters.flat') }} {{ r.unit }}<template v-if="r.tenant"> · {{ r.tenant }}</template></template>
                    <template v-else-if="r.is_main">{{ t('meters.main_hint') }}</template>
                    <template v-else>{{ t('meters.common_hint') }}</template>
                </div>
            </div>
            <div class="text-right text-sm">
                <div class="text-muted-foreground">{{ t('meters.previous') }}</div>
                <b>{{ num(r.previous) }}</b> <span class="text-xs text-muted-foreground">{{ r.unit_label }}</span>
            </div>
        </div>

        <!-- recorded -->
        <div v-if="r.reading && !open" class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 border-t pt-2 text-sm">
            <span>{{ t('meters.reading') }}: <b>{{ num(r.reading.value) }}</b></span>
            <span>{{ t('meters.used') }}: <b>{{ num(r.reading.consumption) }}</b> {{ r.unit_label }}</span>
            <span class="text-xs text-muted-foreground">{{ r.reading.date }}</span>
            <span v-if="r.reading.special" class="rounded-full bg-muted px-2 py-0.5 text-xs">{{ t(`enums.meter_special.${r.reading.special}`) }}</span>
            <span v-if="r.reading.flag" class="rounded-full px-2 py-0.5 text-xs" :class="flagCls[r.reading.flag]">{{ t(`meters.flag_${r.reading.flag}`) }}</span>
            <a v-if="r.reading.has_photo" :href="route('rental.meters.readings.photo', r.reading.id)" target="_blank" rel="noopener" class="text-xs underline">{{ t('checklist.photo') }}</a>
            <span v-if="r.billed" class="rounded-full bg-green-100 px-2 py-0.5 text-xs text-green-800">{{ t('meters.billed') }}</span>
            <Button v-else-if="!r.closed && can('rental.meters.save_readings')" size="sm" variant="ghost" @click="editing = true">{{ t('common.edit') }}</Button>
        </div>
        <p v-else-if="locked && !r.reading" class="mt-2 border-t pt-2 text-sm text-muted-foreground">{{ t('meters.closed') }}</p>

        <!-- entry -->
        <form v-if="open" class="mt-2 grid gap-2 border-t pt-2 sm:grid-cols-2 lg:grid-cols-4" @submit.prevent="save">
            <label class="flex flex-col gap-1 text-sm">{{ t('meters.reading') }} ({{ r.unit_label }}) *
                <Input type="number" step="any" inputmode="decimal" min="0" v-model="form.reading" required />
            </label>
            <label class="flex flex-col gap-1 text-sm">{{ t('leases.date') }}
                <Input type="date" :max="today" v-model="form.reading_date" required />
            </label>
            <label class="flex flex-col gap-1 text-sm">{{ t('meters.special') }}
                <select v-model="form.special" class="h-9 rounded-md border bg-background px-2">
                    <option value="">{{ t('meters.normal') }}</option>
                    <option value="rollover">{{ t('enums.meter_special.rollover') }}</option>
                    <option value="replaced">{{ t('enums.meter_special.replaced') }}</option>
                </select>
            </label>
            <label class="flex flex-col gap-1 text-sm">{{ t('checklist.photo') }}
                <input type="file" accept="image/*" capture="environment" class="text-sm" @change="form.photo = ($event.target as HTMLInputElement).files?.[0] ?? null" />
            </label>
            <label class="flex flex-col gap-1 text-sm sm:col-span-2">{{ t('checklist.remark') }}
                <Input v-model="form.note" />
            </label>
            <div class="flex items-end gap-2 sm:col-span-2">
                <Button type="submit" size="sm" :disabled="form.processing">{{ t('common.save') }}</Button>
                <Button v-if="editing" type="button" size="sm" variant="ghost" @click="editing = false">{{ t('common.cancel') }}</Button>
            </div>
            <p v-for="(m, k) in form.errors" :key="k" class="text-sm text-red-600 sm:col-span-2 lg:col-span-4">{{ m }}</p>
        </form>
    </div>
</template>
