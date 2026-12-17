<script setup lang="ts">
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link } from '@inertiajs/vue3';
import { Hammer } from 'lucide-vue-next';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    module: 'core' | 'rental' | 'construction';
    page: string;
    phase: number;
}>();

const { t, te } = useI18n();

const title = computed(() => {
    const key = `nav.${props.module === 'core' && props.page === 'organization' ? 'admin' : props.module}.${props.page}`;

    return te(key) ? t(key) : props.page;
});

const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: title.value, href: '#' },
]);
</script>

<template>
    <Head :title="title" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-1 flex-col items-center justify-center gap-4 p-10 text-center">
            <div class="flex size-16 items-center justify-center rounded-full bg-muted">
                <Hammer class="size-8 text-muted-foreground" />
            </div>
            <h1 class="text-2xl font-semibold">{{ title }}</h1>
            <p class="text-lg font-medium">{{ t('coming_soon.title') }}</p>
            <p class="max-w-md text-sm text-muted-foreground">{{ t('coming_soon.body', { phase }) }}</p>
            <Button as-child variant="outline">
                <Link href="/dashboard">{{ t('coming_soon.back') }}</Link>
            </Button>
        </div>
    </AppLayout>
</template>
