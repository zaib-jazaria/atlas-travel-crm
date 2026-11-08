<script setup lang="ts">
import ActionIcon from '../../Components/ActionIcon.vue';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';
import TravelFormDialog from '../../Components/Travel/TravelFormDialog.vue';
import { confirmAction } from '../../confirmAction';
import { displayDayMonthYear, submitDayMonthYear } from '../../dateFormat';
import { generateRequestId } from '../../requestId';

interface Booking {
    createdBy: string | null;
    created_at: string | null;
    id: string;
    reference: string;
    status: string;
    latestQuoteStatus: string | null;
    travelers: number;
    total: string;
    financeInvoiceId: string | null;
    paymentAvailable: number;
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
    invoiceLegacyRefundedAmount: string | null;
    invoicePendingRefundAmount: string | null;
    payments: Array<{ paymentNumber: string; amount: string; date: string; method: string; reference: string | null; isAdvance?: boolean }>;
}
interface BookingEditRequest { id: string; bookingId: string; requestedById: string; reason: string; status: string; decisionNote: string | null; created_at: string; reference: string; requesterName: string | null }

const props = defineProps<{
    bookings: { data: Booking[]; total: number; prev_page_url: string | null; next_page_url: string | null };
    search: string;
    attention: 'sync-error' | 'edit-requests' | null;
    summary: { quotations: number; confirmed: number; invoicesWithBalance: number };
    canCreateBooking: boolean;
    canRefundBooking: boolean;
    canRetryInvoice: boolean;
    deliveryConfig: { emailAvailable: boolean; whatsappAvailable: boolean };
    editRequests: BookingEditRequest[];
    canApproveBookingEdits: boolean;
    currentUserId: string;
}>();
const page = usePage();

let bookingRefreshTimer: ReturnType<typeof setInterval> | null = null;
let bookingRefreshInProgress = false;

onMounted(() => {
    bookingRefreshTimer = window.setInterval(() => {
        if (document.visibilityState !== 'visible' || bookingRefreshInProgress) {
            return;
        }

        router.reload({
            only: ['bookings'],
            preserveState: true,
            preserveScroll: true,
            onStart: () => { bookingRefreshInProgress = true; },
            onFinish: () => { bookingRefreshInProgress = false; },
        });
    }, 15000);
});

onUnmounted(() => {
    if (bookingRefreshTimer) {
        window.clearInterval(bookingRefreshTimer);
        bookingRefreshTimer = null;
    }
});

