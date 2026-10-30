<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import AtlasLayout from '../Layouts/AtlasLayout.vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import type { SharedPageProps } from '../types';

type Departure = {
    id: string;
    departureDate: string;
    minimumPax: number;
    maximumPax: number | null;
    confirmedPax: number;
    status: string;
    travelPackage: { name: string; destination: string; defaultMaxPax: number | null };
};
type CashflowMonth = { key: string; label: string; revenue: number; collections: number };
type DashboardMetric = { label: string; value: string | number; note: string; href: string; tone: string; icon: string };
type AttentionRecord = { title: string; description: string | null; meta: string | null };
type AttentionItem = { label: string; detail: string; count: number; tone: string; href: string; records: AttentionRecord[] };
type DashboardAccess = { travel: boolean; bookings: boolean; travelPayments: boolean; createQuotation: boolean; departures: boolean; tourLoad: boolean; commissions: boolean; reminders: boolean; invoices: boolean; receipts: boolean; eInvoices: boolean; employees: boolean; leave: boolean; claims: boolean; attendance: boolean };

const props = defineProps<{
    access: DashboardAccess;
    metrics: {
        confirmedSalesThisMonth: number; confirmedSalesCount: number; travellersThisMonth: number; departuresThisMonth: number;
        openQuotes: number; receivables: number; invoiceCount: number; overdueInvoices: number; overdueAmount: number;
        pendingCommission: number; commissionCount: number; belowMinimum: number; activeBookings: number;
        upcomingDepartures: number; activeEmployees: number | null; outstandingInvoices: number | null; leaveToReview: number; claimsToReview: number;
    };
    departures: Departure[];
    upcomingDepartures: Departure[];
    tourLoad: { departures: number; belowBreakEven: number; costingRequired: number; seatsToReview: number };
    attention: AttentionItem[];
    dashboardDetails: Record<string, AttentionRecord[]>;
    cashflow: CashflowMonth[] | null;
    people: { activeEmployees: number | null; peopleOnLeave: number | null; leaveToReview: number | null; claimsToReview: number | null; clockedIn: number | null } | null;
    asOf: string;
}>();

const page = usePage<SharedPageProps>();
const role = computed(() => page.props.atlas.role ?? 'VIEWER');
const firstName = computed(() => page.props.auth.user?.name?.trim().split(/\s+/)[0] || 'there');
const greeting = computed(() => {
    const hour = new Date().getHours();
    return hour < 12 ? 'Good morning' : hour < 18 ? 'Good afternoon' : 'Good evening';
});
const todayLabel = new Intl.DateTimeFormat('en-MY', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }).format(new Date());
const featuredIndex = ref(0);
const selectedAttention = ref<AttentionItem | null>(null);
let rotationTimer: number | undefined;
const featuredDeparture = computed(() => props.upcomingDepartures.length ? props.upcomingDepartures[featuredIndex.value % props.upcomingDepartures.length] : null);
const departureUrl = computed(() => featuredDeparture.value ? `/travel/departures/${featuredDeparture.value.id}/operations` : '/modules/travel/departures');

onMounted(() => {
    if (props.upcomingDepartures.length > 1) rotationTimer = window.setInterval(() => { featuredIndex.value = (featuredIndex.value + 1) % props.upcomingDepartures.length; }, 7000);
});
onBeforeUnmount(() => { if (rotationTimer !== undefined) window.clearInterval(rotationTimer); });

