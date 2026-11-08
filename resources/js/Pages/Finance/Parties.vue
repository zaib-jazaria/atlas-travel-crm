<script setup lang="ts">
import ActionIcon from '../../Components/ActionIcon.vue';
import FormPopup from '../../Components/FormPopup.vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';
import { confirmAction } from '../../confirmAction';
import { computed, reactive, ref, watch } from 'vue';

type Party = { id: string; code: string; name: string; email: string | null; phone: string | null; taxId: string | null; currency: string; outstanding: string; active: boolean; city?: string | null; state?: string | null; country?: string | null; identificationType?: string | null };
type Filters = { search: string; status: string; customerType: string; taxRegistered: boolean };
type CustomerContact = { name: string; phone: string; email: string; jobTitle: string };
type CustomerForm = {
    code: string; name: string; email: string; phone: string; phone2: string; fax: string; website: string; emailCc: string;
    taxId: string; brn: string; identificationType: string; identificationNumber: string; customerType: string; description: string;
    defaultPaymentTerm: string; salesperson: string; addressLine1: string; addressLine2: string; city: string; state: string;
    postalCode: string; country: string; deliveryAddressLine1: string; deliveryAddressLine2: string; deliveryCity: string;
    deliveryState: string; deliveryPostalCode: string; deliveryCountry: string; currency: string; creditLimit: string;
    externalReference: string; governmentExempt: boolean; requiresEinvoice: boolean; salesTaxExemptionCertNo: string;
    sstRegistrationNo: string; sstCommenceDate: string; sstCeaseDate: string; active: boolean; contacts: CustomerContact[];
};
type SupplierForm = {
    code: string; name: string; email: string; phone: string; taxId: string; brn: string;
    addressLine1: string; addressLine2: string; city: string; state: string; postalCode: string;
    country: string; currency: string; active: boolean;
};
const props = defineProps<{ kind: 'customers' | 'suppliers'; title: string; rows: { data: Party[]; prev_page_url: string | null; next_page_url: string | null; total: number }; filters: Filters }>();
const filters = reactive<Filters>({ ...props.filters });
watch(() => props.filters, (value) => { Object.assign(filters, value); });
const customerForm = useForm<CustomerForm>({
    code: '', name: '', email: '', phone: '', phone2: '', fax: '', website: '', emailCc: '', taxId: '', brn: '',
    identificationType: '', identificationNumber: '', customerType: 'BUSINESS', description: '', defaultPaymentTerm: '',
    salesperson: '', addressLine1: '', addressLine2: '', city: '', state: '', postalCode: '', country: 'MY',
    deliveryAddressLine1: '', deliveryAddressLine2: '', deliveryCity: '', deliveryState: '', deliveryPostalCode: '',
    deliveryCountry: 'MY', currency: 'MYR', creditLimit: '0.00', externalReference: '', governmentExempt: false,
    requiresEinvoice: false, salesTaxExemptionCertNo: '', sstRegistrationNo: '', sstCommenceDate: '', sstCeaseDate: '',
    active: true, contacts: [],
});
const supplierForm = useForm<SupplierForm>({
    code: '', name: '', email: '', phone: '', taxId: '', brn: '', addressLine1: '', addressLine2: '',
    city: '', state: '', postalCode: '', country: 'MY', currency: 'MYR', active: true,
});
const sameDeliveryAddress = ref(true);
const pageTitle = computed(() => props.kind === 'customers' ? 'Manage Customer' : 'Manage Supplier');

function retrieve(): void {
    router.get(`/finance/parties/${props.kind}`, filters, { preserveState: true, replace: true });
}

async function archive(id: string): Promise<void> {
    if (await confirmAction(`Archive this ${props.kind === 'customers' ? 'customer' : 'supplier'}?`)) {
        router.delete(`/finance/parties/${props.kind}/${id}`);
    }
}

function createCustomer(): void {
    if (sameDeliveryAddress.value) {
        customerForm.deliveryAddressLine1 = customerForm.addressLine1;
        customerForm.deliveryAddressLine2 = customerForm.addressLine2;
        customerForm.deliveryCity = customerForm.city;
        customerForm.deliveryState = customerForm.state;
        customerForm.deliveryPostalCode = customerForm.postalCode;
        customerForm.deliveryCountry = customerForm.country;
    }
    customerForm.post('/finance/parties/customers', {
        onSuccess: () => { customerForm.reset(); sameDeliveryAddress.value = true; },
    });
}

