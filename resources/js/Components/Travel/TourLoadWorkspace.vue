<script setup lang="ts">
import TravelFormDialog from './TravelFormDialog.vue';
import ActionIcon from '../ActionIcon.vue';
import { computed, nextTick, ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';

interface CostComponent { id: string; type: string; name: string; supplierName: string | null; costBasis: string; quantity: string; originalCurrency: string; unitCostOriginal: string; lockedFxRate: string; currentFxRate: string | null; notes: string | null }
interface Allotment { id: string; type: string; supplierName: string; reference: string | null; blockedQuantity: number; releasedQuantity: number; depositCurrency: string; depositAmount: string; materializationDate: string | null; releaseDeadlineDate: string; status: string; notes: string | null }
const props = defineProps<{
    departure: { id: string; departureDate: string; returnDate: string; minimumPax: number; maximumPax: number | null; status: string };
    package: { name: string; destination: string };
    sheet: { sellingCurrency: string; notes: string | null } | null;
    components: CostComponent[];
    allotments: Allotment[];
    supplierBills: { id: string; number: string; currency: string; total: string; status: string }[];
    supplierMatches: { id: string; componentId: string | null; supplierInvoiceId: string; amountOriginal: string; fxRate: string; amountMyr: string; number: string; currency: string }[];
    confirmed: { pax: string; revenue: string };
    canManage: boolean;
}>();

const base = `/travel/departures/${props.departure.id}`;
const componentTypes = ['AIR', 'LAND', 'HOTEL', 'TRANSPORT', 'TIPPING', 'VISA', 'INSURANCE', 'MEALS', 'ACTIVITIES', 'OTHER'];
const showSheetForm = ref(false);
const showMatchForm = ref(false);
const showCostForm = ref(false);
const showAllotmentForm = ref(false);
const costFormElement = ref<HTMLFormElement | null>(null);
const allotmentFormElement = ref<HTMLFormElement | null>(null);
const componentId = ref<string | null>(null);
const allotmentId = ref<string | null>(null);
const sheetForm = useForm({ sellingCurrency: props.sheet?.sellingCurrency ?? 'MYR', notes: props.sheet?.notes ?? '' });
const componentForm = useForm({ type: 'LAND', name: '', supplierName: '', costBasis: 'PER_PAX', quantity: '1', originalCurrency: 'MYR', unitCostOriginal: '0', lockedFxRate: '1', currentFxRate: '', notes: '' });
const allotmentForm = useForm({ type: 'AIR', supplierName: '', reference: '', blockedQuantity: 30, releasedQuantity: 0, depositCurrency: 'MYR', depositAmount: '0', materializationDate: '', releaseDeadlineDate: '', status: 'ACTIVE', notes: '' });
const matchForm = useForm({ supplierInvoiceId: '', componentId: '', amountOriginal: '', fxRate: '1', notes: '' });
const pax = computed(() => Number(props.confirmed.pax || 0));
const revenue = computed(() => Number(props.confirmed.revenue || 0));
const fixedCost = computed(() => props.components.filter((row) => row.costBasis === 'FIXED').reduce((sum, row) => sum + Number(row.quantity) * Number(row.unitCostOriginal) * Number(row.lockedFxRate), 0));
const variableCost = computed(() => props.components.filter((row) => row.costBasis === 'PER_PAX').reduce((sum, row) => sum + Number(row.quantity) * Number(row.unitCostOriginal) * Number(row.lockedFxRate), 0));
const margin = computed(() => revenue.value - fixedCost.value - variableCost.value * pax.value);
const averageSell = computed(() => pax.value > 0 ? revenue.value / pax.value : null);
const breakEven = computed(() => averageSell.value !== null && averageSell.value > variableCost.value ? Math.ceil(fixedCost.value / (averageSell.value - variableCost.value)) : null);
const capacity = computed(() => props.departure.maximumPax ?? props.departure.minimumPax);
const myr = (value: number) => `RM ${value.toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

function resetCostForm() { componentId.value = null; componentForm.reset(); componentForm.type = 'LAND'; componentForm.costBasis = 'PER_PAX'; componentForm.quantity = '1'; componentForm.originalCurrency = 'MYR'; componentForm.unitCostOriginal = '0'; componentForm.lockedFxRate = '1'; componentForm.currentFxRate = ''; showCostForm.value = false; }
async function openCostForm() {
    if (showCostForm.value) {
        resetCostForm();
        return;
    }
    showAllotmentForm.value = false;
    showCostForm.value = true;
    await nextTick();
    costFormElement.value?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    costFormElement.value?.querySelector('select, input')?.focus({ preventScroll: true });
}
function editComponent(row: CostComponent) {
    componentId.value = row.id;
    Object.assign(componentForm, { type: row.type, name: row.name, supplierName: row.supplierName ?? '', costBasis: row.costBasis, quantity: String(row.quantity), originalCurrency: row.originalCurrency, unitCostOriginal: String(row.unitCostOriginal), lockedFxRate: String(row.lockedFxRate), currentFxRate: row.currentFxRate ? String(row.currentFxRate) : '', notes: row.notes ?? '' });
    showCostForm.value = true;
}
function saveComponent() {
    componentForm.transform((data) => ({ ...data, currentFxRate: data.currentFxRate || null }));
    const options = { onSuccess: resetCostForm };
    if (componentId.value) componentForm.put(`${base}/cost-components/${componentId.value}`, options);
    else componentForm.post(`${base}/cost-components`, options);
}
function removeComponent(id: string) { if (window.confirm('Remove this cost component?')) router.delete(`${base}/cost-components/${id}`); }
function resetAllotmentForm() { allotmentId.value = null; allotmentForm.reset(); allotmentForm.type = 'AIR'; allotmentForm.blockedQuantity = 30; allotmentForm.releasedQuantity = 0; allotmentForm.depositCurrency = 'MYR'; allotmentForm.depositAmount = '0'; allotmentForm.status = 'ACTIVE'; showAllotmentForm.value = false; }
async function openAllotmentForm() {
    if (showAllotmentForm.value) {
        resetAllotmentForm();
        return;
    }
    showCostForm.value = false;
    showAllotmentForm.value = true;
    await nextTick();
    allotmentFormElement.value?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    allotmentFormElement.value?.querySelector('select, input')?.focus({ preventScroll: true });
}
function editAllotment(row: Allotment) {
    allotmentId.value = row.id;
    Object.assign(allotmentForm, { type: row.type, supplierName: row.supplierName, reference: row.reference ?? '', blockedQuantity: row.blockedQuantity, releasedQuantity: row.releasedQuantity, depositCurrency: row.depositCurrency, depositAmount: String(row.depositAmount), materializationDate: row.materializationDate?.slice(0, 10) ?? '', releaseDeadlineDate: row.releaseDeadlineDate.slice(0, 10), status: row.status, notes: row.notes ?? '' });
    showAllotmentForm.value = true;
}
function saveAllotment() {
    allotmentForm.transform((data) => ({ ...data, materializationDate: data.materializationDate || null }));
    const options = { onSuccess: resetAllotmentForm };
    if (allotmentId.value) allotmentForm.put(`${base}/allotments/${allotmentId.value}`, options);
    else allotmentForm.post(`${base}/allotments`, options);
}
function removeAllotment(id: string) { if (window.confirm('Remove this allotment?')) router.delete(`${base}/allotments/${id}`); }
function saveMatch() {
    matchForm.transform((data) => ({ ...data, componentId: data.componentId || null }));
    matchForm.post(`${base}/supplier-matches`, { onSuccess: () => { matchForm.reset(); showMatchForm.value = false; } });
}
function removeMatch(id: string) { if (window.confirm('Remove this supplier bill match?')) router.delete(`${base}/supplier-matches/${id}`); }
</script>

<template>
    <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" aria-label="Selected departure costing workspace">
        <header class="flex flex-wrap items-center justify-between gap-4 border-b border-slate-200 px-5 py-4">
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2"><h2 class="text-base font-semibold text-slate-950">{{ package.name }}</h2><span class="text-xs text-slate-500">{{ departure.departureDate.slice(0, 10) }} · {{ package.destination }}</span><span class="rounded-full bg-amber-50 px-2.5 py-1 text-[11px] font-semibold text-amber-800">{{ components.length ? 'Costing in progress' : 'Costing required' }}</span></div>
                <p class="mt-1 text-xs text-slate-500">Live cost sheet for {{ pax }} confirmed pax using actual selling prices and locked supplier costs.</p>
            </div>
            <div v-if="canManage" class="flex flex-wrap gap-2">
                <button type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50" :aria-expanded="showCostForm" @click="openCostForm">{{ showCostForm ? 'Close cost form' : '＋ Add cost' }}</button>
                <button type="button" class="rounded-lg bg-teal-700 px-3 py-2 text-sm font-semibold text-white hover:bg-teal-800" :aria-expanded="showAllotmentForm" @click="openAllotmentForm">{{ showAllotmentForm ? 'Close allotment form' : '＋ Add allotment' }}</button>
            </div>
        </header>

        <div class="grid lg:grid-cols-[minmax(0,1.8fr)_minmax(270px,.8fr)]">
            <div class="min-w-0 border-b border-slate-200 lg:border-b-0 lg:border-r">
                <div class="flex items-center justify-between px-5 py-3"><div><h3 class="text-xs font-semibold text-slate-900">Live cost sheet</h3><p class="mt-1 text-[11px] text-slate-500">Fixed costs {{ myr(fixedCost) }} · Cost per passenger {{ myr(variableCost) }}</p></div><span class="text-xs text-slate-500">{{ components.length }} components</span></div>
                <div v-if="components.length" class="overflow-x-auto">
                    <table class="w-full min-w-[680px] text-left text-xs">
                        <thead class="bg-slate-50 text-[10px] font-semibold uppercase tracking-wide text-slate-500"><tr><th class="px-5 py-2.5">Cost component</th><th class="px-3 py-2.5">Basis</th><th class="px-3 py-2.5">Supplier</th><th class="px-3 py-2.5">Original cost</th><th class="px-3 py-2.5">Locked MYR</th><th v-if="canManage" class="px-4 py-2.5 text-right">Action</th></tr></thead>
                        <tbody class="divide-y divide-slate-100"><tr v-for="row in components" :key="row.id"><td class="px-5 py-3"><strong class="block text-slate-900">{{ row.name }}</strong><span class="text-[10px] text-slate-500">{{ row.type }}</span></td><td class="px-3 py-3">{{ row.costBasis === 'PER_PAX' ? 'Per pax' : 'Fixed' }}</td><td class="px-3 py-3">{{ row.supplierName || '—' }}</td><td class="px-3 py-3">{{ row.quantity }} × {{ row.originalCurrency }} {{ Number(row.unitCostOriginal).toFixed(2) }}</td><td class="whitespace-nowrap px-3 py-3 font-medium">{{ myr(Number(row.quantity) * Number(row.unitCostOriginal) * Number(row.lockedFxRate)) }}</td><td v-if="canManage" class="px-4 py-3 text-right"><button type="button" @click="editComponent(row)" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Edit" title="Edit"><ActionIcon name="edit" /></button><button type="button" aria-label="Remove cost component" title="Remove cost component" @click="removeComponent(row.id)" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-rose-600 hover:bg-rose-50 hover:text-rose-700"><ActionIcon name="delete" /></button></td></tr></tbody>
                    </table>
                </div>
                <div v-else class="px-5 py-8 text-center">
                    <div class="mx-auto grid size-9 place-items-center rounded-lg bg-teal-50 text-teal-700"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" class="size-5"><path stroke-linecap="round" stroke-linejoin="round" d="M7 3.75h7l4 4v12.5H7a2 2 0 0 1-2-2v-12.5a2 2 0 0 1 2-2Z"/><path stroke-linecap="round" stroke-linejoin="round" d="M14 3.75v4h4m-9 4h6m-6 3h6m-6 3h4"/></svg></div>
                    <p class="mt-2 text-xs font-semibold text-slate-900">Costing has not been entered</p><p class="mx-auto mt-1 max-w-xs text-[11px] text-slate-500">Add flight, land, hotel, tipping or visa costs to calculate break-even and live margin.</p>
                    <button v-if="canManage" type="button" class="mt-3 text-xs font-semibold text-teal-700 hover:underline" @click="openCostForm">Add first cost</button>
                </div>
                <div class="border-t border-slate-200 p-5">
                    <button v-if="canManage" type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-xs font-semibold text-slate-700" @click="sheetForm.clearErrors(); showSheetForm = true">Edit cost sheet</button><TravelFormDialog v-if="canManage && showSheetForm" title="Edit cost sheet" :busy="sheetForm.processing" @close="showSheetForm = false"><form class="flex flex-wrap items-end gap-3" @submit.prevent="sheetForm.put(`${base}/cost-sheet`, { onSuccess: () => showSheetForm = false })">
                        <label class="text-xs font-medium text-slate-700">Selling currency<input v-model="sheetForm.sellingCurrency" required maxlength="3" class="mt-1 block w-24 rounded-lg border border-slate-300 px-3 py-2"></label>
                        <label class="min-w-48 flex-1 text-xs font-medium text-slate-700">Cost sheet notes<input v-model="sheetForm.notes" maxlength="5000" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                        <button v-if="canManage" :disabled="sheetForm.processing" class="rounded-lg border border-slate-300 px-3 py-2 text-xs font-semibold text-slate-700 disabled:opacity-50">Save sheet</button>
                    </form></TravelFormDialog>
                </div>
            </div>

            <aside class="divide-y divide-slate-200">
                <section class="p-5">
                    <h3 class="text-xs font-semibold text-slate-900">Pax &amp; pricing</h3>
                    <dl class="mt-3 space-y-2 text-xs"><div class="flex justify-between gap-3"><dt class="text-slate-500">Capacity</dt><dd class="font-semibold text-slate-900">{{ capacity }}</dd></div><div class="flex justify-between gap-3"><dt class="text-slate-500">Confirmed pax</dt><dd class="font-semibold text-slate-900">{{ pax }}</dd></div><div class="flex justify-between gap-3"><dt class="text-slate-500">Break-even pax</dt><dd class="font-semibold text-slate-900">{{ breakEven === null ? 'Set costing' : breakEven }}</dd></div><div class="flex justify-between gap-3"><dt class="text-slate-500">Average sold price</dt><dd class="font-semibold text-slate-900">{{ averageSell === null ? '—' : myr(averageSell) }}</dd></div><div class="flex justify-between gap-3"><dt class="text-slate-500">Confirmed revenue</dt><dd class="font-semibold text-slate-900">{{ myr(revenue) }}</dd></div><div class="flex justify-between gap-3"><dt class="text-slate-500">Live margin</dt><dd class="font-semibold" :class="margin < 0 ? 'text-rose-700' : 'text-emerald-700'">{{ components.length ? myr(margin) : '—' }}</dd></div></dl>
                </section>
                <section class="p-5">
                    <div class="flex items-center justify-between gap-2"><div><h3 class="text-xs font-semibold text-slate-900">Supplier allotments</h3><p class="mt-1 text-[11px] text-slate-500">Airline and hotel release deadlines</p></div><span class="text-[11px] text-slate-500">{{ allotments.length }}</span></div>
                    <div v-if="allotments.length" class="mt-3 space-y-2">
                        <article v-for="row in allotments" :key="row.id" class="rounded-lg border border-slate-200 p-3 text-xs"><div class="flex items-start justify-between gap-2"><div><p class="font-semibold text-slate-900">{{ row.type }} · {{ row.supplierName }}</p><p class="mt-1 text-slate-500">{{ row.blockedQuantity - row.releasedQuantity }} remaining · release {{ row.releaseDeadlineDate.slice(0, 10) }}</p><p v-if="row.reference" class="mt-1 text-slate-500">Ref {{ row.reference }}</p></div><div v-if="canManage" class="flex gap-2"><button type="button" class="font-medium text-atlas-700" @click="editAllotment(row)">Edit</button><button type="button" class="text-rose-600" :aria-label="`Remove ${row.supplierName} allotment`" @click="removeAllotment(row.id)"><svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" class="size-4"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h12M8 6V4h4v2m-7 0 .6 10h6.8L13 6m-4 3v4m2-4v4"/></svg></button></div></div></article>
                    </div>
                    <p v-else class="mt-3 rounded-lg bg-slate-50 p-3 text-[11px] text-slate-500">No supplier blocks added yet.</p>
                </section>
            </aside>
        </div>

        <section v-if="canManage" class="border-t border-slate-200 p-5">
            <div class="flex flex-wrap items-center justify-between gap-2"><div><h3 class="text-xs font-semibold text-slate-900">Supplier bill matching</h3><p class="mt-1 text-[11px] text-slate-500">Compare actual supplier invoices against the planned costs.</p></div><span class="text-[11px] text-slate-500">{{ supplierMatches.length }} matched bills</span></div>
            <div v-if="supplierMatches.length" class="mt-3 overflow-x-auto"><table class="w-full min-w-[540px] text-left text-xs"><thead class="text-[10px] font-semibold uppercase text-slate-500"><tr><th class="py-2">Bill</th><th class="py-2">Cost component</th><th class="py-2">Bill amount</th><th class="py-2">MYR amount</th><th class="py-2 text-right">Action</th></tr></thead><tbody class="divide-y divide-slate-100"><tr v-for="row in supplierMatches" :key="row.id"><td class="py-2">{{ row.number }}</td><td class="py-2">{{ components.find((item) => item.id === row.componentId)?.name ?? 'General' }}</td><td class="py-2">{{ row.currency }} {{ row.amountOriginal }}</td><td class="py-2">{{ myr(Number(row.amountMyr)) }}</td><td class="py-2 text-right"><button type="button"  :aria-label="`Remove supplier bill match ${row.number}`" @click="removeMatch(row.id)" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-rose-600 hover:bg-rose-50 hover:text-rose-700" title="Delete"><ActionIcon name="delete" /></button></td></tr></tbody></table></div>
            <button type="button" class="mt-5 rounded-xl bg-atlas-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-700" @click="matchForm.clearErrors(); showMatchForm = true">Match supplier bill</button><TravelFormDialog v-if="showMatchForm" title="Match supplier bill" :busy="matchForm.processing" @close="showMatchForm = false"><form class="mt-3 grid gap-2 border-t border-slate-100 pt-3 sm:grid-cols-2 lg:grid-cols-5" @submit.prevent="saveMatch"><label class="text-[11px] font-medium">Supplier bill<select v-model="matchForm.supplierInvoiceId" required class="mt-1 w-full rounded-md border border-slate-300 bg-white px-2 py-2"><option value="">Select bill</option><option v-for="bill in supplierBills" :key="bill.id" :value="bill.id">{{ bill.number }} · {{ bill.currency }} {{ bill.total }}</option></select></label><label class="text-[11px] font-medium">Cost component<select v-model="matchForm.componentId" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-2 py-2"><option value="">General</option><option v-for="item in components" :key="item.id" :value="item.id">{{ item.name }}</option></select></label><label class="text-[11px] font-medium">Bill currency amount<input v-model="matchForm.amountOriginal" required type="number" min="0.01" step="0.01" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-2 py-2"></label><label class="text-[11px] font-medium">FX rate to MYR<input v-model="matchForm.fxRate" required type="number" min="0.00000001" step="0.00000001" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-2 py-2"></label><div class="flex items-end"><button :disabled="matchForm.processing || !supplierBills.length" class="w-full rounded-md bg-teal-700 px-3 py-2 text-xs font-semibold text-white disabled:opacity-50">Match supplier bill</button></div><label class="text-[11px] font-medium sm:col-span-2 lg:col-span-5">Notes<input v-model="matchForm.notes" maxlength="1000" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-2 py-2"></label><p v-if="Object.keys(matchForm.errors).length" class="text-xs text-rose-700 sm:col-span-2 lg:col-span-5">{{ Object.values(matchForm.errors).join(' · ') }}</p></form></TravelFormDialog>
        </section>

        <Teleport to="body">
            <div v-if="showCostForm && canManage" class="fixed inset-0 z-[90] flex items-center justify-center overflow-y-auto bg-slate-950/55 p-3 backdrop-blur-sm sm:p-6" role="presentation" @click.self="resetCostForm">
                <section class="my-auto w-full max-w-3xl overflow-hidden rounded-2xl bg-white shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="tour-cost-dialog-title">
                    <header class="flex items-start justify-between gap-4 border-b border-slate-200 px-5 py-4"><div><h2 id="tour-cost-dialog-title" class="text-base font-semibold text-slate-950">{{ componentId ? 'Edit cost' : 'Add cost component' }}</h2><p class="mt-1 text-xs text-slate-500">Enter the supplier amount and locked exchange rate used for this tour.</p></div><button type="button" aria-label="Close cost form" class="grid size-11 shrink-0 cursor-pointer place-items-center rounded-xl bg-slate-100 text-slate-700 transition hover:bg-slate-200 hover:text-slate-950 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 disabled:cursor-default disabled:opacity-40" @click="resetCostForm"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" class="size-6"><path d="m6 6 12 12M18 6 6 18" /></svg></button></header>
                    <form ref="costFormElement" class="grid max-h-[calc(100dvh-9rem)] gap-3 overflow-y-auto p-5 sm:grid-cols-2" @submit.prevent="saveComponent">
                        <label class="text-xs font-medium text-slate-700">Type<select v-model="componentForm.type" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2"><option v-for="type in componentTypes" :key="type">{{ type }}</option></select></label>
                        <label class="text-xs font-medium text-slate-700">Name<input v-model="componentForm.name" required maxlength="160" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2"></label>
                        <label class="text-xs font-medium text-slate-700">Supplier<input v-model="componentForm.supplierName" maxlength="160" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2"></label>
                        <label class="text-xs font-medium text-slate-700">Cost basis<select v-model="componentForm.costBasis" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2"><option value="FIXED">Fixed tour cost</option><option value="PER_PAX">Per passenger</option></select></label>
                        <label class="text-xs font-medium text-slate-700">Quantity<input v-model="componentForm.quantity" required type="number" min="0.0001" step="0.0001" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2"></label>
                        <label class="text-xs font-medium text-slate-700">Currency<input v-model="componentForm.originalCurrency" required maxlength="3" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2"></label>
                        <label class="text-xs font-medium text-slate-700">Unit cost<input v-model="componentForm.unitCostOriginal" required type="number" min="0" step="0.0001" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2"></label>
                        <label class="text-xs font-medium text-slate-700">Locked FX rate to MYR<input v-model="componentForm.lockedFxRate" required type="number" min="0.00000001" step="0.00000001" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2"></label>
                        <label class="text-xs font-medium text-slate-700">Current FX rate<input v-model="componentForm.currentFxRate" type="number" min="0.00000001" step="0.00000001" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2"></label>
                        <label class="text-xs font-medium text-slate-700 sm:col-span-2">Notes<input v-model="componentForm.notes" maxlength="5000" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2"></label>
                        <p v-if="Object.keys(componentForm.errors).length" class="rounded-lg bg-rose-50 p-3 text-xs text-rose-700 sm:col-span-2">{{ Object.values(componentForm.errors).join(' · ') }}</p>
                        <div class="flex justify-end gap-2 border-t border-slate-100 pt-4 sm:col-span-2"><button type="button" class="rounded-lg border border-slate-300 px-4 py-2 text-xs font-semibold text-slate-700" @click="resetCostForm">Cancel</button><button :disabled="componentForm.processing" class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white disabled:opacity-50">{{ componentForm.processing ? 'Saving…' : componentId ? 'Update cost' : 'Save cost' }}</button></div>
                    </form>
                </section>
            </div>

            <div v-if="showAllotmentForm && canManage" class="fixed inset-0 z-[90] flex items-center justify-center overflow-y-auto bg-slate-950/55 p-3 backdrop-blur-sm sm:p-6" role="presentation" @click.self="resetAllotmentForm">
                <section class="my-auto w-full max-w-2xl overflow-hidden rounded-2xl bg-white shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="tour-allotment-dialog-title">
                    <header class="flex items-start justify-between gap-4 border-b border-slate-200 px-5 py-4"><div><h2 id="tour-allotment-dialog-title" class="text-base font-semibold text-slate-950">{{ allotmentId ? 'Edit allotment' : 'Add supplier allotment' }}</h2><p class="mt-1 text-xs text-slate-500">Track airline or hotel inventory, deposit and release deadline.</p></div><button type="button" aria-label="Close allotment form" class="grid size-11 shrink-0 cursor-pointer place-items-center rounded-xl bg-slate-100 text-slate-700 transition hover:bg-slate-200 hover:text-slate-950 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 disabled:cursor-default disabled:opacity-40" @click="resetAllotmentForm"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" class="size-6"><path d="m6 6 12 12M18 6 6 18" /></svg></button></header>
                    <form ref="allotmentFormElement" class="grid max-h-[calc(100dvh-9rem)] gap-3 overflow-y-auto p-5 sm:grid-cols-2" @submit.prevent="saveAllotment">
                        <label class="text-xs font-medium text-slate-700">Type<select v-model="allotmentForm.type" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2"><option>AIR</option><option>HOTEL</option></select></label>
                        <label class="text-xs font-medium text-slate-700">Supplier<input v-model="allotmentForm.supplierName" required maxlength="160" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2"></label>
                        <label class="text-xs font-medium text-slate-700">Reference<input v-model="allotmentForm.reference" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2"></label>
                        <label class="text-xs font-medium text-slate-700">Blocked seats / rooms<input v-model.number="allotmentForm.blockedQuantity" required type="number" min="1" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2"></label>
                        <label class="text-xs font-medium text-slate-700">Released quantity<input v-model.number="allotmentForm.releasedQuantity" required type="number" min="0" :max="allotmentForm.blockedQuantity" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2"></label>
                        <label class="text-xs font-medium text-slate-700">Deposit amount<input v-model="allotmentForm.depositAmount" required type="number" min="0" step="0.01" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2"></label>
                        <label class="text-xs font-medium text-slate-700">Deposit currency<input v-model="allotmentForm.depositCurrency" required maxlength="3" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2"></label>
                        <label class="text-xs font-medium text-slate-700">Materialization date<input v-model="allotmentForm.materializationDate" type="date" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2"></label>
                        <label class="text-xs font-medium text-slate-700">Release deadline<input v-model="allotmentForm.releaseDeadlineDate" required type="date" :max="departure.departureDate.slice(0, 10)" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2"><span class="mt-1 block font-normal text-slate-500">On or before {{ departure.departureDate.slice(0, 10) }}.</span><span v-if="allotmentForm.errors.releaseDeadlineDate" class="mt-1 block font-medium text-rose-700">{{ allotmentForm.errors.releaseDeadlineDate }}</span></label>
                        <label class="text-xs font-medium text-slate-700">Status<select v-model="allotmentForm.status" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2"><option>ACTIVE</option><option>RELEASED</option><option>FINALIZED</option><option>CANCELLED</option></select></label>
                        <label class="text-xs font-medium text-slate-700 sm:col-span-2">Notes<input v-model="allotmentForm.notes" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2"></label>
                        <p v-if="Object.keys(allotmentForm.errors).length" class="rounded-lg bg-rose-50 p-3 text-xs text-rose-700 sm:col-span-2">{{ Object.values(allotmentForm.errors).join(' · ') }}</p>
                        <div class="flex justify-end gap-2 border-t border-slate-100 pt-4 sm:col-span-2"><button type="button" class="rounded-lg border border-slate-300 px-4 py-2 text-xs font-semibold text-slate-700" @click="resetAllotmentForm">Cancel</button><button :disabled="allotmentForm.processing" class="rounded-lg bg-teal-700 px-4 py-2 text-xs font-semibold text-white disabled:opacity-50">{{ allotmentForm.processing ? 'Saving…' : 'Save allotment' }}</button></div>
                    </form>
                </section>
            </div>
        </Teleport>
    </section>
</template>
