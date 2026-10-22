<script setup lang="ts">
import { ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';

interface Booking {
    id: string;
    reference: string;
    status: string;
    travelers: number;
    total: string;
    financeInvoiceId: string | null;
    financeSyncError: string | null;
    travelerName: string;
    travelerEmail: string | null;
    travelerPhone: string | null;
    packageName: string;
    destination: string;
    departureDate: string | null;
    salesName: string | null;
    invoiceNumber: string | null;
    invoiceDueDate: string | null;
    invoiceBalance: string | null;
}

const props = defineProps<{
    bookings: { data: Booking[]; total: number; prev_page_url: string | null; next_page_url: string | null };
    search: string;
    summary: { quotations: number; confirmed: number; invoicesWithBalance: number };
    canCreateBooking: boolean;
    canRetryInvoice: boolean;
}>();

const query = ref(props.search);
const acceptanceLink = ref('');
const copied = ref(false);

const formatDate = (value: string | null) => value ? new Date(`${value.slice(0, 10)}T00:00:00`).toLocaleDateString('en-MY', { day: 'numeric', month: 'short', year: 'numeric' }) : 'Date to be confirmed';
const formatMoney = (value: string | null, currency = 'RM') => value === null ? '—' : `${currency} ${Number(value).toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
const statusLabel = (status: string) => status === 'QUOTED' ? 'Quoted' : status.charAt(0) + status.slice(1).toLowerCase();
const statusTone = (status: string) => status === 'CONFIRMED' ? 'bg-emerald-50 text-emerald-800' : status === 'QUOTED' ? 'bg-slate-100 text-slate-600' : status === 'CANCELLED' ? 'bg-rose-50 text-rose-700' : 'bg-amber-50 text-amber-800';

function searchBookings() {
    router.get('/modules/travel/bookings', { search: query.value }, { preserveState: true, replace: true });
}

function whatsappUrl(booking: Booking): string | null {
    const phone = booking.travelerPhone?.replace(/\D/g, '');
    if (!phone) return null;
    const message = `Hello ${booking.travelerName}, regarding your ${booking.reference} booking for ${booking.packageName}.`;
    return `https://wa.me/${phone}?text=${encodeURIComponent(message)}`;
}

function createAcceptanceLink(booking: Booking) {
    copied.value = false;
    router.post(`/travel/bookings/${booking.id}/quote-link`, {}, {
        preserveScroll: true,
        onSuccess: (page) => {
            const flash = page.props.flash as { quoteUrl?: string } | undefined;
            acceptanceLink.value = flash?.quoteUrl ?? '';
        },
    });
}

async function copyAcceptanceLink() {
    if (!acceptanceLink.value) return;
    try {
        await navigator.clipboard.writeText(acceptanceLink.value);
        copied.value = true;
    } catch {
        window.prompt('Copy the acceptance link:', acceptanceLink.value);
    }
}

function confirmBooking(booking: Booking) {
    if (window.confirm(`Confirm booking ${booking.reference} and create its Finance invoice?`)) {
        router.post(`/travel/bookings/${booking.id}/confirm`, {}, { preserveScroll: true });
    }
}
</script>