const query = ref(props.search);
watch(() => props.search, (search) => { query.value = search; });
const acceptanceLink = ref('');
const copied = ref(false);
const sendDialogOpen = ref(false);
const selectedBooking = ref<Booking | null>(null);
const bookingDetails = ref<Booking | null>(null);
const requestedEditBooking = ref<Booking | null>(null);
const editRequestForm = useForm({ reason: '' });
const editDecisionForm = useForm({ decision: '', note: '' });
type Passenger = { id: string; fullName: string; category: string; visaStatus: string; roomId: string | null };
const passengerBooking = ref<Booking | null>(null);
const passengerRows = ref<Passenger[]>([]);
const passengerRooms = ref<Array<{ id: string; label: string; capacity: number }>>([]);
const passengerLoading = ref(false);
const passengerError = ref('');
const canManagePassenger = ref(false);
const passengerForm = useForm({ fullName: '', category: 'ADULT', gender: '', dateOfBirth: '', nationality: '', visaStatus: 'NOT_REQUIRED', passportChecked: false, visaDocsChecked: false, ticketChecked: false, notes: '', roomId: '' });
async function refreshPassengers(booking: Booking) {
    passengerLoading.value = true;
    passengerError.value = '';
    try {
        const response = await fetch(`/travel/bookings/${booking.id}/passengers/data`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (!response.ok) throw new Error('Passenger details could not be loaded.');
        const data = await response.json() as { passengers: Passenger[]; rooms: Array<{ id: string; label: string; capacity: number }>; canManage: boolean };
        passengerRows.value = data.passengers;
        passengerRooms.value = data.rooms;
        canManagePassenger.value = data.canManage;
    } catch (error) {
        passengerError.value = error instanceof Error ? error.message : 'Passenger details could not be loaded.';
    } finally { passengerLoading.value = false; }
}
function openPassengers(booking: Booking) {
    passengerBooking.value = booking;
    passengerForm.reset();
    passengerForm.clearErrors();
    void refreshPassengers(booking);
}
function savePassenger() {
    if (!passengerBooking.value) return;
    const booking = passengerBooking.value;
    passengerForm.transform((data) => ({ ...data, dateOfBirth: data.dateOfBirth || null, nationality: data.nationality || null, roomId: data.roomId || null }));
    passengerForm.post(`/travel/bookings/${booking.id}/passengers`, {
        preserveScroll: true,
        onSuccess: () => { passengerForm.reset(); void refreshPassengers(booking); },
    });
}
const bookingEditRequests = (bookingId: string) => props.editRequests.filter((item) => item.bookingId === bookingId);
function requestBookingEdit() {
    if (!requestedEditBooking.value) return;
    editRequestForm.post(`/travel/bookings/${requestedEditBooking.value.id}/edit-requests`, {
        preserveScroll: true,
        onSuccess: () => { requestedEditBooking.value = null; editRequestForm.reset(); },
    });
}
function decideBookingEdit(request: BookingEditRequest, decision: 'APPROVED' | 'REJECTED') {
    editDecisionForm.decision = decision;
    editDecisionForm.post(`/travel/booking-edit-requests/${request.id}/decision`, { preserveScroll: true });
}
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
const paymentForm = useForm({ requestId: generateRequestId(), date: '', amount: '', method: 'EFT', reference: '', notes: '', proof: null as File | null });
const refundBooking = ref<Booking | null>(null);
const refundForm = useForm({ requestId: generateRequestId(), amount: '', reason: '' });
function remainingRefundAmount(booking: Booking): number {
    const paidCents = Math.round(Number(booking.invoicePaid ?? 0) * 100);
    const approvedCents = Math.round((Number(booking.invoiceRefundedAmount ?? 0) + Number(booking.invoiceLegacyRefundedAmount ?? 0)) * 100);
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
watch(() => (page.props.flash as { openBookingId?: string; openInvoiceBookingId?: string; quoteUrl?: string } | undefined), (flash) => {
    const booking = props.bookings.data.find((item) => item.id === (flash?.openInvoiceBookingId || flash?.openBookingId));
    if (booking) {
        bookingDetails.value = booking;
        if (flash?.openInvoiceBookingId && booking.financeInvoiceId) openInvoiceDialog(booking);
        if (flash?.quoteUrl) {
            openSendDialog(booking);
            acceptanceLink.value = flash.quoteUrl;
        }
    }
}, { immediate: true });

const formatDate = (value: string | null) => displayDayMonthYear(value) || 'Date to be confirmed';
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

function openBookingDetails(booking: Booking) {
    bookingDetails.value = booking;
}
watch(() => props.bookings.data, (rows) => {
    if (bookingDetails.value) bookingDetails.value = rows.find((row) => row.id === bookingDetails.value?.id) ?? null;
    if (invoiceDialogBooking.value) invoiceDialogBooking.value = rows.find((row) => row.id === invoiceDialogBooking.value?.id) ?? null;
});

function closeBookingDetails() {
    bookingDetails.value = null;
}

function whatsappUrl(booking: Booking): string | null {
    const phone = booking.travelerPhone?.replace(/\D/g, '');
    if (!phone) return null;
    const message = `Hello ${booking.travelerName}, regarding your ${booking.reference} booking for ${booking.packageName}.`;
    return `https://wa.me/${phone}?text=${encodeURIComponent(message)}`;
}

function openSendDialog(booking: Booking, preferredChannel: 'whatsapp' | null = null) {
    selectedBooking.value = booking;
    quoteForm.reset();
    quoteForm.clearErrors();
    quoteForm.customerEmail = booking.travelerEmail ?? '';
    quoteForm.customerPhone = booking.travelerPhone ?? '';
    quoteForm.channels = preferredChannel ? [preferredChannel] : [];
    acceptanceLink.value = '';
    copied.value = false;
    deliveryResult.value = { sent: [], failed: [] };
    whatsappPrepared.value = false;
    whatsappShareUrl.value = '';
    sendDialogOpen.value = true;
}
function copyQuoteLink(booking: Booking) {
    openSendDialog(booking);
}
function emailQuote(booking: Booking) {
    openSendDialog(booking);
    quoteForm.channels = props.deliveryConfig.emailAvailable ? ['email'] : [];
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
    paymentForm.requestId = generateRequestId();
    paymentForm.date = displayDayMonthYear(todayInMalaysia());
    paymentForm.method = 'EFT';
    paymentDialogOpen.value = true;
}

function openRefundDialog(booking: Booking): void {
    refundBooking.value = booking;
    refundForm.reset();
    refundForm.clearErrors();
    refundForm.requestId = generateRequestId();
}

function closeRefundDialog(): void {
    if (refundForm.processing) return;
    refundBooking.value = null;
    refundForm.reset();
    refundForm.clearErrors();
}

function saveRefundRequest(): void {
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
    paymentForm.transform((data) => ({ ...data, date: submitDayMonthYear(data.date) }));
    paymentForm.post(`/travel/payments/bookings/${selectedPaymentBooking.value.id}`, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            paymentDialogOpen.value = false;
            selectedPaymentBooking.value = null;
            paymentForm.reset();
            paymentForm.requestId = generateRequestId();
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
            <div v-if="props.attention === 'edit-requests'" class="flex flex-wrap items-center justify-between gap-3 border-b border-amber-200 bg-amber-50 px-5 py-3 text-sm text-amber-900">
                <span>Bookings with pending edit requests. Open a booking to review the reason and approve or reject it.</span>
                <Link href="/modules/travel/bookings" class="font-semibold text-atlas-700 hover:underline">Show all bookings</Link>
            </div>

            <form class="flex flex-wrap gap-2 border-b border-slate-100 px-5 py-3" @submit.prevent="searchBookings">
                <label for="booking-search" class="sr-only">Search bookings and quotations</label>
                <input id="booking-search" v-model="query" type="search" maxlength="100" placeholder="Search bookings and quotations" class="w-full rounded-lg border border-slate-300 px-3.5 py-2 text-sm sm:max-w-sm">
                <button class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Search</button>
                <button v-if="query || props.search" type="button" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="query = ''; searchBookings()">Clear</button>
            </form>

            <div class="overflow-x-auto">
                <table class="w-full min-w-[1120px] text-left text-sm">
                    <thead class="border-b border-slate-200 bg-slate-50/80 text-[10px] font-semibold uppercase tracking-wide text-slate-500">
                        <tr>
                            <th class="px-5 py-3">Quote / booking</th><th class="px-4 py-3">Traveler</th><th class="px-4 py-3">Package / departure</th><th class="px-4 py-3">Status</th><th class="px-4 py-3">Total</th><th class="px-4 py-3">Finance invoice</th><th class="px-4 py-3">Balance</th><th class="px-4 py-3">Created by</th><th class="px-4 py-3">Created at</th><th class="px-5 py-3">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr v-for="booking in bookings.data" :key="booking.id" class="align-middle hover:bg-slate-50/60">
                            <td class="px-5 py-3"><button type="button" class="cursor-pointer font-medium text-atlas-700 hover:underline focus-visible:rounded focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500" @click="openBookingDetails(booking)">{{ booking.reference }}</button><span class="mt-1 block text-xs text-slate-500">{{ booking.salesName || '—' }}</span></td>
                            <td class="px-4 py-3"><span class="block font-medium text-slate-700">{{ booking.travelerName }}</span><span class="mt-1 block text-xs text-slate-500">{{ booking.travelerPhone || booking.travelerEmail || 'No contact details' }}</span></td>
                            <td class="px-4 py-3"><span class="block font-medium text-slate-700">{{ booking.packageName }}</span><span class="mt-1 block text-xs text-slate-500">{{ formatDate(booking.departureDate) }} · {{ booking.travelers }} pax</span></td>
                            <td class="px-4 py-3"><span class="inline-flex min-w-24 flex-col items-center rounded-full px-2.5 py-1 text-xs font-medium leading-tight text-center" :class="statusTone(booking)"><template v-if="booking.latestQuoteStatus === 'LINK_READY'"><span>Quote link</span><span>ready</span></template><template v-else>{{ statusLabel(booking) }}</template></span><span v-if="booking.financeSyncError" class="mt-1 block text-xs text-rose-600" :title="booking.financeSyncError">Invoice needs attention</span></td>
                            <td class="whitespace-nowrap px-4 py-3 font-medium text-slate-800">{{ formatMoney(booking.total) }}</td>
                            <td class="px-4 py-3"><template v-if="booking.financeInvoiceId"><span class="font-semibold text-slate-700">{{ booking.invoiceNumber || 'Invoice issued' }}</span><span class="mt-1 block text-xs text-slate-500">Due {{ formatDate(booking.invoiceDueDate) }}</span></template><span v-else class="text-slate-400">—</span></td>
                            <td class="whitespace-nowrap px-4 py-3 font-medium text-slate-700">{{ formatMoney(booking.financeInvoiceId ? booking.invoiceBalance : booking.paymentAvailable, booking.invoiceCurrency || 'RM') }}</td>
                            <td class="px-4 py-3">{{ booking.createdBy || '—' }}</td>
                            <td class="whitespace-nowrap px-4 py-3">{{ displayDayMonthYear(booking.created_at) || '—' }}</td>
                            <td class="px-5 py-3"><button type="button" class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:border-atlas-300 hover:bg-atlas-50 hover:text-atlas-800" @click="openBookingDetails(booking)">View details &amp; Actions</button></td>
                        </tr>
                        <tr v-if="bookings.data.length === 0"><td colspan="10" class="px-5 py-14 text-center text-sm text-slate-500">No bookings or quotations match your search.</td></tr>
                    </tbody>
                </table>
            </div>

            <div v-if="bookingDetails" class="fixed inset-0 z-40 flex items-center justify-center overflow-y-auto bg-slate-950/50 p-3 sm:p-6" role="presentation" @click.self="closeBookingDetails">
                <section class="my-auto flex max-h-[94vh] w-full max-w-5xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="booking-details-title">
                    <header class="flex items-start justify-between gap-4 border-b border-slate-100 px-5 py-4 sm:px-6">
                        <div><h2 id="booking-details-title" class="text-lg font-semibold text-slate-900">Booking {{ bookingDetails.reference }}</h2><p class="mt-1 text-sm text-slate-500">{{ bookingDetails.travelerName }} · {{ bookingDetails.packageName }}</p></div>
                        <button type="button" aria-label="Close booking details" class="grid size-10 shrink-0 place-items-center rounded-xl bg-slate-100 text-slate-700 hover:bg-slate-200" @click="closeBookingDetails"><span aria-hidden="true" class="text-xl">×</span></button>
                    </header>
                    <div class="min-h-0 flex-1 space-y-6 overflow-y-auto px-5 py-5 sm:px-6">
                        <section>
                            <h3 class="mb-3 text-sm font-semibold text-slate-900">Booking details</h3>
                            <dl class="grid gap-4 rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm sm:grid-cols-3">
                                <div><dt class="text-xs text-slate-500">Status</dt><dd class="mt-1 font-medium text-slate-900">{{ statusLabel(bookingDetails) }}</dd></div>
                                <div><dt class="text-xs text-slate-500">Traveler</dt><dd class="mt-1 font-medium text-slate-900">{{ bookingDetails.travelerName }}</dd></div>
                                <div><dt class="text-xs text-slate-500">Contact</dt><dd class="mt-1 font-medium text-slate-900">{{ bookingDetails.travelerPhone || '—' }}<span class="block text-xs font-normal text-slate-600">{{ bookingDetails.travelerEmail || '—' }}</span></dd></div>
                                <div><dt class="text-xs text-slate-500">Package</dt><dd class="mt-1 font-medium text-slate-900">{{ bookingDetails.packageName }}</dd></div>
                                <div><dt class="text-xs text-slate-500">Destination / departure</dt><dd class="mt-1 font-medium text-slate-900">{{ bookingDetails.destination || '—' }} · {{ formatDate(bookingDetails.departureDate) }}</dd></div>
                                <div><dt class="text-xs text-slate-500">Travelers / salesperson</dt><dd class="mt-1 font-medium text-slate-900">{{ bookingDetails.travelers }} travelers · {{ bookingDetails.salesName || '—' }}</dd></div>
                                <div><dt class="text-xs text-slate-500">Created by</dt><dd class="mt-1 font-medium text-slate-900">{{ bookingDetails.createdBy || '—' }}</dd></div>
                                <div><dt class="text-xs text-slate-500">Created at</dt><dd class="mt-1 font-medium text-slate-900">{{ displayDayMonthYear(bookingDetails.created_at) || '—' }}</dd></div>
                            </dl>
                        </section>
                        <section>
                            <div class="mb-3 flex items-center justify-between"><h3 class="text-sm font-semibold text-slate-900">Invoice and payments</h3><span v-if="bookingDetails.invoiceStatus" class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-700">{{ bookingDetails.invoiceStatus }}</span></div>
                            <div v-if="bookingDetails.financeInvoiceId" class="grid gap-3 rounded-xl border border-slate-200 p-4 text-sm sm:grid-cols-3">
                                <div><p class="text-xs text-slate-500">Invoice</p><p class="mt-1 font-semibold text-slate-900">{{ bookingDetails.invoiceNumber || 'Invoice issued' }}</p></div>
                                <div><p class="text-xs text-slate-500">Invoice date / due</p><p class="mt-1 font-medium text-slate-900">{{ formatDate(bookingDetails.invoiceDate) }} / {{ formatDate(bookingDetails.invoiceDueDate) }}</p></div>
                                <div><p class="text-xs text-slate-500">Invoice value</p><p class="mt-1 font-medium text-slate-900">{{ formatMoney(bookingDetails.invoiceTotal, bookingDetails.invoiceCurrency || 'RM') }}</p></div>
                            </div>
                            <p v-else class="rounded-xl border border-dashed border-slate-300 p-4 text-sm text-slate-500">No finance invoice has been created yet. Remaining booking balance: <span class="font-semibold text-slate-700">{{ formatMoney(bookingDetails.paymentAvailable, 'RM') }}</span></p>
                            <div class="mt-3 overflow-x-auto rounded-xl border border-slate-200">
                                <table class="w-full min-w-[560px] text-left text-sm">
                                    <thead class="bg-slate-50 text-xs font-semibold text-slate-600"><tr><th class="px-4 py-2.5">Receipt</th><th class="px-4 py-2.5">Date</th><th class="px-4 py-2.5">Method / reference</th><th class="px-4 py-2.5 text-right">Amount</th></tr></thead>
                                    <tbody class="divide-y divide-slate-100"><tr v-for="payment in bookingDetails.payments" :key="payment.paymentNumber"><td class="px-4 py-2.5 font-medium">{{ payment.paymentNumber }}<span v-if="payment.isAdvance" class="block text-xs font-normal text-atlas-700">Booking advance</span></td><td class="px-4 py-2.5">{{ formatDate(payment.date) }}</td><td class="px-4 py-2.5">{{ payment.method }}<span v-if="payment.reference" class="block text-xs text-slate-500">{{ payment.reference }}</span></td><td class="px-4 py-2.5 text-right font-medium">{{ formatMoney(payment.amount, bookingDetails.invoiceCurrency || 'RM') }}</td></tr><tr v-if="bookingDetails.payments.length === 0"><td colspan="4" class="px-4 py-5 text-center text-sm text-slate-500">No payments recorded yet.</td></tr></tbody>
                                </table>
                            </div>
                        </section>
                        <section>
                            <div class="mb-3 flex flex-wrap items-center justify-between gap-2"><h3 class="text-sm font-semibold text-slate-900">Actions</h3><p class="text-sm font-semibold text-slate-700">{{ bookingDetails.financeInvoiceId ? 'Invoice balance:' : 'Booking balance:' }} {{ formatMoney(bookingDetails.financeInvoiceId ? bookingDetails.invoiceBalance : bookingDetails.paymentAvailable, bookingDetails.invoiceCurrency || 'RM') }}</p></div>
                            <div class="flex flex-wrap gap-2">
                                <Link v-if="canCreateBooking && bookingDetails.status === 'QUOTED' && (bookingDetails.latestQuoteStatus !== 'ACCEPTED' || bookingEditRequests(bookingDetails.id).some((item) => item.status === 'APPROVED' && item.requestedById === currentUserId))" :href="`/travel/bookings/${bookingDetails.id}/edit`" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Edit Booking</Link>
                                <span v-else-if="canCreateBooking && bookingDetails.status === 'QUOTED' && bookingEditRequests(bookingDetails.id).some((item) => item.status === 'PENDING')" class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm font-medium text-amber-800">Edit approval pending</span>
                                <button v-else-if="canCreateBooking && bookingDetails.status === 'QUOTED' && bookingDetails.latestQuoteStatus === 'ACCEPTED'" type="button" class="rounded-lg border border-amber-300 px-3 py-2 text-sm font-medium text-amber-800 hover:bg-amber-50" @click="requestedEditBooking = bookingDetails; editRequestForm.clearErrors()">Request edit approval</button>
                                <button v-if="bookingDetails.status === 'QUOTED' && bookingDetails.latestQuoteStatus !== 'ACCEPTED' && canCreateBooking && bookingDetails.travelerPhone" type="button" class="rounded-lg border border-emerald-300 px-3 py-2 text-sm font-medium text-emerald-800 hover:bg-emerald-50" @click="openSendDialog(bookingDetails, 'whatsapp')">WhatsApp</button>
                                <a v-if="bookingDetails.status !== 'QUOTED' && whatsappUrl(bookingDetails)" :href="whatsappUrl(bookingDetails) || undefined" target="_blank" rel="noopener noreferrer" class="rounded-lg border border-emerald-300 px-3 py-2 text-sm font-medium text-emerald-800 hover:bg-emerald-50">WhatsApp</a>
                                <button v-if="bookingDetails.status === 'QUOTED' && bookingDetails.latestQuoteStatus !== 'ACCEPTED' && canCreateBooking" type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium hover:bg-slate-50" @click="copyQuoteLink(bookingDetails)">Copy link</button>
                                <button v-if="bookingDetails.status === 'QUOTED' && bookingDetails.latestQuoteStatus !== 'ACCEPTED' && canCreateBooking" type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium hover:bg-slate-50" @click="emailQuote(bookingDetails)">Email</button>
                                <button v-if="canCreateBooking && ['QUOTED', 'CONFIRMED'].includes(bookingDetails.status) && bookingDetails.paymentAvailable > 0" type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium hover:bg-slate-50" @click="openPaymentDialog(bookingDetails)">{{ bookingDetails.financeInvoiceId ? 'Record payment' : 'Record advance payment' }}</button>
                                <button v-if="bookingDetails.status === 'QUOTED' && canCreateBooking" type="button" :disabled="bookingDetails.latestQuoteStatus !== 'ACCEPTED'" :title="bookingDetails.latestQuoteStatus === 'ACCEPTED' ? 'Confirm booking and create invoice' : 'The customer must accept the latest quotation first'" class="rounded-lg border border-emerald-300 px-3 py-2 text-sm font-medium text-emerald-800 hover:bg-emerald-50 disabled:cursor-not-allowed disabled:opacity-50" @click="confirmBooking(bookingDetails)">Confirm booking</button>
                                <button v-if="bookingDetails.latestQuoteStatus === 'ACCEPTED'" type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium hover:bg-slate-50" @click="openAcceptedQuote(bookingDetails)">Accepted quotation PDF</button>
                                <button v-if="bookingDetails.financeInvoiceId" type="button" class="rounded-lg border border-atlas-300 px-3 py-2 text-sm font-semibold text-atlas-800 hover:bg-atlas-50" @click="openInvoiceDialog(bookingDetails)">View / send invoice</button>
                                <button v-if="bookingDetails.status === 'CONFIRMED' && bookingDetails.financeInvoiceId && canRefundBooking && remainingRefundAmount(bookingDetails) > 0" type="button" class="rounded-lg border border-amber-300 px-3 py-2 text-sm font-medium text-amber-800 hover:bg-amber-50" @click="openRefundDialog(bookingDetails)">Request refund</button>
                                <button v-if="bookingDetails.status === 'CONFIRMED'" type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="openPassengers(bookingDetails)">Passengers</button>
                                <button v-if="bookingDetails.financeSyncError && canRetryInvoice" type="button" class="rounded-lg border border-rose-300 px-3 py-2 text-sm font-medium text-rose-700 hover:bg-rose-50" @click="router.post(`/travel/bookings/${bookingDetails.id}/retry-invoice`, {}, { preserveScroll: true })">Retry invoice creation</button>
                            </div>
                            <p v-if="bookingDetails.financeSyncError" class="mt-3 rounded-lg bg-rose-50 px-3 py-2 text-sm text-rose-700">Invoice sync needs attention: {{ bookingDetails.financeSyncError }}</p>
                            <div v-if="bookingEditRequests(bookingDetails.id).length" class="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-950">
                                <p class="font-semibold">Booking edit requests</p>
                                <div v-for="request in bookingEditRequests(bookingDetails.id)" :key="request.id" class="mt-2 border-t border-amber-200 pt-2">
                                    <p>{{ request.requesterName || 'Staff' }} · {{ request.status }} · {{ request.reason }}</p>
                                    <p v-if="request.decisionNote" class="text-xs">Decision: {{ request.decisionNote }}</p>
                                    <div v-if="canApproveBookingEdits && request.status === 'PENDING' && request.requestedById !== currentUserId" class="mt-2 flex gap-2">
                                        <button type="button" class="rounded-lg bg-emerald-700 px-3 py-1.5 text-white" @click="decideBookingEdit(request, 'APPROVED')">Approve</button>
                                        <button type="button" class="rounded-lg bg-rose-700 px-3 py-1.5 text-white" @click="decideBookingEdit(request, 'REJECTED')">Reject</button>
                                    </div>
                                </div>
                            </div>
                            <p v-if="bookingDetails.invoiceShareUrl" class="mt-3 text-xs text-slate-500">The invoice popup includes a customer link, WhatsApp handoff and email option. WhatsApp requires staff to press Send; opening WhatsApp alone does not confirm delivery.</p>
                        </section>
                    </div>
                    <footer class="flex justify-end border-t border-slate-100 px-5 py-3 sm:px-6"><button type="button" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="closeBookingDetails">Close</button></footer>
                </section>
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

            <div v-if="requestedEditBooking" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4" @click.self="requestedEditBooking = null">
                <section class="w-full max-w-2xl rounded-2xl bg-white p-6 shadow-2xl" role="dialog" aria-modal="true" aria-label="Request booking edit">
                    <h2 class="text-lg font-semibold text-slate-900">Request to edit {{ requestedEditBooking.reference }}</h2>
                    <p class="mt-1 text-sm text-slate-600">A superior must approve changes to a customer-accepted quotation. The customer will need to accept the revised quotation before an invoice can be created.</p>
                    <form class="mt-5" @submit.prevent="requestBookingEdit">
                        <label class="block text-sm font-medium text-slate-700">Reason for edit *<textarea v-model="editRequestForm.reason" required minlength="10" maxlength="2000" rows="4" class="mt-2 w-full rounded-xl border border-slate-300 p-3 text-sm" placeholder="Explain the change needed for this booking"></textarea></label>
                        <p v-if="editRequestForm.errors.reason" class="mt-1 text-sm text-rose-700">{{ editRequestForm.errors.reason }}</p>
                        <div class="mt-5 flex justify-end gap-2"><button type="button" class="rounded-lg border border-slate-300 px-4 py-2" @click="requestedEditBooking = null">Cancel</button><button :disabled="editRequestForm.processing" class="rounded-lg bg-atlas-700 px-4 py-2 font-semibold text-white disabled:opacity-50">Send for approval</button></div>
                    </form>
                </section>
            </div>

            <div v-if="passengerBooking" class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-slate-950/50 p-4" @click.self="passengerBooking = null">
                <section class="my-auto max-h-[94vh] w-full max-w-4xl overflow-y-auto rounded-2xl bg-white p-6 shadow-2xl" role="dialog" aria-modal="true" aria-label="Booking passengers">
                    <div class="flex items-start justify-between gap-3"><div><h2 class="text-lg font-semibold text-slate-900">Passengers · {{ passengerBooking.reference }}</h2><p class="text-sm text-slate-600">{{ passengerRows.length }} of {{ passengerBooking.travelers }} passenger records</p></div><button type="button" class="rounded-lg border border-slate-300 px-3 py-2" @click="passengerBooking = null">Close</button></div>
                    <p v-if="passengerLoading" class="mt-5 text-sm text-slate-600">Loading passengers…</p><p v-if="passengerError" class="mt-5 text-sm text-rose-700">{{ passengerError }}</p>
                    <div v-if="!passengerLoading && !passengerError" class="mt-5">
                        <div class="overflow-x-auto rounded-xl border border-slate-200"><table class="w-full text-left text-sm"><thead class="bg-slate-50"><tr><th class="p-3">Name</th><th class="p-3">Category</th><th class="p-3">Visa</th></tr></thead><tbody><tr v-for="row in passengerRows" :key="row.id" class="border-t border-slate-100"><td class="p-3">{{ row.fullName }}</td><td class="p-3">{{ row.category }}</td><td class="p-3">{{ row.visaStatus }}</td></tr><tr v-if="!passengerRows.length"><td colspan="3" class="p-5 text-center text-slate-500">No passenger details entered yet.</td></tr></tbody></table></div>
                        <form v-if="canManagePassenger && passengerRows.length < passengerBooking.travelers" class="mt-5 rounded-xl border border-slate-200 p-4" @submit.prevent="savePassenger">
                            <h3 class="font-semibold text-slate-900">Add passenger</h3>
                            <div class="mt-3 grid gap-3 sm:grid-cols-2"><label class="text-sm">Full name *<input v-model="passengerForm.fullName" required minlength="2" maxlength="160" class="mt-1 w-full rounded-lg border border-slate-300 p-2"></label><label class="text-sm">Category *<select v-model="passengerForm.category" class="mt-1 w-full rounded-lg border border-slate-300 p-2"><option value="ADULT">Adult</option><option value="CHILD">Child</option><option value="INFANT">Infant</option></select></label><label class="text-sm">Date of birth<input v-model="passengerForm.dateOfBirth" type="date" class="mt-1 w-full rounded-lg border border-slate-300 p-2"></label><label class="text-sm">Gender<input v-model="passengerForm.gender" maxlength="20" class="mt-1 w-full rounded-lg border border-slate-300 p-2"></label><label class="text-sm">Nationality (two-letter code)<input v-model="passengerForm.nationality" maxlength="2" class="mt-1 w-full rounded-lg border border-slate-300 p-2"></label><label class="text-sm">Visa status<select v-model="passengerForm.visaStatus" class="mt-1 w-full rounded-lg border border-slate-300 p-2"><option value="NOT_REQUIRED">Not required</option><option value="PENDING_DOCS">Pending documents</option><option value="SUBMITTED">Submitted</option><option value="APPROVED">Approved</option><option value="REJECTED">Rejected</option></select></label><label class="text-sm">Room<select v-model="passengerForm.roomId" class="mt-1 w-full rounded-lg border border-slate-300 p-2"><option value="">Not assigned</option><option v-for="room in passengerRooms" :key="room.id" :value="room.id">{{ room.label }} · {{ room.capacity }} beds</option></select></label><label class="text-sm">Notes<textarea v-model="passengerForm.notes" maxlength="2000" class="mt-1 w-full rounded-lg border border-slate-300 p-2"></textarea></label></div>
                            <div class="mt-3 flex flex-wrap gap-4 text-sm"><label><input v-model="passengerForm.passportChecked" type="checkbox"> Passport checked</label><label><input v-model="passengerForm.visaDocsChecked" type="checkbox"> Visa documents checked</label><label><input v-model="passengerForm.ticketChecked" type="checkbox"> Ticket checked</label></div>
                            <p v-for="(message, field) in passengerForm.errors" :key="field" class="mt-2 text-sm text-rose-700">{{ message }}</p>
                            <button :disabled="passengerForm.processing" class="mt-4 rounded-lg bg-atlas-700 px-4 py-2 font-semibold text-white disabled:opacity-50">Save passenger</button>
                        </form>
                    </div>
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
                        <button type="button" :disabled="quoteForm.processing" class="rounded-lg border border-atlas-200 bg-white px-4 py-2 text-sm font-semibold text-atlas-800 hover:bg-atlas-50 disabled:opacity-50" @click="acceptanceLink ? copyAcceptanceLink() : createOrSendQuote([], true)">{{ acceptanceLink ? (copied ? 'Copied' : 'Copy link') : 'Create & copy link' }}</button>
                        <button type="button" :disabled="quoteForm.processing || quoteForm.channels.length === 0" class="rounded-lg bg-atlas-700 px-4 py-2 text-sm font-semibold text-white hover:bg-atlas-800 disabled:cursor-not-allowed disabled:opacity-50" @click="createOrSendQuote(quoteForm.channels)">{{ quoteForm.processing ? 'Preparing…' : quoteForm.channels.includes('whatsapp') ? (quoteForm.channels.includes('email') ? 'Email & open WhatsApp' : 'Open WhatsApp') : 'Send quotation' }}</button>
                    </footer>
                </section>
            </div>

            <TravelFormDialog v-if="refundBooking" title="Refund booking" :busy="refundForm.processing" @close="closeRefundDialog">
                <form class="space-y-5" @submit.prevent="saveRefundRequest">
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
                    <p class="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900">This request will appear as pending for Finance approval. Approval issues a customer credit note; the cash refund is handled separately.</p>
                    <div class="flex justify-end gap-3"><button type="button" :disabled="refundForm.processing" class="cursor-pointer rounded-xl border border-slate-300 px-5 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50" @click="closeRefundDialog">Cancel</button><button type="submit" :disabled="refundForm.processing || refundableAmount <= 0" class="cursor-pointer rounded-xl bg-atlas-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-atlas-700 disabled:cursor-not-allowed disabled:opacity-50">{{ refundForm.processing ? 'Saving…' : 'Request refund' }}</button></div>
                </form>
            </TravelFormDialog>

            <div v-if="paymentDialogOpen && selectedPaymentBooking" class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-slate-950/50 p-4" role="presentation" @click.self="closePaymentDialog">
                <section class="my-auto w-full max-w-2xl overflow-hidden rounded-2xl bg-white shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="record-payment-title">
                    <header class="flex items-start justify-between gap-4 border-b border-slate-100 px-6 py-5">
                        <div><h2 id="record-payment-title" class="text-lg font-semibold text-slate-900">{{ selectedPaymentBooking.financeInvoiceId ? 'Record payment' : 'Record advance payment' }}</h2><p class="mt-1 text-sm text-slate-500">{{ selectedPaymentBooking.reference }} · {{ selectedPaymentBooking.travelerName }} · Available {{ formatMoney(selectedPaymentBooking.paymentAvailable) }}</p></div>
                        <button type="button" aria-label="Close" :disabled="paymentForm.processing" class="grid size-11 shrink-0 cursor-pointer place-items-center rounded-xl bg-slate-100 text-slate-700 transition hover:bg-slate-200 hover:text-slate-950 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 disabled:cursor-default disabled:opacity-40" @click="closePaymentDialog"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" class="size-6"><path d="m6 6 12 12M18 6 6 18" /></svg></button>
                    </header>
                    <form @submit.prevent="submitBookingPayment">
                        <p v-if="!selectedPaymentBooking.financeInvoiceId" class="px-6 pt-5 text-sm text-slate-600">This records money already received as an advance against the booking. It will be applied to the Finance invoice after the quotation is accepted and the booking is confirmed.</p>
                        <div class="grid gap-4 px-6 py-5 sm:grid-cols-2">
                            <label class="text-sm font-medium text-slate-700">Date *<input v-model="paymentForm.date" required type="text" inputmode="numeric" placeholder="DD/MM/YYYY" maxlength="10" class="mt-1.5 block w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm"><span v-if="paymentForm.errors.date" class="mt-1 block text-xs text-rose-600">{{ paymentForm.errors.date }}</span></label>
                            <label class="text-sm font-medium text-slate-700">Amount (MYR) *<input v-model="paymentForm.amount" required type="number" min="0.01" step="0.01" :max="selectedPaymentBooking.paymentAvailable" class="mt-1.5 block w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm"><span v-if="paymentForm.errors.amount" class="mt-1 block text-xs text-rose-600">{{ paymentForm.errors.amount }}</span></label>
                            <label class="text-sm font-medium text-slate-700">Method *<select v-model="paymentForm.method" required class="mt-1.5 block w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm"><option>EFT</option><option>CASH</option><option>CARD</option><option>CHEQUE</option><option>OTHER</option></select><span v-if="paymentForm.errors.method" class="mt-1 block text-xs text-rose-600">{{ paymentForm.errors.method }}</span></label>
                            <label class="text-sm font-medium text-slate-700">Bank / transaction reference<input v-model="paymentForm.reference" maxlength="120" class="mt-1.5 block w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm"><span v-if="paymentForm.errors.reference" class="mt-1 block text-xs text-rose-600">{{ paymentForm.errors.reference }}</span></label>
                            <label class="text-sm font-medium text-slate-700 sm:col-span-2">Notes<input v-model="paymentForm.notes" maxlength="1000" class="mt-1.5 block w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm"><span v-if="paymentForm.errors.notes" class="mt-1 block text-xs text-rose-600">{{ paymentForm.errors.notes }}</span></label>
                            <label class="text-sm font-medium text-slate-700 sm:col-span-2">Payment slip (PDF, PNG or JPG; 8 MB maximum) *<input :key="paymentUploadKey" required type="file" accept=".pdf,.png,.jpg,.jpeg" class="mt-1.5 block w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm" @change="paymentForm.proof = ($event.target as HTMLInputElement).files?.[0] ?? null"><span v-if="paymentForm.errors.proof" class="mt-1 block text-xs text-rose-600">{{ paymentForm.errors.proof }}</span></label>
                            <p v-if="paymentForm.errors.payment" class="sm:col-span-2 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700">{{ paymentForm.errors.payment }}</p>
                        </div>
                        <footer class="flex justify-end gap-2 border-t border-slate-100 bg-slate-50 px-6 py-4">
                            <button type="button" :disabled="paymentForm.processing" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-50" @click="closePaymentDialog">Cancel</button>
                            <button type="submit" :disabled="paymentForm.processing" class="rounded-lg bg-atlas-700 px-4 py-2 text-sm font-semibold text-white hover:bg-atlas-800 disabled:opacity-50">{{ paymentForm.processing ? 'Recording…' : (selectedPaymentBooking.financeInvoiceId ? 'Record payment' : 'Record advance payment') }}</button>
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
