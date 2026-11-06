<script setup lang="ts">
import { displayDayMonthYear } from '../../dateFormat';
import ActionIcon from '../../Components/ActionIcon.vue';
import { Link } from '@inertiajs/vue3';
import { nextTick, onMounted, onUnmounted, ref } from 'vue';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';
import TourLoadWorkspace from '../../Components/Travel/TourLoadWorkspace.vue';

interface Departure {
    id: string;
    departureDate: string;
    returnDate: string;
    minimumPax: number;
    maximumPax: number | null;
    status: string;
    packageName: string;
    destination: string;
    costSheetId: string | null;
    confirmedPax: number;
    confirmedRevenue: number;
    breakEvenPax: number | null;
    liveMargin: number | null;
    fxExposure: number | null;
    releaseDeadlineDate: string | null;
}
interface SelectedDeparture {
    departure: { id: string; departureDate: string; returnDate: string; minimumPax: number; maximumPax: number | null; status: string };
    package: { name: string; destination: string };
    sheet: { sellingCurrency: string; notes: string | null } | null;
    components: { id: string; type: string; name: string; supplierName: string | null; costBasis: string; quantity: string; originalCurrency: string; unitCostOriginal: string; lockedFxRate: string; currentFxRate: string | null; notes: string | null }[];
    allotments: { id: string; type: string; supplierName: string; reference: string | null; blockedQuantity: number; releasedQuantity: number; depositCurrency: string; depositAmount: string; materializationDate: string | null; releaseDeadlineDate: string; status: string; notes: string | null }[];
    supplierBills: { id: string; number: string; currency: string; total: string; status: string }[];
    supplierMatches: { id: string; componentId: string | null; supplierInvoiceId: string; amountOriginal: string; fxRate: string; amountMyr: string; number: string; currency: string }[];
    confirmed: { pax: string; revenue: string };
    canManage: boolean;
}
const props = defineProps<{
    departures: { data: Departure[]; prev_page_url: string | null; next_page_url: string | null; total: number };
    selected: SelectedDeparture | null;
    summary: { departures: number; belowMinimum: number; costingRequired: number; seatsToReview: number; atRisk: number; belowBreakEven: number; marginAtRisk: number };
}>();

