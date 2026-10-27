<script setup lang="ts">
import { computed, ref } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/TravelFormLayout.vue';

type Contact = { name: string; phone: string | null; email: string | null; jobTitle: string | null };
type Party = { id: string; code: string; name: string; email: string | null; phone: string | null; phone2?: string | null; fax?: string | null; website?: string | null; emailCc?: string | null; taxId: string | null; brn: string | null; identificationType?: string | null; identificationNumber?: string | null; addressLine1: string | null; addressLine2: string | null; city: string | null; state: string | null; postalCode: string | null; country: string; currency: string; creditLimit?: string; externalReference?: string | null; active: boolean; customerType?: string; description?: string | null; defaultPaymentTerm?: string | null; salesperson?: string | null; governmentExempt?: boolean; requiresEinvoice?: boolean; salesTaxExemptionCertNo?: string | null; sstRegistrationNo?: string | null; sstCommenceDate?: string | null; sstCeaseDate?: string | null; deliveryAddressLine1?: string | null; deliveryAddressLine2?: string | null; deliveryCity?: string | null; deliveryState?: string | null; deliveryPostalCode?: string | null; deliveryCountry?: string | null };
const props = defineProps<{ kind: 'customers' | 'suppliers'; party: Party | null; contacts?: Contact[] }>();
const title = computed(() => props.kind === 'customers' ? 'Customer' : 'Supplier');
const form = useForm({
    code: props.party?.code ?? '', name: props.party?.name ?? '', email: props.party?.email ?? '', phone: props.party?.phone ?? '',
    phone2: props.party?.phone2 ?? '', fax: props.party?.fax ?? '', website: props.party?.website ?? '', emailCc: props.party?.emailCc ?? '',
    taxId: props.party?.taxId ?? '', brn: props.party?.brn ?? '', identificationType: props.party?.identificationType ?? '',
    identificationNumber: props.party?.identificationNumber ?? '', customerType: props.party?.customerType ?? 'BUSINESS',
    description: props.party?.description ?? '', defaultPaymentTerm: props.party?.defaultPaymentTerm ?? '', salesperson: props.party?.salesperson ?? '',
    addressLine1: props.party?.addressLine1 ?? '', addressLine2: props.party?.addressLine2 ?? '', city: props.party?.city ?? '',
    state: props.party?.state ?? '', postalCode: props.party?.postalCode ?? '', country: props.party?.country ?? 'MY',
    deliveryAddressLine1: props.party?.deliveryAddressLine1 ?? '', deliveryAddressLine2: props.party?.deliveryAddressLine2 ?? '',
    deliveryCity: props.party?.deliveryCity ?? '', deliveryState: props.party?.deliveryState ?? '',
    deliveryPostalCode: props.party?.deliveryPostalCode ?? '', deliveryCountry: props.party?.deliveryCountry ?? 'MY',
    currency: props.party?.currency ?? 'MYR', creditLimit: props.party?.creditLimit ?? '0', externalReference: props.party?.externalReference ?? '',
    governmentExempt: props.party?.governmentExempt ?? false, requiresEinvoice: props.party?.requiresEinvoice ?? false,
    salesTaxExemptionCertNo: props.party?.salesTaxExemptionCertNo ?? '', sstRegistrationNo: props.party?.sstRegistrationNo ?? '',
    sstCommenceDate: props.party?.sstCommenceDate?.slice(0, 10) ?? '', sstCeaseDate: props.party?.sstCeaseDate?.slice(0, 10) ?? '',
    contacts: (props.contacts ?? []).map((contact) => ({ ...contact, phone: contact.phone ?? '', email: contact.email ?? '', jobTitle: contact.jobTitle ?? '' })),
    active: props.party?.active ?? true,
});
const sameDeliveryAddress = ref(!props.party || (props.party.deliveryAddressLine1 === props.party.addressLine1 && props.party.deliveryCity === props.party.city && props.party.deliveryState === props.party.state && props.party.deliveryPostalCode === props.party.postalCode && props.party.deliveryCountry === props.party.country));
function addContact() { form.contacts.push({ name: '', phone: '', email: '', jobTitle: '' }); }
function submit() {
    if (props.kind === 'customers' && sameDeliveryAddress.value) {
        form.deliveryAddressLine1 = form.addressLine1;
        form.deliveryAddressLine2 = form.addressLine2;
        form.deliveryCity = form.city;
        form.deliveryState = form.state;
        form.deliveryPostalCode = form.postalCode;
        form.deliveryCountry = form.country;
    }
    const url = props.party ? `/finance/parties/${props.kind}/${props.party.id}` : `/finance/parties/${props.kind}`;
    props.party ? form.put(url) : form.post(url);
}
</script>

