<script setup lang="ts">
import { computed } from 'vue';
type Company = {
    name: string;
    registrationNumber?: string | null;
    tourismRegistrationNo?: string | null;
    sstRegistrationNo?: string | null;
    tin?: string | null;
    phone?: string | null;
    email?: string | null;
    website?: string | null;
    address: string[];
    logo: string | null;
};

type Invoice = {
    number: string;
    date: string;
    dueDate: string;
    currency: string;
    subtotal: string | number;
    taxTotal: string | number;
    total: string | number;
    paid: string | number;
    balance: string | number;
    status: string;
    notes?: string | null;
};

type InvoiceLine = {
    description: string;
    quantity: string | number;
    unitPrice: string | number;
    discount: string | number;
    taxAmount: string | number;
    total: string | number;
};

const props = defineProps<{
    company: Company;
    invoice: Invoice;
    customer: { name?: string | null; code?: string | null; email?: string | null; phone?: string | null } | null;
    lines: InvoiceLine[];
    booking: {
        reference: string;
        packageName: string | null;
        destination: string | null;
        departureDate: string | null;
        returnDate: string | null;
        travelers: number;
    };
    downloadUrl: string;
}>();

const visibleLines = computed(() => props.lines.filter((line) => Number(line.quantity) !== 0));
const money = (amount: string | number) => `${props.invoice.currency} ${Number(amount || 0).toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
const date = (value: string | null) => value ? new Date(`${value.slice(0, 10)}T00:00:00`).toLocaleDateString('en-MY', { day: 'numeric', month: 'long', year: 'numeric' }) : '—';
const statusClass = props.invoice.status.toUpperCase() === 'PAID'
    ? 'bg-emerald-50 text-emerald-800 ring-emerald-200'
    : 'bg-amber-50 text-amber-800 ring-amber-200';

function printInvoice() {
    window.print();
}
</script>

<template>
    <main class="min-h-screen bg-slate-100 px-3 py-6 text-slate-900 sm:px-6 sm:py-10 print:bg-white print:p-0">
        <article class="mx-auto max-w-4xl overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-xl print:max-w-none print:rounded-none print:border-0 print:shadow-none">
            <div class="h-2 bg-atlas-600 print:bg-atlas-600" />
            <div class="p-5 sm:p-10 print:p-8">
                <nav class="mb-6 flex flex-wrap items-center justify-between gap-3 print:hidden">
                    <p class="text-xs font-semibold uppercase tracking-[0.18em] text-atlas-700">Customer invoice</p>
                    <div class="flex flex-wrap gap-2">
                        <button type="button" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50" @click="printInvoice">Print</button>
                        <a :href="downloadUrl" class="rounded-lg bg-atlas-700 px-4 py-2 text-sm font-semibold text-white hover:bg-atlas-800">Download invoice PDF</a>
                    </div>
                </nav>

                <header class="flex flex-col justify-between gap-7 border-b border-slate-200 pb-7 sm:flex-row">
                    <div class="flex min-w-0 items-start gap-4">
                        <img v-if="company.logo" :src="company.logo" :alt="`${company.name} logo`" class="max-h-24 max-w-40 object-contain">
                        <div class="min-w-0">
                            <h1 class="text-lg font-bold text-slate-950">{{ company.name }}</h1>
                            <p v-if="company.registrationNumber" class="mt-1 text-xs text-slate-600">Company registration no. {{ company.registrationNumber }}</p>
                            <p v-if="company.tourismRegistrationNo" class="text-xs text-slate-600">Tourism registration no. {{ company.tourismRegistrationNo }}</p>
                            <p v-if="company.address.length" class="mt-2 max-w-md text-xs leading-5 text-slate-600">{{ company.address.join(', ') }}</p>
                            <div class="mt-1 flex flex-wrap gap-x-3 gap-y-1 text-xs text-slate-600">
                                <a v-if="company.phone" :href="`tel:${company.phone}`" class="hover:underline">{{ company.phone }}</a>
                                <a v-if="company.email" :href="`mailto:${company.email}`" class="hover:underline">{{ company.email }}</a>
                                <a v-if="company.website" :href="company.website" target="_blank" rel="noopener noreferrer" class="hover:underline">{{ company.website }}</a>
                            </div>
                            <p v-if="company.sstRegistrationNo || company.tin" class="mt-1 text-xs text-slate-500">
                                <span v-if="company.sstRegistrationNo">SST {{ company.sstRegistrationNo }}</span>
                                <span v-if="company.sstRegistrationNo && company.tin"> · </span>
                                <span v-if="company.tin">TIN {{ company.tin }}</span>
                            </p>
                        </div>
                    </div>
                    <div class="sm:min-w-56 sm:text-right">
                        <p class="text-xs font-semibold uppercase tracking-[0.2em] text-atlas-700">Invoice</p>
                        <h2 class="mt-2 break-all text-2xl font-bold text-slate-950">{{ invoice.number }}</h2>
                        <p class="mt-2 text-sm text-slate-600">Issued {{ date(invoice.date) }}</p>
                        <p class="text-sm text-slate-600">Due {{ date(invoice.dueDate) }}</p>
                        <span class="mt-2 inline-flex rounded-full px-3 py-1 text-xs font-semibold ring-1 ring-inset" :class="statusClass">{{ invoice.status.replaceAll('_', ' ') }}</span>
                    </div>
                </header>

                <section class="grid gap-6 border-b border-slate-200 py-7 sm:grid-cols-2">
                    <div>
                        <h3 class="text-xs font-semibold uppercase tracking-wider text-slate-500">Bill to</h3>
                        <p class="mt-2 text-lg font-semibold text-slate-900">{{ customer?.name || 'Customer' }}</p>
                        <p v-if="customer?.code" class="mt-1 text-sm text-slate-600">{{ customer.code }}</p>
                        <a v-if="customer?.email" :href="`mailto:${customer.email}`" class="block text-sm text-slate-600 hover:underline">{{ customer.email }}</a>
                        <a v-if="customer?.phone" :href="`tel:${customer.phone}`" class="block text-sm text-slate-600 hover:underline">{{ customer.phone }}</a>
                    </div>
                    <div class="sm:text-right">
                        <h3 class="text-xs font-semibold uppercase tracking-wider text-slate-500">Booking &amp; package</h3>
                        <p class="mt-2 text-lg font-semibold text-slate-900">{{ booking.packageName || 'Travel package' }}</p>
                        <p class="text-sm text-slate-600">{{ booking.destination || 'Destination to be confirmed' }}</p>
                        <p class="mt-2 text-sm text-slate-600">Booking reference <strong class="text-slate-800">{{ booking.reference }}</strong></p>
                    </div>
                </section>

                <section class="grid gap-4 py-6 sm:grid-cols-3">
                    <div class="rounded-xl bg-slate-50 p-4"><p class="text-xs font-medium uppercase tracking-wide text-slate-500">Departure</p><p class="mt-1 font-semibold">{{ date(booking.departureDate) }}</p></div>
                    <div class="rounded-xl bg-slate-50 p-4"><p class="text-xs font-medium uppercase tracking-wide text-slate-500">Return</p><p class="mt-1 font-semibold">{{ date(booking.returnDate) }}</p></div>
                    <div class="rounded-xl bg-slate-50 p-4"><p class="text-xs font-medium uppercase tracking-wide text-slate-500">Travellers</p><p class="mt-1 font-semibold">{{ booking.travelers }} {{ booking.travelers === 1 ? 'traveller' : 'travellers' }}</p></div>
                </section>

                <section class="overflow-x-auto rounded-xl border border-slate-200">
                    <table class="w-full min-w-[680px] text-left text-sm">
                        <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500"><tr><th class="px-4 py-3">Description</th><th class="px-4 py-3 text-right">Qty</th><th class="px-4 py-3 text-right">Unit price</th><th class="px-4 py-3 text-right">Discount</th><th class="px-4 py-3 text-right">Tax</th><th class="px-4 py-3 text-right">Amount</th></tr></thead>
                        <tbody class="divide-y divide-slate-100">
                            <tr v-for="(line, index) in visibleLines" :key="`${line.description}-${index}`">
                                <td class="px-4 py-4 font-medium text-slate-800">{{ line.description }}</td>
                                <td class="whitespace-nowrap px-4 py-4 text-right">{{ Number(line.quantity).toLocaleString('en-MY') }}</td>
                                <td class="whitespace-nowrap px-4 py-4 text-right">{{ money(line.unitPrice) }}</td>
                                <td class="whitespace-nowrap px-4 py-4 text-right">{{ money(line.discount) }}</td>
                                <td class="whitespace-nowrap px-4 py-4 text-right">{{ money(line.taxAmount) }}</td>
                                <td class="whitespace-nowrap px-4 py-4 text-right font-semibold">{{ money(line.total) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </section>

                <section class="ml-auto mt-5 max-w-sm rounded-xl bg-atlas-50 p-5">
                    <div class="space-y-2 text-sm text-slate-600">
                        <div class="flex justify-between gap-5"><span>Subtotal</span><span>{{ money(invoice.subtotal) }}</span></div>
                        <div class="flex justify-between gap-5"><span>Tax</span><span>{{ money(invoice.taxTotal) }}</span></div>
                        <div class="flex justify-between gap-5 border-t border-atlas-200 pt-3 font-semibold text-slate-800"><span>Invoice total</span><span>{{ money(invoice.total) }}</span></div>
                        <div class="flex justify-between gap-5"><span>Paid</span><span>{{ money(invoice.paid) }}</span></div>
                    </div>
                    <div class="mt-3 flex items-center justify-between gap-5 border-t-2 border-atlas-300 pt-3"><span class="font-semibold text-slate-800">Balance due</span><strong class="text-2xl font-bold text-atlas-800">{{ money(invoice.balance) }}</strong></div>
                </section>

                <section v-if="invoice.notes" class="mt-7 rounded-xl border border-slate-200 p-5">
                    <h3 class="text-sm font-semibold text-slate-800">Notes</h3>
                    <p class="mt-2 whitespace-pre-line text-sm leading-6 text-slate-600">{{ invoice.notes }}</p>
                </section>

                <footer class="mt-8 border-t border-slate-200 pt-5 text-center text-xs leading-5 text-slate-500">
                    <p class="font-semibold text-slate-700">{{ company.name }} · {{ invoice.number }}</p>
                    <p>Thank you for travelling with us.</p>
                    <a class="mt-3 inline-flex rounded-lg bg-atlas-700 px-5 py-2.5 text-sm font-semibold text-white hover:bg-atlas-800 print:hidden" :href="downloadUrl">Download invoice PDF</a>
                </footer>
            </div>
        </article>
    </main>
</template>

<style>
@media print {
    @page { size: A4; margin: 14mm; }
    body { background: white !important; }
}
</style>
