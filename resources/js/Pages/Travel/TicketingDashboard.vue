<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';
import TravelFormDialog from '../../Components/Travel/TravelFormDialog.vue';
import { displayDayMonthYear } from '../../dateFormat';
import type { SharedPageProps } from '../../types';

type Action = { type: string; label: string; detail: string; count: number; tone: string; recordsUrl: string };
type Month = { label: string; month: string; confirmed: number; quoted: number; cancelled: number; confirmedValue: number; travelers: number };
type RecordRow = { status: string; id: string; reference: string; customerName: string | null; destination: string | null; contact: string | null; date: string; expiresOn: string | null; amount: number | null; href: string };
type RecordPage = { data: RecordRow[]; total: number; current_page: number; last_page: number; from: number | null; to: number | null };
const props = defineProps<{
    access: { enquiries: boolean; bookings: boolean; createEnquiry: boolean; createBooking: boolean };
    actions: Action[];
    outcomes: { won: number; lost: number; inProgress: number };
    bookingTrend: Month[];
    metrics: { confirmedThisMonth: number; confirmedValue: number; travelersThisMonth: number; openQuotes: number };
    period: string;
    asOf: string;
}>();
const page = usePage<SharedPageProps>();
const firstName = computed(() => page.props.auth.user?.name?.trim().split(/\s+/)[0] || 'there');
const money = (amount: number) => `RM ${amount.toLocaleString('en-MY', { maximumFractionDigits: 0 })}`;
const totalOutcomes = computed(() => props.outcomes.won + props.outcomes.lost + props.outcomes.inProgress);
const closedOutcomes = computed(() => props.outcomes.won + props.outcomes.lost);
const winRate = computed(() => closedOutcomes.value ? Math.round(props.outcomes.won / closedOutcomes.value * 100) : null);
const outcomeBackground = computed(() => {
    if (!totalOutcomes.value) return '#e2e8f0';
    const won = props.outcomes.won / totalOutcomes.value * 100;
    const lost = won + props.outcomes.lost / totalOutcomes.value * 100;
    return `conic-gradient(#0d9488 0% ${won}%, #f43f5e ${won}% ${lost}%, #e2e8f0 ${lost}% 100%)`;
});
const bookingPeak = computed(() => Math.max(1, ...props.bookingTrend.flatMap(month => [month.confirmed, month.cancelled])));
const bookingSeries = [
    { key: 'confirmed', label: 'Confirmed', color: 'bg-teal-500' },
    { key: 'cancelled', label: 'Cancelled', color: 'bg-rose-300' },
] as const;
const totalConfirmed = computed(() => props.bookingTrend.reduce((sum, month) => sum + month.confirmed, 0));
const selected = ref<Action | null>(null);
const records = ref<RecordPage | null>(null);
const loading = ref(false);
const error = ref('');
let activeRequest: AbortController | null = null;
async function loadRecords(pageNumber = 1): Promise<void> {
    if (!selected.value) return;
    activeRequest?.abort();
    const controller = new AbortController();
    activeRequest = controller;
    loading.value = true;
    error.value = '';
    try {
        const response = await fetch(`${selected.value.recordsUrl}?page=${pageNumber}`, {
            headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: controller.signal,
        });
        if (!response.ok || !response.headers.get('content-type')?.includes('application/json')) throw new Error('Unable to load records.');
        const result: RecordPage = await response.json();
        if (activeRequest === controller) records.value = result;
    } catch {
        if (!controller.signal.aborted) error.value = 'We could not load these records. Please try again.';
    } finally {
        if (activeRequest === controller) loading.value = false;
    }
}
function openRecords(action: Action): void {
    selected.value = action;
    records.value = null;
    void loadRecords();
}
function closeRecords(): void {
    activeRequest?.abort();
    activeRequest = null;
    selected.value = null;
    records.value = null;
    loading.value = false;
}
onBeforeUnmount(() => activeRequest?.abort());
</script>

