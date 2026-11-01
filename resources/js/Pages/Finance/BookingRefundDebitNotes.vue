<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';
import { displayDayMonthYear } from '../../dateFormat';

type Note = {
    id: string; number: string; date: string; amount: string; currency: string; status: string;
    reason: string | null; bookingId: string; bookingReference: string; invoiceId: string;
    invoiceNumber: string; customerId: string; customerName: string;
};
type SupplierNote = { id: string; number: string; date: string; total: string; currency: string; status: string; reason: string | null; supplierName: string; billNumber: string | null };
defineProps<{ notes: { data: Note[]; total: number; prev_page_url: string | null; next_page_url: string | null }; supplierNotes: SupplierNote[] }>();
const money = (amount: string, currency: string): string => `${currency} ${Number(amount).toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
</script>

<template>
    <AtlasLayout>
        <main class="w-full space-y-6">
            <header>
                <Link href="/modules/finance" class="text-sm font-medium text-atlas-600 hover:text-atlas-700">← Finance</Link>
                <h1 class="mt-2 text-3xl font-semibold text-slate-950">Debit Notes</h1>
                <p class="mt-1 text-sm text-slate-600">Booking refunds and supplier debit notes</p>
            </header>
            <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <h2 class="border-b border-slate-200 px-5 py-4 text-lg font-semibold text-slate-900">Booking refund debit notes <span class="text-sm font-normal text-slate-500">({{ notes.total }})</span></h2>
                <div class="overflow-x-auto">
                    <table class="min-w-full text-left text-sm">
                        <thead class="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-600">
                            <tr><th class="px-5 py-3">Debit note</th><th class="px-5 py-3">Date</th><th class="px-5 py-3">Customer</th><th class="px-5 py-3">Booking</th><th class="px-5 py-3">Invoice</th><th class="px-5 py-3">Amount</th><th class="px-5 py-3">Reason</th><th class="px-5 py-3">Status</th></tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <tr v-for="note in notes.data" :key="note.id" class="hover:bg-slate-50">
                                <td class="whitespace-nowrap px-5 py-4 font-semibold text-slate-900">{{ note.number }}</td>
                                <td class="whitespace-nowrap px-5 py-4">{{ displayDayMonthYear(note.date) }}</td>
                                <td class="px-5 py-4">{{ note.customerName }}</td>
                                <td class="px-5 py-4"><Link :href="`/travel/bookings/${note.bookingId}/edit`" class="cursor-pointer font-medium text-atlas-700 hover:underline">{{ note.bookingReference }}</Link></td>
                                <td class="px-5 py-4"><Link :href="`/finance/invoices/${note.invoiceId}`" class="cursor-pointer font-medium text-atlas-700 hover:underline">{{ note.invoiceNumber }}</Link></td>
                                <td class="whitespace-nowrap px-5 py-4 font-semibold">{{ money(note.amount, note.currency) }}</td>
                                <td class="max-w-xs truncate px-5 py-4" :title="note.reason || ''">{{ note.reason || '—' }}</td>
                                <td class="px-5 py-4"><span class="rounded-full bg-sky-50 px-2.5 py-1 text-xs font-semibold text-sky-800 ring-1 ring-sky-200">{{ note.status }}</span></td>
                            </tr>
                            <tr v-if="!notes.data.length"><td colspan="8" class="px-5 py-12 text-center text-slate-500">No refund debit notes recorded yet.</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="flex justify-between border-t border-slate-200 px-5 py-4 text-sm">
                    <Link v-if="notes.prev_page_url" :href="notes.prev_page_url" class="font-medium text-atlas-600">← Previous</Link><span v-else />
                    <Link v-if="notes.next_page_url" :href="notes.next_page_url" class="font-medium text-atlas-600">Next →</Link>
                </div>
            </section>
            <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-5 py-4">
                    <h2 class="text-lg font-semibold text-slate-900">Supplier debit notes</h2>
                    <Link href="/finance/adjustments?type=debit" class="cursor-pointer text-sm font-semibold text-atlas-700 hover:underline">Manage supplier debit notes →</Link>
                </div>
                <div class="overflow-x-auto"><table class="min-w-full text-left text-sm">
                    <thead class="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-600"><tr><th class="px-5 py-3">Debit note</th><th class="px-5 py-3">Date</th><th class="px-5 py-3">Supplier</th><th class="px-5 py-3">Bill</th><th class="px-5 py-3">Amount</th><th class="px-5 py-3">Status</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr v-for="note in supplierNotes" :key="note.id" class="hover:bg-slate-50"><td class="px-5 py-4 font-semibold">{{ note.number }}</td><td class="px-5 py-4">{{ displayDayMonthYear(note.date) }}</td><td class="px-5 py-4">{{ note.supplierName }}</td><td class="px-5 py-4">{{ note.billNumber || '—' }}</td><td class="px-5 py-4">{{ money(note.total, note.currency) }}</td><td class="px-5 py-4">{{ note.status }}</td></tr>
                        <tr v-if="!supplierNotes.length"><td colspan="6" class="px-5 py-10 text-center text-slate-500">No supplier debit notes recorded yet.</td></tr>
                    </tbody>
                </table></div>
            </section>
        </main>
    </AtlasLayout>
</template>
