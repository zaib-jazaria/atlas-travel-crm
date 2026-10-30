<script setup lang="ts">
import { computed, ref } from 'vue';
import { useForm } from '@inertiajs/vue3';

type Extra = { name: string; quantity: number; unitPrice: number; perTraveler: boolean };
type Company = {
    name: string;
    registrationNumber?: string | null;
    tourismRegistrationNo?: string | null;
    tin?: string | null;
    sstRegistrationNo?: string | null;
    phone?: string | null;
    email?: string | null;
    website?: string | null;
    address?: string[];
    logo?: string | null;
};
type Snapshot = {
    reference: string;
    customerName: string;
    packageName: string;
    destination: string;
    departureDate: string | null;
    travelers: number;
    adults?: number;
    children?: number;
    childrenWithBed?: number;
    childrenWithoutBed?: number;
    infants?: number;
    single?: number;
    passengerTypes?: { type: string; count: number; unitPrice: number }[];
    unitPrice: number;
    extras?: Extra[] | null;
    total: number;
    currency: string;
    specialRequirements: string | null;
    issuedAt?: string;
    company?: Company;
    acknowledgement?: { name: string; signature: string; confirmedAt: string };
};

const props = defineProps<{ quote: { version: number; snapshot: Snapshot; status: string; expiresAt: string; respondedAt: string | null; respondent: string | null; active: boolean }; token: string }>();
const form = useForm({ respondent: '', decision: 'ACCEPTED', signature: '' });
const signatureCanvas = ref<HTMLCanvasElement | null>(null);
const hasSignature = ref(false);
const isDrawing = ref(false);
const signatureError = ref('');
const extras = computed(() => Array.isArray(props.quote.snapshot.extras) ? props.quote.snapshot.extras : []);
const passengerTypes = computed(() => {
    const types = Array.isArray(props.quote.snapshot.passengerTypes) ? props.quote.snapshot.passengerTypes : [
        { type: 'Adult', count: props.quote.snapshot.adults ?? props.quote.snapshot.travelers, unitPrice: props.quote.snapshot.unitPrice },
        { type: 'Child', count: props.quote.snapshot.children ?? 0, unitPrice: props.quote.snapshot.unitPrice },
        { type: 'Infant', count: props.quote.snapshot.infants ?? 0, unitPrice: props.quote.snapshot.unitPrice },
    ];

    return types.filter((item) => Number(item.count) > 0);
});
const passengerSummary = computed(() => passengerTypes.value.map((item) => `${item.count} ${item.type.toLowerCase()}${item.count === 1 ? '' : 's'}`).join(' · '));
const money = (amount: number) => `${props.quote.snapshot.currency || 'MYR'} ${Number(amount || 0).toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
const date = (value?: string | null) => value ? new Date(`${value.slice(0, 10)}T00:00:00`).toLocaleDateString('en-MY', { day: 'numeric', month: 'long', year: 'numeric' }) : 'To be confirmed';
const issuedDate = computed(() => date(props.quote.snapshot.issuedAt));
const expiresDate = computed(() => date(props.quote.expiresAt));
const address = computed(() => (props.quote.snapshot.company?.address ?? []).filter(Boolean).join(', '));
const acceptanceDateTime = computed(() => {
    const value = props.quote.snapshot.acknowledgement?.confirmedAt ?? props.quote.respondedAt;
    return value ? new Date(value).toLocaleString('en-MY', { day: 'numeric', month: 'long', year: 'numeric', hour: 'numeric', minute: '2-digit', hour12: true }) : 'Confirmation time unavailable';
});

function extraTotal(item: Extra): number {
    return Number(item.quantity || 0) * Number(item.unitPrice || 0) * (item.perTraveler ? props.quote.snapshot.travelers : 1);
}

function respond(decision: 'ACCEPTED' | 'DECLINED') {
    signatureError.value = '';
    if (decision === 'ACCEPTED') {
        if (!hasSignature.value || !signatureCanvas.value) {
            signatureError.value = 'Please add your signature before accepting this quotation.';
            return;
        }
        form.signature = signatureCanvas.value.toDataURL('image/png');
    } else {
        form.signature = '';
    }
    form.decision = decision;
    form.post(`/quote/${props.token}/respond`);
}

function printQuote() {
    window.print();
}

function signaturePoint(event: PointerEvent): { x: number; y: number } {
    const canvas = signatureCanvas.value;
    if (!canvas) {
        return { x: 0, y: 0 };
    }
    const bounds = canvas.getBoundingClientRect();

    return { x: (event.clientX - bounds.left) * (canvas.width / bounds.width), y: (event.clientY - bounds.top) * (canvas.height / bounds.height) };
}

function startSignature(event: PointerEvent) {
    const canvas = signatureCanvas.value;
    const context = canvas?.getContext('2d');
    if (!canvas || !context) {
        return;
    }
    event.preventDefault();
    canvas.setPointerCapture(event.pointerId);
    context.lineWidth = 3;
    context.lineCap = 'round';
    context.lineJoin = 'round';
    context.strokeStyle = '#0f172a';
    const point = signaturePoint(event);
    context.beginPath();
    context.moveTo(point.x, point.y);
    isDrawing.value = true;
    signatureError.value = '';
}

function drawSignature(event: PointerEvent) {
    const canvas = signatureCanvas.value;
    const context = canvas?.getContext('2d');
    if (!canvas || !context || !isDrawing.value) {
        return;
    }
    const point = signaturePoint(event);
    context.lineTo(point.x, point.y);
    context.stroke();
    hasSignature.value = true;
}

function finishSignature() {
    isDrawing.value = false;
    signatureCanvas.value?.getContext('2d')?.closePath();
}

function clearSignature() {
    const canvas = signatureCanvas.value;
    canvas?.getContext('2d')?.clearRect(0, 0, canvas.width, canvas.height);
    hasSignature.value = false;
    form.signature = '';
    signatureError.value = '';
}
</script>

<template>
    <main class="min-h-screen bg-slate-100 px-3 py-6 text-slate-900 sm:px-6 sm:py-10 print:bg-white print:p-0">
        <article class="mx-auto max-w-4xl overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-xl print:max-w-none print:rounded-none print:border-0 print:shadow-none">
            <div class="h-2 bg-atlas-600 print:bg-atlas-600" />
            <div class="p-5 sm:p-10 print:p-8">
                <header class="flex flex-col justify-between gap-7 border-b border-slate-200 pb-7 sm:flex-row">
                    <div class="flex min-w-0 items-start gap-4">
                        <img v-if="quote.snapshot.company?.logo" :src="quote.snapshot.company.logo" :alt="`${quote.snapshot.company.name} logo`" class="max-h-24 max-w-40 object-contain">
                        <div class="min-w-0">
                            <h1 class="text-lg font-bold text-slate-950">{{ quote.snapshot.company?.name || 'Travel company' }}</h1>
                            <p v-if="quote.snapshot.company?.registrationNumber" class="mt-1 text-xs text-slate-600">Company registration no. {{ quote.snapshot.company.registrationNumber }}</p>
                            <p v-if="quote.snapshot.company?.tourismRegistrationNo" class="text-xs text-slate-600">Tourism registration no. {{ quote.snapshot.company.tourismRegistrationNo }}</p>
                            <p v-if="address" class="mt-2 max-w-md text-xs leading-5 text-slate-600">{{ address }}</p>
                            <div class="mt-1 flex flex-wrap gap-x-3 gap-y-1 text-xs text-slate-600">
                                <a v-if="quote.snapshot.company?.phone" :href="`tel:${quote.snapshot.company.phone}`" class="hover:underline">{{ quote.snapshot.company.phone }}</a>
                                <a v-if="quote.snapshot.company?.email" :href="`mailto:${quote.snapshot.company.email}`" class="hover:underline">{{ quote.snapshot.company.email }}</a>
                                <a v-if="quote.snapshot.company?.website" :href="quote.snapshot.company.website" target="_blank" rel="noopener noreferrer" class="hover:underline">{{ quote.snapshot.company.website }}</a>
                            </div>
                            <p v-if="quote.snapshot.company?.sstRegistrationNo || quote.snapshot.company?.tin" class="mt-1 text-xs text-slate-500">
                                <span v-if="quote.snapshot.company?.sstRegistrationNo">SST {{ quote.snapshot.company.sstRegistrationNo }}</span>
                                <span v-if="quote.snapshot.company?.sstRegistrationNo && quote.snapshot.company?.tin"> · </span>
                                <span v-if="quote.snapshot.company?.tin">TIN {{ quote.snapshot.company.tin }}</span>
                            </p>
                        </div>
                    </div>
                    <div class="sm:min-w-56 sm:text-right">
                        <p class="text-xs font-semibold uppercase tracking-[0.2em] text-atlas-700">Travel quotation</p>
                        <h2 class="mt-2 text-2xl font-bold text-slate-950">{{ quote.snapshot.reference }}</h2>
                        <p class="mt-2 text-sm text-slate-600">Issued {{ issuedDate }}</p>
                        <p class="text-sm text-slate-600">Valid until {{ expiresDate }}</p>
                        <p class="mt-1 text-xs text-slate-500">Quotation version {{ quote.version }}</p>
                    </div>
                </header>

                <section class="grid gap-6 border-b border-slate-200 py-7 sm:grid-cols-2">
                    <div>
                        <h3 class="text-xs font-semibold uppercase tracking-wider text-slate-500">Prepared for</h3>
                        <p class="mt-2 text-lg font-semibold text-slate-900">{{ quote.snapshot.customerName }}</p>
                    </div>
                    <div class="sm:text-right">
                        <h3 class="text-xs font-semibold uppercase tracking-wider text-slate-500">Package &amp; destination</h3>
                        <p class="mt-2 text-lg font-semibold text-slate-900">{{ quote.snapshot.packageName }}</p>
                        <p class="text-sm text-slate-600">{{ quote.snapshot.destination }}</p>
                    </div>
                </section>

                <section class="grid gap-4 py-6 sm:grid-cols-3">
                    <div class="rounded-xl bg-slate-50 p-4"><p class="text-xs font-medium uppercase tracking-wide text-slate-500">Departure</p><p class="mt-1 font-semibold">{{ date(quote.snapshot.departureDate) }}</p></div>
                    <div class="rounded-xl bg-slate-50 p-4"><p class="text-xs font-medium uppercase tracking-wide text-slate-500">Travellers</p><p class="mt-1 font-semibold">{{ quote.snapshot.travelers }} total</p><p class="mt-1 text-xs text-slate-600">{{ passengerSummary }}</p></div>
                    <div class="rounded-xl bg-slate-50 p-4"><p class="text-xs font-medium uppercase tracking-wide text-slate-500">Quotation status</p><p class="mt-1 font-semibold">{{ quote.active ? 'Awaiting your response' : quote.status.replaceAll('_', ' ') }}</p></div>
                </section>

                <section class="overflow-x-auto rounded-xl border border-slate-200">
                    <table class="w-full min-w-[520px] text-left text-sm">
                        <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500"><tr><th class="px-4 py-3">Description</th><th class="px-4 py-3 text-right">Quantity</th><th class="px-4 py-3 text-right">Unit price</th><th class="px-4 py-3 text-right">Amount</th></tr></thead>
                        <tbody class="divide-y divide-slate-100">
                            <tr v-for="passenger in passengerTypes" :key="passenger.type"><td class="px-4 py-4"><p class="font-semibold text-slate-800">{{ quote.snapshot.packageName }} · {{ passenger.type }}</p><p class="mt-1 text-xs text-slate-500">{{ quote.snapshot.destination }} travel package</p></td><td class="px-4 py-4 text-right">{{ passenger.count }}</td><td class="whitespace-nowrap px-4 py-4 text-right">{{ money(passenger.unitPrice) }}</td><td class="whitespace-nowrap px-4 py-4 text-right font-medium">{{ money(passenger.unitPrice * passenger.count) }}</td></tr>
                            <tr v-for="item in extras" :key="item.name"><td class="px-4 py-4 font-medium text-slate-700">{{ item.name }}</td><td class="px-4 py-4 text-right">{{ item.quantity }}<span v-if="item.perTraveler" class="block text-xs text-slate-500">per traveller</span></td><td class="whitespace-nowrap px-4 py-4 text-right">{{ money(item.unitPrice) }}</td><td class="whitespace-nowrap px-4 py-4 text-right font-medium">{{ money(extraTotal(item)) }}</td></tr>
                        </tbody>
                    </table>
                </section>

                <section class="ml-auto mt-5 max-w-sm rounded-xl bg-atlas-50 p-5">
                    <div class="flex items-center justify-between gap-5 border-t border-atlas-200 pt-3"><span class="font-semibold text-slate-800">Total quotation</span><strong class="text-2xl font-bold text-atlas-800">{{ money(quote.snapshot.total) }}</strong></div>
                    <p class="mt-2 text-right text-xs text-slate-600">{{ quote.snapshot.currency || 'MYR' }} · Final package total</p>
                </section>

                <section v-if="quote.snapshot.specialRequirements" class="mt-7 rounded-xl border border-slate-200 p-5">
                    <h3 class="text-sm font-semibold text-slate-800">Package notes &amp; terms</h3>
                    <p class="mt-2 whitespace-pre-line text-sm leading-6 text-slate-600">{{ quote.snapshot.specialRequirements }}</p>
                </section>

                <section v-if="quote.status === 'ACCEPTED' || quote.snapshot.acknowledgement" class="quote-acknowledgement mt-7 rounded-xl border-2 border-emerald-600 bg-emerald-50/70 p-5 print:bg-white">
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <div><p class="text-xs font-bold uppercase tracking-[0.18em] text-emerald-800">Customer acknowledgement</p><p class="mt-1 text-sm font-semibold text-slate-800">Accepted and confirmed {{ acceptanceDateTime }}</p></div>
                        <span class="rounded-md border-2 border-emerald-700 px-3 py-1 text-sm font-black tracking-[0.16em] text-emerald-800">ACCEPTED</span>
                    </div>
                    <div class="mt-4 grid gap-4 border-t border-emerald-200 pt-4 sm:grid-cols-2">
                        <div><p class="text-xs font-medium uppercase tracking-wide text-slate-500">Signed by</p><p class="mt-1 font-semibold text-slate-900">{{ quote.snapshot.acknowledgement?.name || quote.respondent || quote.snapshot.customerName }}</p></div>
                        <div><p class="text-xs font-medium uppercase tracking-wide text-slate-500">Customer signature</p><img v-if="quote.snapshot.acknowledgement?.signature" :src="quote.snapshot.acknowledgement.signature" alt="Customer signature" class="mt-1 h-16 max-w-64 object-contain object-left"><p v-else class="mt-2 text-sm italic text-slate-500">No signature image was recorded for this acceptance.</p></div>
                    </div>
                </section>

                <section v-if="quote.active" class="mt-7 border-t border-slate-200 pt-6 print:hidden">
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <div class="max-w-xl"><h3 class="font-semibold text-slate-900">Respond to this quotation</h3><p class="mt-1 text-sm leading-6 text-slate-600">Enter your name and sign below to accept. Your signature, name, and confirmation time will be recorded on the quotation. Acceptance does not charge you or reserve seats; your consultant will confirm availability and next steps.</p></div>
                        <p class="text-xs text-slate-500">Link valid until {{ new Date(quote.expiresAt).toLocaleString('en-MY') }}</p>
                    </div>
                    <label class="mt-4 block max-w-md text-sm font-medium">Your name<input v-model="form.respondent" required maxlength="160" autocomplete="name" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5 focus:border-atlas-500 focus:outline-none focus:ring-2 focus:ring-atlas-100"></label>
                    <div class="mt-4 max-w-2xl rounded-xl border border-slate-200 bg-white p-4">
                        <div class="flex flex-wrap items-center justify-between gap-2"><label for="customer-signature" class="text-sm font-semibold text-slate-800">Signature <span class="font-normal text-slate-500">(required to accept)</span></label><button type="button" class="text-xs font-semibold text-atlas-700 hover:underline" @click="clearSignature">Clear signature</button></div>
                        <canvas id="customer-signature" ref="signatureCanvas" width="720" height="180" aria-label="Draw your signature here" class="mt-2 block h-36 w-full touch-none rounded-lg border border-dashed border-slate-300 bg-white" @pointerdown="startSignature" @pointermove="drawSignature" @pointerup="finishSignature" @pointercancel="finishSignature" />
                        <p class="mt-2 text-xs text-slate-500">Use your mouse, trackpad, or finger to sign in the box.</p>
                    </div>
                    <p v-if="signatureError || form.errors.signature || form.errors.respondent || form.errors.decision" class="mt-2 text-sm text-red-600">{{ signatureError || form.errors.signature || form.errors.respondent || form.errors.decision }}</p>
                    <div class="mt-4 flex flex-wrap gap-3"><button :disabled="form.processing || !form.respondent.trim()" class="rounded-xl bg-atlas-700 px-5 py-2.5 text-sm font-semibold text-white hover:bg-atlas-800 disabled:opacity-50" @click="respond('ACCEPTED')">Accept &amp; sign quotation</button><button :disabled="form.processing || !form.respondent.trim()" class="rounded-xl border border-slate-300 bg-white px-5 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-50" @click="respond('DECLINED')">Decline quotation</button><button type="button" class="rounded-xl border border-slate-200 px-4 py-2.5 text-sm font-semibold text-slate-600 hover:bg-slate-50" @click="printQuote">Print / Save PDF</button></div>
                </section>
                <section v-else class="mt-7 flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 pt-6">
                    <p class="rounded-xl bg-atlas-50 px-4 py-3 text-sm text-slate-700">{{ quote.status === 'ACCEPTED' ? 'Thank you. Your acceptance has been recorded. Your consultant will follow up.' : quote.status === 'DECLINED' ? 'Your response has been recorded.' : 'This quotation link is no longer active. Please contact your travel consultant.' }}</p>
                    <button type="button" class="rounded-xl border border-slate-200 px-4 py-2.5 text-sm font-semibold text-slate-600 hover:bg-slate-50 print:hidden" @click="printQuote">Print / Save PDF</button>
                </section>

                <footer class="mt-8 border-t border-slate-200 pt-5 text-center text-xs leading-5 text-slate-500">
                    <p class="font-semibold text-slate-700">{{ quote.snapshot.company?.name || 'Travel company' }}</p>
                    <p>Thank you for considering us for your journey.</p>
                </footer>
            </div>
        </article>
    </main>
</template>

<style>
@media print {
    @page { size: A4; margin: 14mm; }
    body { background: white !important; }
    a { color: inherit !important; text-decoration: none !important; }

    .quote-acknowledgement {
        break-inside: avoid-page;
        page-break-inside: avoid;
    }
}
</style>
