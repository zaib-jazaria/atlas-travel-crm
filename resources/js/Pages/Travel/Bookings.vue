<script setup lang="ts">
import ActionIcon from '../../Components/ActionIcon.vue';
import { computed, ref } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';
import TravelFormDialog from '../../Components/Travel/TravelFormDialog.vue';
import { confirmAction } from '../../confirmAction';
import { displayDayMonthYear } from '../../dateFormat';

interface Booking {
    id: string;
    reference: string;
    status: string;
    latestQuoteStatus: string | null;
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
    invoiceDate: string | null;
    invoiceIssuedAt: string | null;
    invoiceShareUrl: string | null;
    invoiceDueDate: string | null;
    invoiceTotal: string | null;
    invoicePaid: string | null;
    invoiceBalance: string | null;
    invoiceCurrency: string | null;
    invoiceStatus: string | null;
    invoiceCustomerName: string | null;
    invoiceRefundedAmount: string | null;
    invoicePendingRefundAmount: string | null;
}

const props = defineProps<{
    bookings: { data: Booking[]; total: number; prev_page_url: string | null; next_page_url: string | null };
    search: string;
    attention: 'sync-error' | null;
    summary: { quotations: number; confirmed: number; invoicesWithBalance: number };
    canCreateBooking: boolean;
    canRefundBooking: boolean;
    canRetryInvoice: boolean;
    deliveryConfig: { emailAvailable: boolean; whatsappAvailable: boolean };
}>();

const query = ref(props.search);
const acceptanceLink = ref('');
const copied = ref(false);
const sendDialogOpen = ref(false);
const selectedBooking = ref<Booking | null>(null);
const selectedAcceptedQuote = ref<Booking | null>(null);
const acceptedQuotePreviewUrl = ref('');
const deliveryResult = ref<{ sent: string[]; failed: string[] }>({ sent: [], failed: [] });
const whatsappPrepared = ref(false);
const whatsappShareUrl = ref('');
const copyAfterCreate = ref(false);
const quoteForm = useForm({ customerEmail: '', customerPhone: '', channels: [] as string[] });
const paymentDialogOpen = ref(false);
const selectedPaymentBooking = ref<Booking | null>(null);
const paymentUploadKey = ref(0);
const paymentForm = useForm({ requestId: crypto.randomUUID(), date: '', amount: '', method: 'BANK', reference: '', notes: '', proof: null as File | null });
const refundBooking = ref<Booking | null>(null);
const refundForm = useForm({ requestId: crypto.randomUUID(), amount: '', reason: '' });
function remainingRefundAmount(booking: Booking): number {
    const paidCents = Math.round(Number(booking.invoicePaid ?? 0) * 100);
    const approvedCents = Math.round(Number(booking.invoiceRefundedAmount ?? 0) * 100);
    const pendingCents = Math.round(Number(booking.invoicePendingRefundAmount ?? 0) * 100);
    return Math.max(0, paidCents - approvedCents - pendingCents) / 100;
}
const refundableAmount = computed(() => refundBooking.value ? remainingRefundAmount(refundBooking.value) : 0);
const invoiceDialogBooking = ref<Booking | null>(null);
const invoiceEmail = useForm({ email: '' });
const invoicePhone = ref('');
const invoiceLinkCopied = ref(false);
const invoicePreviewUrl = computed(() => invoiceDialogBooking.value?.financeInvoiceId
    ? `/travel/invoices/${invoiceDialogBooking.value.financeInvoiceId}/pdf`
    : '');
const invoiceWhatsAppUrl = computed(() => {
    const booking = invoiceDialogBooking.value;
    const phone = invoicePhone.value.replace(/\D/g, '');
    if (!booking?.financeInvoiceId || !phone || !booking.invoiceShareUrl) return '';
    const internationalPhone = phone.startsWith('00') ? phone.slice(2) : phone.startsWith('0') ? `60${phone.slice(1)}` : phone;
    const message = `Hello ${booking.travelerName}, please find invoice ${booking.invoiceNumber || booking.reference} for ${booking.packageName}:\n\n${booking.invoiceShareUrl}`;
    return `https://wa.me/${internationalPhone}?text=${encodeURIComponent(message)}`;
});

