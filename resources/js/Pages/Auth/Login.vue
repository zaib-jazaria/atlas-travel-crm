<script setup lang="ts">
import { ref } from 'vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import BrandLogo from '../../Components/BrandLogo.vue';

const page = usePage<{ flash: { success?: string | null } }>();
const props = defineProps<{ platform?: boolean }>();
const form = useForm({ agency_code: '', email: '', password: '' });
const showPassword = ref(false);
const travelHeroImage = '/travel-login-hero-8k.png';
const travelHeroImageWebp = '/travel-login-hero.webp';
function submit(): void {
    form.transform(({ agency_code, ...data }) => props.platform ? data : { ...data, agency_code })
        .post(props.platform ? '/platform/login' : '/login');
}
</script>

<template>
    <main class="min-h-dvh overflow-x-hidden bg-[#f4f1e8] p-0 text-[#122a40] sm:p-4 lg:p-6">
        <Head title="MyAtlas" />
        <div class="mx-auto grid min-h-dvh w-full max-w-[1480px] grid-cols-1 overflow-hidden bg-[#fffefa] shadow-2xl shadow-[#10263c]/10 sm:min-h-[calc(100dvh-2rem)] sm:rounded-[1.75rem] md:grid-cols-[minmax(0,0.95fr)_minmax(340px,1.05fr)] lg:min-h-[calc(100dvh-3rem)] lg:grid-cols-[minmax(0,1.38fr)_minmax(440px,1fr)]">
            <section class="order-2 hidden min-w-0 flex-col justify-center gap-4 overflow-hidden bg-[#fffefa] md:order-1 md:flex md:gap-4 md:p-5 lg:gap-5 lg:p-8" aria-label="MyAtlas travel operations">
                <Link :href="props.platform ? '/platform/login' : '/login'" class="hidden w-fit flex-col items-start gap-1 md:flex" aria-label="MyAtlas sign in">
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

            <section class="order-1 flex min-w-0 items-center justify-center bg-[#fffefa] px-5 py-3 sm:px-10 sm:py-9 md:order-2 md:px-7 md:py-10 lg:px-10 xl:px-16">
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
                    <div class="mb-4 md:mb-8">
                        <p class="text-xs font-semibold uppercase tracking-[0.18em] text-[#008d96]">Welcome back</p>
                        <h2 class="mt-1.5 text-[1.65rem] font-semibold leading-tight tracking-tight text-[#102942] sm:mt-3 sm:text-3xl sm:leading-normal md:text-[2.1rem]">Sign in to your workspace</h2>
                        <p class="mt-1.5 text-sm leading-5 text-slate-600 sm:mt-3 sm:leading-6">Open your workspace and pick up where your team left off.</p>
                    </div>

                    <div v-if="page.props.flash?.success" role="status" class="mb-3 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 md:mb-5">{{ page.props.flash.success }}</div>

                    <form class="space-y-3 md:space-y-5" @submit.prevent="submit">
                        <div v-if="!props.platform">
                            <label for="agency-code" class="mb-2 block text-sm font-medium text-slate-700">Agency code</label>
                            <input id="agency-code" v-model="form.agency_code" type="text" autocomplete="organization" required class="h-12 w-full rounded-xl border border-slate-300 px-4 text-sm outline-none focus:border-atlas-500 focus:ring-4 focus:ring-atlas-100" placeholder="Agency code provided by your administrator">
                            <p v-if="form.errors.agency_code" role="alert" class="mt-2 text-sm text-rose-600">{{ form.errors.agency_code }}</p>
                        </div>
                        <div>
                            <label for="email" class="mb-1.5 block text-sm font-medium text-[#19364d] md:mb-2">Work email</label>
                            <input id="email" v-model="form.email" type="email" autocomplete="username" required autofocus :aria-invalid="Boolean(form.errors.email)" :aria-describedby="form.errors.email ? 'email-error' : undefined" placeholder="you@company.com" class="h-11 w-full rounded-xl border border-slate-300 bg-white px-4 text-sm text-slate-900 outline-none transition placeholder:text-slate-400 focus:border-[#008d96] focus:ring-4 focus:ring-[#d9f1ef] md:h-12">
                            <p v-if="form.errors.email" id="email-error" role="alert" class="mt-2 text-sm text-rose-700">{{ form.errors.email }}</p>
                        </div>
                        <div>
                            <div class="mb-1.5 flex items-center justify-between gap-3 md:mb-2">
                                <label for="password" class="text-sm font-medium text-[#19364d]">Password</label>
                                <Link :href="props.platform ? '/platform/forgot-password' : '/forgot-password'" class="rounded text-xs font-semibold text-[#007987] hover:text-[#005b66] hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#008d96] focus-visible:ring-offset-2">Forgot password or username?</Link>
                            </div>
                            <div class="relative">
                                <input id="password" v-model="form.password" :type="showPassword ? 'text' : 'password'" autocomplete="current-password" required :aria-invalid="Boolean(form.errors.password)" :aria-describedby="form.errors.password ? 'password-error' : undefined" placeholder="Enter your password" class="h-11 w-full rounded-xl border border-slate-300 bg-white px-4 pr-14 text-sm text-slate-900 outline-none transition placeholder:text-slate-400 focus:border-[#008d96] focus:ring-4 focus:ring-[#d9f1ef] md:h-12">
                                <button type="button" class="absolute inset-y-0 right-3 rounded px-2 text-xs font-medium text-slate-600 hover:text-[#007987] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#008d96]" :aria-label="showPassword ? 'Hide password' : 'Show password'" @click="showPassword = !showPassword">{{ showPassword ? 'Hide' : 'Show' }}</button>
                            </div>
                            <p v-if="form.errors.password" id="password-error" role="alert" class="mt-2 text-sm text-rose-700">{{ form.errors.password }}</p>
                        </div>
                        <button type="submit" :disabled="form.processing" class="group flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-[#007987] px-4 text-sm font-semibold text-white shadow-lg shadow-[#007987]/20 transition hover:-translate-y-0.5 hover:bg-[#006570] hover:shadow-xl hover:shadow-[#007987]/25 focus:outline-none focus:ring-4 focus:ring-[#b8e4e5] disabled:translate-y-0 disabled:cursor-wait disabled:opacity-65 md:h-12">
                            {{ form.processing ? 'Signing in…' : props.platform ? 'Platform Owner sign in' : 'Sign in to your workspace' }}
                            <span v-if="!form.processing" aria-hidden="true" class="transition-transform group-hover:translate-x-1">→</span>
                        </button>
                    </form>

                    <div class="mt-4 rounded-xl border border-[#e6e4dc] bg-[#faf9f4] p-3 md:mt-7 md:p-4">
                        <p class="text-xs leading-5 text-slate-600"><span class="font-semibold text-[#19364d]">{{ props.platform ? 'Use your central Platform Owner account.' : 'Use your agency code and work email.' }}</span> If you no longer have access to it, ask your company administrator to update your account.</p>
                    </div>
                    <p class="mt-4 text-center text-xs text-slate-500 md:mt-8">Secure access to your company workspace</p>
                </div>
            </section>
        </div>
    </main>
</template>
