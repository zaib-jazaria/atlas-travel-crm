<script setup lang="ts">
import ActionIcon from '../../Components/ActionIcon.vue';
import { ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';

interface Invoice { id: string; number: string; bookingReference: string; date: string; dueDate: string; currency: string; total: string; paid: string; balance: string; status: string }
const props = defineProps<{ invoices: { data: Invoice[]; total: number; prev_page_url: string | null; next_page_url: string | null }; search: string }>();
const search = ref(props.search);
watch(() => props.search, (search) => { search.value = search; });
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
                <button v-if="search || props.search" type="button" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="search = ''; router.get('/travel/invoices', { search: '' }, { preserveState: true, replace: true })">Clear</button>
            </form>
            <div class="overflow-x-auto">
                <table class="min-w-full text-left text-sm">
                    <thead class="bg-slate-50 text-slate-600"><tr><th class="px-5 py-3">Invoice</th><th class="px-5 py-3">Booking</th><th class="px-5 py-3">Date</th><th class="px-5 py-3">Due date</th><th class="px-5 py-3">Status</th><th class="px-5 py-3 text-right">Total</th><th class="px-5 py-3 text-right">Balance</th><th class="px-5 py-3">Action</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr v-for="invoice in invoices.data" :key="invoice.id" class="hover:bg-slate-50/60">
                            <td class="whitespace-nowrap px-5 py-4 font-semibold text-slate-900">{{ invoice.number }}</td><td class="px-5 py-4 text-slate-600">{{ invoice.bookingReference }}</td><td class="whitespace-nowrap px-5 py-4">{{ date(invoice.date) }}</td><td class="whitespace-nowrap px-5 py-4">{{ date(invoice.dueDate) }}</td>
                            <td class="px-5 py-4"><span class="rounded-full px-2.5 py-1 text-xs font-semibold" :class="invoice.status === 'VOID' ? 'bg-rose-50 text-rose-700' : 'bg-emerald-50 text-emerald-700'">{{ invoice.status }}</span></td><td class="whitespace-nowrap px-5 py-4 text-right">{{ money(invoice.total, invoice.currency) }}</td><td class="whitespace-nowrap px-5 py-4 text-right font-semibold">{{ money(invoice.balance, invoice.currency) }}</td>
                            <td class="whitespace-nowrap px-5 py-4"><Link :href="`/travel/invoices/${invoice.id}`" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="View" title="View"><ActionIcon name="view" /></Link><a :href="`/travel/invoices/${invoice.id}/pdf`" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="PDF" title="PDF"><ActionIcon name="download" /></a></td>
                        </tr>
                        <tr v-if="!invoices.data.length"><td colspan="8" class="px-5 py-12 text-center text-slate-500">No booking invoices found.</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="flex justify-between border-t border-slate-200 px-5 py-4 text-sm"><Link v-if="invoices.prev_page_url" :href="invoices.prev_page_url" class="font-medium text-atlas-700">← Previous</Link><span v-else /><Link v-if="invoices.next_page_url" :href="invoices.next_page_url" class="font-medium text-atlas-700">Next →</Link></div>
        </section>
    </AtlasLayout>
</template>
