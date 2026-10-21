<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';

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
}

const props = defineProps<{
    departures: { data: Departure[]; prev_page_url: string | null; next_page_url: string | null; total: number };
    summary: { departures: number; belowMinimum: number; costingRequired: number; seatsToReview: number };
}>();

const formatDate = (value: string) => new Date(`${value.slice(0, 10)}T00:00:00`).toLocaleDateString('en-MY', { day: 'numeric', month: 'short', year: 'numeric' });
const formatMoney = (value: number) => new Intl.NumberFormat('en-MY', { style: 'currency', currency: 'MYR' }).format(Number(value || 0));
const capacity = (departure: Departure) => departure.maximumPax ?? departure.minimumPax;
const loadPercent = (departure: Departure) => capacity(departure) > 0 ? Math.min(100, Math.round((departure.confirmedPax / capacity(departure)) * 100)) : 0;
</script>

<template>
    <AtlasLayout>
        <header class="mb-6 flex flex-wrap items-end justify-between gap-4">
            <div>
                <Link href="/modules/travel/departures" class="text-sm font-medium text-atlas-600 hover:text-atlas-700">← Departures</Link>
                <h1 class="mt-2 text-3xl font-semibold tracking-tight text-slate-950">Tour Load &amp; Yield</h1>
                <p class="mt-1 text-sm text-slate-500">Upcoming group departures, passenger load and costing readiness.</p>
            </div>
            <Link href="/modules/travel/departures" class="rounded-lg border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">Manage departures</Link>
        </header>

        <section class="mb-5 grid gap-3 sm:grid-cols-2 xl:grid-cols-4" aria-label="Tour load summary">
            <article v-for="metric in [
                { label: 'Upcoming departures', value: summary.departures, tone: 'text-slate-950' },
                { label: 'Below minimum pax', value: summary.belowMinimum, tone: summary.belowMinimum ? 'text-amber-700' : 'text-emerald-700' },
                { label: 'Cost sheets needed', value: summary.costingRequired, tone: summary.costingRequired ? 'text-rose-700' : 'text-emerald-700' },
                { label: 'Seats to review', value: summary.seatsToReview, tone: 'text-atlas-700' },
            ]" :key="metric.label" class="rounded-xl border border-slate-200 bg-white px-5 py-4 shadow-sm">
                <p class="text-sm text-slate-500">{{ metric.label }}</p>
                <p class="mt-2 text-2xl font-semibold" :class="metric.tone">{{ metric.value.toLocaleString() }}</p>
            </article>
        </section>

        <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-5 py-4">
                <div><h2 class="text-base font-semibold text-slate-900">Upcoming group departures</h2><p class="mt-1 text-sm text-slate-500">{{ departures.total.toLocaleString() }} departures with live passenger and sales totals</p></div>
                <span class="rounded-full bg-atlas-50 px-3 py-1 text-xs font-semibold text-atlas-700">{{ summary.departures }} active</span>
            </div>

            <div v-if="departures.data.length" class="overflow-x-auto">
                <table class="w-full min-w-[820px] text-left text-sm">
                    <thead class="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                        <tr><th class="px-5 py-3">Package / destination</th><th class="px-4 py-3">Departure</th><th class="px-4 py-3">Passenger load</th><th class="px-4 py-3">Confirmed sales</th><th class="px-4 py-3">Costing</th><th class="px-5 py-3 text-right">Action</th></tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr v-for="departure in departures.data" :key="departure.id" class="hover:bg-slate-50/70">
                            <td class="px-5 py-4"><strong class="block text-slate-900">{{ departure.packageName }}</strong><span class="mt-1 block text-xs text-slate-500">{{ departure.destination }}</span></td>
                            <td class="whitespace-nowrap px-4 py-4"><strong class="font-medium text-slate-800">{{ formatDate(departure.departureDate) }}</strong><span class="mt-1 block text-xs text-slate-500">Returns {{ formatDate(departure.returnDate) }}</span></td>
                            <td class="px-4 py-4">
                                <div class="flex items-center justify-between gap-3 text-xs"><span><strong class="text-slate-900">{{ departure.confirmedPax }}</strong> / {{ capacity(departure) }} pax</span><span class="text-slate-500">Min {{ departure.minimumPax }}</span></div>
                                <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-slate-100"><div class="h-full rounded-full" :class="departure.confirmedPax < departure.minimumPax ? 'bg-amber-500' : 'bg-emerald-500'" :style="{ width: `${loadPercent(departure)}%` }"></div></div>
                                <span class="mt-1 block text-[11px] text-slate-500">{{ loadPercent(departure) }}% capacity</span>
                            </td>
                            <td class="whitespace-nowrap px-4 py-4 font-medium text-slate-800">{{ formatMoney(departure.confirmedRevenue) }}</td>
                            <td class="px-4 py-4"><span class="rounded-full px-2.5 py-1 text-xs font-medium" :class="departure.costSheetId ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-800'">{{ departure.costSheetId ? 'Ready' : 'Needed' }}</span></td>
                            <td class="px-5 py-4 text-right"><Link :href="`/travel/departures/${departure.id}/operations`" class="font-semibold text-atlas-700 hover:text-atlas-950">Open tour load&nbsp; →</Link></td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div v-else class="px-6 py-14 text-center"><span class="mx-auto grid size-11 place-items-center rounded-full bg-atlas-50 text-xl text-atlas-700" aria-hidden="true">✈</span><h3 class="mt-3 text-sm font-semibold text-slate-900">No upcoming departures</h3><p class="mt-1 text-sm text-slate-500">Create a departure to start tracking passenger load and yield.</p><Link href="/travel/departures/create" class="mt-4 inline-flex rounded-lg bg-atlas-700 px-4 py-2 text-sm font-semibold text-white hover:bg-atlas-800">Create departure</Link></div>

            <footer v-if="departures.prev_page_url || departures.next_page_url" class="flex items-center justify-between border-t border-slate-200 px-5 py-3 text-sm">
                <Link v-if="departures.prev_page_url" :href="departures.prev_page_url" class="font-medium text-atlas-700 hover:underline">← Previous</Link><span v-else class="text-slate-400">← Previous</span>
                <span class="text-xs text-slate-500">Showing {{ departures.data.length }} of {{ departures.total.toLocaleString() }}</span>
                <Link v-if="departures.next_page_url" :href="departures.next_page_url" class="font-medium text-atlas-700 hover:underline">Next →</Link><span v-else class="text-slate-400">Next →</span>
            </footer>
        </section>
    </AtlasLayout>
</template>
