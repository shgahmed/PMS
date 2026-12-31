<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    type: 'units' | 'tenants' | 'buildings' | 'land' | 'vehicle' | 'machine';
    canImport?: boolean;
    canExport?: boolean;
    buttonClass?: string;
}>();

const { t } = useI18n();
const prefix = computed(() => (['land', 'vehicle', 'machine'].includes(props.type) ? 'core.import' : 'rental.import'));
</script>

<template>
    <Button v-if="canExport" as-child variant="outline" :class="buttonClass">
        <a :href="route(`${prefix}.export`, type)">{{ t('import.export') }}</a>
    </Button>
    <Button v-if="canImport" as-child variant="outline" :class="buttonClass">
        <Link :href="route(`${prefix}.show`, type)">{{ t('import.button') }}</Link>
    </Button>
</template>
