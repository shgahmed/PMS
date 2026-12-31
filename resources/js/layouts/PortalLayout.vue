<script setup lang="ts">
import FlashMessages from '@/components/FlashMessages.vue';
import InstallPrompt from '@/components/InstallPrompt.vue';
import LanguageSwitcher from '@/components/LanguageSwitcher.vue';
import PrintPad from '@/components/PrintPad.vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { FileText, Home, LogOut, MessageSquareWarning, Receipt, Wallet } from 'lucide-vue-next';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n();
const page = usePage<{ portalTenant: { id: number; name: string } | null; portalAlerts: { id: string; ticket: string; title: string }[]; name: string }>();
const tenant = computed(() => page.props.portalTenant);
const closedAlerts = computed(() => page.props.portalAlerts ?? []);

const tabs = computed(() => [
    { key: 'home', href: route('portal.home'), icon: Home, label: t('portal.nav.home'), active: route().current('portal.home') },
    { key: 'bills', href: route('portal.bills'), icon: Receipt, label: t('portal.nav.bills'), active: !!route().current('portal.bills*') },
    { key: 'payments', href: route('portal.payments'), icon: Wallet, label: t('portal.nav.payments'), active: !!route().current('portal.payments') },
    { key: 'complaints', href: route('portal.complaints'), icon: MessageSquareWarning, label: t('portal.nav.complaints'), active: !!route().current('portal.complaints') },
    { key: 'documents', href: route('portal.documents'), icon: FileText, label: t('portal.nav.documents'), active: !!route().current('portal.documents*') },
]);

const logout = () => router.post(route('portal.logout'));
</script>

<template>
    <div class="min-h-svh bg-muted/30 pb-20 md:pb-0">
        <header class="border-b bg-background print:hidden">
            <div class="mx-auto flex max-w-4xl items-center justify-between gap-3 px-4 py-3">
                <div>
                    <div class="text-xs text-muted-foreground">{{ page.props.name }} · {{ t('portal.title') }}</div>
                    <div class="font-semibold">{{ tenant?.name }}</div>
                </div>
                <div class="flex items-center gap-2">
                    <LanguageSwitcher />
                    <button type="button" class="rounded-md p-2 text-muted-foreground hover:bg-accent" :title="t('portal.logout')" @click="logout">
                        <LogOut class="size-4" />
                    </button>
                </div>
            </div>
            <nav class="mx-auto hidden max-w-4xl gap-1 px-4 pb-2 md:flex">
                <Link v-for="x in tabs" :key="x.key" :href="x.href" class="flex items-center gap-2 rounded-md px-3 py-1.5 text-sm" :class="x.active ? 'bg-primary text-primary-foreground' : 'hover:bg-accent'">
                    <component :is="x.icon" class="size-4" /> {{ x.label }}
                </Link>
            </nav>
        </header>

        <main class="mx-auto max-w-4xl">
            <PrintPad />
            <FlashMessages />
            <div v-for="alert in closedAlerts" :key="alert.id" class="mx-auto max-w-4xl px-4 pt-4">
                <Link :href="route('portal.complaints')" class="block rounded-md border border-green-300 bg-green-50 px-3 py-2 text-sm text-green-900">
                    {{ t('portal.closed_notice', { ticket: alert.ticket }) }}
                </Link>
            </div>
            <div class="flex flex-col gap-4 p-4"><slot /></div>
        </main>

        <InstallPrompt lifted />

        <nav class="fixed inset-x-0 bottom-0 z-10 grid grid-cols-5 border-t bg-background md:hidden print:hidden">
            <Link v-for="x in tabs" :key="x.key" :href="x.href" class="flex flex-col items-center gap-0.5 py-2 text-xs" :class="x.active ? 'font-semibold text-primary' : 'text-muted-foreground'">
                <component :is="x.icon" class="size-5" /> {{ x.label }}
            </Link>
        </nav>
    </div>
</template>