const formatDate = (value: string | null) => displayDayMonthYear(value) || 'No allotment';
const formatMoney = (value: number | null) => value === null ? '—' : `RM ${Number(value).toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
const capacity = (departure: Departure) => departure.maximumPax ?? departure.minimumPax;
const loadPercent = (departure: Departure) => capacity(departure) > 0 ? Math.min(100, Math.round((departure.confirmedPax / capacity(departure)) * 100)) : 0;
const departureHref = (id: string) => `/travel/tour-load?departure=${encodeURIComponent(id)}`;
type InsightTab = 'Overview' | 'Collections' | 'Costs' | 'Readiness' | 'Activity';
const insightTabs: InsightTab[] = ['Overview', 'Collections', 'Costs', 'Readiness', 'Activity'];
const insightData = ref<any>(null);
const insightLoading = ref(false);
const insightError = ref('');
const insightTab = ref<InsightTab>('Overview');
let insightReturnFocus: HTMLElement | null = null;
async function openInsights(id: string, trigger: HTMLElement): Promise<void> {
    insightReturnFocus = trigger;
    insightData.value = null;
    insightError.value = '';
    insightLoading.value = true;
    insightTab.value = 'Overview';
    try {
        const response = await fetch(`/travel/departures/${encodeURIComponent(id)}/insights`, { headers: { Accept: 'application/json' } });
        if (!response.ok) throw new Error('Departure information could not be loaded.');
        insightData.value = await response.json();
    } catch (error) {
        insightError.value = error instanceof Error ? error.message : 'Departure information could not be loaded.';
    } finally {
        insightLoading.value = false;
        await nextTick();
        document.getElementById('departure-insights-close')?.focus();
    }
}
function closeInsights(): void { insightData.value = null; insightError.value = ''; nextTick(() => insightReturnFocus?.focus()); }
function formatInsightMoney(value: string | number | null): string { return value === null ? 'Not available' : `RM ${Number(value).toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`; }
function onInsightsKeydown(event: KeyboardEvent): void { if (event.key === 'Escape' && (insightData.value || insightLoading.value || insightError.value)) closeInsights(); }
onMounted(() => {
    window.addEventListener('keydown', onInsightsKeydown);
    const query = new URLSearchParams(window.location.search);
    if (query.get('insights') === '1' && query.get('departure')) {
        void openInsights(query.get('departure') as string, document.activeElement as HTMLElement);
        query.delete('insights');
        const cleanedUrl = `${window.location.pathname}?${query.toString()}`;
        window.history.replaceState(window.history.state, '', cleanedUrl);
    }
});
onUnmounted(() => window.removeEventListener('keydown', onInsightsKeydown));
</script>

<template>
    <AtlasLayout>
        <div class="min-h-full bg-slate-50/60 -mx-4 -my-5 px-4 py-6 sm:-mx-6 sm:px-6 lg:-mx-8 lg:px-8">
            <header class="mb-5 flex flex-wrap items-end justify-between gap-4">
                <div>
                    <p class="text-[10px] font-bold uppercase tracking-[.18em] text-teal-700">Outbound group operations</p>
                    <h1 class="mt-2 text-2xl font-semibold tracking-tight text-slate-950 sm:text-[27px]">Are the next departures ready to run?</h1>
                    <p class="mt-1 text-xs text-slate-500">Break-even uses confirmed selling prices, locked supplier costs and the latest manual FX check.</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <span class="inline-flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-[11px] font-semibold text-slate-700"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" class="size-4 text-teal-700"><path stroke-linecap="round" stroke-linejoin="round" d="M7 3v3m10-3v3M4 9h16m-14-4h12a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2Z"/><path stroke-linecap="round" stroke-linejoin="round" d="m9 15 2 2 4-4"/></svg>Upcoming departures</span>
                    <Link href="/travel/departures/create" class="inline-flex items-center gap-2 rounded-lg bg-teal-700 px-4 py-2.5 text-xs font-semibold text-white shadow-sm hover:bg-teal-800"><span aria-hidden="true" class="text-base leading-none">＋</span>New departure</Link>
                </div>
            </header>

            <div class="flex flex-col">
            <section class="order-2 mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4" aria-label="Tour load summary">
                <article class="flex min-h-[100px] items-start gap-3 rounded-xl border border-slate-200 bg-white p-4"><span class="grid size-9 shrink-0 place-items-center rounded-lg bg-rose-50 text-rose-600"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" class="size-5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4m0 4h.01M10.3 3.9 2.8 17a2 2 0 0 0 1.7 3h15a2 2 0 0 0 1.7-3l-7.5-13.1a2 2 0 0 0-3.4 0Z"/></svg></span><div><p class="text-[11px] font-semibold text-slate-900">At risk</p><p class="mt-1 text-2xl font-semibold leading-none text-slate-950">{{ summary.atRisk }}</p><p class="mt-1.5 text-[11px] text-slate-500">departures needing attention</p></div></article>
                <article class="flex min-h-[100px] items-start gap-3 rounded-xl border border-slate-200 bg-white p-4"><span class="grid size-9 shrink-0 place-items-center rounded-lg bg-amber-50 text-amber-700"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" class="size-5"><path stroke-linecap="round" stroke-linejoin="round" d="m4 7 5 5 4-4 7 7m0 0v-5m0 5h-5"/></svg></span><div><p class="text-[11px] font-semibold text-slate-900">Below break-even</p><p class="mt-1 text-2xl font-semibold leading-none text-slate-950">{{ summary.belowBreakEven }}</p><p class="mt-1.5 text-[11px] text-slate-500">{{ summary.costingRequired }} still need costing</p></div></article>
                <article class="flex min-h-[100px] items-start gap-3 rounded-xl border border-slate-200 bg-white p-4"><span class="grid size-9 shrink-0 place-items-center rounded-lg bg-emerald-50 text-emerald-700"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" class="size-5"><path stroke-linecap="round" stroke-linejoin="round" d="m3 11 18-7-7 18-3-8-8-3Z"/><path stroke-linecap="round" stroke-linejoin="round" d="m11 14 5-5"/></svg></span><div><p class="text-[11px] font-semibold text-slate-900">Open seats</p><p class="mt-1 text-2xl font-semibold leading-none text-slate-950">{{ summary.seatsToReview.toLocaleString() }}</p><p class="mt-1.5 text-[11px] text-slate-500">remaining departure capacity</p></div></article>
                <article class="flex min-h-[100px] items-start gap-3 rounded-xl border border-slate-200 bg-white p-4"><span class="grid size-9 shrink-0 place-items-center rounded-lg bg-sky-50 text-sky-700"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" class="size-5"><circle cx="12" cy="12" r="9"/><path stroke-linecap="round" stroke-linejoin="round" d="M15 8.5c-.6-.7-1.5-1-2.8-1-1.5 0-2.5.7-2.5 1.8 0 2.7 5.6 1 5.6 4 0 1.2-1.1 2-2.8 2-1.2 0-2.3-.4-3-1.2M12 6v12"/></svg></span><div><p class="text-[11px] font-semibold text-slate-900">Margin at risk</p><p class="mt-1 text-2xl font-semibold leading-none text-slate-950">{{ formatMoney(summary.marginAtRisk) }}</p><p class="mt-1.5 text-[11px] text-slate-500">loss across departures on this page</p></div></article>
            </section>

            <div class="order-1 mb-4 grid items-start gap-4 xl:grid-cols-[minmax(0,2.5fr)_minmax(260px,.9fr)]">
                <section class="min-w-0 overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
                    <header class="flex items-center justify-between gap-3 border-b border-slate-200 px-4 py-3"><div><h2 class="text-sm font-semibold text-slate-950">Group</h2><p class="mt-0.5 text-[11px] text-slate-500">Load, margin and deadlines for active group series.</p></div><span class="rounded-md bg-slate-100 px-2 py-1 text-[10px] font-medium text-slate-500">{{ departures.total }} departures</span></header>
                    <div v-if="departures.data.length" class="overflow-x-auto">
                        <table class="w-full min-w-[900px] text-left text-[11px]">
                            <thead class="bg-slate-50 text-[9px] font-semibold uppercase tracking-wide text-slate-500"><tr><th class="px-4 py-2.5">Tour / departure</th><th class="px-3 py-2.5">Confirmed pax</th><th class="px-3 py-2.5">Break-even</th><th class="px-3 py-2.5">Capacity</th><th class="px-3 py-2.5">Release deadline</th><th class="px-3 py-2.5">Live margin</th><th class="px-3 py-2.5">FX exposure</th><th class="px-4 py-2.5 text-right">Action</th></tr></thead>
                            <tbody class="divide-y divide-slate-100">
                                <tr v-for="departure in departures.data" :key="departure.id" tabindex="0" class="cursor-pointer transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-atlas-500" :class="selected?.departure.id === departure.id ? 'bg-sky-50/70' : 'hover:bg-slate-50/70'" @click="openInsights(departure.id, $event.currentTarget as HTMLElement)" @keydown.enter="openInsights(departure.id, $event.currentTarget as HTMLElement)">
                                    <td class="px-4 py-3"><div class="flex items-center gap-2"><span class="size-1.5 shrink-0 rounded-full" :class="departure.liveMargin !== null && departure.liveMargin < 0 || departure.confirmedPax < departure.minimumPax ? 'bg-rose-500' : 'bg-emerald-500'"></span><div><strong class="block text-xs font-semibold text-slate-900">{{ departure.packageName }}</strong><span class="mt-1 block text-[10px] text-slate-500">{{ departure.destination }} · {{ formatDate(departure.departureDate) }}</span></div></div></td>
                                    <td class="px-3 py-3"><div class="font-semibold text-slate-900">{{ departure.confirmedPax }}</div><div class="mt-1 h-1.5 w-20 overflow-hidden rounded-full bg-slate-100"><div class="h-full rounded-full" :class="departure.confirmedPax < departure.minimumPax ? 'bg-rose-500' : 'bg-teal-600'" :style="{ width: `${loadPercent(departure)}%` }"></div></div><span class="mt-1 block text-[9px] text-slate-500">{{ loadPercent(departure) }}% of {{ capacity(departure) }} seats</span></td>
                                    <td class="px-3 py-3"><span v-if="departure.breakEvenPax !== null" class="font-medium text-slate-800">{{ departure.breakEvenPax }} pax</span><span v-else class="text-slate-500">Set costing</span></td>
                                    <td class="px-3 py-3 font-medium text-slate-800">{{ capacity(departure) }} max</td>
                                    <td class="px-3 py-3 text-slate-600">{{ formatDate(departure.releaseDeadlineDate) }}</td>
                                    <td class="px-3 py-3 font-semibold" :class="departure.liveMargin !== null && departure.liveMargin < 0 ? 'text-rose-700' : 'text-slate-800'">{{ formatMoney(departure.liveMargin) }}</td>
                                    <td class="px-3 py-3" :class="departure.fxExposure !== null && departure.fxExposure > 0 ? 'text-amber-700' : 'text-slate-500'">{{ formatMoney(departure.fxExposure) }}</td>
                                    <td class="px-4 py-3 text-right"><Link :href="departureHref(departure.id)" preserve-scroll class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Open tour operations" title="Open tour operations" @click.stop><ActionIcon name="view" /></Link></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div v-else class="px-6 py-12 text-center"><p class="text-sm font-semibold text-slate-900">No upcoming group departures</p><p class="mt-1 text-xs text-slate-500">Create a departure to start tracking passenger load and tour costs.</p><Link href="/travel/departures/create" class="mt-3 inline-flex rounded-lg bg-teal-700 px-3 py-2 text-xs font-semibold text-white">New departure</Link></div>
                    <footer v-if="departures.prev_page_url || departures.next_page_url" class="flex items-center justify-between border-t border-slate-200 px-4 py-3 text-xs"><Link v-if="departures.prev_page_url" :href="departures.prev_page_url" class="font-medium text-teal-700 hover:underline">← Previous</Link><span v-else class="text-slate-400">← Previous</span><span class="text-[10px] text-slate-500">Showing {{ departures.data.length }} of {{ departures.total }}</span><Link v-if="departures.next_page_url" :href="departures.next_page_url" class="font-medium text-teal-700 hover:underline">Next →</Link><span v-else class="text-slate-400">Next →</span></footer>
                </section>

                <aside class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
                    <header class="border-b border-slate-200 px-4 py-3"><h2 class="text-sm font-semibold text-slate-950">Deadline watch</h2><p class="mt-0.5 text-[11px] text-slate-500">Release unused allotments before penalties apply.</p></header>
                    <div v-if="departures.data.some((item) => item.releaseDeadlineDate)" class="divide-y divide-slate-100">
                        <Link v-for="item in departures.data.filter((row) => row.releaseDeadlineDate).slice(0, 5)" :key="item.id" :href="departureHref(item.id)" preserve-scroll class="block px-4 py-3 hover:bg-slate-50"><p class="text-xs font-semibold text-slate-900">{{ item.packageName }}</p><p class="mt-1 text-[10px] text-slate-500">{{ item.destination }} · {{ formatDate(item.departureDate) }}</p><p class="mt-2 text-[10px] font-semibold text-amber-700">Release by {{ formatDate(item.releaseDeadlineDate) }}</p></Link>
                    </div>
                    <div v-else class="px-4 py-10 text-center"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" class="mx-auto size-5 text-teal-700"><path stroke-linecap="round" stroke-linejoin="round" d="M7 3v3m10-3v3M4 9h16m-14-4h12a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2Z"/><path stroke-linecap="round" stroke-linejoin="round" d="m9 15 2 2 4-4"/></svg><p class="mt-3 text-[11px] font-semibold text-slate-900">No allotment deadlines recorded</p><p class="mx-auto mt-1 max-w-48 text-[10px] leading-4 text-slate-500">Add airline or hotel blocks to track the release calendar.</p></div>
                </aside>
            </div>
            </div>

            <div v-if="selected" class="mt-4"><TourLoadWorkspace v-bind="selected" /></div>
            <div v-else-if="departures.data.length" class="mt-4 rounded-xl border border-dashed border-slate-300 bg-white px-5 py-8 text-center"><p class="text-sm font-semibold text-slate-800">Select a departure to manage its tour load</p><p class="mt-1 text-xs text-slate-500">Costing, supplier allotments and bill matching will open here on this page.</p></div>
            <div v-if="insightLoading || insightError || insightData" class="fixed inset-0 z-[80] flex items-center justify-center bg-slate-950/50 p-0 backdrop-blur-sm sm:p-4" @click.self="closeInsights">
                <section role="dialog" aria-modal="true" aria-labelledby="insights-title" class="flex h-full w-full max-w-6xl flex-col overflow-hidden bg-white shadow-xl sm:h-[90vh] sm:rounded-2xl">
                    <header class="flex items-start justify-between gap-4 border-b border-slate-200 px-5 py-4 sm:px-7"><div><p class="text-[10px] font-bold uppercase tracking-widest text-teal-700">Departure insights</p><h2 id="insights-title" class="mt-1 text-xl font-semibold text-slate-950">{{ insightData?.departure.packageName ?? 'Departure details' }}</h2><p v-if="insightData" class="mt-1 text-sm text-slate-600">{{ insightData.departure.destination }} · {{ formatDate(insightData.departure.departureDate) }} – {{ formatDate(insightData.departure.returnDate) }} · {{ insightData.departure.status }}</p></div><button id="departure-insights-close" type="button" class="grid size-10 shrink-0 place-items-center rounded-lg border border-slate-200 text-slate-700 hover:bg-slate-50" aria-label="Close departure insights" @click="closeInsights">×</button></header>
                    <p v-if="insightLoading" class="m-auto text-sm text-slate-500" aria-live="polite">Loading departure information…</p><div v-else-if="insightError" class="m-auto p-6 text-center"><p class="text-rose-700">{{ insightError }}</p><button type="button" class="mt-3 rounded-lg border px-4 py-2" @click="closeInsights">Close</button></div>
                    <template v-else-if="insightData"><nav class="flex gap-5 overflow-x-auto border-b border-slate-200 px-5 sm:px-7" aria-label="Departure insight tabs"><button v-for="tab in insightTabs" :key="tab" type="button" class="shrink-0 border-b-2 px-1 py-3 text-sm" :class="insightTab === tab ? 'border-teal-600 font-semibold text-teal-700' : 'border-transparent text-slate-600'" :aria-selected="insightTab === tab" @click="insightTab = tab">{{ tab }}</button></nav>
                        <main class="flex-1 overflow-y-auto p-5 sm:p-7">
                            <template v-if="insightTab === 'Overview'"><div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4"><article v-for="item in [{label:'Net invoiced',value:insightData.summary.invoiced},{label:'Collected against invoices',value:insightData.summary.collected},{label:'Outstanding balance',value:insightData.summary.outstanding},{label:'Projected profit',value:insightData.summary.projectedProfit}]" :key="item.label" class="rounded-xl border border-slate-200 bg-slate-50 p-4"><p class="text-xs text-slate-600">{{ item.label }}</p><p class="mt-2 text-xl font-semibold text-slate-950">{{ formatInsightMoney(item.value) }}</p><p v-if="item.label === 'Outstanding balance'" class="mt-1 text-[11px] text-slate-500">Overdue subset {{ formatInsightMoney(insightData.summary.overdue) }}</p><p v-if="item.label === 'Projected profit'" class="mt-1 text-[11px] text-amber-700">Unavailable until cost completeness is verified.</p></article></div><section class="mt-5 rounded-xl border border-slate-200 p-4"><h3 class="font-semibold">Bookings and capacity</h3><p class="mt-2 text-sm">{{ insightData.summary.confirmedBookings }} confirmed bookings · {{ insightData.summary.confirmedPax }} confirmed passengers · {{ insightData.summary.tentativeBookings }} quoted or lead · {{ insightData.summary.cancelledBookings }} cancelled</p><p class="mt-1 text-sm text-slate-600">Capacity {{ insightData.departure.capacity ?? 'not set' }} · Minimum {{ insightData.departure.minimumPax }} · {{ insightData.summary.confirmedPax >= insightData.departure.minimumPax ? 'minimum reached' : 'below minimum' }}</p><p class="mt-3 text-sm text-amber-700">{{ insightData.summary.costingIncomplete ? 'Costing incomplete: no components recorded.' : `Recorded forecast ${formatInsightMoney(insightData.summary.forecastCost)}; completeness is not tracked.` }}</p></section></template>
                            <template v-else-if="insightTab === 'Collections'"><h3 class="font-semibold">Customer invoices</h3><div class="mt-3 overflow-x-auto rounded-xl border border-slate-200"><table class="w-full min-w-[760px] text-left text-sm"><thead class="bg-slate-50 text-xs text-slate-600"><tr><th class="p-3">Customer</th><th class="p-3">Invoice</th><th class="p-3">Due date</th><th class="p-3">Total / paid / balance</th><th class="p-3">Status</th></tr></thead><tbody class="divide-y divide-slate-100"><tr v-for="invoice in insightData.invoices" :key="invoice.id"><td class="p-3">{{ invoice.customerName }}</td><td class="p-3">{{ invoice.number }}</td><td class="p-3">{{ formatDate(invoice.dueDate) }}</td><td class="p-3">{{ invoice.currency }} {{ invoice.total }} / {{ invoice.paid }} / {{ invoice.balance }}</td><td class="p-3">{{ invoice.status }}{{ invoice.balance > 0 && invoice.dueDate < new Date().toISOString().slice(0, 10) ? ' · OVERDUE' : '' }}</td></tr><tr v-if="!insightData.invoices.length"><td colspan="5" class="p-6 text-center text-slate-500">No issued invoices linked to confirmed bookings.</td></tr></tbody></table></div></template>
                            <template v-else-if="insightTab === 'Costs'"><p class="text-sm text-slate-600">Forecast and actual supplier bills are separate. Bill payments use their recorded paid amount.</p><div class="mt-3 overflow-x-auto rounded-xl border border-slate-200"><table class="w-full min-w-[650px] text-left text-sm"><thead class="bg-slate-50 text-xs text-slate-600"><tr><th class="p-3">Component</th><th class="p-3">Supplier</th><th class="p-3">Basis / currency / FX</th><th class="p-3">Forecast MYR</th></tr></thead><tbody class="divide-y divide-slate-100"><tr v-for="(cost,index) in insightData.costs" :key="index"><td class="p-3">{{ cost.name }} · {{ cost.type }}</td><td class="p-3">{{ cost.supplierName || 'Not specified' }}</td><td class="p-3">{{ cost.costBasis }} · {{ cost.originalCurrency }} @ {{ cost.lockedFxRate }}</td><td class="p-3">{{ formatInsightMoney(cost.forecastMyr) }}</td></tr><tr v-if="!insightData.costs.length"><td colspan="4" class="p-6 text-center text-slate-500">No cost components recorded.</td></tr></tbody></table></div><h3 class="mt-6 font-semibold">Departure linked supplier bills</h3><p class="mt-1 text-xs text-slate-600">Actual bills are totalled separately by currency, so different currencies are never combined.</p><div class="mt-3 grid gap-3 sm:grid-cols-2 xl:grid-cols-3"><article v-for="totals in insightData.supplierBillTotals" :key="totals.currency" class="rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm"><p class="font-semibold">{{ totals.currency }} bills</p><p class="mt-1">Total {{ Number(totals.total).toLocaleString(undefined, { minimumFractionDigits: 2 }) }}</p><p class="text-slate-600">Paid {{ Number(totals.paid).toLocaleString(undefined, { minimumFractionDigits: 2 }) }} · Pending {{ Number(totals.balance).toLocaleString(undefined, { minimumFractionDigits: 2 }) }}</p></article></div><div class="mt-3 overflow-x-auto rounded-xl border border-slate-200"><table class="w-full min-w-[560px] text-left text-sm"><thead class="bg-slate-50 text-xs text-slate-600"><tr><th class="p-3">Bill</th><th class="p-3">Due</th><th class="p-3">Currency</th><th class="p-3">Total · paid · balance</th></tr></thead><tbody class="divide-y divide-slate-100"><tr v-for="bill in insightData.supplierBills" :key="bill.id"><td class="p-3">{{ bill.number }}</td><td class="p-3">{{ formatDate(bill.dueDate) }}</td><td class="p-3">{{ bill.currency }}</td><td class="p-3">{{ bill.total }} · {{ bill.paid }} · {{ bill.balance }}</td></tr><tr v-if="!insightData.supplierBills.length"><td colspan="4" class="p-6 text-center text-slate-500">No supplier bills linked to this departure.</td></tr></tbody></table></div><p class="mt-3 text-xs text-amber-700">Unlinked bills are excluded; shared bills are not apportioned.</p></template>
                            <template v-else-if="insightTab === 'Readiness'"><div class="space-y-3 text-sm"><p>Passenger records {{ insightData.readiness.passengerRecords }} / {{ insightData.readiness.passengersExpected }}</p><p>Passport checks recorded {{ insightData.readiness.passportChecked }}</p><p>Visa checks recorded {{ insightData.readiness.visaChecked }}</p><p>Ticket checks recorded {{ insightData.readiness.ticketsChecked }}</p><p>Room assignments {{ insightData.readiness.roomAssigned }} · rooms {{ insightData.readiness.rooms.length }}</p><p>Active supplier allotments {{ insightData.readiness.allotments.length }}</p></div></template>
                            <p v-else class="text-sm text-slate-600">{{ insightData.activity.message }}</p>
                        </main></template>
                </section>
            </div>
        </div>
    </AtlasLayout>
</template>