const formatDate = (value: string | null) => value ? new Date(`${value.slice(0, 10)}T00:00:00`).toLocaleDateString('en-MY', { day: 'numeric', month: 'short', year: 'numeric' }) : 'Date to be confirmed';
const formatMoney = (value: string | null, currency = 'RM') => value === null ? '—' : `${currency} ${Number(value).toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
const todayInMalaysia = () => {
    const parts = new Intl.DateTimeFormat('en-US', { timeZone: 'Asia/Kuala_Lumpur', year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(new Date());
    const values = Object.fromEntries(parts.map((part) => [part.type, part.value]));
    return `${values.year}-${values.month}-${values.day}`;
};
const statusLabel = (booking: Booking) => {
    if (booking.status === 'CONFIRMED') return 'Confirmed';
    if (booking.status === 'CANCELLED') return 'Cancelled';
    if (booking.status !== 'QUOTED') return booking.status.charAt(0) + booking.status.slice(1).toLowerCase();
    if (booking.latestQuoteStatus === 'ACCEPTED') return 'Quote accepted';
    if (booking.latestQuoteStatus === 'DECLINED') return 'Quote declined';
    if (booking.latestQuoteStatus === 'SENT') return 'Quote sent to customer';
    if (booking.latestQuoteStatus === 'LINK_READY') return 'Quote link ready';
    return 'Quoted';
};
const statusTone = (booking: Booking) => {
    if (booking.status === 'CONFIRMED') return 'bg-emerald-50 text-emerald-800';
    if (booking.status === 'CANCELLED' || booking.latestQuoteStatus === 'DECLINED') return 'bg-rose-50 text-rose-700';
    if (booking.latestQuoteStatus === 'ACCEPTED') return 'bg-teal-50 text-teal-800';
    if (booking.latestQuoteStatus === 'SENT') return 'bg-sky-50 text-sky-800';
    if (booking.latestQuoteStatus === 'LINK_READY') return 'bg-amber-50 text-amber-800';
    if (booking.status === 'QUOTED') return 'bg-slate-100 text-slate-600';
    return 'bg-violet-50 text-violet-800';
};

function searchBookings() {
    router.get('/modules/travel/bookings', { search: query.value, attention: props.attention || undefined }, { preserveState: true, replace: true });
}

function whatsappUrl(booking: Booking): string | null {
    const phone = booking.travelerPhone?.replace(/\D/g, '');
    if (!phone) return null;
    const message = `Hello ${booking.travelerName}, regarding your ${booking.reference} booking for ${booking.packageName}.`;
    return `https://wa.me/${phone}?text=${encodeURIComponent(message)}`;
}

function openSendDialog(booking: Booking) {
    selectedBooking.value = booking;
    quoteForm.reset();
    quoteForm.clearErrors();
    quoteForm.customerEmail = booking.travelerEmail ?? '';
    quoteForm.customerPhone = booking.travelerPhone ?? '';
    quoteForm.channels = [];
    acceptanceLink.value = '';
    copied.value = false;
    deliveryResult.value = { sent: [], failed: [] };
    whatsappPrepared.value = false;
    whatsappShareUrl.value = '';
    sendDialogOpen.value = true;
}

function createOrSendQuote(channels: string[], shouldCopy = false) {
    if (!selectedBooking.value) return;
    copyAfterCreate.value = shouldCopy;
    quoteForm.channels = channels;
    copied.value = false;
    whatsappPrepared.value = false;
    whatsappShareUrl.value = '';
    const booking = selectedBooking.value;
    const whatsappWindow = channels.includes('whatsapp') && !shouldCopy ? window.open('about:blank', '_blank') : null;
    quoteForm.post(`/travel/bookings/${selectedBooking.value.id}/quote-link`, {
        preserveScroll: true,
        onSuccess: (page) => {
            const flash = (page.props as unknown as { flash?: { quoteUrl?: string; quoteDelivery?: { sent?: string[]; failed?: string[]; prepared?: string[] } } }).flash;
            acceptanceLink.value = flash?.quoteUrl ?? '';
            deliveryResult.value = { sent: flash?.quoteDelivery?.sent ?? [], failed: flash?.quoteDelivery?.failed ?? [] };
            whatsappPrepared.value = (flash?.quoteDelivery?.prepared ?? []).includes('whatsapp');
            if (whatsappPrepared.value && acceptanceLink.value) {
                whatsappShareUrl.value = buildQuoteWhatsAppUrl(booking, acceptanceLink.value);
                if (whatsappWindow) whatsappWindow.location.href = whatsappShareUrl.value;
            } else if (whatsappWindow) {
                whatsappWindow.close();
            }
            if (copyAfterCreate.value) void copyAcceptanceLink();
        },
        onError: () => whatsappWindow?.close(),
    });
}

function buildQuoteWhatsAppUrl(booking: Booking, quoteUrl: string): string {
    const phone = quoteForm.customerPhone.replace(/\D/g, '');
    const internationalPhone = phone.startsWith('00') ? phone.slice(2) : phone.startsWith('0') ? `60${phone.slice(1)}` : phone;
    const whatsappQuoteUrl = quoteUrl.replace(/^http:\/\/localhost(?=[:/])/i, 'http://127.0.0.1');
    const message = `Hello ${booking.travelerName}, your quotation ${booking.reference} for ${booking.packageName} is ready. Please review and respond here:\n\n${whatsappQuoteUrl}`;
    return `https://wa.me/${internationalPhone}?text=${encodeURIComponent(message)}`;
}