const money = (amount: number) => `RM ${Number(amount || 0).toLocaleString('en-MY', { maximumFractionDigits: 0 })}`;
const shortDate = (value: string) => new Intl.DateTimeFormat('en-MY', { day: '2-digit', month: 'short', year: 'numeric' }).format(new Date(`${value.slice(0, 10)}T00:00:00`));
const monthDate = (value: string) => new Intl.DateTimeFormat('en-MY', { day: 'numeric', month: 'short' }).format(new Date(`${value.slice(0, 10)}T00:00:00`));
const photoFor = (departure: Departure | null) => {
    const destination = `${departure?.travelPackage.destination ?? ''} ${departure?.travelPackage.name ?? ''}`.toLowerCase();
    if (/kashmir|srinagar|pahalgam|gulmarg|agra|india/.test(destination)) return '/images/kashmir-featured-departure.jpg';
    if (/turkey|turkiye|cappadocia|konya|pamukkale/.test(destination)) return '/images/cappadocia-featured-departure.jpg';
    if (/istanbul|balkan|greece/.test(destination)) return '/images/istanbul-featured-departure.jpg';
    return '/images/cappadocia-featured-departure.jpg';
};
const visibleAttention = computed(() => props.attention.filter((item) => item.count > 0).slice(0, 5));
const openAttention = (item: AttentionItem) => { selectedAttention.value = item; };
const detailKeyForHref = (href: string, label: string) => {
    const normalizedLabel = label.toLowerCase();
    if (normalizedLabel.includes('people on leave')) return 'leaveOnToday';
    if (normalizedLabel.includes('upcoming departure')) return 'upcomingDepartures';
    if (href.startsWith('/travel/departures/')) return 'upcomingDepartures';
    if (href.startsWith('/modules/travel/departures')) return 'departures';
    if (href.startsWith('/modules/travel/bookings') || href.startsWith('/travel/bookings')) return 'bookings';
    if (href.startsWith('/modules/finance/invoices') || href.startsWith('/travel/payments')) return 'invoices';
    if (href.startsWith('/modules/finance/receipts')) return 'receipts';
    if (href.startsWith('/modules/hr/employees')) return 'employees';
    if (href.startsWith('/modules/hr/leave')) return 'leave';
    if (href.startsWith('/modules/hr/claims')) return 'claims';
    if (href.startsWith('/modules/hr/attendance')) return 'attendance';
    if (href.startsWith('/travel/tour-load')) return 'upcomingDepartures';
    return '';
};
const dashboardItemCount = (label: string, href: string, fallback: number) => {
    if (href.startsWith('/modules/finance/invoices')) return label.toLowerCase().includes('overdue') ? props.metrics.overdueInvoices : props.metrics.invoiceCount;
    if (href.startsWith('/modules/travel/departures')) return label.toLowerCase().includes('upcoming') ? props.metrics.upcomingDepartures : props.metrics.departuresThisMonth;
    if (href.startsWith('/modules/travel/bookings')) return label.toLowerCase().includes('quote') ? props.metrics.openQuotes : props.metrics.confirmedSalesCount;
    if (href.startsWith('/modules/hr/employees')) return props.people?.activeEmployees ?? fallback;
    if (href.startsWith('/modules/hr/leave')) return label.toLowerCase().includes('review') ? (props.people?.leaveToReview ?? fallback) : (props.people?.peopleOnLeave ?? fallback);
    if (href.startsWith('/modules/hr/claims')) return props.people?.claimsToReview ?? fallback;
    if (href.startsWith('/modules/hr/attendance')) return props.people?.clockedIn ?? fallback;
    return fallback;
};
const openDashboardDetail = (label: string, detail: string, href: string, records?: AttentionRecord[], count?: number) => {
    const matchingRecords = records ?? props.dashboardDetails[detailKeyForHref(href, label)] ?? [];
    selectedAttention.value = { label, detail, count: count ?? dashboardItemCount(label, href, matchingRecords.length), tone: 'warning', href, records: matchingRecords };
};
const closeAttention = () => { selectedAttention.value = null; };
const attentionActionLabel = computed(() => {
    const path = selectedAttention.value?.href.split('?')[0] ?? '';
    const destinations: Record<string, string> = {
        '/modules/finance/invoices': 'Open Finance · Invoices',
        '/modules/travel/departures': 'Open Travel · Departures',
        '/travel/reminders': 'Open Travel · Reminders',
        '/travel/commissions': 'Open Travel · Commissions',
        '/modules/hr/leave': 'Open HR · Leave',
        '/modules/hr/claims': 'Open HR · Claims',
        '/modules/travel/bookings': 'Open Travel · Bookings',
        '/modules/finance/receipts': 'Open Finance · Receipt Payment',
        '/modules/hr/employees': 'Open HR · Employees',
        '/modules/hr/attendance': 'Open HR · Attendance',
        '/travel/tour-load': 'Open Travel · Tour Load',
        '/travel/payments': 'Open Travel · Receipt',
    };

    return destinations[path] ?? 'Open module';
});
const canOpenMetric = (href: string) => {
    if (href.startsWith('/modules/travel/departures') || href.startsWith('/travel/departures/')) return props.access.departures;
    if (href.startsWith('/travel/tour-load')) return props.access.tourLoad;
    if (href.startsWith('/travel/commissions')) return props.access.commissions;
    if (href.startsWith('/travel/reminders')) return props.access.reminders;
    if (href.startsWith('/travel/payments')) return props.access.travelPayments;
    if (href.startsWith('/modules/travel') || href.startsWith('/travel/bookings')) return props.access.bookings;
    if (href.startsWith('/modules/finance/receipts')) return props.access.receipts;
    if (href.startsWith('/finance/myinvois')) return props.access.eInvoices;
    if (href.startsWith('/modules/finance')) return props.access.invoices;
    if (href.startsWith('/modules/hr/employees')) return props.access.employees;
    if (href.startsWith('/modules/hr/leave')) return props.access.leave;
    if (href.startsWith('/modules/hr/claims')) return props.access.claims;
    if (href.startsWith('/modules/hr/attendance')) return props.access.attendance;
    return false;
};
const kpis = computed<DashboardMetric[]>(() => {
    if (role.value === 'OWNER') return [
        { label: 'Confirmed sales this month', value: money(props.metrics.confirmedSalesThisMonth), note: `${props.metrics.confirmedSalesCount} confirmed bookings`, href: '/modules/travel/bookings', tone: 'mint', icon: '↗' },
        { label: 'Outstanding payments', value: money(props.metrics.receivables), note: `${props.metrics.invoiceCount} invoices awaiting payment`, href: '/modules/finance/invoices', tone: 'rose', icon: '▤' },
        { label: 'Travellers this month', value: props.metrics.travellersThisMonth, note: `${props.metrics.departuresThisMonth} scheduled departures`, href: '/modules/travel/departures', tone: 'cyan', icon: '♙' },
        { label: 'People on leave', value: props.people?.peopleOnLeave ?? 0, note: 'Approved leave today', href: '/modules/hr/leave', tone: 'violet', icon: '◷' },
    ].filter((metric) => canOpenMetric(metric.href));
    if (role.value === 'ADMIN') return [
        { label: 'Departures this month', value: props.metrics.departuresThisMonth, note: `${props.metrics.travellersThisMonth} confirmed travellers`, href: '/modules/travel/departures', tone: 'cyan', icon: '✈' },
        { label: 'Open quotes', value: props.metrics.openQuotes, note: 'Sales team follow-up queue', href: '/modules/travel/bookings', tone: 'amber', icon: '◷' },
        { label: 'Outstanding payments', value: money(props.metrics.receivables), note: `${props.metrics.invoiceCount} finance invoices`, href: '/modules/finance/invoices', tone: 'rose', icon: '▤' },
        { label: 'Active employees', value: props.people?.activeEmployees ?? 0, note: 'Employee register', href: '/modules/hr/employees', tone: 'mint', icon: '♙' },
    ].filter((metric) => canOpenMetric(metric.href));
    if (role.value === 'ACCOUNTANT') return [
        { label: 'Outstanding payments', value: money(props.metrics.receivables), note: `${props.metrics.invoiceCount} open invoices`, href: '/modules/finance/invoices', tone: 'rose', icon: '▤' },
        { label: 'Overdue invoices', value: money(props.metrics.overdueAmount), note: `${props.metrics.overdueInvoices} need collection`, href: '/modules/finance/invoices', tone: 'amber', icon: '!' },
        { label: 'Collections this month', value: money(props.cashflow?.at(-1)?.collections ?? 0), note: 'Posted Finance receipts', href: '/modules/finance/receipts', tone: 'cyan', icon: '↗' },
        { label: 'People on leave', value: props.people?.peopleOnLeave ?? 0, note: 'Approved leave today', href: '/modules/hr/leave', tone: 'violet', icon: '◷' },
    ].filter((metric) => canOpenMetric(metric.href));
    if (role.value === 'CLERK' || role.value === 'TICKETING') return [
        { label: 'My confirmed sales', value: money(props.metrics.confirmedSalesThisMonth), note: `${props.metrics.confirmedSalesCount} bookings this month`, href: '/modules/travel/bookings', tone: 'mint', icon: '↗' },
        { label: 'My open quotes', value: props.metrics.openQuotes, note: 'Ready for follow-up', href: '/modules/travel/bookings', tone: 'amber', icon: '◷' },
        { label: 'My outstanding invoices', value: money(props.metrics.receivables), note: `${props.metrics.invoiceCount} invoices`, href: '/travel/payments', tone: 'rose', icon: '▤' },
        { label: 'My pending commission', value: money(props.metrics.pendingCommission), note: `${props.metrics.commissionCount} awaiting approval`, href: '/travel/commissions', tone: 'violet', icon: '＄' },
    ].filter((metric) => canOpenMetric(metric.href));
    if (role.value === 'HR') return [
        { label: 'Active employees', value: props.people?.activeEmployees ?? 0, note: 'Employee register', href: '/modules/hr/employees', tone: 'mint', icon: '♙' },
        { label: 'People on leave', value: props.people?.peopleOnLeave ?? 0, note: 'Approved leave today', href: '/modules/hr/leave', tone: 'violet', icon: '◷' },
        { label: 'Leave to review', value: props.people?.leaveToReview ?? 0, note: 'Pending applications', href: '/modules/hr/leave', tone: 'amber', icon: '◷' },
        { label: 'Claims to review', value: props.people?.claimsToReview ?? 0, note: 'Pending claims', href: '/modules/hr/claims', tone: 'rose', icon: '▤' },
    ].filter((metric) => canOpenMetric(metric.href));
    const available: DashboardMetric[] = [];
    if (props.access.departures) available.push({ label: 'Departures this month', value: props.metrics.departuresThisMonth, note: `${props.metrics.travellersThisMonth} confirmed travellers`, href: '/modules/travel/departures', tone: 'cyan', icon: '✈' });
    if (props.access.bookings) available.push({ label: 'Confirmed bookings', value: props.metrics.activeBookings, note: 'Active company bookings', href: '/modules/travel/bookings', tone: 'violet', icon: '✓' });
    if (props.access.invoices) available.push({ label: 'Outstanding payments', value: money(props.metrics.receivables), note: `${props.metrics.invoiceCount} open invoices`, href: '/modules/finance/invoices', tone: 'rose', icon: '▤' });
    if (props.access.employees) available.push({ label: 'Active employees', value: props.people?.activeEmployees ?? 0, note: 'Employee register', href: '/modules/hr/employees', tone: 'mint', icon: '♙' });
    if (props.access.leave) available.push({ label: 'Leave to review', value: props.people?.leaveToReview ?? 0, note: 'Pending applications', href: '/modules/hr/leave', tone: 'amber', icon: '◷' });
    if (props.access.claims) available.push({ label: 'Claims to review', value: props.people?.claimsToReview ?? 0, note: 'Pending claims', href: '/modules/hr/claims', tone: 'rose', icon: '▤' });
    if (props.access.attendance) available.push({ label: 'Clocked in', value: props.people?.clockedIn ?? 0, note: 'Currently working', href: '/modules/hr/attendance', tone: 'cyan', icon: '◷' });
    if (props.access.receipts) available.push({ label: 'Collections this month', value: money(props.cashflow?.at(-1)?.collections ?? 0), note: 'Posted Finance receipts', href: '/modules/finance/receipts', tone: 'cyan', icon: '↗' });
    return available.filter((metric) => canOpenMetric(metric.href)).slice(0, 4);
});
const cashMax = computed(() => Math.max(1, ...(props.cashflow ?? []).flatMap((month) => [month.revenue, month.collections])));
const peopleItems = computed(() => [
    { label: 'Active employees', value: props.people?.activeEmployees, href: '/modules/hr/employees', tone: 'mint', icon: '♙', visible: props.access.employees },
    { label: 'Leave to review', value: props.people?.leaveToReview, href: '/modules/hr/leave', tone: 'blue', icon: '◷', visible: props.access.leave },
    { label: 'Claims to review', value: props.people?.claimsToReview, href: '/modules/hr/claims', tone: 'amber', icon: '▤', visible: props.access.claims },
    { label: 'Clocked in', value: props.people?.clockedIn, href: '/modules/hr/attendance', tone: 'blue', icon: '◷', visible: props.access.attendance },
].filter((item) => item.visible && item.value !== null && item.value !== undefined));
const todayDepartures = computed(() => props.departures.slice(0, 6));
const openDeparture = (departure: Departure) => openDashboardDetail(`${departure.travelPackage.name} · ${departure.travelPackage.destination}`, 'Departure details', `/travel/departures/${departure.id}/operations`, [{ title: `${departure.confirmedPax} confirmed travellers`, description: `Departure ${shortDate(departure.departureDate)}`, meta: `${departure.minimumPax} minimum · ${departure.maximumPax ?? departure.travelPackage.defaultMaxPax ?? '—'} capacity · ${departure.status}` }], 1);
</script>

