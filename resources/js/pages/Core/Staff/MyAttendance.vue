<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, router, usePage } from '@inertiajs/vue3';
import { Camera, LoaderCircle, LogIn, LogOut } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
    staff: { id: number; code: string; name: string; designation: string; building: string | null } | null;
    today: { status: string; check_in: string | null; check_out: string | null; source: string; locked: boolean } | null;
    history: { date: string; status: string; check_in: string | null; check_out: string | null }[];
    lateAfter: string;
    selfieRequired: boolean;
    dateLabel: string;
}>();

const { t } = useI18n();
const page = usePage();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.core.myattendance'), href: '#' },
]);

const errors = computed(() => Object.values((page.props.errors ?? {}) as Record<string, string>));
const mode = ref<'in' | 'out'>('in');
const busy = ref(false);
const fileInput = ref<HTMLInputElement | null>(null);
const locating = ref(false);

const canIn = computed(() => !!props.staff && !props.today?.locked && !props.today?.check_in);
const canOut = computed(() => !!props.staff && !!props.today?.check_in && !props.today?.check_out);

const pick = (m: 'in' | 'out') => {
    mode.value = m;
    if (fileInput.value) {
        fileInput.value.value = '';
        fileInput.value.click();
    }
};

// where the phone says it is; never blocks the check-in if the person refuses or it takes too long
const locate = (): Promise<{ lat?: number; lng?: number }> =>
    new Promise((resolve) => {
        if (!('geolocation' in navigator)) return resolve({});
        locating.value = true;
        navigator.geolocation.getCurrentPosition(
            (p) => { locating.value = false; resolve({ lat: +p.coords.latitude.toFixed(7), lng: +p.coords.longitude.toFixed(7) }); },
            () => { locating.value = false; resolve({}); },
            { enableHighAccuracy: true, timeout: 8000, maximumAge: 30000 },
        );
    });

const send = async (file: File | null) => {
    busy.value = true;
    const where = await locate();
    const data: Record<string, unknown> = { ...where };
    if (file) data.photo = file;
    router.post(route(mode.value === 'in' ? 'core.my-attendance.in' : 'core.my-attendance.out'), data as never, {
        forceFormData: true,
        preserveScroll: true,
        onFinish: () => (busy.value = false),
    });
};

const onFile = (e: Event) => send((e.target as HTMLInputElement).files?.[0] ?? null);
const withoutSelfie = (m: 'in' | 'out') => {
    mode.value = m;
    send(null);
};
const tone = (s: string) => ({ present: 'bg-green-100 text-green-800', late: 'bg-amber-100 text-amber-800', half_day: 'bg-amber-100 text-amber-800', absent: 'bg-red-100 text-red-800' })[s] ?? 'bg-blue-100 text-blue-800';
</script>

<template>
    <Head :title="t('nav.core.myattendance')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="mx-auto flex w-full max-w-md flex-col gap-4 p-4">
            <div>
                <h1 class="text-2xl font-semibold">{{ t('nav.core.myattendance') }}</h1>
                <p v-if="staff" class="text-sm text-muted-foreground">{{ staff.name }} · {{ t(`enums.designation.${staff.designation}`) }}<template v-if="staff.building"> · {{ staff.building }}</template></p>
                <p class="text-sm text-muted-foreground">{{ dateLabel }}</p>
            </div>

            <p v-for="(m, i) in errors" :key="i" class="rounded-md bg-red-100 px-3 py-2 text-sm text-red-800">{{ m }}</p>
            <p v-if="!staff" class="rounded-md bg-amber-100 px-3 py-2 text-sm text-amber-900">{{ t('myattendance.not_linked') }}</p>

            <Card v-if="staff">
                <CardContent class="flex flex-col gap-4 pt-6 text-center">
                    <div v-if="today?.check_in" class="flex flex-col items-center gap-1">
                        <span class="rounded-full px-3 py-1 text-sm" :class="tone(today.status)">{{ t(`enums.attendance.${today.status}`) }}</span>
                        <div class="text-sm">
                            {{ t('staff.check_in') }}: <b>{{ today.check_in }}</b>
                            <template v-if="today.check_out"> · {{ t('staff.check_out') }}: <b>{{ today.check_out }}</b></template>
                        </div>
                    </div>
                    <p v-else-if="today?.locked" class="text-sm">{{ t('myattendance.locked', { status: t(`enums.attendance.${today.status}`) }) }}</p>
                    <p v-else class="text-sm text-muted-foreground">{{ t('myattendance.not_yet', { time: lateAfter }) }}</p>

                    <input ref="fileInput" type="file" accept="image/*" capture="user" class="hidden" @change="onFile" />

                    <Button v-if="canIn" size="lg" class="h-16 text-lg" :disabled="busy" @click="selfieRequired ? pick('in') : withoutSelfie('in')">
                        <LoaderCircle v-if="busy" class="mr-2 size-5 animate-spin" /><Camera v-else-if="selfieRequired" class="mr-2 size-5" /><LogIn v-else class="mr-2 size-5" />
                        {{ t('myattendance.check_in') }}
                    </Button>
                    <Button v-if="canOut" size="lg" variant="outline" class="h-16 text-lg" :disabled="busy" @click="pick('out')">
                        <LoaderCircle v-if="busy" class="mr-2 size-5 animate-spin" /><LogOut v-else class="mr-2 size-5" />
                        {{ t('myattendance.check_out') }}
                    </Button>
                    <p v-if="canIn && selfieRequired" class="text-xs text-muted-foreground">{{ t('myattendance.selfie_hint') }}</p>
                    <p v-if="locating" class="text-xs text-muted-foreground">{{ t('myattendance.locating') }}</p>
                </CardContent>
            </Card>

            <Card v-if="history.length">
                <CardHeader class="pb-2"><CardTitle class="text-base">{{ t('myattendance.recent') }}</CardTitle></CardHeader>
                <CardContent class="p-0">
                    <div v-for="h in history" :key="h.date" class="flex items-center justify-between border-t px-4 py-2 text-sm">
                        <span>{{ h.date }}</span>
                        <span class="text-xs text-muted-foreground">{{ h.check_in ?? '—' }} → {{ h.check_out ?? '—' }}</span>
                        <span class="rounded-full px-2 py-0.5 text-xs" :class="tone(h.status)">{{ t(`enums.attendance.${h.status}`) }}</span>
                    </div>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
