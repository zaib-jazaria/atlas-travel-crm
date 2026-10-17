<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';

type Branch = { id: string; code: string; name: string; isHeadOffice: boolean };
type Profile = Record<string, string | boolean | null>;
const props = defineProps<{
    account: { id: string; name: string; baseCurrency: string };
    profile: Profile | null;
    enabledCurrencies: string[];
    branchIds: string[];
    branches: Branch[];
    canManage: boolean;
}>();
const page = usePage();
const currencies = ['MYR', 'USD', 'SGD', 'EUR', 'GBP', 'AUD', 'CNY', 'IDR', 'JPY', 'THB', 'AED'];
const currencyOptions = computed(() => [...new Set([...currencies, ...props.enabledCurrencies, props.account.baseCurrency].filter(Boolean))].sort((a, b) => a === 'MYR' ? -1 : b === 'MYR' ? 1 : a.localeCompare(b)));
const logoInput = ref<HTMLInputElement | null>(null);
const form = useForm({
    companyName: String(props.profile?.name ?? props.account.name ?? ''),
    baseCurrency: String(props.account.baseCurrency || 'MYR'),
    enabledCurrencies: props.enabledCurrencies.length ? [...props.enabledCurrencies] : [String(props.account.baseCurrency || 'MYR')],
    branchIds: [...props.branchIds],
    registrationType: String(props.profile?.registrationType ?? 'BRN'),
    registrationNumber: String(props.profile?.registrationNumber ?? ''),
    remark: String(props.profile?.remark ?? ''),
    msicCode: String(props.profile?.msicCode ?? '79110'),
    bankAccountNumber: String(props.profile?.bankAccountNumber ?? ''),
    businessActivity: String(props.profile?.businessActivity ?? ''),
    tin: String(props.profile?.tin ?? ''),
    tourismRegistrationNo: String(props.profile?.tourismRegistrationNo ?? ''),
    lhdnEmployerNumber: String(props.profile?.lhdnEmployerNumber ?? ''),
    epfEmployerNumber: String(props.profile?.epfEmployerNumber ?? ''),
    socsoEmployerCode: String(props.profile?.socsoEmployerCode ?? ''),
    allowTinSearch: Boolean(props.profile?.allowTinSearch ?? false),
    sstRegistrationNo: String(props.profile?.sstRegistrationNo ?? ''),
    sstCommenceDate: String(props.profile?.sstCommenceDate ?? '').slice(0, 10),
    sstCeaseDate: String(props.profile?.sstCeaseDate ?? '').slice(0, 10),
    sstStatus: String(props.profile?.sstStatus ?? ''),
    marginSchemeNo: String(props.profile?.marginSchemeNo ?? ''),
    phonePrimary: String(props.profile?.phonePrimary ?? ''),
    phoneSecondary: String(props.profile?.phoneSecondary ?? ''),
    fax: String(props.profile?.fax ?? ''),
    email: String(props.profile?.email ?? ''),
    website: String(props.profile?.website ?? ''),
    mailingAddress1: String(props.profile?.mailingAddress1 ?? ''),
    mailingAddress2: String(props.profile?.mailingAddress2 ?? ''),
    mailingCity: String(props.profile?.mailingCity ?? ''),
    mailingState: String(props.profile?.mailingState ?? ''),
    mailingPostCode: String(props.profile?.mailingPostCode ?? ''),
    mailingCountry: String(props.profile?.mailingCountry ?? 'Malaysia'),
    legalAddress1: String(props.profile?.legalAddress1 ?? ''),
    legalAddress2: String(props.profile?.legalAddress2 ?? ''),
    legalCity: String(props.profile?.legalCity ?? ''),
    legalState: String(props.profile?.legalState ?? ''),
    legalPostCode: String(props.profile?.legalPostCode ?? ''),
    legalCountry: String(props.profile?.legalCountry ?? ''),
    logo: null as File | null,
    removeLogo: false,
});
const logoData = computed(() => (page.props.atlas as { branding: { logoData: string | null } }).branding?.logoData);
const errors = computed(() => Object.values(form.errors));
function selectLogo(event: Event) {
    form.logo = (event.target as HTMLInputElement).files?.[0] ?? null;
    if (form.logo) form.removeLogo = false;
}
function save() {
    form.transform((data) => ({ ...data, _method: 'put' })).post('/settings/company-profile', {
        forceFormData: true,
        preserveScroll: true,
    });
}
const inputClass = 'mt-1.5 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 text-sm text-slate-800 shadow-sm transition focus:border-atlas-500 focus:outline-none focus:ring-2 focus:ring-atlas-100 disabled:bg-slate-50 disabled:text-slate-500';
</script>