function createSupplier(): void {
    supplierForm.post('/finance/parties/suppliers', { onSuccess: () => supplierForm.reset() });
}

function addContact(): void {
    customerForm.contacts.push({ name: '', phone: '', email: '', jobTitle: '' });
}

function money(amount: string): string {
    return `RM ${Number(amount || 0).toLocaleString('en-MY', { minimumFractionDigits: 2 })}`;
}
</script>

<template>
    <AtlasLayout>
        <main class="w-full space-y-5">
            <header class="flex flex-wrap items-end justify-between gap-4">
                <div>
                    <Link href="/modules/finance" class="text-sm font-medium text-atlas-600">← Finance</Link>
                    <h1 class="mt-2 text-3xl font-semibold text-slate-950">{{ pageTitle }}</h1>
                    <p class="mt-1 text-sm text-slate-500">{{ rows.total.toLocaleString() }} records in this company</p>
                </div>
                <FormPopup v-if="kind === 'customers'" title="New Customer" :busy="customerForm.processing">
                    <form class="space-y-5" @submit.prevent="createCustomer">
                        <section class="rounded-xl border border-slate-200 p-4">
                            <h2 class="text-sm font-semibold text-slate-900">Customer details</h2>
                            <div class="mt-3 grid gap-3 sm:grid-cols-2">
                                <label class="text-sm font-medium">Name <span class="text-rose-600">*</span><input v-model="customerForm.name" required maxlength="180" autocomplete="organization" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">Code <span class="text-rose-600">*</span><input v-model="customerForm.code" required maxlength="50" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">Customer type<select v-model="customerForm.customerType" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2"><option value="BUSINESS">Business</option><option value="INDIVIDUAL">Individual</option></select></label>
                                <label class="text-sm font-medium">Default currency <span class="text-rose-600">*</span><input v-model="customerForm.currency" required minlength="3" maxlength="3" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">Default payment term<input v-model="customerForm.defaultPaymentTerm" maxlength="100" placeholder="e.g. 30 days" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">Credit limit (MYR)<input v-model="customerForm.creditLimit" type="number" min="0" step="0.01" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">Salesperson<input v-model="customerForm.salesperson" maxlength="100" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium sm:col-span-2">External reference<input v-model="customerForm.externalReference" maxlength="100" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium sm:col-span-2">Description<textarea v-model="customerForm.description" maxlength="2000" rows="2" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></textarea></label>
                            </div>
                        </section>

                        <section class="rounded-xl border border-slate-200 p-4">
                            <h2 class="text-sm font-semibold text-slate-900">Tax information</h2>
                            <div class="mt-3 grid gap-3 sm:grid-cols-2">
                                <label class="text-sm font-medium">Tax Identification Number (TIN)<input v-model="customerForm.taxId" maxlength="50" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">Business registration number (BRN)<input v-model="customerForm.brn" maxlength="50" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">SST registration number<input v-model="customerForm.sstRegistrationNo" maxlength="50" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">Sales tax exemption certificate<input v-model="customerForm.salesTaxExemptionCertNo" maxlength="100" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">SST commencement date<input v-model="customerForm.sstCommenceDate" type="date" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">SST cessation date<input v-model="customerForm.sstCeaseDate" type="date" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">ID type<select v-model="customerForm.identificationType" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2"><option value="">Not specified</option><option value="BRN">Business registration number</option><option value="NRIC">MyKad / NRIC</option><option value="PASSPORT">Passport</option><option value="ARMY">Police / army ID</option></select></label>
                                <label class="text-sm font-medium">ID number<input v-model="customerForm.identificationNumber" maxlength="50" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="inline-flex items-center gap-2 text-sm sm:col-span-2"><input v-model="customerForm.governmentExempt" type="checkbox" class="size-4 rounded border-slate-300 text-atlas-600"> Government or exempt institution</label>
                                <label class="inline-flex items-center gap-2 text-sm sm:col-span-2"><input v-model="customerForm.requiresEinvoice" type="checkbox" class="size-4 rounded border-slate-300 text-atlas-600"> Require e-Invoice</label>
                            </div>
                            <p class="mt-2 text-xs text-slate-500">Customer tax details support Malaysia e-Invoice identification.</p>
                        </section>

                        <section class="rounded-xl border border-slate-200 p-4">
                            <h2 class="text-sm font-semibold text-slate-900">Contact and billing address</h2>
                            <div class="mt-3 grid gap-3 sm:grid-cols-2">
                                <label class="text-sm font-medium">Email<input v-model="customerForm.email" type="email" maxlength="180" autocomplete="email" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">Phone number (1)<input v-model="customerForm.phone" maxlength="40" autocomplete="tel" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">Phone number (2)<input v-model="customerForm.phone2" maxlength="40" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">Fax<input v-model="customerForm.fax" maxlength="40" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">Website<input v-model="customerForm.website" type="url" maxlength="180" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">Email CC<input v-model="customerForm.emailCc" type="email" maxlength="180" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium sm:col-span-2">Address line 1<input v-model="customerForm.addressLine1" maxlength="180" autocomplete="address-line1" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium sm:col-span-2">Address line 2<input v-model="customerForm.addressLine2" maxlength="180" autocomplete="address-line2" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">City<input v-model="customerForm.city" maxlength="100" autocomplete="address-level2" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">State<input v-model="customerForm.state" maxlength="100" autocomplete="address-level1" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">Postcode<input v-model="customerForm.postalCode" maxlength="20" autocomplete="postal-code" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">Country code<input v-model="customerForm.country" required minlength="2" maxlength="2" autocomplete="country" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="inline-flex items-center gap-2 text-sm font-medium sm:col-span-2"><input v-model="sameDeliveryAddress" type="checkbox" class="size-4 rounded border-slate-300 text-atlas-600"> Delivery address same as billing</label>
                            </div>
                        </section>

                        <section v-if="!sameDeliveryAddress" class="rounded-xl border border-slate-200 p-4">
                            <h2 class="text-sm font-semibold text-slate-900">Delivery address</h2>
                            <div class="mt-3 grid gap-3 sm:grid-cols-2">
                                <label class="text-sm font-medium sm:col-span-2">Address line 1<input v-model="customerForm.deliveryAddressLine1" maxlength="180" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium sm:col-span-2">Address line 2<input v-model="customerForm.deliveryAddressLine2" maxlength="180" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">City<input v-model="customerForm.deliveryCity" maxlength="100" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">State<input v-model="customerForm.deliveryState" maxlength="100" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">Postcode<input v-model="customerForm.deliveryPostalCode" maxlength="20" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">Country code<input v-model="customerForm.deliveryCountry" minlength="2" maxlength="2" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                            </div>
                        </section>

                        <section class="rounded-xl border border-slate-200 p-4">
                            <div class="flex items-center justify-between gap-3"><h2 class="text-sm font-semibold text-slate-900">Contact persons</h2><button type="button" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-medium hover:bg-slate-50" @click="addContact">Add contact</button></div>
                            <div v-for="(contact, index) in customerForm.contacts" :key="index" class="mt-3 grid gap-2 rounded-lg border border-slate-200 p-3 sm:grid-cols-4">
                                <label class="text-xs font-medium">Name<input v-model="contact.name" maxlength="160" class="mt-1 block w-full rounded border-slate-300 px-2 py-2"></label>
                                <label class="text-xs font-medium">Phone<input v-model="contact.phone" maxlength="40" class="mt-1 block w-full rounded border-slate-300 px-2 py-2"></label>
                                <label class="text-xs font-medium">Email<input v-model="contact.email" type="email" maxlength="180" class="mt-1 block w-full rounded border-slate-300 px-2 py-2"></label>
                                <label class="text-xs font-medium">Job title<input v-model="contact.jobTitle" maxlength="100" class="mt-1 block w-full rounded border-slate-300 px-2 py-2"></label>
                                <button type="button" class="text-left text-xs font-medium text-rose-700 sm:col-span-4" @click="customerForm.contacts.splice(index, 1)">Remove contact</button>
                            </div>
                            <p v-if="!customerForm.contacts.length" class="mt-3 text-sm text-slate-500">No additional contacts added.</p>
                        </section>

                        <section class="rounded-xl border border-slate-200 p-4">
                            <h2 class="text-sm font-semibold text-slate-900">Account status</h2>
                            <label class="mt-3 inline-flex items-center gap-2 text-sm font-medium"><input v-model="customerForm.active" type="checkbox" class="size-4 rounded border-slate-300 text-atlas-600"> Active customer</label>
                        </section>

                        <p v-for="(error, key) in customerForm.errors" :key="key" class="text-sm text-rose-700">{{ error }}</p>
                        <div class="flex justify-end gap-2"><button type="button" class="rounded-lg border border-slate-300 px-4 py-2 text-sm" @click="customerForm.reset()">Clear</button><button :disabled="customerForm.processing" class="rounded-lg bg-atlas-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{{ customerForm.processing ? 'Saving…' : 'Save customer' }}</button></div>
                    </form>
                </FormPopup>
                <FormPopup v-else title="New Supplier" :busy="supplierForm.processing">
                    <form class="space-y-5" @submit.prevent="createSupplier">
                        <section class="rounded-xl border border-slate-200 p-4">
                            <h2 class="text-sm font-semibold text-slate-900">Supplier details</h2>
                            <div class="mt-3 grid gap-3 sm:grid-cols-2">
                                <label class="text-sm font-medium">Name <span class="text-rose-600">*</span><input v-model="supplierForm.name" required maxlength="180" autocomplete="organization" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">Code <span class="text-rose-600">*</span><input v-model="supplierForm.code" required maxlength="50" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">Default currency <span class="text-rose-600">*</span><input v-model="supplierForm.currency" required minlength="3" maxlength="3" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">Email<input v-model="supplierForm.email" type="email" maxlength="180" autocomplete="email" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">Phone number<input v-model="supplierForm.phone" maxlength="40" autocomplete="tel" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                            </div>
                        </section>
                        <section class="rounded-xl border border-slate-200 p-4">
                            <h2 class="text-sm font-semibold text-slate-900">Tax information</h2>
                            <div class="mt-3 grid gap-3 sm:grid-cols-2">
                                <label class="text-sm font-medium">Tax Identification Number (TIN)<input v-model="supplierForm.taxId" maxlength="50" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">Business registration number (BRN)<input v-model="supplierForm.brn" maxlength="50" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                            </div>
                        </section>
                        <section class="rounded-xl border border-slate-200 p-4">
                            <h2 class="text-sm font-semibold text-slate-900">Address</h2>
                            <div class="mt-3 grid gap-3 sm:grid-cols-2">
                                <label class="text-sm font-medium sm:col-span-2">Address line 1<input v-model="supplierForm.addressLine1" maxlength="180" autocomplete="address-line1" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium sm:col-span-2">Address line 2<input v-model="supplierForm.addressLine2" maxlength="180" autocomplete="address-line2" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">City<input v-model="supplierForm.city" maxlength="100" autocomplete="address-level2" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">State<input v-model="supplierForm.state" maxlength="100" autocomplete="address-level1" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">Postcode<input v-model="supplierForm.postalCode" maxlength="20" autocomplete="postal-code" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                                <label class="text-sm font-medium">Country code<input v-model="supplierForm.country" required minlength="2" maxlength="2" autocomplete="country" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                            </div>
                        </section>
                        <section class="rounded-xl border border-slate-200 p-4">
                            <h2 class="text-sm font-semibold text-slate-900">Account status</h2>
                            <label class="mt-3 inline-flex items-center gap-2 text-sm font-medium"><input v-model="supplierForm.active" type="checkbox" class="size-4 rounded border-slate-300 text-atlas-600"> Active supplier</label>
                        </section>
                        <p v-for="(error, key) in supplierForm.errors" :key="key" class="text-sm text-rose-700">{{ error }}</p>
                        <div class="flex justify-end gap-2"><button type="button" class="rounded-lg border border-slate-300 px-4 py-2 text-sm" @click="supplierForm.reset()">Clear</button><button :disabled="supplierForm.processing" class="rounded-lg bg-atlas-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{{ supplierForm.processing ? 'Saving…' : 'Save supplier' }}</button></div>
                    </form>
                </FormPopup>
            </header>

            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <form class="grid gap-3 md:grid-cols-12" @submit.prevent="retrieve">
                    <label v-if="kind === 'customers'" class="text-xs font-medium text-slate-700 md:col-span-3">Customer type<select v-model="filters.customerType" class="mt-1 block w-full rounded-md border border-slate-300 bg-white px-2.5 py-2 text-sm"><option value="all">All types</option><option value="business">Business</option><option value="individual">Individual</option></select></label>
                    <label class="text-xs font-medium text-slate-700" :class="kind === 'customers' ? 'md:col-span-2' : 'md:col-span-3'">Status<select v-model="filters.status" class="mt-1 block w-full rounded-md border border-slate-300 bg-white px-2.5 py-2 text-sm"><option value="active">Active</option><option value="all">All statuses</option><option value="archived">Archived</option></select></label>
                    <label class="text-xs font-medium text-slate-700" :class="kind === 'customers' ? 'md:col-span-5' : 'md:col-span-7'">Search<input v-model="filters.search" placeholder="Search code, name, phone, email, city…" class="mt-1 block w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm"></label>
                    <button class="self-end rounded-md bg-atlas-600 px-5 py-2 text-sm font-semibold text-white hover:bg-atlas-700 md:col-span-2">Search</button>
                    <button v-if="filters.search || props.filters.search" type="button" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="filters.search = ''; retrieve()">Clear</button>
                    <label class="inline-flex items-center gap-2 text-xs text-slate-700 md:col-span-12"><input v-model="filters.taxRegistered" type="checkbox" class="size-4 rounded border-slate-300 text-atlas-600" @change="retrieve">Tax registered only</label>
                </form>
            </section>

            <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <div class="overflow-x-auto">
                    <table class="min-w-full text-left text-sm">
                        <thead class="bg-slate-50 text-xs font-semibold text-slate-700"><tr><th class="px-5 py-3">Code</th><th class="px-5 py-3">Name</th><th class="px-5 py-3">Phone</th><th class="px-5 py-3">Email</th><th class="px-5 py-3">City</th><th class="px-5 py-3">State</th><th class="px-5 py-3">Country / Currency</th><th class="px-5 py-3">Outstanding</th><th class="px-5 py-3">Status</th><th class="px-5 py-3">Actions</th></tr></thead>
                        <tbody class="divide-y divide-slate-100">
                            <tr v-for="party in rows.data" :key="party.id" class="even:bg-slate-50/50 hover:bg-atlas-50/50">
                                <td class="whitespace-nowrap px-5 py-4"><Link :href="`/finance/parties/${kind}/${party.id}/edit`" class="font-medium text-sky-700 underline-offset-2 hover:underline">{{ party.code }}</Link></td>
                                <td class="min-w-56 px-5 py-4 font-medium text-slate-800">{{ party.name }}<span v-if="party.taxId" class="block text-xs font-normal text-slate-500">TIN {{ party.taxId }}</span></td>
                                <td class="whitespace-nowrap px-5 py-4">{{ party.phone || '—' }}</td><td class="px-5 py-4">{{ party.email || '—' }}</td>
                                <td class="px-5 py-4">{{ party.city || '—' }}</td><td class="px-5 py-4">{{ party.state || '—' }}</td>
                                <td class="whitespace-nowrap px-5 py-4">{{ party.country || '—' }} · {{ party.currency }}</td><td class="whitespace-nowrap px-5 py-4 text-right tabular-nums">{{ money(party.outstanding) }}</td>
                                <td class="px-5 py-4"><span :class="party.active ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'" class="rounded-full px-2.5 py-1 text-xs font-medium">{{ party.active ? 'Active' : 'Archived' }}</span></td>
                                <td class="whitespace-nowrap px-5 py-4"><Link :href="`/finance/parties/${kind}/${party.id}/edit`" class="inline-flex cursor-pointer size-8 items-center justify-center rounded-lg text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" :aria-label="`Edit ${kind === 'customers' ? 'customer' : 'supplier'}`" title="Edit"><ActionIcon name="edit" /></Link><button v-if="party.active" type="button" class="inline-flex cursor-pointer size-8 items-center justify-center rounded-lg text-rose-600 hover:bg-rose-50" aria-label="Archive" title="Archive" @click="archive(party.id)"><ActionIcon name="archive" /></button></td>
                            </tr>
                            <tr v-if="!rows.data.length"><td colspan="10" class="px-5 py-12 text-center text-slate-500">No {{ kind === 'customers' ? 'customers' : 'suppliers' }} match these filters.</td></tr>
                        </tbody>
                    </table>
                </div>
                <footer class="flex items-center justify-between border-t border-slate-200 px-4 py-3 text-sm text-slate-600"><Link v-if="rows.prev_page_url" :href="rows.prev_page_url" class="font-medium text-atlas-700">← Previous</Link><span v-else></span><span>{{ rows.total.toLocaleString() }} records</span><Link v-if="rows.next_page_url" :href="rows.next_page_url" class="font-medium text-atlas-700">Next →</Link><span v-else></span></footer>
            </section>
        </main>
    </AtlasLayout>
</template>
