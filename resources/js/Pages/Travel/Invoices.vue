<script setup lang="ts">
import { ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';

interface Invoice { id: string; number: string; bookingReference: string; date: string; dueDate: string; currency: string; total: string; paid: string; balance: string; status: string }
const props = defineProps<{ invoices: { data: Invoice[]; total: number; prev_page_url: string | null; next_page_url: string | null }; search: string }>();
const search = ref(props.search);
const money = (value: string, currency: string) => `${currency} ${Number(value).toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
const date = (value: string) => new Date(`${value.slice(0, 10)}T00:00:00`).toLocaleDateString('en-MY', { day: 'numeric', month: 'short', year: 'numeric' });
</script>

<template>
    <AtlasLayout>
        <header class="mb-6">
            <Link href="/modules/travel" class="text-sm font-medium text-atlas-600">← Travel</Link>
            <h1 class="mt-2 text-3xl font-semibold text-slate-950">Invoices</h1>
            <p class="mt-2 text-sm text-slate-500">{{ invoices.total }} invoices issued for travel bookings.</p>
        </header>
        <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <form class="flex flex-wrap gap-3 border-b border-slate-200 p-5" @submit.prevent="router.get('/travel/invoices', { search }, { preserveState: true, replace: true })">
                <label for="invoice-search" class="sr-only">Search invoice or booking number</label>
                <input id="invoice-search" v-model="search" type="search" maxlength="100" placeholder="Search invoice or booking number…" class="w-full rounded-xl border border-slate-300 px-4 py-2.5 text-sm sm:max-w-sm">
                <button class="rounded-xl bg-atlas-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-atlas-700">Search</button>
            </form>
            <div class="overflow-x-auto">
                <table class="min-w-full text-left text-sm">
                    <thead class="bg-slate-50 text-slate-600"><tr><th class="px-5 py-3">Invoice</th><th class="px-5 py-3">Booking</th><th class="px-5 py-3">Date</th><th class="px-5 py-3">Due date</th><th class="px-5 py-3">Status</th><th class="px-5 py-3 text-right">Total</th><th class="px-5 py-3 text-right">Balance</th><th class="px-5 py-3">Action</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr v-for="invoice in invoices.data" :key="invoice.id" class="hover:bg-slate-50/60">
                            <td class="whitespace-nowrap px-5 py-4 font-semibold text-slate-900">{{ invoice.number }}</td><td class="px-5 py-4 text-slate-600">{{ invoice.bookingReference }}</td><td class="whitespace-nowrap px-5 py-4">{{ date(invoice.date) }}</td><td class="whitespace-nowrap px-5 py-4">{{ date(invoice.dueDate) }}</td>
                            <td class="px-5 py-4"><span class="rounded-full px-2.5 py-1 text-xs font-semibold" :class="invoice.status === 'VOID' ? 'bg-rose-50 text-rose-700' : 'bg-emerald-50 text-emerald-700'">{{ invoice.status }}</span></td><td class="whitespace-nowrap px-5 py-4 text-right">{{ money(invoice.total, invoice.currency) }}</td><td class="whitespace-nowrap px-5 py-4 text-right font-semibold">{{ money(invoice.balance, invoice.currency) }}</td>
                            <td class="whitespace-nowrap px-5 py-4"><Link :href="`/travel/invoices/${invoice.id}`" class="font-semibold text-atlas-700 hover:underline">View</Link><a :href="`/travel/invoices/${invoice.id}/pdf`" class="ml-4 font-medium text-slate-600 hover:text-atlas-700">PDF</a></td>
                        </tr>
                        <tr v-if="!invoices.data.length"><td colspan="8" class="px-5 py-12 text-center text-slate-500">No booking invoices found.</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="flex justify-between border-t border-slate-200 px-5 py-4 text-sm"><Link v-if="invoices.prev_page_url" :href="invoices.prev_page_url" class="font-medium text-atlas-700">← Previous</Link><span v-else /><Link v-if="invoices.next_page_url" :href="invoices.next_page_url" class="font-medium text-atlas-700">Next →</Link></div>
        </section>
    </AtlasLayout>
</template>