<template>
    <AtlasLayout>
        <Head title="Ticketing & tours · Dashboard" />
        <div class="mx-auto max-w-[1600px] space-y-4 pb-8">
            <header class="flex flex-wrap items-end justify-between gap-4 px-1 pb-2">
                <div>
                    <p class="text-sm font-medium text-atlas-600">{{ page.props.atlas.company?.name || 'Ticketing & tours' }}</p>
                    <h1 class="mt-1 text-[28px] font-semibold tracking-tight text-slate-950">Your next great journey starts here, {{ firstName }}.</h1>
                    <p class="mt-1 text-sm text-slate-500">Follow up on new leads, keep bookings moving, and see how your bookings are doing.</p>
                    <p class="mt-3 inline-flex items-center gap-2 rounded-full bg-slate-100 px-3 py-1 text-xs font-medium text-slate-600"><span class="size-1.5 rounded-full bg-teal-500" />Your assigned records <span class="text-slate-300">|</span> Updated {{ asOf }}</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Link v-if="access.createEnquiry" href="/travel/enquiries/create" class="rounded-lg border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 transition hover:bg-slate-50">New enquiry</Link>
                    <Link v-if="access.createBooking" href="/travel/bookings/create" class="rounded-lg bg-atlas-700 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-atlas-950">＋&nbsp; Create booking</Link>
                </div>
            </header>

            <section v-if="actions.length" aria-labelledby="follow-up-title">
                <div class="mb-3 flex items-center gap-2"><span class="size-2 rounded-full bg-amber-500" /><h2 id="follow-up-title" class="text-sm font-semibold text-slate-800">Your follow-up priorities</h2></div>
                <div class="grid gap-3" :class="actions.length > 1 ? 'lg:grid-cols-2' : ''">
                    <button v-for="action in actions" :key="action.type" type="button" class="group flex min-h-[102px] w-full items-center gap-3 rounded-lg border border-slate-200 bg-white px-4 py-4 text-left transition hover:border-atlas-200 hover:shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-300" @click="openRecords(action)">
                        <span class="grid size-11 shrink-0 place-items-center rounded-lg text-xl" :class="action.tone === 'amber' ? 'bg-amber-50 text-amber-600' : 'bg-atlas-50 text-atlas-600'">{{ action.tone === 'amber' ? '◷' : '↗' }}</span>
                        <span class="min-w-0 flex-1"><span class="block text-xs font-medium text-slate-600">{{ action.label }}</span><strong class="mt-1 block truncate text-[21px] leading-6 text-slate-950">{{ action.count.toLocaleString() }}</strong><span class="mt-1 block truncate text-[11px] text-slate-500">{{ action.detail }}</span></span>
                        <span class="shrink-0 rounded-md px-2 py-1 text-[10px] font-semibold" :class="action.tone === 'amber' ? 'bg-amber-50 text-amber-700' : 'bg-atlas-50 text-atlas-700'">{{ action.count ? 'Follow up' : 'All caught up' }}</span>
                    </button>
                </div>
            </section>

            <section v-if="access.bookings" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4" aria-label="Booking summary">
                <div class="flex min-h-[102px] items-center gap-3 rounded-lg border border-slate-200 bg-white px-4 py-4"><span class="grid size-11 shrink-0 place-items-center rounded-lg bg-atlas-50 text-xl text-atlas-600">✓</span><span class="min-w-0"><span class="block text-xs font-medium text-slate-600">Confirmed bookings · this month</span><strong class="mt-1 block truncate text-[21px] leading-6 text-slate-950">{{ metrics.confirmedThisMonth }}</strong><span class="mt-1 block truncate text-[11px] text-slate-500">Bookings created in {{ period }}</span></span></div>
                <div class="flex min-h-[102px] items-center gap-3 rounded-lg border border-slate-200 bg-white px-4 py-4"><span class="grid size-11 shrink-0 place-items-center rounded-lg bg-emerald-50 text-xl text-emerald-600">RM</span><span class="min-w-0"><span class="block text-xs font-medium text-slate-600">Confirmed booking value</span><strong class="mt-1 block truncate text-[21px] leading-6 text-slate-950">{{ money(metrics.confirmedValue) }}</strong><span class="mt-1 block truncate text-[11px] text-slate-500">For bookings created this month</span></span></div>
                <div class="flex min-h-[102px] items-center gap-3 rounded-lg border border-slate-200 bg-white px-4 py-4"><span class="grid size-11 shrink-0 place-items-center rounded-lg bg-emerald-50 text-xl text-emerald-600">✈</span><span class="min-w-0"><span class="block text-xs font-medium text-slate-600">Travellers booked · this month</span><strong class="mt-1 block truncate text-[21px] leading-6 text-slate-950">{{ metrics.travelersThisMonth }}</strong><span class="mt-1 block truncate text-[11px] text-slate-500">On this month's confirmed bookings</span></span></div>
                <Link href="/modules/travel/bookings" class="flex min-h-[102px] items-center gap-3 rounded-lg border border-slate-200 bg-white px-4 py-4 transition hover:border-atlas-200 hover:shadow-sm"><span class="grid size-11 shrink-0 place-items-center rounded-lg bg-amber-50 text-xl text-amber-600">◷</span><span class="min-w-0"><span class="block text-xs font-medium text-slate-600">Open bookings</span><strong class="mt-1 block truncate text-[21px] leading-6 text-slate-950">{{ metrics.openQuotes }}</strong><span class="mt-1 block truncate text-[11px] text-slate-500">Your open bookings across all dates</span></span><span class="ml-auto text-xs text-atlas-600" aria-hidden="true">↗</span></Link>
            </section>

            <section class="grid gap-3" :class="access.enquiries && access.bookings ? 'xl:grid-cols-[minmax(0,1fr)_minmax(0,1.35fr)]' : ''" aria-label="Sales analytics">
                <article v-if="access.enquiries" class="rounded-lg border border-slate-200 bg-white p-4">
                    <div class="flex items-start justify-between gap-3"><div><h2 class="font-semibold text-slate-900">Enquiry outcomes</h2><p class="mt-1 text-xs text-slate-500">Enquiries created in {{ period }} · current status</p></div><span class="rounded-lg bg-slate-100 px-2 py-1 text-xs font-medium text-slate-500">{{ totalOutcomes }} total</span></div>
                    <div class="mt-7 flex flex-wrap items-center justify-center gap-7 sm:justify-start">
                        <div class="relative flex size-40 shrink-0 items-center justify-center rounded-full" :style="{ background: outcomeBackground }" role="img" :aria-label="`${outcomes.won} won, ${outcomes.lost} lost, ${outcomes.inProgress} in progress`">
                            <div class="flex size-28 flex-col items-center justify-center rounded-full bg-white"><span class="text-3xl font-semibold text-slate-900">{{ winRate === null ? '—' : `${winRate}%` }}</span><span class="mt-1 text-[11px] text-slate-500">Win rate</span></div>
                        </div>
                        <dl class="min-w-32 flex-1 space-y-4 text-sm">
                            <div class="flex items-center justify-between gap-5"><dt class="flex items-center gap-2 text-slate-600"><span class="size-2.5 rounded-full bg-teal-600" />Won</dt><dd class="font-semibold text-slate-900">{{ outcomes.won }}</dd></div>
                            <div class="flex items-center justify-between gap-5"><dt class="flex items-center gap-2 text-slate-600"><span class="size-2.5 rounded-full bg-rose-500" />Lost</dt><dd class="font-semibold text-slate-900">{{ outcomes.lost }}</dd></div>
                            <div class="flex items-center justify-between gap-5"><dt class="flex items-center gap-2 text-slate-600"><span class="size-2.5 rounded-full bg-slate-200" />In progress</dt><dd class="font-semibold text-slate-900">{{ outcomes.inProgress }}</dd></div>
                        </dl>
                    </div>
                    <p class="mt-6 rounded-xl bg-slate-50 px-3 py-2.5 text-xs leading-5 text-slate-500">{{ !totalOutcomes ? 'No enquiries created this month yet. New leads will appear here.' : closedOutcomes ? 'Win rate is won enquiries divided by all won and lost enquiries.' : 'No won or lost enquiries yet. Your open enquiries are shown as in progress.' }}</p>
                </article>

                <article v-if="access.bookings" class="rounded-lg border border-slate-200 bg-white p-4">
                    <div class="flex flex-wrap items-start justify-between gap-3"><div><h2 class="font-semibold text-slate-900">Confirmed vs cancelled bookings</h2><p class="mt-1 text-xs text-slate-500">Bookings created each month, grouped by their current status</p></div><span class="rounded-lg bg-teal-50 px-2.5 py-1 text-xs font-semibold text-teal-700">{{ totalConfirmed }} confirmed</span></div>
                    <div class="mt-5 flex flex-wrap gap-4 text-[11px] text-slate-500"><span class="flex items-center gap-1.5"><span class="size-2 rounded-sm bg-teal-500" />Confirmed</span><span class="flex items-center gap-1.5"><span class="size-2 rounded-sm bg-rose-300" />Cancelled</span></div>
                    <div class="mt-5 grid h-56 grid-cols-6 items-end gap-3 border-b border-slate-200 px-2 pt-6 sm:gap-6" role="img" aria-label="Grouped column chart of confirmed and cancelled bookings for each of the last six months. Detailed values follow in an accessible table.">
                        <div v-for="month in bookingTrend" :key="month.month" class="grid h-full min-w-0 grid-cols-2 items-end gap-1 sm:gap-1.5">
                            <div v-for="series in bookingSeries" :key="series.key" class="relative w-full rounded-t-sm transition-opacity hover:opacity-75" :class="series.color" :style="{ height: `${month[series.key] / bookingPeak * 100}%` }" :title="`${month.month} · ${series.label}: ${month[series.key]}`">
                                <span class="absolute -top-5 left-1/2 -translate-x-1/2 text-[9px] font-semibold tabular-nums text-slate-500 sm:text-[10px]">{{ month[series.key] }}</span>
                            </div>
                        </div>
                    </div>
                    <div class="mt-2 grid grid-cols-6 gap-3 px-2 text-center text-[11px] text-slate-500 sm:gap-6"><span v-for="month in bookingTrend" :key="month.month">{{ month.label }}</span></div>
                    <table class="sr-only"><caption>Booking counts by creation month and current status</caption><thead><tr><th>Month</th><th>Confirmed</th><th>Cancelled</th></tr></thead><tbody><tr v-for="month in bookingTrend" :key="month.month"><th>{{ month.month }}</th><td>{{ month.confirmed }}</td><td>{{ month.cancelled }}</td></tr></tbody></table>
                    <p v-if="!bookingTrend.some(month => month.confirmed + month.cancelled)" class="mt-3 text-xs text-slate-500">No confirmed or cancelled bookings in this period.</p>
                </article>
            </section>

            <TravelFormDialog v-if="selected" :title="selected.label" @close="closeRecords">
                <div class="mb-5 flex flex-wrap items-center justify-between gap-3"><p class="text-sm text-slate-500">{{ selected.detail }}</p><span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-semibold text-slate-600">{{ records?.total ?? selected.count }} records</span></div>
                <div v-if="error" role="alert" class="rounded-xl border border-rose-200 bg-rose-50 p-5 text-sm text-rose-700">{{ error }}<button type="button" class="ml-2 font-semibold underline" @click="loadRecords(records?.current_page ?? 1)">Try again</button></div>
                <div v-else-if="loading" role="status" class="rounded-xl bg-slate-50 px-5 py-14 text-center text-sm text-slate-500">Loading your records…</div>
                <div v-else-if="records?.data.length" class="overflow-x-auto rounded-xl border border-slate-200">
                    <table class="w-full text-left text-sm"><thead class="bg-slate-50 text-xs text-slate-500"><tr><th class="px-4 py-3">{{ selected.type === 'recent-enquiries' ? 'Enquiry' : 'Booking' }}</th><th class="px-4 py-3">Customer / destination</th><th class="px-4 py-3">Status</th><th class="px-4 py-3">{{ selected.type === 'recent-enquiries' ? 'Received' : 'Issued / expires' }}</th><th v-if="selected.type === 'awaiting-approval'" class="px-4 py-3 text-right">Value</th><th class="px-4 py-3"><span class="sr-only">Open record</span></th></tr></thead>
                        <tbody class="divide-y divide-slate-100"><tr v-for="row in records.data" :key="row.id" class="hover:bg-slate-50"><td class="whitespace-nowrap px-4 py-4 font-semibold text-slate-700">{{ row.reference }}</td><td class="px-4 py-4"><span class="block font-medium text-slate-800">{{ row.customerName || '—' }}</span><span class="mt-1 block text-xs text-slate-500">{{ row.destination || 'Destination to confirm' }}</span><span v-if="row.contact" class="mt-1 block text-xs text-slate-500">{{ row.contact }}</span></td><td class="whitespace-nowrap px-4 py-4"><span class="inline-flex rounded-full border px-2.5 py-1 text-xs font-semibold" :class="row.status === 'NEW' ? 'border-amber-200 bg-amber-50 text-amber-800' : 'border-sky-200 bg-sky-50 text-sky-800'">{{ row.status === 'NEW' ? 'New' : row.status === 'QUOTED' ? 'Awaiting customer approval' : row.status.replaceAll('_', ' ') }}</span></td><td class="whitespace-nowrap px-4 py-4 text-xs text-slate-600">{{ displayDayMonthYear(row.date) }}<span v-if="row.expiresOn" class="mt-1 block text-slate-400">Expires {{ displayDayMonthYear(row.expiresOn) }}</span></td><td v-if="row.amount !== null" class="whitespace-nowrap px-4 py-4 text-right font-medium text-slate-700">{{ money(row.amount) }}</td><td class="px-4 py-4"><Link :href="row.href" class="whitespace-nowrap rounded-lg border border-slate-200 px-3 py-2 text-xs font-semibold text-atlas-700 hover:bg-atlas-50" @click="closeRecords">Open <span aria-hidden="true">↗</span></Link></td></tr></tbody>
                    </table>
                </div>
                <div v-else class="rounded-xl border border-dashed border-slate-200 bg-slate-50 px-5 py-14 text-center"><p class="font-medium text-slate-700">You're all caught up.</p><p class="mt-2 text-sm text-slate-500">There are no matching records in this queue.</p></div>
                <div v-if="records && records.last_page > 1 && !error" class="mt-5 flex items-center justify-between gap-3 text-xs text-slate-500"><span>{{ records.from }}–{{ records.to }} of {{ records.total }}</span><div class="flex gap-2"><button type="button" :disabled="loading || records.current_page === 1" class="rounded-lg border border-slate-200 px-3 py-2 font-semibold text-slate-600 hover:bg-slate-50 disabled:opacity-40" @click="loadRecords(records.current_page - 1)">Previous</button><button type="button" :disabled="loading || records.current_page === records.last_page" class="rounded-lg border border-slate-200 px-3 py-2 font-semibold text-slate-600 hover:bg-slate-50 disabled:opacity-40" @click="loadRecords(records.current_page + 1)">Next</button></div></div>
            </TravelFormDialog>
        </div>
    </AtlasLayout>
</template>