<template>
    <AtlasLayout>
        <Head title="MyAtlas Overview" />
        <div class="mx-auto max-w-[1600px] space-y-4">
            <header class="flex flex-wrap items-end justify-between gap-4 px-1 pb-2">
                <div><p class="text-sm font-medium text-atlas-600">{{ page.props.atlas.company?.name }}</p><h1 class="mt-1 text-[28px] font-semibold tracking-tight text-slate-950">{{ greeting }}, {{ firstName }}</h1><p class="mt-1 text-sm text-slate-500">{{ todayLabel }}</p></div>
                <div class="flex items-center gap-2"><Link v-if="access.createQuotation" href="/travel/bookings/create" class="rounded-lg bg-atlas-700 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-atlas-950">＋&nbsp; Create quotation</Link></div>
            </header>

            <section class="grid gap-3" :class="access.departures ? 'xl:grid-cols-[minmax(0,1fr)_minmax(330px,.78fr)]' : ''" aria-label="Business overview">
                <div class="grid gap-3 sm:grid-cols-2">
                    <button v-for="metric in kpis" :key="metric.label" type="button" class="flex min-h-[102px] w-full items-center gap-3 rounded-lg border border-slate-200 bg-white px-4 py-4 text-left transition hover:border-atlas-200 hover:shadow-sm" @click="openDashboardDetail(metric.label, metric.note, metric.href)">
                        <span class="grid size-11 shrink-0 place-items-center rounded-lg text-xl" :class="{ 'bg-emerald-50 text-emerald-600': metric.tone === 'mint', 'bg-rose-50 text-rose-500': metric.tone === 'rose', 'bg-atlas-50 text-atlas-600': metric.tone === 'cyan', 'bg-violet-50 text-violet-600': metric.tone === 'violet', 'bg-amber-50 text-amber-600': metric.tone === 'amber' }">{{ metric.icon }}</span>
                        <span class="min-w-0"><span class="block text-xs font-medium text-slate-600">{{ metric.label }}</span><strong class="mt-1 block truncate text-[21px] leading-6 text-slate-950">{{ metric.value }}</strong><span class="mt-1 block truncate text-[11px] text-slate-500">{{ metric.note }}</span></span>
                    </button>
                </div>
                <button v-if="access.departures" type="button" class="group relative flex min-h-[218px] overflow-hidden rounded-xl bg-slate-800 bg-cover bg-center text-left text-white shadow-sm" :style="{ backgroundImage: `linear-gradient(180deg, rgba(8,20,38,.08), rgba(8,20,38,.78)), url('${photoFor(featuredDeparture)}')` }" aria-label="View featured departure" @click="featuredDeparture ? openDeparture(featuredDeparture) : openDashboardDetail('Departures', 'Scheduled travel groups', '/modules/travel/departures')">
                    <div class="flex w-full flex-col justify-between p-5 sm:p-6"><div class="flex items-start justify-between"><span class="rounded-md border border-white/50 bg-white/15 px-2.5 py-1 text-[10px] font-semibold uppercase tracking-wide backdrop-blur">✈ &nbsp;Featured departure</span><span class="text-[10px] text-white/90">{{ featuredDeparture ? `${featuredIndex + 1} of ${upcomingDepartures.length} departures` : 'Next on the calendar' }}</span></div>
                        <div><h2 class="max-w-md text-[26px] font-semibold leading-[1.08] tracking-tight">{{ featuredDeparture ? 'Next stop, extraordinary.' : 'Every great trip starts here.' }}</h2><p class="mt-2 text-xs font-medium text-white/90">{{ featuredDeparture ? `${featuredDeparture.travelPackage.name} · ${shortDate(featuredDeparture.departureDate)}` : 'Add your first departure to the calendar' }}</p></div>
                        <div class="flex items-end gap-2 border-t border-white/25 pt-3"><strong class="text-2xl leading-none">{{ featuredDeparture ? Math.max(0, (featuredDeparture.maximumPax ?? featuredDeparture.minimumPax) - featuredDeparture.confirmedPax) : '＋' }}</strong><span class="pb-0.5 text-[11px]">{{ featuredDeparture ? (featuredDeparture.maximumPax ? 'seats remaining' : 'more to minimum') : 'create a departure' }}</span><span class="ml-auto rounded-full border border-white/50 p-2 text-lg transition group-hover:bg-white/15">↗</span><span v-if="featuredDeparture" class="ml-2 pb-1 text-[10px] text-white/85">{{ featuredDeparture.confirmedPax }} confirmed · {{ featuredDeparture.minimumPax }} minimum</span></div>
                    </div>
                </button>
            </section>

