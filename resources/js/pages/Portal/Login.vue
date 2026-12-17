<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AuthBase from '@/layouts/AuthLayout.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { LoaderCircle } from 'lucide-vue-next';
import { useI18n } from 'vue-i18n';

const props = defineProps<{ phone: string | null; resendSeconds: number }>();
const { t } = useI18n();

const askForm = useForm({ phone: props.phone ?? '' });
const codeForm = useForm({ phone: props.phone ?? '', code: '' });

const ask = () => askForm.post(route('portal.code'));
const verify = () => codeForm.post(route('portal.verify'), { onFinish: () => codeForm.reset('code') });
const again = () => router.post(route('portal.reset'));
const resend = () => {
    askForm.phone = props.phone ?? '';
    askForm.post(route('portal.code'), { preserveScroll: true });
};
</script>

<template>
    <AuthBase :title="t('portal.login_title')" :description="phone ? t('portal.login_code_hint', { phone }) : t('portal.login_hint')">
        <Head :title="t('portal.title')" />

        <form v-if="!phone" class="flex flex-col gap-6" @submit.prevent="ask">
            <div class="grid gap-2">
                <Label for="phone">{{ t('portal.phone') }}</Label>
                <Input id="phone" type="tel" inputmode="tel" autocomplete="tel" autofocus required v-model="askForm.phone" placeholder="01XXXXXXXXX" />
                <InputError :message="askForm.errors.phone" />
            </div>
            <Button type="submit" class="w-full" :disabled="askForm.processing">
                <LoaderCircle v-if="askForm.processing" class="h-4 w-4 animate-spin" />
                {{ t('portal.send_code') }}
            </Button>
        </form>

        <form v-else class="flex flex-col gap-6" @submit.prevent="verify">
            <div class="grid gap-2">
                <Label for="code">{{ t('portal.code') }}</Label>
                <Input id="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" autofocus required v-model="codeForm.code" class="text-center text-xl tracking-[0.5em]" placeholder="------" />
                <InputError :message="codeForm.errors.code" />
                <InputError :message="askForm.errors.phone" />
            </div>
            <Button type="submit" class="w-full" :disabled="codeForm.processing || codeForm.code.length !== 6">
                <LoaderCircle v-if="codeForm.processing" class="h-4 w-4 animate-spin" />
                {{ t('portal.login') }}
            </Button>
            <div class="flex justify-between text-sm text-muted-foreground">
                <button type="button" class="underline" @click="again">{{ t('portal.other_number') }}</button>
                <button type="button" class="underline" :disabled="askForm.processing" @click="resend">{{ t('portal.resend') }}</button>
            </div>
        </form>
    </AuthBase>
</template>
