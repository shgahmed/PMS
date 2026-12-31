<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { usePermission } from '@/composables/usePermission';
import type { SharedData } from '@/types';
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    title: string;
    placeholder: string;
    /** Route and permission prefix, e.g. rental.units */
    resource: string;
    columns: { label: string; right?: boolean }[];
    /** editBlocked explains why that row cannot be edited. */
    rows: { id: number; cells: (string | null)[]; editBlocked?: string }[];
    /** Edit in the form on the same page. */
    inlineEdit?: boolean;
    noDelete?: boolean;
    activeId?: number | null;
}>();

const emit = defineEmits<{ edit: [id: number] }>();

const { t } = useI18n();
const { can } = usePermission();
const page = usePage<SharedData>();

const PER_PAGE = 20;
const search = ref('');
const current = ref(1);
const tried = ref(false);
const busy = ref(false);

const matches = computed(() => {
    const needle = search.value.trim().toLowerCase();
    return needle ? props.rows.filter((r) => r.cells.some((c) => (c ?? '').toLowerCase().includes(needle))) : props.rows;
});
const pages = computed(() => Math.max(1, Math.ceil(matches.value.length / PER_PAGE)));
const shown = computed(() => matches.value.slice((current.value - 1) * PER_PAGE, current.value * PER_PAGE));

watch(search, () => (current.value = 1));
watch(pages, (n) => (current.value = Math.min(current.value, n)));

const canEdit = computed(() => can(`${props.resource}.edit`));
const canDelete = computed(() => !props.noDelete && can(`${props.resource}.delete`));

const remove = (id: number) => {
    if (!confirm(t('common.confirm_delete'))) return;
    tried.value = true;
    router.delete(route(`${props.resource}.destroy`, id), {
        data: { return_to: 'create' },
        preserveScroll: true,
        preserveState: true,
        onStart: () => (busy.value = true),
        onFinish: () => (busy.value = false),
    });
};
</script>

<template>
    <Card class="mx-4 mb-4">
        <CardHeader class="flex flex-col gap-3 space-y-0 sm:flex-row sm:items-center sm:justify-between">
            <CardTitle>
                {{ title }} <span class="text-sm font-normal text-muted-foreground">({{ matches.length }})</span>
            </CardTitle>
            <Input v-model="search" type="search" class="sm:max-w-xs" :placeholder="placeholder" :aria-label="placeholder" />
        </CardHeader>
        <CardContent>
            <p v-if="tried && page.props.flash?.error" role="alert" class="mb-3 rounded-md bg-red-100 px-3 py-2 text-sm text-red-800 dark:bg-red-900/30 dark:text-red-300">
                {{ page.props.flash.error }}
            </p>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="border-b bg-muted/50 text-left">
                        <tr>
                            <th v-for="c in columns" :key="c.label" class="px-3 py-2" :class="{ 'text-right': c.right }">{{ c.label }}</th>
                            <th v-if="canEdit || canDelete" class="px-3 py-2 text-right">{{ t('common.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in shown" :key="r.id" class="border-b last:border-0 hover:bg-muted/30" :class="{ 'bg-muted': r.id === activeId }">
                            <td v-for="(cell, i) in r.cells" :key="i" class="px-3 py-2" :class="{ 'font-medium': i === 0, 'text-right': columns[i]?.right }">
                                <Link v-if="i === 0" :href="route(`${resource}.show`, r.id)" class="hover:underline">{{ cell }}</Link>
                                <template v-else>{{ cell || '—' }}</template>
                            </td>
                            <td v-if="canEdit || canDelete" class="px-3 py-2">
                                <div class="flex justify-end gap-1">
                                    <span v-if="canEdit && r.editBlocked" :title="r.editBlocked">
                                        <Button type="button" size="sm" variant="outline" disabled>{{ t('common.edit') }}</Button>
                                    </span>
                                    <Button v-else-if="canEdit && inlineEdit" type="button" size="sm" variant="outline" @click="emit('edit', r.id)">{{ t('common.edit') }}</Button>
                                    <Button v-else-if="canEdit" as-child size="sm" variant="outline">
                                        <Link :href="`${route(`${resource}.edit`, r.id)}?return_to=create`">{{ t('common.edit') }}</Link>
                                    </Button>
                                    <Button v-if="canDelete" type="button" size="sm" variant="ghost" class="text-red-600 hover:text-red-700" :disabled="busy" @click="remove(r.id)">
                                        {{ t('common.delete') }}
                                    </Button>
                                </div>
                            </td>
                        </tr>
                        <tr v-if="shown.length === 0">
                            <td :colspan="columns.length + 1" class="px-3 py-8 text-center text-muted-foreground">{{ t('common.no_data') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <nav v-if="pages > 1" class="mt-3 flex items-center justify-end gap-2 text-sm">
                <Button type="button" size="sm" variant="outline" :disabled="current === 1" @click="current--">{{ t('saved_list.previous') }}</Button>
                <span class="text-muted-foreground">{{ current }} / {{ pages }}</span>
                <Button type="button" size="sm" variant="outline" :disabled="current === pages" @click="current++">{{ t('saved_list.next') }}</Button>
            </nav>
        </CardContent>
    </Card>
</template>