<section v-if="access.departures || attention.length" class="grid gap-3 xl:grid-cols-[minmax(0,1.55fr)_minmax(320px,.72fr)]">
                <article v-if="access.departures" class="overflow-hidden rounded-lg border border-slate-200 bg-white">
                    <header class="flex items-center justify-between border-b border-slate-200 px-4 py-3"><div class="flex items-center gap-3"><span class="text-lg text-atlas-700">▦</span><div><h2 class="text-sm font-semibold text-slate-900">Departures this month</h2><p class="mt-0.5 text-xs text-slate-500">{{ departures.length }} groups · {{ metrics.travellersThisMonth }} confirmed travellers</p></div></div><button type="button" class="text-xs font-semibold text-atlas-700" @click="openDashboardDetail('Departures this month', `${departures.length} groups · ${metrics.travellersThisMonth} confirmed travellers`, '/modules/travel/departures')">View departures&nbsp; →</button></header>
                    <div v-if="departures.length" class="flex overflow-x-auto border-b border-slate-200 px-3 py-2"> <button v-for="(departure, index) in departures.slice(0,8)" :key="departure.id" type="button" class="flex min-w-[76px] flex-col items-center rounded-md border-r border-slate-200 px-3 py-1.5 text-[10px] text-slate-500 last:border-r-0" :class="index === 0 ? 'bg-atlas-50' : 'hover:bg-slate-50'" @click="openDeparture(departure)"><span>{{ new Intl.DateTimeFormat('en-MY', { weekday: 'short' }).format(new Date(`${departure.departureDate.slice(0,10)}T00:00:00`)) }}</span><strong class="mt-0.5 text-sm text-slate-900">{{ new Date(`${departure.departureDate.slice(0,10)}T00:00:00`).getDate() }}</strong><i class="mt-1 size-1.5 rounded-full" :class="departure.confirmedPax >= departure.minimumPax ? 'bg-emerald-500' : 'bg-amber-500'"></i></button></div>
                    <div v-if="todayDepartures.length" class="overflow-x-auto"><table class="w-full min-w-[690px] text-left text-xs"><thead class="bg-slate-50 text-[9px] font-semibold uppercase tracking-wide text-slate-500"><tr><th class="px-4 py-2.5">Package / trip</th><th class="px-3 py-2.5">Departure</th><th class="px-3 py-2.5">Confirmed</th><th class="px-3 py-2.5">Capacity</th><th class="px-3 py-2.5">Readiness</th><th class="px-3 py-2.5">Next action</th></tr></thead><tbody class="divide-y divide-slate-100"><tr v-for="departure in todayDepartures" :key="departure.id" class="cursor-pointer hover:bg-slate-50" tabindex="0" @click="openDeparture(departure)" @keydown.enter="openDeparture(departure)"><td class="px-4 py-3"><span class="mr-2 inline-block h-6 w-1 align-middle rounded-full" :class="departure.confirmedPax < departure.minimumPax ? 'bg-amber-500' : 'bg-emerald-500'"></span><span class="inline-block align-middle"><strong class="block text-slate-800">{{ departure.travelPackage.name }}</strong><small class="block text-[10px] text-slate-500">{{ departure.travelPackage.destination }}</small></span></td><td class="px-3 py-3 whitespace-nowrap">{{ monthDate(departure.departureDate) }}</td><td class="px-3 py-3 whitespace-nowrap"><strong>{{ departure.confirmedPax }}</strong> pax</td><td class="px-3 py-3">{{ departure.maximumPax ?? '—' }} max</td><td class="px-3 py-3"><span class="rounded px-2 py-1 text-[10px]" :class="departure.confirmedPax < departure.minimumPax ? 'bg-amber-100 text-amber-800' : 'bg-emerald-100 text-emerald-800'">{{ departure.confirmedPax < departure.minimumPax ? 'Below minimum' : 'Minimum met' }}</span></td><td class="px-3 py-3 text-slate-600">{{ departure.confirmedPax < departure.minimumPax ? `Sell ${departure.minimumPax - departure.confirmedPax} more seats` : 'Prepare documents' }}</td></tr></tbody></table></div>
                    <div v-else class="px-4 py-7 text-center text-sm text-slate-500">No departures this month.</div>
                </article>
                <article class="overflow-hidden rounded-lg border border-slate-200 bg-white">
                    <header class="border-b border-slate-200 px-4 py-3"><h2 class="text-sm font-semibold text-slate-900">Needs attention</h2><p class="mt-0.5 text-xs text-slate-500">Prioritised from live operations</p></header>
                    <div v-if="visibleAttention.length" class="divide-y divide-slate-100"><button v-for="item in visibleAttention" :key="item.label" type="button" class="flex w-full items-center gap-3 px-4 py-3 text-left hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-atlas-500" @click="openAttention(item)"><span class="grid size-9 shrink-0 place-items-center rounded-lg text-sm" :class="item.tone === 'danger' ? 'bg-rose-50 text-rose-600' : 'bg-amber-50 text-amber-700'">{{ item.tone === 'danger' ? '!' : '◷' }}</span><span class="min-w-0 flex-1"><strong class="block truncate text-xs text-slate-800">{{ item.label }}</strong><small class="mt-0.5 block truncate text-[10px] text-slate-500">{{ item.detail }}</small></span><span class="rounded-md px-2 py-1 text-[10px] font-semibold" :class="item.tone === 'danger' ? 'bg-rose-100 text-rose-700' : 'bg-amber-100 text-amber-800'">{{ item.count }}</span><span class="text-slate-500">›</span></button></div>
                    <div v-else class="flex min-h-44 flex-col items-center justify-center px-5 text-center"><span class="grid size-9 place-items-center rounded-full bg-emerald-50 text-emerald-700">✓</span><strong class="mt-2 text-sm text-slate-800">All clear</strong><span class="mt-1 text-xs text-slate-500">There are no urgent items in your accessible work queues.</span></div>
                </article>
            </section>

