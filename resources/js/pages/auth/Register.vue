<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import LanguageSwitcher from '@/components/LanguageSwitcher.vue';
import { Label } from '@/components/ui/label';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowRight, Eye, EyeOff, Facebook, Instagram, Linkedin, LoaderCircle, Lock, Mail, User, Youtube } from 'lucide-vue-next';
import { ref } from 'vue';

const showPassword = ref(false);
const showConfirmPassword = ref(false);

const form = useForm({
    name: '',
    email: '',
    password: '',
    password_confirmation: '',
});

const submit = () => {
    form.post(route('register'), {
        onFinish: () => form.reset('password', 'password_confirmation'),
    });
};
</script>

<template>
    <div class="ep-login relative flex min-h-svh items-center justify-center overflow-x-hidden px-4 py-10 sm:px-6">
        <Head title="Create account" />

        <!-- Atmospheric background -->
        <div class="pointer-events-none absolute inset-0 overflow-hidden" aria-hidden="true">
            <div class="absolute inset-0 bg-[radial-gradient(125%_95%_at_88%_42%,#8a1630_0%,#4a0d1a_38%,#1a070e_72%,#090308_100%)]" />
            <svg class="absolute inset-0 h-full w-full opacity-[0.28]" viewBox="0 0 1440 900" preserveAspectRatio="xMidYMid slice" fill="none">
                <path d="M-100 180C260 40 520 90 780 220C1040 350 1220 330 1540 180" stroke="white" stroke-width="1.15" />
                <path d="M-120 280C240 120 500 160 780 300C1060 440 1260 410 1560 250" stroke="white" stroke-width="1" opacity="0.75" />
                <path d="M-80 520C220 360 480 390 760 520C1040 650 1240 620 1520 460" stroke="white" stroke-width="1.05" opacity="0.65" />
                <path d="M-60 640C260 480 520 500 800 630C1080 760 1280 730 1560 560" stroke="white" stroke-width="0.9" opacity="0.45" />
                <path d="M-40 760C280 600 560 610 840 740C1120 870 1320 840 1580 680" stroke="white" stroke-width="0.8" opacity="0.3" />
            </svg>
            <div class="absolute inset-0 bg-[radial-gradient(circle_at_18%_18%,rgba(255,255,255,0.07),transparent_40%)]" />
        </div>

        <div class="absolute right-4 top-4 z-20">
            <LanguageSwitcher variant="sidebar" />
        </div>

        <div class="relative z-10 w-full max-w-[420px]">
            <div class="rounded-[22px] bg-white px-8 pb-7 pt-8 shadow-[0_28px_80px_rgba(0,0,0,0.45)] sm:px-10 sm:pb-8 sm:pt-9">
                <div class="mb-6 flex flex-col items-center text-center">
                    <div class="mb-5 h-[72px] w-[72px] overflow-hidden rounded-[14px] shadow-md ring-1 ring-black/5">
                        <img src="/images/logo-ep.jpg" alt="Elegant Property" class="h-full w-full object-cover" />
                    </div>
                    <h1 class="ep-login-title text-[28px] leading-tight tracking-[-0.01em] text-[#2f2f2f] sm:text-[30px]">
                        Property Management
                    </h1>
                    <p class="mt-2 text-[13.5px] leading-snug text-[#8a8a8a]">
                        Create your Elegant Property account
                    </p>
                </div>

                <form class="space-y-4" @submit.prevent="submit">
                    <div class="space-y-1.5">
                        <Label for="name" class="text-[13px] font-semibold text-[#3a3a3a]">Full name</Label>
                        <div class="relative">
                            <User class="pointer-events-none absolute left-3.5 top-1/2 size-[16px] -translate-y-1/2 text-[#9a9a9a]" />
                            <input
                                id="name"
                                v-model="form.name"
                                type="text"
                                required
                                autofocus
                                tabindex="1"
                                autocomplete="name"
                                placeholder="Your full name"
                                class="ep-login-input h-11 w-full rounded-xl border border-[#e3e3e3] bg-white pl-10 pr-3 text-sm text-[#2f2f2f] placeholder:text-[#b0b0b0] outline-none transition focus:border-[#9b1c2e]/60 focus:ring-2 focus:ring-[#9b1c2e]/15"
                            />
                        </div>
                        <InputError :message="form.errors.name" />
                    </div>

                    <div class="space-y-1.5">
                        <Label for="email" class="text-[13px] font-semibold text-[#3a3a3a]">Email address</Label>
                        <div class="relative">
                            <Mail class="pointer-events-none absolute left-3.5 top-1/2 size-[16px] -translate-y-1/2 text-[#9a9a9a]" />
                            <input
                                id="email"
                                v-model="form.email"
                                type="email"
                                required
                                tabindex="2"
                                autocomplete="email"
                                placeholder="you@company.com"
                                class="ep-login-input h-11 w-full rounded-xl border border-[#e3e3e3] bg-white pl-10 pr-3 text-sm text-[#2f2f2f] placeholder:text-[#b0b0b0] outline-none transition focus:border-[#9b1c2e]/60 focus:ring-2 focus:ring-[#9b1c2e]/15"
                            />
                        </div>
                        <InputError :message="form.errors.email" />
                    </div>

                    <div class="space-y-1.5">
                        <Label for="password" class="text-[13px] font-semibold text-[#3a3a3a]">Password</Label>
                        <div class="relative">
                            <Lock class="pointer-events-none absolute left-3.5 top-1/2 size-[16px] -translate-y-1/2 text-[#9a9a9a]" />
                            <input
                                id="password"
                                v-model="form.password"
                                :type="showPassword ? 'text' : 'password'"
                                required
                                tabindex="3"
                                autocomplete="new-password"
                                placeholder="Create a password"
                                class="ep-login-input h-11 w-full rounded-xl border border-[#e3e3e3] bg-white pl-10 pr-11 text-sm text-[#2f2f2f] placeholder:text-[#b0b0b0] outline-none transition focus:border-[#9b1c2e]/60 focus:ring-2 focus:ring-[#9b1c2e]/15"
                            />
                            <button
                                type="button"
                                class="absolute right-3 top-1/2 -translate-y-1/2 rounded-md p-1 text-[#9a9a9a] transition hover:text-[#5a5a5a]"
                                tabindex="4"
                                :aria-label="showPassword ? 'Hide password' : 'Show password'"
                                @click="showPassword = !showPassword"
                            >
                                <EyeOff v-if="showPassword" class="size-[16px]" />
                                <Eye v-else class="size-[16px]" />
                            </button>
                        </div>
                        <InputError :message="form.errors.password" />
                    </div>

                    <div class="space-y-1.5">
                        <Label for="password_confirmation" class="text-[13px] font-semibold text-[#3a3a3a]">Confirm password</Label>
                        <div class="relative">
                            <Lock class="pointer-events-none absolute left-3.5 top-1/2 size-[16px] -translate-y-1/2 text-[#9a9a9a]" />
                            <input
                                id="password_confirmation"
                                v-model="form.password_confirmation"
                                :type="showConfirmPassword ? 'text' : 'password'"
                                required
                                tabindex="5"
                                autocomplete="new-password"
                                placeholder="Confirm your password"
                                class="ep-login-input h-11 w-full rounded-xl border border-[#e3e3e3] bg-white pl-10 pr-11 text-sm text-[#2f2f2f] placeholder:text-[#b0b0b0] outline-none transition focus:border-[#9b1c2e]/60 focus:ring-2 focus:ring-[#9b1c2e]/15"
                            />
                            <button
                                type="button"
                                class="absolute right-3 top-1/2 -translate-y-1/2 rounded-md p-1 text-[#9a9a9a] transition hover:text-[#5a5a5a]"
                                tabindex="6"
                                :aria-label="showConfirmPassword ? 'Hide password' : 'Show password'"
                                @click="showConfirmPassword = !showConfirmPassword"
                            >
                                <EyeOff v-if="showConfirmPassword" class="size-[16px]" />
                                <Eye v-else class="size-[16px]" />
                            </button>
                        </div>
                        <InputError :message="form.errors.password_confirmation" />
                    </div>

                    <button
                        type="submit"
                        class="mt-2 inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-[#9b1c2e] text-sm font-semibold text-white shadow-[0_10px_24px_rgba(155,28,46,0.28)] transition hover:bg-[#861828] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#9b1c2e]/40 disabled:cursor-not-allowed disabled:opacity-70"
                        tabindex="7"
                        :disabled="form.processing"
                    >
                        <LoaderCircle v-if="form.processing" class="size-4 animate-spin" />
                        <template v-else>
                            Create account
                            <ArrowRight class="size-4" />
                        </template>
                    </button>
                </form>

                <p class="mt-5 text-center text-[13px] text-[#6a6a6a]">
                    Already have an account?
                    <Link :href="route('login')" class="font-semibold text-[#9b1c2e] transition hover:text-[#7d1625] hover:underline" tabindex="8">
                        Sign in
                    </Link>
                </p>

                <div class="mt-6">
                    <div class="relative mb-5">
                        <div class="absolute inset-0 flex items-center" aria-hidden="true">
                            <div class="w-full border-t border-[#ececec]" />
                        </div>
                        <div class="relative flex justify-center">
                            <div class="flex items-center gap-3.5 bg-white px-3 text-[#b5b5b5]">
                                <a href="https://facebook.com" target="_blank" rel="noopener noreferrer" aria-label="Facebook" class="transition hover:text-[#9b1c2e]">
                                    <Facebook class="size-[15px]" />
                                </a>
                                <a href="https://instagram.com" target="_blank" rel="noopener noreferrer" aria-label="Instagram" class="transition hover:text-[#9b1c2e]">
                                    <Instagram class="size-[15px]" />
                                </a>
                                <a href="https://linkedin.com" target="_blank" rel="noopener noreferrer" aria-label="LinkedIn" class="transition hover:text-[#9b1c2e]">
                                    <Linkedin class="size-[15px]" />
                                </a>
                                <a href="https://youtube.com" target="_blank" rel="noopener noreferrer" aria-label="YouTube" class="transition hover:text-[#9b1c2e]">
                                    <Youtube class="size-[15px]" />
                                </a>
                            </div>
                        </div>
                    </div>

                    <p class="text-center text-[11.5px] text-[#9a9a9a]">
                        © 2025 Elegant Property. All rights reserved.
                    </p>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
.ep-login-title {
    font-family: 'Libre Baskerville', Georgia, 'Times New Roman', serif;
}

.ep-login :deep(.border-input) {
    border-color: rgba(255, 255, 255, 0.28);
}

.ep-login :deep(.text-muted-foreground) {
    color: rgba(255, 255, 255, 0.72);
}

.ep-login :deep(.bg-primary) {
    background-color: #9b1c2e;
}

.ep-login :deep(.text-primary-foreground) {
    color: #fff;
}
</style>
