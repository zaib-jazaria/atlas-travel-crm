<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import BrandLogo from '../../Components/BrandLogo.vue';

const props = defineProps<{ token: string; email: string; agencyCode: string; platform?: boolean }>();
const form = useForm({ agency_code: props.agencyCode, token: props.token, email: props.email, password: '', password_confirmation: '' });
function submit(): void {
    form.transform(({ agency_code, ...data }) => props.platform ? data : { ...data, agency_code })
        .post(props.platform ? '/platform/password/reset' : '/password/reset');
}
</script>

<template>
    <main class="min-h-screen bg-[#f4f7fb] p-0 sm:p-5 lg:p-8">
        <Head title="MyAtlas · Reset password" />
        <div class="mx-auto grid min-h-screen max-w-[1240px] overflow-hidden bg-white shadow-2xl shadow-slate-900/10 sm:min-h-[calc(100vh-2.5rem)] sm:rounded-[2rem] lg:grid-cols-[0.9fr_1.1fr]">
            <section class="relative isolate flex min-h-[210px] flex-col justify-between overflow-hidden bg-slate-900 p-7 text-white sm:min-h-[260px] sm:p-10 lg:min-h-full lg:p-12">
                <div class="absolute inset-0 -z-20 bg-cover bg-center" style="background-image: url('/images/cappadocia-featured-departure.jpg')"></div>
                <div class="absolute inset-0 -z-10 bg-[linear-gradient(180deg,rgba(3,11,25,.46),rgba(3,12,29,.88))]"></div>
                <Link :href="props.platform ? '/platform/login' : '/login'" class="flex w-fit flex-col items-start gap-2" aria-label="MyAtlas sign in"><BrandLogo class="w-[160px] brightness-0 invert" /><span class="text-xs font-normal text-white/70">Powered by Jazaria AI</span></Link>
                <div class="max-w-md py-6"><span class="text-xs font-semibold uppercase tracking-[0.18em] text-atlas-100">Secure access</span><h1 class="mt-3 text-3xl font-semibold leading-tight sm:text-4xl">A fresh start for your workspace.</h1><p class="mt-3 text-sm leading-6 text-white/75">Choose a strong password to keep your account protected.</p></div>
                <p class="hidden text-xs text-white/55 lg:block">Travel operations in one workspace</p>
            </section>
            <section class="flex items-center justify-center px-6 py-10 sm:px-12 lg:px-16">
                <div class="w-full max-w-[430px]">
                    <Link :href="props.platform ? '/platform/login' : '/login'" class="mb-9 inline-flex items-center gap-2 text-sm font-medium text-slate-500 hover:text-atlas-700"><span aria-hidden="true">←</span> Back to sign in</Link>
                    <p class="text-xs font-semibold uppercase tracking-[0.18em] text-atlas-600">Account recovery</p>
                    <h2 class="mt-3 text-3xl font-semibold tracking-tight text-slate-950">Set a new password</h2>
                    <p class="mt-3 text-sm leading-6 text-slate-500">Choose at least 12 characters with letters and numbers.</p>
                    <form class="mt-7 space-y-5" @submit.prevent="submit">
                        <div v-if="!props.platform">
                            <label for="agency-code" class="mb-2 block text-sm font-medium text-slate-700">Agency code</label>
                            <input id="agency-code" v-model="form.agency_code" type="text" autocomplete="organization" required class="h-12 w-full rounded-xl border border-slate-300 px-4 text-sm outline-none focus:border-atlas-500 focus:ring-4 focus:ring-atlas-100" placeholder="Agency code provided by your administrator">
                            <p v-if="form.errors.agency_code" role="alert" class="mt-2 text-sm text-rose-600">{{ form.errors.agency_code }}</p>
                        </div>
                        <div>
                            <label for="email" class="mb-2 block text-sm font-medium text-slate-700">Work email</label>
                            <input id="email" v-model="form.email" type="email" autocomplete="username" required class="h-12 w-full rounded-xl border border-slate-300 px-4 text-sm outline-none focus:border-atlas-500 focus:ring-4 focus:ring-atlas-100">
                            <p v-if="form.errors.email" role="alert" class="mt-2 text-sm text-rose-600">{{ form.errors.email }}</p>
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
                        <button type="submit" :disabled="form.processing" class="h-12 w-full rounded-xl bg-atlas-600 px-4 text-sm font-semibold text-white shadow-lg shadow-atlas-600/20 transition hover:bg-atlas-700 focus:outline-none focus:ring-4 focus:ring-atlas-200 disabled:cursor-wait disabled:opacity-65">{{ form.processing ? 'Updating password…' : 'Save new password' }}</button>
                    </form>
                </div>
            </section>
        </div>
    </main>
</template>
