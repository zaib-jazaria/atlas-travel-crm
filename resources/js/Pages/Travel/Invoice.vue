<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';

interface Invoice { id: string; number: string; date: string; dueDate: string; currency: string; subtotal: string; taxTotal: string; total: string; paid: string; balance: string; status: string; notes: string | null }
const props = defineProps<{
    invoice: Invoice;
    customer: { name: string; code: string; email: string | null; phone: string | null } | null;
    lines: { description: string; quantity: string; unitPrice: string; discount: string; taxAmount: string; total: string }[];
    bookingInfo: { id: string; reference: string; travelers: number; packageCode: string | null; packageName: string | null; destination: string | null; departureDate: string | null; returnDate: string | null };
    companyName: string;
    logo: string | null;
    profile: { registrationNumber?: string; phonePrimary?: string; email?: string; legalAddress1?: string; legalAddress2?: string; legalCity?: string; legalPostCode?: string; legalState?: string; legalCountry?: string } | null;
}>();
const money = (value: string) => `${props.invoice.currency} ${Number(value).toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
const date = (value: string | null) => value ? new Date(`${value.slice(0, 10)}T00:00:00`).toLocaleDateString('en-MY', { day: 'numeric', month: 'short', year: 'numeric' }) : '—';
</script>

<template>
    <AtlasLayout>
        <div class="mx-auto max-w-5xl">
            <header class="mb-6 flex flex-wrap items-center justify-between gap-4">
                <Link href="/travel/invoices" class="text-sm font-semibold text-atlas-700">← Travel invoices</Link>
                <div class="flex flex-wrap gap-3"><Link :href="`/travel/bookings/${bookingInfo.id}/edit`" class="rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700">View booking</Link><a :href="`/travel/invoices/${invoice.id}/pdf`" class="rounded-xl bg-atlas-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-atlas-700">Download PDF</a></div>
            </header>
            <article class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <div class="h-2 bg-atlas-600" />
                <div class="p-6 sm:p-10">
                    <header class="flex flex-wrap justify-between gap-6 border-b border-slate-200 pb-7">
                        <div class="max-w-sm"><img v-if="logo" :src="logo" :alt="companyName" class="mb-4 max-h-16 max-w-40 object-contain"><h2 class="text-xl font-semibold text-slate-950">{{ companyName }}</h2><p v-if="profile?.registrationNumber" class="mt-1 text-xs text-slate-500">Registration: {{ profile.registrationNumber }}</p><p class="mt-2 text-sm leading-6 text-slate-500">{{ [profile?.legalAddress1, profile?.legalAddress2, profile?.legalCity, profile?.legalPostCode, profile?.legalState, profile?.legalCountry].filter(Boolean).join(', ') }}</p><p class="text-sm text-slate-500">{{ [profile?.email, profile?.phonePrimary].filter(Boolean).join(' · ') }}</p></div>
                        <div class="sm:text-right"><h1 class="text-3xl font-bold tracking-wide text-atlas-700">INVOICE</h1><p class="mt-2 text-lg font-semibold text-slate-900">{{ invoice.number }}</p><span class="mt-3 inline-block rounded-full px-3 py-1 text-xs font-semibold" :class="invoice.status === 'VOID' ? 'bg-rose-50 text-rose-700' : 'bg-emerald-50 text-emerald-700'">{{ invoice.status }}</span></div>
                    </header>
                    <div class="grid gap-6 py-7 sm:grid-cols-2"><section><h2 class="text-xs font-semibold uppercase tracking-wider text-slate-500">Bill to</h2><p class="mt-3 text-lg font-semibold">{{ customer?.name ?? 'Customer' }}</p><p class="mt-1 text-sm text-slate-500">{{ customer?.email }}</p><p class="text-sm text-slate-500">{{ customer?.phone }}</p></section><dl class="grid grid-cols-2 gap-3 text-sm"><dt class="text-slate-500">Invoice date</dt><dd class="text-right font-medium">{{ date(invoice.date) }}</dd><dt class="text-slate-500">Due date</dt><dd class="text-right font-medium">{{ date(invoice.dueDate) }}</dd><dt class="text-slate-500">Currency</dt><dd class="text-right font-medium">{{ invoice.currency }}</dd></dl></div>
                    <section class="mb-7 rounded-xl border border-atlas-100 bg-atlas-50/60 p-5"><h2 class="text-xs font-semibold uppercase tracking-wider text-atlas-700">Booking details</h2><dl class="mt-4 grid gap-4 text-sm sm:grid-cols-3"><div><dt class="text-slate-500">Booking reference</dt><dd class="mt-1 font-semibold">{{ bookingInfo.reference }}</dd></div><div><dt class="text-slate-500">Package</dt><dd class="mt-1 font-semibold">{{ bookingInfo.packageCode }} · {{ bookingInfo.packageName }}</dd></div><div><dt class="text-slate-500">Destination</dt><dd class="mt-1 font-semibold">{{ bookingInfo.destination ?? '—' }}</dd></div><div><dt class="text-slate-500">Departure</dt><dd class="mt-1 font-semibold">{{ date(bookingInfo.departureDate) }}</dd></div><div><dt class="text-slate-500">Return</dt><dd class="mt-1 font-semibold">{{ date(bookingInfo.returnDate) }}</dd></div><div><dt class="text-slate-500">Travellers</dt><dd class="mt-1 font-semibold">{{ bookingInfo.travelers }}</dd></div></dl></section>
                    <div class="overflow-x-auto"><table class="min-w-full text-left text-sm"><thead class="bg-slate-50 text-slate-500"><tr><th class="px-3 py-3">Description</th><th class="px-3 py-3 text-right">Qty</th><th class="px-3 py-3 text-right">Unit price</th><th class="px-3 py-3 text-right">Discount</th><th class="px-3 py-3 text-right">Tax</th><th class="px-3 py-3 text-right">Total</th></tr></thead><tbody class="divide-y divide-slate-100"><tr v-for="(line, index) in lines" :key="index"><td class="min-w-56 px-3 py-4 text-slate-700">{{ line.description }}</td><td class="px-3 py-4 text-right">{{ Number(line.quantity) }}</td><td class="whitespace-nowrap px-3 py-4 text-right">{{ money(line.unitPrice) }}</td><td class="whitespace-nowrap px-3 py-4 text-right">{{ money(line.discount) }}</td><td class="whitespace-nowrap px-3 py-4 text-right">{{ money(line.taxAmount) }}</td><td class="whitespace-nowrap px-3 py-4 text-right font-semibold">{{ money(line.total) }}</td></tr></tbody></table></div>
                    <dl class="ml-auto mt-6 max-w-sm space-y-3 text-sm"><div class="flex justify-between"><dt class="text-slate-500">Subtotal</dt><dd>{{ money(invoice.subtotal) }}</dd></div><div class="flex justify-between"><dt class="text-slate-500">Tax</dt><dd>{{ money(invoice.taxTotal) }}</dd></div><div class="flex justify-between border-t border-slate-200 pt-3 font-semibold"><dt>Total</dt><dd>{{ money(invoice.total) }}</dd></div><div class="flex justify-between"><dt class="text-slate-500">Paid</dt><dd>{{ money(invoice.paid) }}</dd></div><div class="flex justify-between rounded-xl bg-atlas-50 p-4 text-base font-bold text-atlas-800"><dt>Balance due</dt><dd>{{ money(invoice.balance) }}</dd></div></dl>
                    <p v-if="invoice.notes" class="mt-8 whitespace-pre-line border-t border-slate-200 pt-5 text-xs leading-6 text-slate-500">{{ invoice.notes }}</p>
                </div>
            </article>
        </div>
    </AtlasLayout>
</template>