<template>
    <AtlasLayout>
        <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
            <header class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-4">
                <div>
                    <h1 class="text-lg font-semibold text-slate-900">Bookings &amp; quotations</h1>
                    <p class="mt-1 text-sm text-slate-500">{{ summary.quotations }} quotations · {{ summary.confirmed }} confirmed bookings · {{ summary.invoicesWithBalance }} invoices with a balance</p>
                </div>
                <div class="flex items-center gap-3">
                    <span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-medium text-slate-600">{{ bookings.total.toLocaleString() }} records</span>
                    <Link v-if="canCreateBooking" href="/travel/bookings/create" class="rounded-lg bg-atlas-700 px-3.5 py-2 text-sm font-semibold text-white hover:bg-atlas-800">New booking</Link>
                </div>
            </header>

            <div v-if="acceptanceLink" class="flex flex-wrap items-center gap-3 border-b border-emerald-200 bg-emerald-50 px-5 py-3 text-sm">
                <span class="font-medium text-emerald-800">Acceptance link created</span>
                <a :href="acceptanceLink" target="_blank" rel="noopener noreferrer" class="min-w-0 flex-1 truncate text-emerald-800 underline">{{ acceptanceLink }}</a>
                <button type="button" class="rounded-md border border-emerald-300 px-3 py-1.5 font-semibold text-emerald-800 hover:bg-white" @click="copyAcceptanceLink">{{ copied ? 'Copied' : 'Copy link' }}</button>
            </div>

            <form class="flex flex-wrap gap-2 border-b border-slate-100 px-5 py-3" @submit.prevent="searchBookings">
                <label for="booking-search" class="sr-only">Search bookings and quotations</label>
                <input id="booking-search" v-model="query" type="search" maxlength="100" placeholder="Search bookings and quotations" class="w-full rounded-lg border border-slate-300 px-3.5 py-2 text-sm sm:max-w-sm">
                <button class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Search</button>
            </form>

            <div class="overflow-x-auto">
                <table class="w-full min-w-[1120px] text-left text-sm">
                    <thead class="border-b border-slate-200 bg-slate-50/80 text-[10px] font-semibold uppercase tracking-wide text-slate-500">
                        <tr>
                            <th class="px-5 py-3">Quote / booking</th><th class="px-4 py-3">Traveler</th><th class="px-4 py-3">Package / departure</th><th class="px-4 py-3">Status</th><th class="px-4 py-3">Total</th><th class="px-4 py-3">Finance invoice</th><th class="px-4 py-3">Balance</th><th class="px-5 py-3">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr v-for="booking in bookings.data" :key="booking.id" class="align-middle hover:bg-slate-50/60">
                            <td class="px-5 py-3"><Link v-if="canCreateBooking" :href="`/travel/bookings/${booking.id}/edit`" class="font-medium text-slate-700 hover:text-atlas-700">{{ booking.reference }}</Link><span v-else class="font-medium text-slate-700">{{ booking.reference }}</span><span class="mt-1 block text-xs text-slate-500">{{ booking.salesName || '—' }}</span></td>
                            <td class="px-4 py-3"><span class="block font-medium text-slate-700">{{ booking.travelerName }}</span><span class="mt-1 block text-xs text-slate-500">{{ booking.travelerPhone || booking.travelerEmail || 'No contact details' }}</span></td>
                            <td class="px-4 py-3"><span class="block font-medium text-slate-700">{{ booking.packageName }}</span><span class="mt-1 block text-xs text-slate-500">{{ formatDate(booking.departureDate) }} · {{ booking.travelers }} pax</span></td>
                            <td class="px-4 py-3"><span class="rounded-full px-2.5 py-1 text-xs font-medium" :class="statusTone(booking.status)">{{ statusLabel(booking.status) }}</span><span v-if="booking.financeSyncError" class="mt-1 block text-xs text-rose-600" :title="booking.financeSyncError">Invoice needs attention</span></td>
                            <td class="whitespace-nowrap px-4 py-3 font-medium text-slate-800">{{ formatMoney(booking.total) }}</td>
                            <td class="px-4 py-3"><template v-if="booking.financeInvoiceId"><span class="font-semibold text-slate-700">{{ booking.invoiceNumber || 'Invoice issued' }}</span><span class="mt-1 block text-xs text-slate-500">Due {{ formatDate(booking.invoiceDueDate) }}</span></template><span v-else class="text-slate-400">—</span></td>
                            <td class="whitespace-nowrap px-4 py-3 font-medium text-slate-700">{{ formatMoney(booking.invoiceBalance) }}</td>
                            <td class="px-5 py-3">
                                <div class="flex min-w-[390px] flex-wrap items-center gap-x-3 gap-y-1 text-[11px] font-medium text-atlas-700">
                                    <button v-if="booking.status === 'QUOTED' && canCreateBooking" type="button" class="hover:text-atlas-950 hover:underline" @click="createAcceptanceLink(booking)">Acceptance link</button>
                                    <button v-if="booking.status === 'QUOTED' && canCreateBooking" type="button" class="hover:text-atlas-950 hover:underline" @click="confirmBooking(booking)">Confirm booking</button>
                                    <Link v-if="booking.status === 'QUOTED' && canCreateBooking" :href="`/travel/bookings/${booking.id}/edit`" class="hover:text-atlas-950 hover:underline">Edit quote</Link>
                                    <a v-if="booking.financeInvoiceId" :href="`/travel/invoices/${booking.financeInvoiceId}/pdf`" target="_blank" rel="noopener noreferrer" class="hover:text-atlas-950 hover:underline">Open invoice</a>
                                    <a v-if="whatsappUrl(booking)" :href="whatsappUrl(booking) || undefined" target="_blank" rel="noopener noreferrer" class="hover:text-atlas-950 hover:underline">WhatsApp</a>
                                    <Link v-if="booking.status === 'CONFIRMED' && Number(booking.invoiceBalance || 0) > 0 && canCreateBooking" :href="`/travel/payments?bookingId=${booking.id}`" class="hover:text-atlas-950 hover:underline">Record payment</Link>
                                    <Link v-if="booking.status === 'CONFIRMED'" :href="`/travel/bookings/${booking.id}/passengers`" class="hover:text-atlas-950 hover:underline">Passengers</Link>
                                    <button v-if="booking.financeSyncError && canRetryInvoice" type="button" class="text-rose-700 hover:underline" @click="router.post(`/travel/bookings/${booking.id}/retry-invoice`, {}, { preserveScroll: true })">Retry invoice</button>
                                    <Link v-if="!booking.financeInvoiceId && booking.status !== 'QUOTED'" :href="`/travel/bookings/${booking.id}/edit`" class="hover:text-atlas-950 hover:underline">Open booking</Link>
                                </div>
                            </td>
                        </tr>
                        <tr v-if="bookings.data.length === 0"><td colspan="8" class="px-5 py-14 text-center text-sm text-slate-500">No bookings or quotations match your search.</td></tr>
                    </tbody>
                </table>
            </div>

            <footer class="flex items-center justify-between border-t border-slate-200 px-5 py-3 text-sm">
                <Link v-if="bookings.prev_page_url" :href="bookings.prev_page_url" class="font-medium text-atlas-700 hover:underline">← Previous</Link><span v-else class="text-slate-300">← Previous</span>
                <span class="text-xs text-slate-500">Showing {{ bookings.data.length }} of {{ bookings.total.toLocaleString() }}</span>
                <Link v-if="bookings.next_page_url" :href="bookings.next_page_url" class="font-medium text-atlas-700 hover:underline">Next →</Link><span v-else class="text-slate-300">Next →</span>
            </footer>
        </section>
    </AtlasLayout>
</template>