<template>
    <AtlasLayout :busy="form.processing">
        <main class="mx-auto max-w-5xl">
            <Link :href="`/finance/parties/${kind}`" class="text-sm font-medium text-atlas-600">← {{ title }} list</Link>
            <h1 class="mt-2 text-2xl font-semibold text-slate-950">{{ props.party ? `Edit ${title}` : `New ${title}` }}</h1>
            <p class="mt-1 text-sm text-slate-600">Company-scoped contact, tax, and billing details.</p>
            <form class="mt-5 space-y-4" @submit.prevent="submit">
                <section class="rounded-xl border border-slate-200 bg-white p-5"><h2 class="font-semibold">Customer details</h2><div class="mt-4 grid gap-3 sm:grid-cols-2">
                    <label class="text-sm font-medium">Name *<input v-model="form.name" required maxlength="180" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                    <label class="text-sm font-medium">Code *<input v-model="form.code" required maxlength="50" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                    <template v-if="kind === 'customers'"><label class="text-sm font-medium">Customer type<select v-model="form.customerType" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2"><option value="BUSINESS">Business</option><option value="INDIVIDUAL">Individual</option></select></label><label class="text-sm font-medium">Default payment term<input v-model="form.defaultPaymentTerm" maxlength="100" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label></template>
                    <label class="text-sm font-medium">Default currency *<input v-model="form.currency" required maxlength="3" minlength="3" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                    <label v-if="kind === 'customers'" class="text-sm font-medium">Credit limit (MYR)<input v-model="form.creditLimit" type="number" min="0" step="0.01" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                    <label v-if="kind === 'customers'" class="text-sm font-medium">Salesperson<input v-model="form.salesperson" maxlength="100" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                    <label v-if="kind === 'customers'" class="text-sm font-medium">External reference<input v-model="form.externalReference" maxlength="100" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                    <label v-if="kind === 'customers'" class="text-sm font-medium sm:col-span-2">Description<textarea v-model="form.description" maxlength="2000" rows="2" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></textarea></label>
                    <label v-if="kind === 'suppliers'" class="text-sm font-medium">Email<input v-model="form.email" type="email" maxlength="180" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label><label v-if="kind === 'suppliers'" class="text-sm font-medium">Phone<input v-model="form.phone" maxlength="40" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                </div></section>

                <section class="rounded-xl border border-slate-200 bg-white p-5"><h2 class="font-semibold">Tax information</h2><div class="mt-4 grid gap-3 sm:grid-cols-2">
                    <label class="text-sm font-medium">Tax Identification Number (TIN)<input v-model="form.taxId" maxlength="50" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label><label class="text-sm font-medium">Business registration number<input v-model="form.brn" maxlength="50" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                    <template v-if="kind === 'customers'"><label class="text-sm font-medium">MyInvois ID type<select v-model="form.identificationType" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2"><option value="">Not specified</option><option value="BRN">Business registration number</option><option value="NRIC">MyKad / NRIC</option><option value="PASSPORT">Passport</option><option value="ARMY">Police / army ID</option></select></label><label class="text-sm font-medium">MyInvois ID number<input v-model="form.identificationNumber" maxlength="50" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label><label class="text-sm font-medium">SST registration number<input v-model="form.sstRegistrationNo" maxlength="50" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label><label class="text-sm font-medium">Sales tax exemption certificate<input v-model="form.salesTaxExemptionCertNo" maxlength="100" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label><label class="text-sm font-medium">SST commencement date<input v-model="form.sstCommenceDate" type="date" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label><label class="text-sm font-medium">SST cessation date<input v-model="form.sstCeaseDate" type="date" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label><label class="flex items-center gap-2 text-sm"><input v-model="form.governmentExempt" type="checkbox" class="size-4 rounded border-slate-300 text-atlas-600"> Government or exempt institution</label><label class="flex items-center gap-2 text-sm"><input v-model="form.requiresEinvoice" type="checkbox" class="size-4 rounded border-slate-300 text-atlas-600"> Require e-Invoice</label></template>
                </div></section>

                <section class="rounded-xl border border-slate-200 bg-white p-5"><h2 class="font-semibold">Contact details</h2><div class="mt-4 grid gap-3 sm:grid-cols-2">
                    <label class="text-sm font-medium">Contact email<input v-model="form.email" type="email" maxlength="180" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label><label class="text-sm font-medium">Phone number (1)<input v-model="form.phone" maxlength="40" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                    <template v-if="kind === 'customers'"><label class="text-sm font-medium">Phone number (2)<input v-model="form.phone2" maxlength="40" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label><label class="text-sm font-medium">Fax<input v-model="form.fax" maxlength="40" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label><label class="text-sm font-medium">Website<input v-model="form.website" type="url" maxlength="180" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label><label class="text-sm font-medium">Email CC<input v-model="form.emailCc" type="email" maxlength="180" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label></template>
                </div></section>

                <section class="rounded-xl border border-slate-200 bg-white p-5"><h2 class="font-semibold">Billing address</h2><div class="mt-4 grid gap-3 sm:grid-cols-2">
                    <label class="text-sm font-medium sm:col-span-2">Address line 1<input v-model="form.addressLine1" maxlength="180" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label><label class="text-sm font-medium sm:col-span-2">Address line 2<input v-model="form.addressLine2" maxlength="180" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label><label class="text-sm font-medium">City<input v-model="form.city" maxlength="100" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label><label class="text-sm font-medium">State<input v-model="form.state" maxlength="100" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label><label class="text-sm font-medium">Postcode<input v-model="form.postalCode" maxlength="20" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label><label class="text-sm font-medium">Country code *<input v-model="form.country" required maxlength="2" minlength="2" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                    <label v-if="kind === 'customers'" class="flex items-center gap-2 text-sm sm:col-span-2"><input v-model="sameDeliveryAddress" type="checkbox" class="size-4 rounded border-slate-300 text-atlas-600"> Delivery address same as billing</label>
                </div></section>

                <section v-if="kind === 'customers' && !sameDeliveryAddress" class="rounded-xl border border-slate-200 bg-white p-5"><h2 class="font-semibold">Delivery address</h2><div class="mt-4 grid gap-3 sm:grid-cols-2"><label class="text-sm font-medium sm:col-span-2">Address line 1<input v-model="form.deliveryAddressLine1" maxlength="180" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label><label class="text-sm font-medium sm:col-span-2">Address line 2<input v-model="form.deliveryAddressLine2" maxlength="180" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label><label class="text-sm font-medium">City<input v-model="form.deliveryCity" maxlength="100" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label><label class="text-sm font-medium">State<input v-model="form.deliveryState" maxlength="100" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label><label class="text-sm font-medium">Postcode<input v-model="form.deliveryPostalCode" maxlength="20" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label><label class="text-sm font-medium">Country code<input v-model="form.deliveryCountry" maxlength="2" minlength="2" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label></div></section>

                <section v-if="kind === 'customers'" class="rounded-xl border border-slate-200 bg-white p-5"><div class="flex items-center justify-between"><h2 class="font-semibold">Contact persons</h2><button type="button" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm" @click="addContact">Add contact</button></div><div v-for="(contact,index) in form.contacts" :key="index" class="mt-3 grid gap-2 rounded-lg border p-3 sm:grid-cols-4"><label class="text-xs font-medium">Name<input v-model="contact.name" maxlength="160" class="mt-1 block w-full rounded border-slate-300 px-2 py-2"></label><label class="text-xs font-medium">Phone<input v-model="contact.phone" maxlength="40" class="mt-1 block w-full rounded border-slate-300 px-2 py-2"></label><label class="text-xs font-medium">Email<input v-model="contact.email" type="email" maxlength="180" class="mt-1 block w-full rounded border-slate-300 px-2 py-2"></label><label class="text-xs font-medium">Job title<input v-model="contact.jobTitle" maxlength="100" class="mt-1 block w-full rounded border-slate-300 px-2 py-2"></label><button type="button" class="text-left text-xs text-rose-700 sm:col-span-4" @click="form.contacts.splice(index,1)">Remove contact</button></div><p v-if="!form.contacts.length" class="mt-3 text-sm text-slate-500">No additional contacts added.</p></section>

                <div v-for="(error,key) in form.errors" :key="key" class="text-sm text-rose-700">{{ error }}</div><div class="flex justify-end"><button :disabled="form.processing" class="rounded-xl bg-atlas-600 px-5 py-2.5 text-sm font-semibold text-white disabled:opacity-50">{{ form.processing ? 'Saving…' : `Save ${title.toLowerCase()}` }}</button></div>
            </form>
        </main>
    </AtlasLayout>
</template>