<template>
    <Head title="Company profile" />
    <AtlasLayout>
        <main class="mx-auto max-w-7xl space-y-5 text-slate-900">
            <header>
                <h1 class="font-serif text-3xl font-medium tracking-tight text-slate-950">Company settings</h1>
                <p class="mt-1 text-sm text-slate-500">Manage your legal, statutory and workspace details for Atlas.</p>
            </header>

            <form class="space-y-5" @submit.prevent="save">
                <section class="overflow-hidden rounded-xl border border-slate-200 bg-white">
                    <div class="border-b border-slate-200 px-5 py-4"><h2 class="text-base font-semibold">Company profile</h2><p class="mt-1 text-sm text-slate-500">Registered company identity and primary contact details.</p></div>
                    <div class="grid gap-5 p-5 md:grid-cols-2">
                        <label class="text-sm font-medium md:col-span-2">Registered company name<input v-model="form.companyName" :disabled="!canManage" required maxlength="160" :class="inputClass"></label>
                        <label class="text-sm font-medium">Registration type<select v-model="form.registrationType" :disabled="!canManage" :class="inputClass"><option value="BRN">Business registration number</option><option value="NRIC">NRIC</option><option value="PASSPORT">Passport</option><option value="ARMY">Army number</option><option value="POLICE">Police number</option></select></label>
                        <label class="text-sm font-medium">Registration number<input v-model="form.registrationNumber" :disabled="!canManage" maxlength="30" :class="inputClass"></label>
                        <label class="text-sm font-medium">Primary phone<input v-model="form.phonePrimary" :disabled="!canManage" maxlength="40" :class="inputClass"></label>
                        <label class="text-sm font-medium">Secondary phone<input v-model="form.phoneSecondary" :disabled="!canManage" maxlength="40" :class="inputClass"></label>
                        <label class="text-sm font-medium">Fax<input v-model="form.fax" :disabled="!canManage" maxlength="40" :class="inputClass"></label>
                        <label class="text-sm font-medium">Email address<input v-model="form.email" :disabled="!canManage" type="email" maxlength="160" :class="inputClass"></label>
                        <label class="text-sm font-medium">Website<input v-model="form.website" :disabled="!canManage" type="url" maxlength="200" placeholder="https://" :class="inputClass"></label>
                        <label class="text-sm font-medium md:col-span-2">Company logo<input ref="logoInput" :disabled="!canManage" type="file" accept="image/png,image/jpeg,image/webp" class="mt-2 block w-full text-sm text-slate-600 file:mr-4 file:rounded-lg file:border-0 file:bg-atlas-50 file:px-4 file:py-2 file:font-medium file:text-atlas-700 hover:file:bg-atlas-100" @change="selectLogo"><span class="mt-1 block text-xs text-slate-500">PNG, JPG or WebP, up to 450 KB.</span><img v-if="logoData && !form.removeLogo" :src="logoData" alt="Current company logo" class="mt-3 h-16 max-w-48 rounded-lg border border-slate-200 bg-white object-contain p-2"><span v-if="form.logo" class="mt-2 block text-xs text-slate-600">Selected: {{ form.logo.name }}</span><label v-if="logoData && canManage" class="mt-2 inline-flex items-center gap-2 text-xs font-normal text-slate-600"><input v-model="form.removeLogo" type="checkbox" class="size-4 rounded border-slate-300 accent-atlas-600">Remove current logo</label></label>
                        <label class="text-sm font-medium md:col-span-2">Notes<textarea v-model="form.remark" :disabled="!canManage" rows="3" maxlength="1000" :class="inputClass"></textarea></label>
                    </div>
                </section>

                <section class="overflow-hidden rounded-xl border border-slate-200 bg-white">
                    <div class="border-b border-slate-200 px-5 py-4"><h2 class="text-base font-semibold">Tax and statutory registration</h2><p class="mt-1 text-sm text-slate-500">These details are used for MyInvois and Malaysian payroll filings.</p></div>
                    <div class="grid gap-5 p-5 md:grid-cols-2">
                        <label class="text-sm font-medium">Tax Identification Number (TIN)<input v-model="form.tin" :disabled="!canManage" maxlength="30" :class="inputClass"></label>
                        <label class="flex items-center gap-2 self-end pb-2 text-sm font-medium"><input v-model="form.allowTinSearch" :disabled="!canManage" type="checkbox" class="size-4 rounded border-slate-300 accent-atlas-600">Allow TIN search</label>
                        <label class="text-sm font-medium">MSIC code<input v-model="form.msicCode" :disabled="!canManage" maxlength="5" inputmode="numeric" :class="inputClass"></label>
                        <label class="text-sm font-medium">Business activity<input v-model="form.businessActivity" :disabled="!canManage" maxlength="300" :class="inputClass"></label>
                        <label class="text-sm font-medium">Tourism registration number<input v-model="form.tourismRegistrationNo" :disabled="!canManage" maxlength="40" :class="inputClass"></label>
                        <label class="text-sm font-medium">LHDN employer number<input v-model="form.lhdnEmployerNumber" :disabled="!canManage" maxlength="40" :class="inputClass"></label>
                        <label class="text-sm font-medium">EPF employer number<input v-model="form.epfEmployerNumber" :disabled="!canManage" maxlength="40" :class="inputClass"></label>
                        <label class="text-sm font-medium">PERKESO / SOCSO employer code<input v-model="form.socsoEmployerCode" :disabled="!canManage" maxlength="40" :class="inputClass"></label>
                        <label class="text-sm font-medium">SST registration number<input v-model="form.sstRegistrationNo" :disabled="!canManage" maxlength="30" :class="inputClass"></label>
                        <label class="text-sm font-medium">SST status<input v-model="form.sstStatus" :disabled="!canManage" maxlength="30" placeholder="Registered, exempt, or not registered" :class="inputClass"></label>
                        <label class="text-sm font-medium">SST commencement date<input v-model="form.sstCommenceDate" :disabled="!canManage" type="date" :class="inputClass"></label>
                        <label class="text-sm font-medium">SST cessation date<input v-model="form.sstCeaseDate" :disabled="!canManage" type="date" :class="inputClass"></label>
                        <label class="text-sm font-medium">Margin scheme number<input v-model="form.marginSchemeNo" :disabled="!canManage" maxlength="40" :class="inputClass"></label>
                        <label class="text-sm font-medium">Bank account number<input v-model="form.bankAccountNumber" :disabled="!canManage" maxlength="40" :class="inputClass"></label>
                        <div class="text-sm text-slate-600 md:col-span-2">Verification status: <span class="font-medium text-slate-800">{{ profile?.verificationStatus || 'New' }}</span><span v-if="profile?.lastVerifiedDate"> · Last verified {{ String(profile.lastVerifiedDate).slice(0, 10) }}</span></div>
                    </div>
                </section>

                <section class="overflow-hidden rounded-xl border border-slate-200 bg-white">
                    <div class="border-b border-slate-200 px-5 py-4"><h2 class="text-base font-semibold">Business addresses</h2><p class="mt-1 text-sm text-slate-500">Keep mailing and registered legal addresses available for company documents.</p></div>
                    <div class="grid gap-5 p-5 lg:grid-cols-2">
                        <fieldset class="grid gap-4 sm:grid-cols-2"><legend class="mb-1 text-sm font-semibold">Mailing address</legend><label class="text-sm font-medium sm:col-span-2">Address line 1<input v-model="form.mailingAddress1" :disabled="!canManage" maxlength="160" :class="inputClass"></label><label class="text-sm font-medium sm:col-span-2">Address line 2<input v-model="form.mailingAddress2" :disabled="!canManage" maxlength="160" :class="inputClass"></label><label class="text-sm font-medium">City<input v-model="form.mailingCity" :disabled="!canManage" maxlength="100" :class="inputClass"></label><label class="text-sm font-medium">State<input v-model="form.mailingState" :disabled="!canManage" maxlength="100" :class="inputClass"></label><label class="text-sm font-medium">Postcode<input v-model="form.mailingPostCode" :disabled="!canManage" maxlength="20" :class="inputClass"></label><label class="text-sm font-medium">Country<input v-model="form.mailingCountry" :disabled="!canManage" maxlength="100" :class="inputClass"></label></fieldset>
                        <fieldset class="grid gap-4 sm:grid-cols-2"><legend class="mb-1 text-sm font-semibold">Legal address</legend><label class="text-sm font-medium sm:col-span-2">Address line 1<input v-model="form.legalAddress1" :disabled="!canManage" maxlength="160" :class="inputClass"></label><label class="text-sm font-medium sm:col-span-2">Address line 2<input v-model="form.legalAddress2" :disabled="!canManage" maxlength="160" :class="inputClass"></label><label class="text-sm font-medium">City<input v-model="form.legalCity" :disabled="!canManage" maxlength="100" :class="inputClass"></label><label class="text-sm font-medium">State<input v-model="form.legalState" :disabled="!canManage" maxlength="100" :class="inputClass"></label><label class="text-sm font-medium">Postcode<input v-model="form.legalPostCode" :disabled="!canManage" maxlength="20" :class="inputClass"></label><label class="text-sm font-medium">Country<input v-model="form.legalCountry" :disabled="!canManage" maxlength="100" :class="inputClass"></label></fieldset>
                    </div>
                </section>

                <section class="overflow-hidden rounded-xl border border-slate-200 bg-white">
                    <div class="border-b border-slate-200 px-5 py-4"><h2 class="text-base font-semibold">Company currency and branch settings</h2><p class="mt-1 text-sm text-slate-500">Select the ledger currency, currencies enabled for transactions and branches included in this workspace.</p></div>
                    <div class="space-y-5 p-5">
                        <label class="block max-w-sm text-sm font-medium">Base currency<select v-model="form.baseCurrency" :disabled="!canManage" :class="inputClass"><option v-for="currency in currencyOptions" :key="currency" :value="currency">{{ currency }}</option></select></label>
                        <fieldset><legend class="text-sm font-semibold">Enabled currencies</legend><div class="mt-3 grid gap-2 sm:grid-cols-3 lg:grid-cols-4"><label v-for="currency in currencyOptions" :key="currency" class="flex items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm"><input v-model="form.enabledCurrencies" :disabled="!canManage" type="checkbox" :value="currency" class="size-4 rounded border-slate-300 accent-atlas-600">{{ currency }}</label></div><p v-if="form.errors.enabledCurrencies" class="mt-2 text-xs text-rose-700">{{ form.errors.enabledCurrencies }}</p></fieldset>
                        <fieldset><legend class="text-sm font-semibold">Branch allocation</legend><p class="mt-1 text-xs text-slate-500">Leave all boxes clear if this company has no active branches.</p><div v-if="branches.length" class="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-3"><label v-for="branch in branches" :key="branch.id" class="flex items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm"><input v-model="form.branchIds" :disabled="!canManage" type="checkbox" :value="branch.id" class="size-4 rounded border-slate-300 accent-atlas-600"><span>{{ branch.name }} <span v-if="branch.isHeadOffice" class="text-xs text-slate-500">· HQ</span><span class="block text-xs text-slate-500">{{ branch.code }}</span></span></label></div><p v-else class="mt-3 rounded-lg bg-slate-50 p-3 text-sm text-slate-500">There are no active branches in this company.</p><p v-if="form.errors.branchIds" class="mt-2 text-xs text-rose-700">{{ form.errors.branchIds }}</p></fieldset>
                    </div>
                </section>

                <div v-if="errors.length" class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700"><p v-for="(error, index) in errors" :key="index">{{ error }}</p></div>
                <div v-if="canManage" class="flex justify-end"><button type="submit" :disabled="form.processing" class="rounded-lg bg-atlas-700 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-atlas-950 focus:outline-none focus:ring-2 focus:ring-atlas-500 focus:ring-offset-2 disabled:cursor-wait disabled:opacity-60">{{ form.processing ? 'Saving…' : 'Save company settings' }}</button></div>
                <p v-else class="rounded-lg border border-slate-200 bg-white px-4 py-3 text-sm text-slate-600">You can view these company details, but only a company owner or administrator can make changes.</p>
            </form>
        </main>
    </AtlasLayout>
</template>