function markWhatsAppAsSent() {
    if (!selectedBooking.value) return;
    const quoteToken = acceptanceLink.value.split('/').filter(Boolean).pop() ?? '';
    router.post(`/travel/bookings/${selectedBooking.value.id}/quote-link/mark-sent`, { quoteToken }, {
        preserveScroll: true,
        onSuccess: () => {
            deliveryResult.value = { sent: [...deliveryResult.value.sent, 'WhatsApp'], failed: deliveryResult.value.failed };
            whatsappPrepared.value = false;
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

async function confirmBooking(booking: Booking) {
    if (await confirmAction(`Confirm booking ${booking.reference} and create its Finance invoice?`)) {
        router.post(`/travel/bookings/${booking.id}/confirm`, {}, { preserveScroll: true });
    }
}

function openPaymentDialog(booking: Booking) {
    selectedPaymentBooking.value = booking;
    paymentForm.reset();
    paymentForm.clearErrors();
    paymentForm.requestId = crypto.randomUUID();
    paymentForm.date = todayInMalaysia();
    paymentForm.method = 'BANK';
    paymentDialogOpen.value = true;
}

function openRefundDialog(booking: Booking): void {
    refundBooking.value = booking;
    refundForm.reset();
    refundForm.clearErrors();
    refundForm.requestId = crypto.randomUUID();
}

function closeRefundDialog(): void {
    if (refundForm.processing) return;
    refundBooking.value = null;
    refundForm.reset();
    refundForm.clearErrors();
}

function saveRefundDebitNote(): void {
    if (!refundBooking.value) return;
    refundForm.post(`/travel/bookings/${refundBooking.value.id}/refunds`, {
        preserveScroll: true,
        onSuccess: () => { refundBooking.value = null; refundForm.reset(); refundForm.clearErrors(); },
    });
}

function closePaymentDialog() {
    if (paymentForm.processing) return;
    paymentDialogOpen.value = false;
    selectedPaymentBooking.value = null;
    paymentForm.reset();
    paymentForm.clearErrors();
    paymentUploadKey.value++;
}

function submitBookingPayment() {
    if (!selectedPaymentBooking.value) return;
    paymentForm.post(`/travel/payments/bookings/${selectedPaymentBooking.value.id}`, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            paymentDialogOpen.value = false;
            selectedPaymentBooking.value = null;
            paymentForm.reset();
            paymentForm.requestId = crypto.randomUUID();
            paymentUploadKey.value++;
        },
    });
}

function openInvoiceDialog(booking: Booking) {
    invoiceDialogBooking.value = booking;
    invoiceLinkCopied.value = false;
    invoiceEmail.reset();
    invoiceEmail.clearErrors();
    invoiceEmail.email = booking.travelerEmail ?? '';
    invoicePhone.value = booking.travelerPhone ?? '';
}

function closeInvoiceDialog() {
    if (invoiceEmail.processing) return;
    invoiceDialogBooking.value = null;
    invoiceEmail.reset();
    invoiceEmail.clearErrors();
    invoicePhone.value = '';
    invoiceLinkCopied.value = false;
}

async function copyInvoiceLink() {
    const url = invoiceDialogBooking.value?.invoiceShareUrl;
    if (!url) return;
    try {
        await navigator.clipboard.writeText(url);
        invoiceLinkCopied.value = true;
    } catch {
        window.prompt('Copy the customer invoice link:', url);
    }
}

function emailInvoice() {
    if (!invoiceDialogBooking.value?.financeInvoiceId) return;
    invoiceEmail.post(`/travel/invoices/${invoiceDialogBooking.value.financeInvoiceId}/email`, {
        preserveScroll: true,
        onSuccess: () => {
            invoiceDialogBooking.value = null;
            invoiceEmail.reset();
            invoiceEmail.clearErrors();
            invoicePhone.value = '';
        },
    });
}

function closeSendDialog() {
    sendDialogOpen.value = false;
    selectedBooking.value = null;
}

function openAcceptedQuote(booking: Booking) {
    selectedAcceptedQuote.value = booking;
    // Each open requests a fresh PDF; browsers may otherwise reuse an older iframe response.
    acceptedQuotePreviewUrl.value = `/travel/bookings/${booking.id}/accepted-quote/pdf?_=${Date.now()}`;
}

function closeAcceptedQuote() {
    selectedAcceptedQuote.value = null;
    acceptedQuotePreviewUrl.value = '';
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

            <div v-if="props.attention === 'sync-error'" class="flex flex-wrap items-center justify-between gap-3 border-b border-amber-200 bg-amber-50 px-5 py-3 text-sm text-amber-900">
                <span>Showing only bookings with a finance synchronisation error.</span>
                <Link href="/modules/travel/bookings" class="font-semibold text-atlas-700 hover:underline">Show all bookings</Link>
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
                            <td class="px-4 py-3"><span class="inline-flex min-w-24 flex-col items-center rounded-full px-2.5 py-1 text-xs font-medium leading-tight text-center" :class="statusTone(booking)"><template v-if="booking.latestQuoteStatus === 'LINK_READY'"><span>Quote link</span><span>ready</span></template><template v-else>{{ statusLabel(booking) }}</template></span><span v-if="booking.financeSyncError" class="mt-1 block text-xs text-rose-600" :title="booking.financeSyncError">Invoice needs attention</span></td>
                            <td class="whitespace-nowrap px-4 py-3 font-medium text-slate-800">{{ formatMoney(booking.total) }}</td>
                            <td class="px-4 py-3"><template v-if="booking.financeInvoiceId"><span class="font-semibold text-slate-700">{{ booking.invoiceNumber || 'Invoice issued' }}</span><span class="mt-1 block text-xs text-slate-500">Due {{ formatDate(booking.invoiceDueDate) }}</span></template><span v-else class="text-slate-400">—</span></td>
                            <td class="whitespace-nowrap px-4 py-3 font-medium text-slate-700">{{ formatMoney(booking.invoiceBalance) }}</td>
                            <td class="px-5 py-3">
                                <div class="flex flex-wrap items-center gap-1 text-[11px] font-medium text-atlas-700">
                                    <button v-if="booking.status === 'QUOTED' && booking.latestQuoteStatus !== 'ACCEPTED' && canCreateBooking" type="button" @click="openSendDialog(booking)" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" :aria-label="booking.latestQuoteStatus === 'SENT' ? 'Resend quote' : 'Acceptance link'" :title="booking.latestQuoteStatus === 'SENT' ? 'Resend quote' : 'Acceptance link'"><ActionIcon name="link" /></button>
                                    <button v-if="booking.status === 'QUOTED' && canCreateBooking" type="button" @click="confirmBooking(booking)" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-emerald-600 hover:bg-emerald-50 hover:text-emerald-700" aria-label="Confirm booking" title="Confirm booking"><ActionIcon name="approve" /></button>
                                    <Link v-if="booking.status === 'QUOTED' && canCreateBooking" :href="`/travel/bookings/${booking.id}/edit`" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Edit quote" title="Edit quote"><ActionIcon name="edit" /></Link>
                                    <button v-if="booking.latestQuoteStatus === 'ACCEPTED'" type="button" @click="openAcceptedQuote(booking)" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Accepted quote" title="Accepted quote"><ActionIcon name="document" /></button>
                                    <button v-if="booking.financeInvoiceId" type="button" @click="openInvoiceDialog(booking)" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Open invoice" title="Open invoice"><ActionIcon name="document" /></button>
                                    <button v-if="booking.status === 'CONFIRMED' && booking.financeInvoiceId && canRefundBooking && remainingRefundAmount(booking) > 0" type="button" @click="openRefundDialog(booking)" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 text-amber-700 hover:bg-amber-50 hover:text-amber-800" aria-label="Refund" title="Refund"><ActionIcon name="refund" /></button>
                                    <a v-if="whatsappUrl(booking)" :href="whatsappUrl(booking) || undefined" target="_blank" rel="noopener noreferrer" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-emerald-600 hover:bg-emerald-50 hover:text-emerald-700" aria-label="WhatsApp" title="WhatsApp"><ActionIcon name="whatsapp" /></a>
                                    <button v-if="booking.status === 'CONFIRMED' && Number(booking.invoiceBalance || 0) > 0 && canCreateBooking" type="button" @click="openPaymentDialog(booking)" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Record payment" title="Record payment"><ActionIcon name="payment" /></button>
                                    <Link v-if="booking.status === 'CONFIRMED'" :href="`/travel/bookings/${booking.id}/passengers`" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Passengers" title="Passengers"><ActionIcon name="people" /></Link>
                                    <button v-if="booking.financeSyncError && canRetryInvoice" type="button" @click="router.post(`/travel/bookings/${booking.id}/retry-invoice`, {}, { preserveScroll: true })" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Retry invoice" title="Retry invoice"><ActionIcon name="refresh" /></button>
                                    <Link v-if="!booking.financeInvoiceId && booking.status !== 'QUOTED'" :href="`/travel/bookings/${booking.id}/edit`" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Edit booking" title="Open booking"><ActionIcon name="edit" /></Link>
                                </div>
                            </td>
                        </tr>
                        <tr v-if="bookings.data.length === 0"><td colspan="8" class="px-5 py-14 text-center text-sm text-slate-500">No bookings or quotations match your search.</td></tr>
                    </tbody>
                </table>
            </div>

            <div v-if="selectedAcceptedQuote" class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-slate-950/60 p-3 sm:p-6" role="presentation" @click.self="closeAcceptedQuote">
                <section class="my-auto flex max-h-[94vh] w-full max-w-5xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="accepted-quote-title">
                    <header class="flex items-start justify-between gap-4 border-b border-slate-100 px-5 py-4 sm:px-6">
                        <div class="min-w-0"><h2 id="accepted-quote-title" class="text-lg font-semibold text-slate-900">Accepted quotation</h2><p class="mt-1 truncate text-sm text-slate-500">Quotation No. {{ selectedAcceptedQuote.reference }} · {{ selectedAcceptedQuote.packageName }} · {{ selectedAcceptedQuote.travelerName }}</p></div>
                        <button type="button" aria-label="Close accepted quotation preview" class="grid size-11 shrink-0 cursor-pointer place-items-center rounded-xl bg-slate-100 text-slate-700 transition hover:bg-slate-200 hover:text-slate-950 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 disabled:cursor-default disabled:opacity-40" @click="closeAcceptedQuote"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" class="size-6"><path d="m6 6 12 12M18 6 6 18" /></svg></button>
                    </header>
                    <iframe :src="acceptedQuotePreviewUrl" :title="`Accepted quotation ${selectedAcceptedQuote.reference}`" class="min-h-[55vh] flex-1 bg-slate-100 sm:min-h-[68vh]" />
                    <footer class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 px-5 py-4 sm:px-6">
                        <p class="text-xs text-slate-500">Customer acknowledgement and acceptance timestamp are included in this document.</p>
                        <div class="flex items-center gap-2"><button type="button" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50" @click="closeAcceptedQuote">Close</button><a :href="`${acceptedQuotePreviewUrl}&download=1`" class="rounded-lg bg-atlas-700 px-4 py-2 text-sm font-semibold text-white hover:bg-atlas-800">Download PDF</a></div>
                    </footer>
                </section>
            </div>

            <footer class="flex items-center justify-between border-t border-slate-200 px-5 py-3 text-sm">
                <Link v-if="bookings.prev_page_url" :href="bookings.prev_page_url" class="font-medium text-atlas-700 hover:underline">← Previous</Link><span v-else class="text-slate-300">← Previous</span>
                <span class="text-xs text-slate-500">Showing {{ bookings.data.length }} of {{ bookings.total.toLocaleString() }}</span>
                <Link v-if="bookings.next_page_url" :href="bookings.next_page_url" class="font-medium text-atlas-700 hover:underline">Next →</Link><span v-else class="text-slate-300">Next →</span>
            </footer>

            <div v-if="sendDialogOpen && selectedBooking" class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-slate-950/50 p-4" role="presentation" @click.self="closeSendDialog">
                <section class="my-auto w-full max-w-2xl overflow-hidden rounded-2xl bg-white shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="send-quote-title">
                    <header class="flex items-start justify-between gap-4 border-b border-slate-100 px-6 py-5">
                        <div><h2 id="send-quote-title" class="text-lg font-semibold text-slate-900">Send quotation</h2><p class="mt-1 text-sm text-slate-500">{{ selectedBooking.reference }} · {{ selectedBooking.packageName }} · {{ selectedBooking.travelerName }}</p></div>
                        <button type="button" aria-label="Close" class="grid size-11 shrink-0 cursor-pointer place-items-center rounded-xl bg-slate-100 text-slate-700 transition hover:bg-slate-200 hover:text-slate-950 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 disabled:cursor-default disabled:opacity-40" @click="closeSendDialog"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" class="size-6"><path d="m6 6 12 12M18 6 6 18" /></svg></button>
                    </header>
                    <div class="space-y-5 px-6 py-5">
                        <div class="grid gap-4 sm:grid-cols-2">
                            <label class="text-sm font-medium text-slate-700">Customer email
                                <input v-model="quoteForm.customerEmail" type="email" maxlength="255" :required="quoteForm.channels.includes('email')" autocomplete="email" class="mt-1.5 block w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm focus:border-atlas-500 focus:outline-none focus:ring-2 focus:ring-atlas-100">
                                <span v-if="quoteForm.errors.customerEmail" class="mt-1 block text-xs text-rose-600">{{ quoteForm.errors.customerEmail }}</span>
                            </label>
                            <label class="text-sm font-medium text-slate-700">WhatsApp number
                                <input v-model="quoteForm.customerPhone" type="tel" maxlength="40" :required="quoteForm.channels.includes('whatsapp')" autocomplete="tel" placeholder="+60 12 345 6789" class="mt-1.5 block w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm focus:border-atlas-500 focus:outline-none focus:ring-2 focus:ring-atlas-100">
                                <span v-if="quoteForm.errors.customerPhone" class="mt-1 block text-xs text-rose-600">{{ quoteForm.errors.customerPhone }}</span>
                            </label>
                        </div>
                        <fieldset>
                            <legend class="text-sm font-medium text-slate-700">Send through</legend>
                            <div class="mt-2 grid gap-3 sm:grid-cols-2">
                                <label class="flex items-start gap-3 rounded-xl border border-slate-200 p-3" :class="deliveryConfig.emailAvailable ? 'cursor-pointer hover:border-atlas-300' : 'opacity-60'">
                                    <input v-model="quoteForm.channels" type="checkbox" value="email" :disabled="!deliveryConfig.emailAvailable" class="mt-0.5 accent-atlas-600">
                                    <span><span class="block text-sm font-semibold text-slate-800">Email</span><span class="mt-0.5 block text-xs text-slate-500">{{ deliveryConfig.emailAvailable ? 'Send the secure quotation link by email.' : 'Configure a company mail sender to enable email delivery.' }}</span></span>
                                </label>
                                <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-3 hover:border-atlas-300">
                                    <input v-model="quoteForm.channels" type="checkbox" value="whatsapp" class="mt-0.5 accent-atlas-600">
                                    <span><span class="block text-sm font-semibold text-slate-800">WhatsApp</span><span class="mt-0.5 block text-xs text-slate-500">Open WhatsApp with the quotation link prefilled; press Send in WhatsApp to deliver.</span></span>
                                </label>
                            </div>
                            <p v-if="quoteForm.channels.includes('whatsapp')" class="mt-2 text-xs leading-5 text-slate-500">After sending the message in WhatsApp, return here and confirm it was sent so the booking status updates.</p>
                        </fieldset>
                        <div v-if="quoteForm.errors.whatsapp || quoteForm.errors.channels" class="rounded-lg bg-rose-50 px-3 py-2 text-sm text-rose-700">{{ quoteForm.errors.whatsapp || quoteForm.errors.channels }}</div>
                        <div v-if="deliveryResult.sent.length || deliveryResult.failed.length" class="space-y-1 rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm">
                            <p v-if="deliveryResult.sent.length" class="font-medium text-emerald-700">Sent by {{ deliveryResult.sent.join(' and ') }}.</p>
                            <p v-for="failure in deliveryResult.failed" :key="failure" class="text-rose-700">{{ failure }}</p>
                        </div>
                        <div v-if="acceptanceLink" class="rounded-xl border border-emerald-200 bg-emerald-50 p-3">
                            <p class="text-sm font-semibold text-emerald-900">Acceptance link ready</p>
                            <a :href="acceptanceLink" target="_blank" rel="noopener noreferrer" class="mt-1 block truncate text-xs text-emerald-800 underline">{{ acceptanceLink }}</a>
                            <button type="button" class="mt-2 rounded-lg border border-emerald-300 bg-white px-3 py-1.5 text-sm font-semibold text-emerald-800 hover:bg-emerald-100" @click="copyAcceptanceLink">{{ copied ? 'Copied' : 'Copy link' }}</button>
                            <a v-if="whatsappShareUrl && whatsappPrepared" :href="whatsappShareUrl" target="_blank" rel="noopener noreferrer" class="ml-2 inline-block rounded-lg border border-emerald-300 bg-white px-3 py-1.5 text-sm font-semibold text-emerald-800 hover:bg-emerald-100">Open WhatsApp</a>
                            <button v-if="whatsappPrepared" type="button" class="ml-2 rounded-lg border border-emerald-300 bg-white px-3 py-1.5 text-sm font-semibold text-emerald-800 hover:bg-emerald-100" @click="markWhatsAppAsSent">I sent it in WhatsApp</button>
                        </div>
                    </div>
                    <footer class="flex flex-wrap justify-end gap-2 border-t border-slate-100 bg-slate-50 px-6 py-4">
                        <button type="button" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="closeSendDialog">Close</button>
                        <button type="button" :disabled="quoteForm.processing" class="rounded-lg border border-atlas-200 bg-white px-4 py-2 text-sm font-semibold text-atlas-800 hover:bg-atlas-50 disabled:opacity-50" @click="createOrSendQuote([], true)">{{ acceptanceLink ? 'Create & copy new link' : 'Create & copy link' }}</button>
                        <button type="button" :disabled="quoteForm.processing || quoteForm.channels.length === 0" class="rounded-lg bg-atlas-700 px-4 py-2 text-sm font-semibold text-white hover:bg-atlas-800 disabled:cursor-not-allowed disabled:opacity-50" @click="createOrSendQuote(quoteForm.channels)">{{ quoteForm.processing ? 'Preparing…' : quoteForm.channels.includes('whatsapp') ? (quoteForm.channels.includes('email') ? 'Email & open WhatsApp' : 'Open WhatsApp') : 'Send quotation' }}</button>
                    </footer>
                </section>
            </div>

            <TravelFormDialog v-if="refundBooking" title="Refund booking" :busy="refundForm.processing" compact @close="closeRefundDialog">
                <form class="space-y-5" @submit.prevent="saveRefundDebitNote">
                    <div class="rounded-xl border border-slate-200 bg-slate-50 p-4">
                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Booking</p>
                        <p class="mt-1 font-semibold text-slate-900">{{ refundBooking.reference }}</p>
                        <p class="mt-1 text-sm text-slate-600">{{ refundBooking.packageName }}</p>
                    </div>
                    <dl class="grid grid-cols-2 gap-x-5 gap-y-4 text-sm">
                        <div><dt class="text-slate-500">Invoice number</dt><dd class="mt-1 font-semibold text-slate-900">{{ refundBooking.invoiceNumber || '—' }}</dd></div>
                        <div><dt class="text-slate-500">Customer name</dt><dd class="mt-1 font-semibold text-slate-900">{{ refundBooking.invoiceCustomerName || refundBooking.travelerName }}</dd></div>
                        <div><dt class="text-slate-500">Invoice date</dt><dd class="mt-1 font-medium text-slate-800">{{ displayDayMonthYear(refundBooking.invoiceDate) || '—' }}</dd></div>
                        <div><dt class="text-slate-500">Issued on</dt><dd class="mt-1 font-medium text-slate-800">{{ displayDayMonthYear(refundBooking.invoiceIssuedAt) || '—' }}</dd></div>
                        <div><dt class="text-slate-500">Due date</dt><dd class="mt-1 font-medium text-slate-800">{{ displayDayMonthYear(refundBooking.invoiceDueDate) || '—' }}</dd></div>
                        <div><dt class="text-slate-500">Invoice status</dt><dd class="mt-1 font-medium text-slate-800">{{ refundBooking.invoiceStatus || '—' }}</dd></div>
                        <div><dt class="text-slate-500">Invoice total</dt><dd class="mt-1 font-medium text-slate-800">{{ formatMoney(refundBooking.invoiceTotal, refundBooking.invoiceCurrency || 'RM') }}</dd></div>
                        <div><dt class="text-slate-500">Paid</dt><dd class="mt-1 font-medium text-slate-800">{{ formatMoney(refundBooking.invoicePaid, refundBooking.invoiceCurrency || 'RM') }}</dd></div>
                        <div><dt class="text-slate-500">Balance</dt><dd class="mt-1 font-medium text-slate-800">{{ formatMoney(refundBooking.invoiceBalance, refundBooking.invoiceCurrency || 'RM') }}</dd></div>
                        <div><dt class="text-slate-500">Available to request</dt><dd class="mt-1 font-semibold text-amber-800">{{ formatMoney(String(refundableAmount), refundBooking.invoiceCurrency || 'RM') }}</dd></div>
                    </dl>
                    <label class="block border-t border-slate-200 pt-5 text-sm font-semibold text-slate-800">Refund amount ({{ refundBooking.invoiceCurrency || 'MYR' }})
                        <input v-model="refundForm.amount" required type="number" min="0.01" step="0.01" :max="refundableAmount" inputmode="decimal" placeholder="0.00" class="mt-2 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-atlas-500 focus:outline-none">
                        <span v-if="refundForm.errors.amount" class="mt-1 block text-xs font-normal text-rose-700">{{ refundForm.errors.amount }}</span>
                    </label>
                    <label class="block text-sm font-semibold text-slate-800">Reason (optional)<textarea v-model="refundForm.reason" rows="2" maxlength="2000" class="mt-2 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-atlas-500 focus:outline-none" /></label>
                    <div class="flex justify-end gap-3"><button type="button" :disabled="refundForm.processing" class="cursor-pointer rounded-xl border border-slate-300 px-5 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50" @click="closeRefundDialog">Cancel</button><button type="submit" :disabled="refundForm.processing || refundableAmount <= 0" class="cursor-pointer rounded-xl bg-atlas-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-atlas-700 disabled:cursor-not-allowed disabled:opacity-50">{{ refundForm.processing ? 'Saving…' : 'Request refund' }}</button></div>
                </form>
            </TravelFormDialog>

            <div v-if="paymentDialogOpen && selectedPaymentBooking" class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-slate-950/50 p-4" role="presentation" @click.self="closePaymentDialog">
                <section class="my-auto w-full max-w-2xl overflow-hidden rounded-2xl bg-white shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="record-payment-title">
                    <header class="flex items-start justify-between gap-4 border-b border-slate-100 px-6 py-5">
                        <div><h2 id="record-payment-title" class="text-lg font-semibold text-slate-900">Record payment</h2><p class="mt-1 text-sm text-slate-500">{{ selectedPaymentBooking.reference }} · {{ selectedPaymentBooking.travelerName }} · Balance {{ formatMoney(selectedPaymentBooking.invoiceBalance) }}</p></div>
                        <button type="button" aria-label="Close" :disabled="paymentForm.processing" class="grid size-11 shrink-0 cursor-pointer place-items-center rounded-xl bg-slate-100 text-slate-700 transition hover:bg-slate-200 hover:text-slate-950 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 disabled:cursor-default disabled:opacity-40" @click="closePaymentDialog"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" class="size-6"><path d="m6 6 12 12M18 6 6 18" /></svg></button>
                    </header>
                    <form @submit.prevent="submitBookingPayment">
                        <div class="grid gap-4 px-6 py-5 sm:grid-cols-2">
                            <label class="text-sm font-medium text-slate-700">Date *<input v-model="paymentForm.date" required type="date" class="mt-1.5 block w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm"><span v-if="paymentForm.errors.date" class="mt-1 block text-xs text-rose-600">{{ paymentForm.errors.date }}</span></label>
                            <label class="text-sm font-medium text-slate-700">Amount (MYR) *<input v-model="paymentForm.amount" required type="number" min="0.01" step="0.01" :max="selectedPaymentBooking.invoiceBalance || undefined" class="mt-1.5 block w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm"><span v-if="paymentForm.errors.amount" class="mt-1 block text-xs text-rose-600">{{ paymentForm.errors.amount }}</span></label>
                            <label class="text-sm font-medium text-slate-700">Method *<select v-model="paymentForm.method" required class="mt-1.5 block w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm"><option>BANK</option><option>CASH</option><option>CARD</option><option>EFT</option><option>CHEQUE</option><option>OTHER</option></select><span v-if="paymentForm.errors.method" class="mt-1 block text-xs text-rose-600">{{ paymentForm.errors.method }}</span></label>
                            <label class="text-sm font-medium text-slate-700">Bank / transaction reference<input v-model="paymentForm.reference" maxlength="120" class="mt-1.5 block w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm"><span v-if="paymentForm.errors.reference" class="mt-1 block text-xs text-rose-600">{{ paymentForm.errors.reference }}</span></label>
                            <label class="text-sm font-medium text-slate-700 sm:col-span-2">Notes<input v-model="paymentForm.notes" maxlength="1000" class="mt-1.5 block w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm"><span v-if="paymentForm.errors.notes" class="mt-1 block text-xs text-rose-600">{{ paymentForm.errors.notes }}</span></label>
                            <label class="text-sm font-medium text-slate-700 sm:col-span-2">Payment slip (PDF, PNG or JPG; 8 MB maximum) *<input :key="paymentUploadKey" required type="file" accept=".pdf,.png,.jpg,.jpeg" class="mt-1.5 block w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm" @change="paymentForm.proof = ($event.target as HTMLInputElement).files?.[0] ?? null"><span v-if="paymentForm.errors.proof" class="mt-1 block text-xs text-rose-600">{{ paymentForm.errors.proof }}</span></label>
                        </div>
                        <footer class="flex justify-end gap-2 border-t border-slate-100 bg-slate-50 px-6 py-4">
                            <button type="button" :disabled="paymentForm.processing" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-50" @click="closePaymentDialog">Cancel</button>
                            <button type="submit" :disabled="paymentForm.processing" class="rounded-lg bg-atlas-700 px-4 py-2 text-sm font-semibold text-white hover:bg-atlas-800 disabled:opacity-50">{{ paymentForm.processing ? 'Recording…' : 'Record payment' }}</button>
                        </footer>
                    </form>
                </section>
            </div>

            <div v-if="invoiceDialogBooking" class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-slate-950/50 p-4" role="presentation" @click.self="closeInvoiceDialog">
                <section class="my-auto flex max-h-[94vh] w-full max-w-5xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="booking-invoice-title">
                    <header class="flex flex-wrap items-start justify-between gap-4 border-b border-slate-100 px-5 py-4 sm:px-6">
                        <div><h2 id="booking-invoice-title" class="text-lg font-semibold text-slate-900">Invoice {{ invoiceDialogBooking.invoiceNumber || '' }}</h2><p class="mt-1 text-sm text-slate-500">{{ invoiceDialogBooking.reference }} · {{ invoiceDialogBooking.travelerName }} · {{ invoiceDialogBooking.packageName }}</p></div>
                        <button type="button" aria-label="Close" :disabled="invoiceEmail.processing" class="grid size-11 shrink-0 cursor-pointer place-items-center rounded-xl bg-slate-100 text-slate-700 transition hover:bg-slate-200 hover:text-slate-950 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 disabled:cursor-default disabled:opacity-40" @click="closeInvoiceDialog"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" class="size-6"><path d="m6 6 12 12M18 6 6 18" /></svg></button>
                    </header>
                    <div class="flex flex-wrap items-end gap-3 border-b border-slate-100 bg-slate-50 px-5 py-3 sm:px-6">
                        <a :href="`${invoicePreviewUrl}?download=1`" class="rounded-lg bg-atlas-700 px-4 py-2 text-sm font-semibold text-white hover:bg-atlas-800">Download PDF</a>
                        <a v-if="invoiceDialogBooking.invoiceShareUrl" :href="invoiceDialogBooking.invoiceShareUrl" target="_blank" rel="noopener noreferrer" title="Open the same secure invoice page the customer receives." class="rounded-lg border border-atlas-300 bg-white px-4 py-2 text-sm font-semibold text-atlas-800 hover:bg-atlas-50">Customer page</a>
                        <button v-if="invoiceDialogBooking.invoiceShareUrl" type="button" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50" @click="copyInvoiceLink">{{ invoiceLinkCopied ? 'Link copied' : 'Copy customer link' }}</button>
                        <a v-if="invoiceWhatsAppUrl" :href="invoiceWhatsAppUrl" target="_blank" rel="noopener noreferrer" class="rounded-lg border border-emerald-300 bg-white px-4 py-2 text-sm font-semibold text-emerald-800 hover:bg-emerald-50">Open WhatsApp</a>
                        <span v-else class="text-xs text-slate-500">Enter a WhatsApp number to share the invoice link.</span>
                        <label class="min-w-48 flex-1 text-xs font-medium text-slate-600">WhatsApp number<input v-model="invoicePhone" type="tel" maxlength="40" autocomplete="tel" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"></label>
                        <form class="flex min-w-64 flex-1 items-end gap-2" @submit.prevent="emailInvoice">
                            <label class="min-w-40 flex-1 text-xs font-medium text-slate-600">Email invoice<input v-model="invoiceEmail.email" required type="email" maxlength="255" autocomplete="email" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"><span v-if="invoiceEmail.errors.email" class="mt-1 block text-xs text-rose-600">{{ invoiceEmail.errors.email }}</span></label>
                            <button type="submit" :disabled="invoiceEmail.processing || !deliveryConfig.emailAvailable" :title="deliveryConfig.emailAvailable ? '' : 'Configure a company mail sender to enable email delivery.'" class="rounded-lg border border-atlas-300 bg-white px-4 py-2 text-sm font-semibold text-atlas-800 hover:bg-atlas-50 disabled:cursor-not-allowed disabled:opacity-50">{{ invoiceEmail.processing ? 'Sending…' : 'Email PDF' }}</button>
                        </form>
                    </div>
                    <p class="border-b border-slate-100 px-5 py-2 text-xs text-slate-500 sm:px-6">WhatsApp opens a prefilled message with a secure invoice link. Press Send in WhatsApp to deliver it; the link is valid for 30 days.</p>
                    <div class="min-h-0 flex-1 bg-slate-100 p-3 sm:p-4"><iframe :src="invoicePreviewUrl" :title="`Invoice ${invoiceDialogBooking.invoiceNumber || invoiceDialogBooking.reference} PDF preview`" class="h-[58vh] w-full rounded-lg border border-slate-200 bg-white"></iframe></div>
                    <footer class="flex justify-end border-t border-slate-100 px-5 py-3 sm:px-6"><button type="button" :disabled="invoiceEmail.processing" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-50" @click="closeInvoiceDialog">Close</button></footer>
                </section>
            </div>
        </section>
    </AtlasLayout>
</template>
