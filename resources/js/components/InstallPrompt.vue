<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Download, X } from 'lucide-vue-next';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';

/** "Install this app" banner: Android / desktop Chrome ask through the browser, iPhone has to be told how. */
defineProps<{ lifted?: boolean }>();

interface InstallEvent extends Event {
    prompt: () => Promise<void>;
    userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }>;
}

const { t } = useI18n();
const KEY = 'cpms.install.dismissed';
const DAYS = 30;

const deferred = ref<InstallEvent | null>(null);
const iosHint = ref(false);
const visible = ref(false);

const installed = () => window.matchMedia('(display-mode: standalone)').matches || (navigator as unknown as { standalone?: boolean }).standalone === true;
const recentlyDismissed = () => {
    const at = Number(localStorage.getItem(KEY) ?? 0);
    return at > 0 && Date.now() - at < DAYS * 86400000;
};

const onPrompt = (e: Event) => {
    e.preventDefault();
    deferred.value = e as InstallEvent;
    if (!installed() && !recentlyDismissed()) visible.value = true;
};
const onInstalled = () => {
    visible.value = false;
    deferred.value = null;
};

onMounted(() => {
    window.addEventListener('beforeinstallprompt', onPrompt);
    window.addEventListener('appinstalled', onInstalled);

    const ua = navigator.userAgent;
    const ios = /iPad|iPhone|iPod/.test(ua) && !/CriOS|FxiOS/.test(ua);
    if (ios && !installed() && !recentlyDismissed()) {
        iosHint.value = true;
        visible.value = true;
    }
});
onBeforeUnmount(() => {
    window.removeEventListener('beforeinstallprompt', onPrompt);
    window.removeEventListener('appinstalled', onInstalled);
});

const install = async () => {
    if (!deferred.value) return;
    await deferred.value.prompt();
    await deferred.value.userChoice;
    deferred.value = null;
    visible.value = false;
};
const dismiss = () => {
    localStorage.setItem(KEY, String(Date.now()));
    visible.value = false;
};
</script>

<template>
    <div v-if="visible" class="fixed inset-x-3 z-30 mx-auto flex max-w-md items-center gap-3 rounded-lg border bg-background p-3 shadow-lg print:hidden" :class="lifted ? 'bottom-20 md:bottom-4' : 'bottom-4'">
        <img src="/icons/icon-192.png" alt="" class="size-10 shrink-0 rounded-lg" />
        <div class="flex-1 text-sm">
            <div class="font-medium">{{ t('install.title') }}</div>
            <div class="text-xs text-muted-foreground">{{ iosHint ? t('install.ios') : t('install.hint') }}</div>
        </div>
        <Button v-if="!iosHint" size="sm" @click="install"><Download class="mr-1 size-4" />{{ t('install.button') }}</Button>
        <button type="button" class="rounded p-1 text-muted-foreground hover:bg-accent" :title="t('install.later')" @click="dismiss"><X class="size-4" /></button>
    </div>
</template>
