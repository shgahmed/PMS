<script setup lang="ts">
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Link } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight, Download, Eye, File } from 'lucide-vue-next';
import { computed, onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';

export interface QuickDocument {
    id: number | string;
    name: string;
    mime: string;
    type: string;
    label_key?: string;
    url: string;
    download_url: string;
    image: boolean;
    pdf: boolean;
}

const props = defineProps<{
    title: string;
    documents?: QuickDocument[];
    zipUrl?: string | null;
    canDownload: boolean;
    detailsUrl?: string | null;
}>();

const { t } = useI18n();

const docs = computed(() => props.documents ?? []);
const open = ref(false);
const index = ref(0);
const current = computed(() => docs.value[index.value] ?? null);

const step = (by: number) => {
    const total = docs.value.length;
    if (total < 2) return;
    index.value = (index.value + by + total) % total;
};

const onKey = (event: KeyboardEvent) => {
    if (event.key === 'ArrowRight') step(1);
    if (event.key === 'ArrowLeft') step(-1);
};

const openPreview = () => {
    if (!docs.value.length) return;
    index.value = 0;
    open.value = true;
    window.addEventListener('keydown', onKey);
};

const closePreview = () => {
    open.value = false;
    window.removeEventListener('keydown', onKey);
};

onUnmounted(closePreview);

const action = 'grid h-8 w-8 place-items-center rounded-lg border border-[#9b1c2e]/25 bg-white text-[#9b1c2e] transition hover:bg-[#9b1c2e] hover:text-white';
const arrow = 'absolute top-1/2 grid h-10 w-10 -translate-y-1/2 place-items-center rounded-full bg-white/95 text-[#9b1c2e] shadow-md';
</script>

<template>
    <div v-if="docs.length" class="flex items-center gap-1.5">
        <button type="button" :class="action" :title="t('props.view_documents')" :aria-label="t('props.view_documents')" @click="openPreview">
            <Eye class="h-4 w-4" />
        </button>
        <template v-if="canDownload">
            <a
                v-if="docs.length === 1"
                :href="docs[0].download_url"
                :download="docs[0].name"
                :class="action"
                :title="t('props.download_document')"
                :aria-label="t('props.download_document')"
            >
                <Download class="h-4 w-4" />
            </a>
            <DropdownMenu v-else>
                <DropdownMenuTrigger as-child>
                    <button type="button" :class="action" :title="t('props.download_documents')" :aria-label="t('props.download_documents')">
                        <Download class="h-4 w-4" />
                    </button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="start" class="max-h-80 w-72 max-w-[90vw] overflow-y-auto">
                    <DropdownMenuItem v-if="zipUrl" as-child>
                        <a :href="zipUrl" download class="cursor-pointer font-semibold">
                            <Download />
                            {{ t('props.download_all_documents', { n: docs.length }) }}
                        </a>
                    </DropdownMenuItem>
                    <DropdownMenuSeparator v-if="zipUrl" />
                    <DropdownMenuItem v-for="doc in docs" :key="doc.id" as-child>
                        <a :href="doc.download_url" :download="doc.name" class="cursor-pointer" :title="doc.name">
                            <span class="min-w-0">
                                <span class="block truncate">{{ doc.name }}</span>
                                <span class="block truncate text-xs text-muted-foreground">{{ t(doc.label_key ?? `vault.cat.${doc.type}`, doc.type) }}</span>
                            </span>
                        </a>
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
        </template>

        <Dialog :open="open" @update:open="(value) => !value && closePreview()">
            <DialogContent class="max-w-3xl rounded-[22px] border-0 p-5 sm:rounded-[22px]">
                <DialogHeader>
                    <DialogTitle class="pr-8 text-[#2f2f2f] dark:text-foreground">{{ title }}</DialogTitle>
                    <DialogDescription>
                        {{ current?.name }}
                        <template v-if="docs.length > 1"> · {{ index + 1 }} / {{ docs.length }}</template>
                    </DialogDescription>
                </DialogHeader>
                <div class="relative flex min-h-[280px] items-center justify-center overflow-hidden rounded-2xl bg-[#faf7f8]">
                    <img v-if="current?.image" :src="current.url" :alt="current.name" class="max-h-[70vh] w-full object-contain" />
                    <iframe v-else-if="current?.pdf" :src="current.url" :title="current.name" class="h-[70vh] w-full rounded-xl bg-white" />
                    <div v-else-if="current" class="flex flex-col items-center gap-3 px-6 py-10 text-center">
                        <File class="h-10 w-10 text-[#9b1c2e]" />
                        <p class="text-sm font-medium text-[#2f2f2f]">{{ current.name }}</p>
                        <a :href="current.url" target="_blank" class="text-sm font-semibold text-[#9b1c2e] hover:underline">{{ t('props.open_document') }}</a>
                    </div>
                    <template v-if="docs.length > 1">
                        <button type="button" :class="[arrow, 'left-3']" :aria-label="t('props.previous_document')" @click="step(-1)">
                            <ChevronLeft class="h-5 w-5" />
                        </button>
                        <button type="button" :class="[arrow, 'right-3']" :aria-label="t('props.next_document')" @click="step(1)">
                            <ChevronRight class="h-5 w-5" />
                        </button>
                    </template>
                </div>
                <div v-if="detailsUrl" class="flex flex-wrap items-center justify-end gap-4 text-sm font-semibold text-[#9b1c2e]">
                    <a v-if="canDownload && current" :href="current.download_url" :download="current.name" class="inline-flex items-center gap-1.5 hover:underline">
                        <Download class="h-4 w-4" />{{ t('vault.download') }}
                    </a>
                    <Link :href="detailsUrl" class="rounded-lg bg-[#9b1c2e] px-3 py-1.5 text-white hover:bg-[#7f1625]">{{ t('vault.view_details') }}</Link>
                </div>
            </DialogContent>
        </Dialog>
    </div>
    <span v-else class="text-[#8a8a8a]">—</span>
</template>
