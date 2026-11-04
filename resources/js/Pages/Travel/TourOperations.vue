<script setup lang="ts">
import { displayDayMonthYear } from '../../dateFormat';
import TravelFormDialog from '../../Components/Travel/TravelFormDialog.vue';
import ActionIcon from '../../Components/ActionIcon.vue';
import { computed, ref } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';
import { confirmAction } from '../../confirmAction';

interface CostComponent { id: string; type: string; name: string; supplierName: string | null; costBasis: string; quantity: string; originalCurrency: string; unitCostOriginal: string; lockedFxRate: string; currentFxRate: string | null; notes: string | null }
interface Allotment { id: string; type: string; supplierName: string; reference: string | null; blockedQuantity: number; releasedQuantity: number; depositCurrency: string; depositAmount: string; materializationDate: string | null; releaseDeadlineDate: string; status: string; notes: string | null }
const props = defineProps<{
    departure: { createdBy: string | null; created_at: string | null; id: string; departureDate: string; returnDate: string; minimumPax: number; maximumPax: number | null; status: string };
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
const showCostForm = ref(false);
const showAllotmentForm = ref(false);
const showMatchForm = ref(false);
const showSheetForm = ref(false);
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
const myr = (value: number) => `RM ${value.toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

function editComponent(row: CostComponent) {
    componentForm.clearErrors();
    showCostForm.value = true;
    componentId.value = row.id;
    Object.assign(componentForm, { type: row.type, name: row.name, supplierName: row.supplierName ?? '', costBasis: row.costBasis, quantity: String(row.quantity), originalCurrency: row.originalCurrency, unitCostOriginal: String(row.unitCostOriginal), lockedFxRate: String(row.lockedFxRate), currentFxRate: row.currentFxRate ? String(row.currentFxRate) : '', notes: row.notes ?? '' });
}
function saveComponent() {
    const options = { onSuccess: () => { componentId.value = null; componentForm.reset(); showCostForm.value = false; } };
    componentForm.transform((data) => ({ ...data, currentFxRate: data.currentFxRate || null }));
    if (componentId.value) componentForm.put(`${base}/cost-components/${componentId.value}`, options);
    else componentForm.post(`${base}/cost-components`, options);
}
async function removeComponent(id: string) {
    if (await confirmAction('Remove this cost component?')) router.delete(`${base}/cost-components/${id}`);
}
function editAllotment(row: Allotment) {
    allotmentForm.clearErrors();
    showAllotmentForm.value = true;
    allotmentId.value = row.id;
    Object.assign(allotmentForm, { type: row.type, supplierName: row.supplierName, reference: row.reference ?? '', blockedQuantity: row.blockedQuantity, releasedQuantity: row.releasedQuantity, depositCurrency: row.depositCurrency, depositAmount: String(row.depositAmount), materializationDate: row.materializationDate?.slice(0, 10) ?? '', releaseDeadlineDate: row.releaseDeadlineDate.slice(0, 10), status: row.status, notes: row.notes ?? '' });
}
function saveAllotment() {
    const options = { onSuccess: () => { allotmentId.value = null; allotmentForm.reset(); showAllotmentForm.value = false; } };
    allotmentForm.transform((data) => ({ ...data, materializationDate: data.materializationDate || null }));
    if (allotmentId.value) allotmentForm.put(`${base}/allotments/${allotmentId.value}`, options);
    else allotmentForm.post(`${base}/allotments`, options);
}
async function removeAllotment(id: string) {
    if (await confirmAction('Remove this allotment?')) router.delete(`${base}/allotments/${id}`);
}
function saveMatch() {
    matchForm.transform((data) => ({ ...data, componentId: data.componentId || null }));
    matchForm.post(`${base}/supplier-matches`, { onSuccess: () => { matchForm.reset(); showMatchForm.value = false; } });
}
async function removeMatch(id: string) {
    if (await confirmAction('Remove this supplier bill match?')) router.delete(`${base}/supplier-matches/${id}`);
}
</script>

<template>
    <AtlasLayout>
        <Link href="/modules/travel/departures" class="text-sm font-medium text-atlas-600">← Departures</Link>
        <h1 class="mt-3 text-3xl font-semibold text-slate-950">{{ package.name }} · Tour load</h1><dl  class="mt-5 grid gap-4 rounded-xl border border-slate-200 bg-white p-4 text-sm sm:grid-cols-2">
                <div><dt class="font-medium text-slate-500">Created by</dt><dd class="mt-1 text-slate-900">{{ departure.createdBy || '—' }}</dd></div>
                <div><dt class="font-medium text-slate-500">Created at</dt><dd class="mt-1 text-slate-900">{{ displayDayMonthYear(departure.created_at) || '—' }}</dd></div>
            </dl>

        <p class="mt-1 text-sm text-slate-600">{{ package.destination }} · {{ displayDayMonthYear(departure.departureDate) }} to {{ displayDayMonthYear(departure.returnDate) }}</p>
        <div class="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <div v-for="metric in [{ label: 'Confirmed', value: `${pax} pax` }, { label: 'Revenue', value: myr(revenue) }, { label: 'Break even estimate', value: breakEven === null ? 'Add costing and sales' : `${breakEven} pax` }, { label: 'Margin at current load', value: components.length ? myr(margin) : 'Costing needed' }]" :key="metric.label" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-sm text-slate-500">{{ metric.label }}</p><p class="mt-2 text-2xl font-semibold text-slate-950">{{ metric.value }}</p></div>
        </div>
        <section class="mt-7 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
            <h2 class="text-xl font-semibold text-slate-950">Live cost sheet</h2>
            <p class="mt-1 text-sm text-slate-500">Fixed cost {{ myr(fixedCost) }} · Cost per traveller {{ myr(variableCost) }}</p>
            <button v-if="canManage" type="button" class="mt-5 rounded-xl bg-atlas-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-700" @click="sheetForm.clearErrors(); showSheetForm = true">Edit cost sheet</button><TravelFormDialog v-if="canManage && showSheetForm" title="Edit cost sheet" :busy="sheetForm.processing" @close="showSheetForm = false"><form class="mt-5 flex flex-wrap items-end gap-3" @submit.prevent="sheetForm.put(`${base}/cost-sheet`, { onSuccess: () => showSheetForm = false })">
                <label class="text-sm font-medium">Selling currency<input v-model="sheetForm.sellingCurrency" required maxlength="3" class="mt-1 block w-28 rounded-xl border border-slate-300 px-3 py-2"></label>
                <label class="min-w-48 flex-1 text-sm font-medium">Notes<input v-model="sheetForm.notes" class="mt-1 block w-full rounded-xl border border-slate-300 px-3 py-2"></label>
                <button :disabled="sheetForm.processing" class="rounded-xl bg-atlas-500 px-4 py-2 text-sm font-semibold text-white">Save sheet</button>
            </form></TravelFormDialog>
            <div class="mt-5 overflow-x-auto"><table class="min-w-full divide-y divide-slate-200 text-left text-sm"><thead><tr><th class="px-3 py-2">Cost</th><th class="px-3 py-2">Basis</th><th class="px-3 py-2">Supplier</th><th class="px-3 py-2">Original</th><th class="px-3 py-2">Locked MYR</th><th v-if="canManage" class="px-3 py-2">Action</th></tr></thead><tbody><tr v-for="row in components" :key="row.id" class="border-t border-slate-100"><td class="px-3 py-3">{{ row.type }} · {{ row.name }}</td><td class="px-3 py-3">{{ row.costBasis }}</td><td class="px-3 py-3">{{ row.supplierName || '—' }}</td><td class="px-3 py-3">{{ row.quantity }} × {{ row.originalCurrency }} {{ row.unitCostOriginal }}</td><td class="px-3 py-3">{{ myr(Number(row.quantity) * Number(row.unitCostOriginal) * Number(row.lockedFxRate)) }}</td><td v-if="canManage" class="px-3 py-3"><button @click="editComponent(row)" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" type="button" aria-label="Edit" title="Edit"><ActionIcon name="edit" /></button><button @click="removeComponent(row.id)" aria-label="Delete record" title="Delete record" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-rose-600 hover:bg-rose-50 hover:text-rose-700" type="button"><ActionIcon name="delete" /></button></td></tr><tr v-if="!components.length"><td colspan="6" class="px-3 py-6 text-slate-500">No costs recorded.</td></tr></tbody></table></div>
            <button v-if="canManage" type="button" class="mt-5 rounded-xl bg-atlas-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-700" @click="componentId = null; componentForm.reset(); componentForm.clearErrors(); showCostForm = true">Add cost</button><TravelFormDialog v-if="canManage && showCostForm" :title="componentId ? 'Edit cost' : 'Add cost'" :busy="componentForm.processing" @close="showCostForm = false"><form class="mt-6 grid gap-3 border-t border-slate-200 pt-5 sm:grid-cols-3" @submit.prevent="saveComponent">
                <label class="text-sm">Type<select v-model="componentForm.type" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2"><option v-for="type in componentTypes" :key="type">{{ type }}</option></select></label>
                <label class="text-sm">Name<input v-model="componentForm.name" required maxlength="160" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2"></label>
                <label class="text-sm">Supplier<input v-model="componentForm.supplierName" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2"></label>
                <label class="text-sm">Basis<select v-model="componentForm.costBasis" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2"><option>FIXED</option><option>PER_PAX</option></select></label>
                <label class="text-sm">Quantity<input v-model="componentForm.quantity" required type="number" min="0.0001" step="0.0001" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2"></label>
                <label class="text-sm">Currency<input v-model="componentForm.originalCurrency" required maxlength="3" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2"></label>
                <label class="text-sm">Unit cost<input v-model="componentForm.unitCostOriginal" required type="number" min="0" step="0.0001" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2"></label>
                <label class="text-sm">Locked FX rate<input v-model="componentForm.lockedFxRate" required type="number" min="0.00000001" step="0.00000001" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2"></label>
                <label class="text-sm">Current FX rate<input v-model="componentForm.currentFxRate" type="number" min="0.00000001" step="0.00000001" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2"></label>
                <label class="text-sm sm:col-span-3">Notes<input v-model="componentForm.notes" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2"></label>
                <p v-if="Object.keys(componentForm.errors).length" class="text-sm text-red-600 sm:col-span-3">{{ Object.values(componentForm.errors).join(' · ') }}</p>
                <div class="flex gap-3 sm:col-span-3"><button :disabled="componentForm.processing" class="rounded-xl bg-atlas-500 px-4 py-2 text-sm font-semibold text-white">{{ componentId ? 'Update cost' : 'Add cost' }}</button><button v-if="componentId" type="button" class="text-sm text-slate-600" @click="componentId = null; componentForm.reset(); showCostForm = false">Cancel</button></div>
            </form></TravelFormDialog>
        </section>
        <section v-if="canManage" class="mt-7 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
            <h2 class="text-xl font-semibold text-slate-950">Supplier bill matching</h2><p class="mt-1 text-sm text-slate-500">Allocate supplier bill amounts to this departure to compare actual spending with your cost sheet.</p>
            <div class="mt-4 overflow-x-auto"><table class="min-w-full text-left text-sm"><thead><tr><th class="px-3 py-2">Bill</th><th class="px-3 py-2">Cost component</th><th class="px-3 py-2">Original amount</th><th class="px-3 py-2">MYR amount</th><th class="px-3 py-2">Action</th></tr></thead><tbody><tr v-for="row in supplierMatches" :key="row.id" class="border-t border-slate-100"><td class="px-3 py-3">{{ row.number }}</td><td class="px-3 py-3">{{ components.find((item) => item.id === row.componentId)?.name ?? 'General' }}</td><td class="px-3 py-3">{{ row.currency }} {{ row.amountOriginal }}</td><td class="px-3 py-3">{{ myr(Number(row.amountMyr)) }}</td><td class="px-3 py-3"><button @click="removeMatch(row.id)" aria-label="Remove item" title="Remove item" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-rose-600 hover:bg-rose-50 hover:text-rose-700" type="button"><ActionIcon name="delete" /></button></td></tr><tr v-if="!supplierMatches.length"><td colspan="5" class="px-3 py-6 text-slate-500">No supplier bills matched yet.</td></tr></tbody></table></div>
            <button v-if="canManage" type="button" class="mt-5 rounded-xl bg-atlas-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-700" @click="matchForm.clearErrors(); showMatchForm = true">Match supplier bill</button><TravelFormDialog v-if="canManage && showMatchForm" title="Match supplier bill" :busy="matchForm.processing" @close="showMatchForm = false"><form class="mt-5 grid gap-3 border-t border-slate-200 pt-5 sm:grid-cols-3" @submit.prevent="saveMatch"><label class="text-sm">Supplier bill<select v-model="matchForm.supplierInvoiceId" required class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2"><option value="">Select bill</option><option v-for="bill in supplierBills" :key="bill.id" :value="bill.id">{{ bill.number }} · {{ bill.currency }} {{ bill.total }}</option></select></label><label class="text-sm">Cost component<select v-model="matchForm.componentId" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2"><option value="">General</option><option v-for="item in components" :key="item.id" :value="item.id">{{ item.name }}</option></select></label><label class="text-sm">Amount in bill currency<input v-model="matchForm.amountOriginal" required type="number" min="0.01" step="0.01" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2"></label><label class="text-sm">FX rate to MYR<input v-model="matchForm.fxRate" required type="number" min="0.00000001" step="0.00000001" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2"></label><label class="text-sm sm:col-span-2">Notes<input v-model="matchForm.notes" maxlength="1000" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2"></label><p class="text-sm text-red-600 sm:col-span-3">{{ Object.values(matchForm.errors).join(' · ') }}</p><button :disabled="matchForm.processing" class="rounded-xl bg-atlas-500 px-4 py-2 text-sm font-semibold text-white sm:col-span-3">Match bill</button></form></TravelFormDialog>
        </section>
        <section class="mt-7 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
            <h2 class="text-xl font-semibold text-slate-950">Seat and hotel allotments</h2>
            <div class="mt-4 overflow-x-auto"><table class="min-w-full divide-y divide-slate-200 text-left text-sm"><thead><tr><th class="px-3 py-2">Supplier</th><th class="px-3 py-2">Blocked / released</th><th class="px-3 py-2">Release deadline</th><th class="px-3 py-2">Status</th><th v-if="canManage" class="px-3 py-2">Action</th></tr></thead><tbody><tr v-for="row in allotments" :key="row.id" class="border-t border-slate-100"><td class="px-3 py-3">{{ row.type }} · {{ row.supplierName }}</td><td class="px-3 py-3">{{ row.blockedQuantity }} / {{ row.releasedQuantity }}</td><td class="px-3 py-3">{{ row.releaseDeadlineDate.slice(0, 10) }}</td><td class="px-3 py-3">{{ row.status }}</td><td v-if="canManage" class="px-3 py-3"><button @click="editAllotment(row)" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" type="button" aria-label="Edit" title="Edit"><ActionIcon name="edit" /></button><button @click="removeAllotment(row.id)" aria-label="Delete record" title="Delete record" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-rose-600 hover:bg-rose-50 hover:text-rose-700" type="button"><ActionIcon name="delete" /></button></td></tr><tr v-if="!allotments.length"><td colspan="5" class="px-3 py-6 text-slate-500">No allotments recorded.</td></tr></tbody></table></div>
            <button v-if="canManage" type="button" class="mt-5 rounded-xl bg-atlas-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-700" @click="allotmentId = null; allotmentForm.reset(); allotmentForm.clearErrors(); showAllotmentForm = true">Add allotment</button><TravelFormDialog v-if="canManage && showAllotmentForm" :title="allotmentId ? 'Edit allotment' : 'Add allotment'" :busy="allotmentForm.processing" @close="showAllotmentForm = false"><form class="mt-6 grid gap-3 border-t border-slate-200 pt-5 sm:grid-cols-3" @submit.prevent="saveAllotment">
                <label class="text-sm">Type<select v-model="allotmentForm.type" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2"><option>AIR</option><option>HOTEL</option></select></label>
                <label class="text-sm">Supplier<input v-model="allotmentForm.supplierName" required maxlength="160" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2"></label>
                <label class="text-sm">Reference<input v-model="allotmentForm.reference" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2"></label>
                <label class="text-sm">Blocked<input v-model.number="allotmentForm.blockedQuantity" required type="number" min="1" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2"></label>
                <label class="text-sm">Released<input v-model.number="allotmentForm.releasedQuantity" required type="number" min="0" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2"></label>
                <label class="text-sm">Deposit currency<input v-model="allotmentForm.depositCurrency" required maxlength="3" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2"></label>
                <label class="text-sm">Deposit amount<input v-model="allotmentForm.depositAmount" required type="number" min="0" step="0.01" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2"></label>
                <label class="text-sm">Materialization<input v-model="allotmentForm.materializationDate" type="date" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2"></label>
                <label class="text-sm">Release deadline<input v-model="allotmentForm.releaseDeadlineDate" required type="date" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2"></label>
                <label class="text-sm">Status<select v-model="allotmentForm.status" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2"><option>ACTIVE</option><option>RELEASED</option><option>FINALIZED</option><option>CANCELLED</option></select></label>
                <label class="text-sm sm:col-span-2">Notes<input v-model="allotmentForm.notes" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2"></label>
                <p v-if="Object.keys(allotmentForm.errors).length" class="text-sm text-red-600 sm:col-span-3">{{ Object.values(allotmentForm.errors).join(' · ') }}</p>
                <div class="flex gap-3 sm:col-span-3"><button :disabled="allotmentForm.processing" class="rounded-xl bg-atlas-500 px-4 py-2 text-sm font-semibold text-white">{{ allotmentId ? 'Update allotment' : 'Add allotment' }}</button><button v-if="allotmentId" type="button" class="text-sm text-slate-600" @click="allotmentId = null; allotmentForm.reset(); showAllotmentForm = false">Cancel</button></div>
            </form></TravelFormDialog>
        </section>
    </AtlasLayout>
</template>
