<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import BrandLogo from '../../Components/BrandLogo.vue';

const props = defineProps<{ token: string; recipient: { name: string; email: string; agencyCode: string } | null }>();
const form = useForm({ password: '', password_confirmation: '' });
const travelHeroImage = '/travel-login-hero-8k.png';
const travelHeroImageWebp = '/travel-login-hero.webp';
</script>

<template>
    <main class="min-h-dvh overflow-x-hidden bg-[#f4f1e8] p-0 text-[#122a40] sm:p-4 lg:p-6">
        <Head title="MyAtlas · Set up your account" />
        <div class="mx-auto grid min-h-dvh w-full max-w-[1480px] grid-cols-1 overflow-hidden bg-[#fffefa] shadow-2xl shadow-[#10263c]/10 sm:min-h-[calc(100dvh-2rem)] sm:rounded-[1.75rem] md:grid-cols-[minmax(0,0.95fr)_minmax(340px,1.05fr)] lg:min-h-[calc(100dvh-3rem)] lg:grid-cols-[minmax(0,1.38fr)_minmax(440px,1fr)]">
            <section class="order-2 hidden min-w-0 flex-col justify-center gap-4 overflow-hidden bg-[#fffefa] md:order-1 md:flex md:gap-4 md:p-5 lg:gap-5 lg:p-8" aria-label="MyAtlas travel operations">
                <Link href="/login" class="hidden w-fit flex-col items-start gap-1 md:flex" aria-label="MyAtlas sign in">
                    <BrandLogo class="w-[150px]" />
                    <span class="text-[11px] font-medium text-slate-600"><span class="mr-1 text-[#008d96]">///</span>Powered by Jazaria AI</span>
                </Link>

                <figure class="hidden aspect-[2.2/1] w-full overflow-hidden rounded-[1.25rem] bg-[#fffefa] md:block">
                    <picture class="block h-full w-full">
                        <source :srcset="travelHeroImageWebp" type="image/webp" />
                        <img :src="travelHeroImage" alt="Travel illustration featuring an airplane, globe, compass and world landmarks" width="1983" height="793" fetchpriority="high" decoding="async" class="block h-full w-full select-none object-cover object-left" />
                    </picture>
                </figure>

                <div class="hidden max-w-xl pb-1 md:block">
                    <p class="mb-2 text-[11px] font-semibold uppercase tracking-[0.18em] text-[#c66f4e]">Your travel business, in sync</p>
                    <h1 class="max-w-lg text-3xl font-semibold leading-tight tracking-[-0.035em] text-[#102942] lg:text-[2.7rem]">Make every journey <span class="text-[#008d96]">memorable.</span></h1>
                    <p class="mt-3 max-w-lg text-sm leading-6 text-slate-600">Bring bookings, finance and people operations together in one workspace built for travel teams.</p>
                    <div class="mt-4 grid max-w-lg grid-cols-3 gap-2 border-t border-[#d9ddd5] pt-3 sm:gap-3">
                        <div><span class="block text-xs font-semibold text-[#102942]">Bookings</span><span class="mt-1 block text-[10px] leading-4 text-slate-600">From enquiry to departure</span></div>
                        <div class="border-l border-[#d9ddd5] pl-3 sm:pl-5"><span class="block text-xs font-semibold text-[#102942]">Finance</span><span class="mt-1 block text-[10px] leading-4 text-slate-600">One clear view of cashflow</span></div>
                        <div class="border-l border-[#d9ddd5] pl-3 sm:pl-5"><span class="block text-xs font-semibold text-[#102942]">Your team</span><span class="mt-1 block text-[10px] leading-4 text-slate-600">HR and payroll in one place</span></div>
                    </div>
                </div>
            </section>
            <section class="order-1 flex min-w-0 items-center justify-center bg-[#fffefa] px-5 py-8 sm:px-10 md:order-2 md:px-7 md:py-10 lg:px-10 xl:px-16">
                <div class="w-full max-w-[430px]">
                    <div class="mb-3 flex flex-col items-center gap-0.5 md:hidden">
                        <BrandLogo class="w-[108px]" />
                        <span class="text-[10px] leading-4 text-slate-600">Powered by Jazaria AI</span>
                    </div>
                    <figure class="mb-3 aspect-[3.3/1] w-full overflow-hidden rounded-xl bg-[#fffefa] md:hidden">
                        <picture class="block h-full w-full">
                            <source :srcset="travelHeroImageWebp" type="image/webp" />
                            <img :src="travelHeroImage" alt="Travel illustration featuring an airplane, globe, compass and world landmarks" width="1983" height="793" fetchpriority="high" decoding="async" class="block h-full w-full select-none object-cover object-center" />
                        </picture>
                    </figure>
                    <Link href="/login" class="mb-9 inline-flex items-center gap-2 text-sm font-medium text-slate-500 hover:text-atlas-700"><span aria-hidden="true">←</span> Back to sign in</Link>
                    <p class="text-xs font-semibold uppercase tracking-[0.18em] text-atlas-600">Account invitation</p>
                    <h2 class="mt-3 text-3xl font-semibold tracking-tight text-slate-950">Create your password</h2>
                    <p class="mt-3 text-sm leading-6 text-slate-500">{{ recipient ? `Hello ${recipient.name}. Choose at least 12 characters with letters and numbers.` : 'This invitation has expired or has already been used. Please ask your administrator for a new invitation.' }}</p>
                    <p v-if="recipient" class="mt-4 text-sm text-slate-700">Agency code: <strong>{{ recipient.agencyCode }}</strong></p>
                    <form v-if="recipient" class="mt-7 space-y-5" @submit.prevent="form.post(`/account/setup/${token}`)">
                        <p v-if="form.errors.invitation" role="alert" class="text-sm text-rose-600">{{ form.errors.invitation }}</p>
                        <div>
                            <label for="email" class="mb-2 block text-sm font-medium text-slate-700">Work email</label>
                            <input id="email" :value="recipient.email" readonly type="email" autocomplete="username" required class="h-12 w-full rounded-xl border border-slate-300 px-4 text-sm outline-none focus:border-atlas-500 focus:ring-4 focus:ring-atlas-100">

                        </div>
                        <div>
                            <label for="password" class="mb-2 block text-sm font-medium text-slate-700">New password</label>
                            <input id="password" v-model="form.password" type="password" autocomplete="new-password" required class="h-12 w-full rounded-xl border border-slate-300 px-4 text-sm outline-none focus:border-atlas-500 focus:ring-4 focus:ring-atlas-100">
                            <p v-if="form.errors.password" role="alert" class="mt-2 text-sm text-rose-600">{{ form.errors.password }}</p>
                        </div>
                        <div>
                            <label for="password_confirmation" class="mb-2 block text-sm font-medium text-slate-700">Confirm new password</label>
                            <input id="password_confirmation" v-model="form.password_confirmation" type="password" autocomplete="new-password" required class="h-12 w-full rounded-xl border border-slate-300 px-4 text-sm outline-none focus:border-atlas-500 focus:ring-4 focus:ring-atlas-100">
                        </div>
                        <button type="submit" :disabled="form.processing" class="h-12 w-full rounded-xl bg-atlas-600 px-4 text-sm font-semibold text-white shadow-lg shadow-atlas-600/20 transition hover:bg-atlas-700 focus:outline-none focus:ring-4 focus:ring-atlas-200 disabled:cursor-wait disabled:opacity-65">{{ form.processing ? 'Activating…' : 'Activate account' }}</button>
                    </form>
                </div>
            </section>
        </div>
    </main>
</template>
