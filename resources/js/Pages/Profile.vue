<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import AtlasLayout from '../Layouts/AtlasLayout.vue';
import type { SharedPageProps } from '../types';

type PersonalField = 'dateOfBirth' | 'citizenship' | 'countryCode' | 'identityNumber' | 'oldIdentityNumber' | 'passportNumber' | 'taxNumber' | 'epfNumber' | 'socsoNumber' | 'eisNumber';
type Employment = { employeeNo: string; status: string; department: string | null; jobTitle: string | null; startDate: string | null; endDate: string | null; branch: string | null; manager: string | null; basicSalary: string | null; fixedAllowance: string | null };
const props = defineProps<{ profile: { name: string; email: string; staffId: string | null; active: boolean; createdAt: string | null }; personal: Partial<Record<PersonalField, string | null>> | null; employment: Employment | null }>();
const page = usePage<SharedPageProps>();
const form = useForm({
    _method: 'put', name: props.profile.name, email: props.profile.email,
    photo: null as File | null, removePhoto: false,
    dateOfBirth: props.personal?.dateOfBirth?.slice(0, 10) ?? '', citizenship: props.personal?.citizenship ?? '', countryCode: props.personal?.countryCode ?? '',
    identityNumber: props.personal?.identityNumber ?? '', oldIdentityNumber: props.personal?.oldIdentityNumber ?? '', passportNumber: props.personal?.passportNumber ?? '',
    taxNumber: props.personal?.taxNumber ?? '', epfNumber: props.personal?.epfNumber ?? '', socsoNumber: props.personal?.socsoNumber ?? '', eisNumber: props.personal?.eisNumber ?? '',
});
watch(() => page.props.atlas.company?.id, () => {
    form.name = props.profile.name;
    form.email = props.profile.email;
    for (const key of ['dateOfBirth', 'citizenship', 'countryCode', 'identityNumber', 'oldIdentityNumber', 'passportNumber', 'taxNumber', 'epfNumber', 'socsoNumber', 'eisNumber'] as PersonalField[]) {
        form[key] = props.personal?.[key] ?? '';
    }
    form.clearErrors();
});
const preview = ref<string | null>(null);
const photoFailed = ref(false);
const photoUrl = computed(() => form.removePhoto ? null : preview.value ?? page.props.auth.user?.photoUrl);
const initials = computed(() => form.name.trim().split(/\s+/).slice(0, 2).map(part => part[0] ?? '').join('').toUpperCase());
const inputClass = 'mt-2 block w-full rounded-xl border border-slate-300 bg-white px-3.5 py-2.5 text-sm text-slate-900 outline-none transition focus:border-atlas-500 focus:ring-2 focus:ring-atlas-100';
const identityFields: { key: PersonalField; label: string; max: number }[] = [
    { key: 'identityNumber', label: 'Identity number', max: 40 }, { key: 'oldIdentityNumber', label: 'Old identity number', max: 40 },
    { key: 'passportNumber', label: 'Passport number', max: 40 }, { key: 'citizenship', label: 'Citizenship (2-letter code)', max: 2 },
    { key: 'countryCode', label: 'Passport country code', max: 2 },
];
const statutoryFields: { key: PersonalField; label: string }[] = [
    { key: 'taxNumber', label: 'Tax number (TIN)' }, { key: 'epfNumber', label: 'EPF number' },
    { key: 'socsoNumber', label: 'SOCSO number' }, { key: 'eisNumber', label: 'EIS number' },
];
function date(value: string | null | undefined): string {
    return value ? new Intl.DateTimeFormat('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }).format(new Date(value.slice(0, 10) + 'T00:00:00')) : '—';
}
const employmentDetails = computed(() => props.employment ? [
    ['Employee code', props.employment.employeeNo], ['Status', props.employment.status],
    ['Department', props.employment.department], ['Job title', props.employment.jobTitle],
    ['Branch', props.employment.branch], ['Manager', props.employment.manager],
    ['Start date', date(props.employment.startDate)], ['End date', date(props.employment.endDate)],
    ['Basic monthly salary', props.employment.basicSalary], ['Fixed monthly allowance', props.employment.fixedAllowance],
] : []);
function releasePreview(): void {
    if (preview.value) URL.revokeObjectURL(preview.value);
    preview.value = null;
}
function selectPhoto(event: Event): void {
    releasePreview();
    form.photo = (event.target as HTMLInputElement).files?.[0] ?? null;
    form.removePhoto = false;
    photoFailed.value = false;
    if (form.photo) preview.value = URL.createObjectURL(form.photo);
}
function removePhoto(): void {
    releasePreview();
    form.photo = null;
    form.removePhoto = true;
}
function save(): void {
    form.post('/profile', { forceFormData: true, preserveScroll: 'errors', onSuccess: () => {
        releasePreview();
        form.name = props.profile.name;
        form.email = props.profile.email;
        form.photo = null;
        form.removePhoto = false;
        photoFailed.value = false;
    } });
}
onBeforeUnmount(releasePreview);
</script>

<template>
    <Head title="My profile" />
    <AtlasLayout>
        <div class="mx-auto max-w-5xl pb-8">
            <header class="mb-7"><p class="text-sm font-semibold text-atlas-600">Your account</p><h1 class="mt-2 text-3xl font-semibold tracking-tight text-slate-950">My profile</h1><p class="mt-2 text-sm text-slate-500">Keep your personal details up to date in one place.</p></header>
            <form class="space-y-6" @submit.prevent="save">
                <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                    <div class="h-20 bg-gradient-to-r from-atlas-800 via-atlas-600 to-teal-500"></div>
                    <div class="px-6 pb-6 sm:px-8">
                        <div class="-mt-10 flex flex-wrap items-end justify-between gap-5">
                            <div class="flex items-end gap-4"><img v-if="photoUrl && !photoFailed" :src="photoUrl" alt="Your profile photo" class="size-24 rounded-2xl border-4 border-white bg-white object-cover shadow-sm" @error="photoFailed = true"><div v-else class="grid size-24 place-items-center rounded-2xl border-4 border-white bg-atlas-50 text-2xl font-semibold text-atlas-700 shadow-sm">{{ initials }}</div><div class="pb-1"><h2 class="text-xl font-semibold text-slate-950">{{ profile.name }}</h2><p class="mt-1 text-sm text-slate-500">{{ page.props.atlas.roleLabel ?? page.props.atlas.role }}</p></div></div>
                            <span class="rounded-full bg-emerald-50 px-3 py-1 text-xs font-semibold text-emerald-700 ring-1 ring-emerald-200">{{ profile.active ? 'Active account' : 'Inactive account' }}</span>
                        </div>
                        <div class="mt-5 flex flex-wrap items-center gap-3"><label for="profile-photo" class="cursor-pointer rounded-lg border border-slate-300 px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Change photo</label><input id="profile-photo" type="file" accept="image/png,image/jpeg,image/webp" class="sr-only" @change="selectPhoto"><button v-if="photoUrl" type="button" class="text-xs font-semibold text-slate-500 hover:text-rose-600" @click="removePhoto">Remove photo</button><span class="text-xs text-slate-400">JPG, PNG or WebP · up to 1 MB</span></div>
                        <p v-if="form.errors.photo" class="mt-2 text-sm text-rose-600">{{ form.errors.photo }}</p>
                    </div>
                </section>
                <div v-if="form.hasErrors" role="alert" class="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-700"><p class="font-semibold">Please check your details.</p><p v-for="(error, key) in form.errors" :key="key" class="mt-1">{{ error }}</p></div>
                <div class="grid items-start gap-6 lg:grid-cols-[1fr_280px]">
                    <div class="space-y-6">
                        <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm sm:p-7">
                            <h2 class="text-lg font-semibold text-slate-950">Personal & contact details</h2><p class="mt-1 text-sm text-slate-500">Your name also updates your linked employee record.</p>
                            <div class="mt-6 grid gap-5 sm:grid-cols-2">
                                <label class="text-sm font-medium text-slate-700">Full name *<input v-model="form.name" required maxlength="160" autocomplete="name" :aria-invalid="!!form.errors.name" :class="inputClass"></label>
                                <label class="text-sm font-medium text-slate-700">Email<input v-model="form.email" readonly type="email" maxlength="255" autocomplete="email" :aria-invalid="!!form.errors.email" :class="[inputClass, 'read-only:bg-slate-50 read-only:text-slate-500']"><span class="mt-1.5 block text-xs font-normal text-slate-500">Contact your administrator to change your email.</span></label>
                                <label v-if="personal" class="text-sm font-medium text-slate-700">Date of birth<input v-model="form.dateOfBirth" type="date" :class="inputClass"></label>
                            </div>
                        </section>
                        <template v-if="personal">
                            <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm sm:p-7"><h2 class="text-lg font-semibold text-slate-950">Identity & nationality</h2><p class="mt-1 text-sm text-slate-500">Your identification details held by HR.</p><div class="mt-6 grid gap-5 sm:grid-cols-2"><label v-for="field in identityFields" :key="field.key" class="text-sm font-medium text-slate-700">{{ field.label }}<input v-model="form[field.key]" :maxlength="field.max" :required="field.key === 'citizenship'" :aria-invalid="!!form.errors[field.key]" :class="inputClass"></label></div></section>
                            <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm sm:p-7"><h2 class="text-lg font-semibold text-slate-950">Tax & statutory details</h2><div class="mt-6 grid gap-5 sm:grid-cols-2"><label v-for="field in statutoryFields" :key="field.key" class="text-sm font-medium text-slate-700">{{ field.label }}<input v-model="form[field.key]" maxlength="40" :aria-invalid="!!form.errors[field.key]" :class="inputClass"></label></div></section>
                        </template>
                        <div v-else class="rounded-2xl border border-dashed border-slate-300 bg-slate-50 p-6 text-sm text-slate-500">No employee record is linked to your account in this company. Your account details can still be updated here.</div>
                    </div>
                    <aside class="space-y-6">
                        <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm"><h2 class="font-semibold text-slate-950">Account information</h2><dl class="mt-5 space-y-4 text-sm"><div><dt class="text-xs text-slate-500">Company</dt><dd class="mt-1 font-medium text-slate-800">{{ page.props.atlas.company?.name }}</dd></div><div><dt class="text-xs text-slate-500">Role</dt><dd class="mt-1 font-medium text-slate-800">{{ page.props.atlas.roleLabel ?? page.props.atlas.role }}</dd></div><div><dt class="text-xs text-slate-500">Staff ID</dt><dd class="mt-1 font-medium text-slate-800">{{ profile.staffId || '—' }}</dd></div><div><dt class="text-xs text-slate-500">Account created</dt><dd class="mt-1 font-medium text-slate-800">{{ date(profile.createdAt) }}</dd></div></dl></section>
                        <section v-if="employment" class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm"><h2 class="font-semibold text-slate-950">Employment information</h2><p class="mt-1 text-xs leading-5 text-slate-500">Managed by your administrator.</p><dl class="mt-5 space-y-4 text-sm"><div v-for="[label, value] in employmentDetails" :key="String(label)"><dt class="text-xs text-slate-500">{{ label }}</dt><dd class="mt-1 break-words font-medium text-slate-800">{{ value ?? '—' }}</dd></div></dl></section>
                    </aside>
                </div>
                <footer class="flex flex-wrap items-center justify-between gap-4 rounded-2xl border border-slate-200 bg-white px-6 py-4 shadow-sm"><p class="text-xs text-slate-500">Changes apply to your own profile.</p><button :disabled="form.processing" class="rounded-xl bg-atlas-600 px-6 py-2.5 text-sm font-semibold text-white transition hover:bg-atlas-700 disabled:opacity-50">{{ form.processing ? 'Saving…' : 'Save changes' }}</button></footer>
            </form>
        </div>
    </AtlasLayout>
</template>