<section v-if="access.tourLoad" class="overflow-hidden rounded-lg border border-slate-200 bg-white" aria-label="Tour load summary">
                <header class="flex items-center justify-between border-b border-slate-200 px-4 py-3"><div><h2 class="text-sm font-semibold text-slate-900">Tour load</h2><p class="mt-0.5 text-xs text-slate-500">Upcoming group departures and live break-even position</p></div><button type="button" class="text-xs font-medium text-atlas-700 hover:text-atlas-950" @click="openDashboardDetail('Tour load', 'Upcoming group departures and live break-even position', '/travel/tour-load')">Open tour load&nbsp; →</button></header>
                <div class="grid grid-cols-2 border-b border-slate-200 sm:grid-cols-4"><button v-for="item in [{label:'upcoming groups',value:tourLoad.departures},{label:'below break-even',value:tourLoad.belowBreakEven},{label:'need cost sheet',value:tourLoad.costingRequired},{label:'seats to review',value:tourLoad.seatsToReview}]" :key="item.label" type="button" class="border-b border-r border-slate-100 px-4 py-3 text-left hover:bg-slate-50 last:border-r-0 sm:border-b-0" @click="openDashboardDetail(item.label, 'Tour load summary', '/travel/tour-load')"><strong class="block text-lg text-slate-900">{{ item.value }}</strong><span class="text-[11px] text-slate-500">{{ item.label }}</span></button></div>
                <div v-if="upcomingDepartures.length" class="divide-y divide-slate-100"><button v-for="departure in upcomingDepartures.slice(0,3)" :key="departure.id" type="button" class="grid w-full items-center gap-2 px-4 py-3 text-left text-xs transition hover:bg-slate-50 sm:grid-cols-[minmax(0,1fr)_150px_170px_18px]" @click="openDeparture(departure)"><span><strong class="block text-slate-800">{{ departure.travelPackage.name }}</strong><span class="mt-0.5 block text-[11px] text-slate-500">{{ shortDate(departure.departureDate) }} · {{ departure.travelPackage.destination }}</span></span><span class="text-slate-600">{{ departure.confirmedPax }}/{{ departure.maximumPax ?? departure.minimumPax }} pax</span><span class="text-slate-600">{{ departure.confirmedPax < departure.minimumPax ? `Break-even ${departure.minimumPax} pax` : 'Minimum met' }}</span><span class="text-slate-400">›</span></button></div>
                <div v-else class="px-4 py-5 text-sm text-slate-500">No upcoming group departures. Create one to begin tracking tour load.</div>
            </section>

            <section class="grid gap-3 xl:grid-cols-3">
                <article v-if="cashflow && access.invoices && access.receipts" class="overflow-hidden rounded-lg border border-slate-200 bg-white xl:col-span-1"><header class="flex items-center justify-between border-b border-slate-200 px-4 py-3"><div><h2 class="text-sm font-semibold text-slate-900">Cash & collections</h2><p class="mt-0.5 text-[10px] text-slate-500">Finance invoices and posted receipts · MYR</p></div><button type="button" class="text-[10px] font-semibold text-atlas-600" @click="openDashboardDetail('Posted receipts', 'Finance collections for this month', '/modules/finance/receipts')">View payments →</button></header><div class="flex gap-4 px-4 pt-3 text-[10px] text-slate-500"><span><i class="mr-1 inline-block size-2 rounded-full bg-atlas-600"></i>Revenue</span><span><i class="mr-1 inline-block size-2 rounded-full bg-atlas-100"></i>Collections</span></div><div class="flex h-28 items-end justify-around gap-2 px-4 pb-2 pt-3" role="img" aria-label="Revenue and collections by month"> <div v-for="month in cashflow" :key="month.key" class="flex h-full flex-1 flex-col items-center justify-end gap-1"><div class="flex h-full w-full items-end justify-center gap-1 border-b border-slate-200 bg-slate-50/70"><i class="w-3 rounded-t bg-atlas-600" :style="{ height: `${month.revenue ? Math.max(3, month.revenue / cashMax * 100) : 0}%` }" :title="`Revenue ${money(month.revenue)}`"></i><i class="w-3 rounded-t bg-atlas-100" :style="{ height: `${month.collections ? Math.max(3, month.collections / cashMax * 100) : 0}%` }" :title="`Collections ${money(month.collections)}`"></i></div><span class="text-[9px] text-slate-500">{{ month.label }}</span></div></div><button type="button" class="flex w-full items-center justify-between border-t border-slate-200 bg-slate-50 px-4 py-3 text-left" @click="openDashboardDetail('Outstanding invoices', `${metrics.invoiceCount} invoices awaiting payment`, '/modules/finance/invoices')"><span><small class="block text-[10px] text-slate-500">Current receivables</small><strong class="text-sm text-slate-900">{{ money(metrics.receivables) }}</strong></span><span class="text-[10px] text-slate-500">{{ metrics.invoiceCount }} invoices outstanding&nbsp; ›</span></button></article>
                <article v-if="peopleItems.length" class="overflow-hidden rounded-lg border border-slate-200 bg-white"><header class="flex items-center justify-between border-b border-slate-200 px-4 py-3"><div><h2 class="text-sm font-semibold text-slate-900">People today</h2><p class="mt-0.5 text-[10px] text-slate-500">Human resources</p></div><button v-if="access.employees" type="button" class="text-[10px] font-semibold text-atlas-600" @click="openDashboardDetail('Active employees', 'Employee register', '/modules/hr/employees')">View employees →</button></header><div class="grid grid-cols-2"><button v-for="item in peopleItems" :key="item.label" type="button" class="flex min-h-[72px] items-center gap-3 border-b border-r border-slate-100 px-4 py-3 text-left hover:bg-slate-50 last:border-r-0" @click="openDashboardDetail(item.label, 'People summary', item.href)"><span class="text-lg" :class="item.tone === 'mint' ? 'text-emerald-600' : item.tone === 'amber' ? 'text-amber-600' : 'text-atlas-600'">{{ item.icon }}</span><span><strong class="block text-base leading-5 text-slate-900">{{ item.value }}</strong><small class="text-[10px] text-slate-500">{{ item.label }}</small></span></button></div></article>
                <article v-if="access.departures" class="overflow-hidden rounded-lg border border-slate-200 bg-white"><header class="flex items-center justify-between border-b border-slate-200 px-4 py-3"><div><h2 class="text-sm font-semibold text-slate-900">Upcoming departures</h2><p class="mt-0.5 text-xs text-slate-500">Next scheduled groups</p></div><button type="button" class="text-[10px] font-semibold text-atlas-600" @click="openDashboardDetail('Upcoming departures', 'Next scheduled groups', '/modules/travel/departures')">View all →</button></header><div v-if="upcomingDepartures.length" class="divide-y divide-slate-100"><button v-for="departure in upcomingDepartures.slice(0,4)" :key="departure.id" type="button" class="flex w-full items-center gap-2 px-4 py-3 text-left hover:bg-slate-50" @click="openDeparture(departure)"><time class="w-12 shrink-0 text-[10px] font-medium text-slate-600">{{ monthDate(departure.departureDate) }}</time><span class="min-w-0 flex-1"><strong class="block truncate text-[10px] text-slate-800">{{ departure.travelPackage.destination }} · {{ departure.travelPackage.name }}</strong><small class="text-[9px] text-slate-500">{{ departure.confirmedPax }}/{{ departure.minimumPax }} pax</small></span><span class="rounded px-1.5 py-1 text-[9px]" :class="departure.confirmedPax >= departure.minimumPax ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-100 text-amber-800'">{{ departure.confirmedPax >= departure.minimumPax ? 'Ready' : 'Below min' }}</span></button></div><p v-else class="px-4 py-8 text-center text-xs text-slate-500">No scheduled departures.</p></article>
            </section>
        </div>
        <div v-if="selectedAttention" class="fixed inset-0 z-[100] flex items-center justify-center bg-slate-950/50 p-4" @click.self="closeAttention">
            <section class="flex max-h-[min(80vh,720px)] w-full max-w-2xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl" role="dialog" aria-modal="true" :aria-label="selectedAttention.label">
                <header class="flex items-start justify-between gap-4 border-b border-slate-200 px-5 py-4 sm:px-6">
                    <div><h2 class="text-lg font-semibold text-slate-950">{{ selectedAttention.label }}</h2><p class="mt-1 text-sm text-slate-600">{{ selectedAttention.detail }} · {{ selectedAttention.count }} record{{ selectedAttention.count === 1 ? '' : 's' }}</p></div>
                    <button type="button" class="grid size-9 shrink-0 place-items-center rounded-lg text-slate-500 hover:bg-slate-100 hover:text-slate-900" aria-label="Close details" @click="closeAttention">×</button>
                </header>
                <div class="min-h-0 flex-1 overflow-y-auto p-4 sm:p-6">
                    <ul v-if="selectedAttention.records.length" class="divide-y divide-slate-100 rounded-xl border border-slate-200">
                        <li v-for="(record, index) in selectedAttention.records" :key="`${record.title}-${index}`" class="px-4 py-3">
                            <strong class="block text-sm text-slate-900">{{ record.title }}</strong>
                            <span v-if="record.description" class="mt-0.5 block text-sm text-slate-600">{{ record.description }}</span>
                            <small v-if="record.meta" class="mt-1 block text-xs text-slate-500">{{ record.meta }}</small>
                        </li>
                    </ul>
                    <p v-else class="rounded-xl border border-dashed border-slate-300 px-4 py-10 text-center text-sm text-slate-500">No matching records are available to preview.</p>
                    <p v-if="selectedAttention.count > selectedAttention.records.length" class="mt-3 text-xs text-slate-500">Showing the first {{ selectedAttention.records.length }} records. Open the module to see the full list.</p>
                </div>
                <footer class="flex justify-end gap-3 border-t border-slate-200 px-5 py-4 sm:px-6">
                    <button type="button" class="rounded-lg border border-slate-300 px-4 py-2.5 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="closeAttention">Close</button>
                    <Link :href="selectedAttention.href" class="rounded-lg bg-atlas-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-800" @click="closeAttention">{{ attentionActionLabel }}</Link>
                </footer>
            </section>
        </div>
    </AtlasLayout>
</template>
