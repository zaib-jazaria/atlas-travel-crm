<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';

type Snapshot = { reference: string; customerName: string; packageName: string; destination: string; departureDate: string | null; travelers: number; unitPrice: number; extras: { name: string; quantity: number; unitPrice: number; perTraveler: boolean }[]; total: number; currency: string; specialRequirements: string | null };
const props = defineProps<{ quote: { version: number; snapshot: Snapshot; status: string; expiresAt: string; active: boolean }; token: string }>();
const form = useForm({ respondent: '', decision: 'ACCEPTED' });
function respond(decision: 'ACCEPTED' | 'DECLINED') {
    form.decision = decision;
    form.post(`/quote/${props.token}/respond`);
}
</script>

<template>
    <main class="min-h-screen bg-slate-50 px-4 py-10 text-slate-900">
        <article class="mx-auto max-w-2xl overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-lg">
            <header class="bg-slate-950 px-7 py-7 text-white"><p class="text-sm font-medium text-atlas-100">Atlas travel quotation</p><h1 class="mt-2 text-3xl font-semibold">{{ quote.snapshot.packageName }}</h1><p class="mt-2 text-slate-300">{{ quote.snapshot.destination }} · {{ quote.snapshot.reference }}</p></header>
            <div class="space-y-6 p-7">
                <div class="grid gap-4 sm:grid-cols-2"><div><p class="text-xs uppercase tracking-wide text-slate-500">Prepared for</p><p class="font-medium">{{ quote.snapshot.customerName }}</p></div><div><p class="text-xs uppercase tracking-wide text-slate-500">Departure</p><p class="font-medium">{{ quote.snapshot.departureDate?.slice(0, 10) ?? 'To be confirmed' }}</p></div><div><p class="text-xs uppercase tracking-wide text-slate-500">Travellers</p><p class="font-medium">{{ quote.snapshot.travelers }}</p></div><div><p class="text-xs uppercase tracking-wide text-slate-500">Price per traveller</p><p class="font-medium">RM {{ Number(quote.snapshot.unitPrice).toFixed(2) }}</p></div></div>
                <section v-if="quote.snapshot.extras.length" class="border-t border-slate-200 pt-5"><h2 class="font-semibold">Additional items</h2><div v-for="item in quote.snapshot.extras" :key="item.name" class="mt-2 flex justify-between text-sm"><span>{{ item.name }} · {{ item.quantity }}{{ item.perTraveler ? ' per traveller' : '' }}</span><span>RM {{ Number(item.unitPrice).toFixed(2) }}</span></div></section>
                <p v-if="quote.snapshot.specialRequirements" class="rounded-xl bg-slate-50 p-4 text-sm text-slate-600">{{ quote.snapshot.specialRequirements }}</p>
                <div class="flex items-center justify-between border-t border-slate-200 pt-5"><span class="font-semibold">Total quotation</span><strong class="text-2xl text-atlas-700">RM {{ Number(quote.snapshot.total).toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}</strong></div>
                <div v-if="quote.active" class="border-t border-slate-200 pt-5"><p class="text-sm text-slate-600">Review this quotation and tell your travel consultant your decision. Acceptance does not charge you or confirm seats.</p><label class="mt-4 block text-sm font-medium">Your name<input v-model="form.respondent" required maxlength="160" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"></label><p v-if="form.errors.respondent || form.errors.decision" class="mt-2 text-sm text-red-600">{{ form.errors.respondent || form.errors.decision }}</p><div class="mt-4 flex gap-3"><button :disabled="form.processing || !form.respondent.trim()" class="rounded-xl bg-atlas-500 px-5 py-2.5 text-sm font-semibold text-white disabled:opacity-50" @click="respond('ACCEPTED')">Accept quotation</button><button :disabled="form.processing || !form.respondent.trim()" class="rounded-xl border border-slate-300 px-5 py-2.5 text-sm font-semibold disabled:opacity-50" @click="respond('DECLINED')">Decline</button></div><p class="mt-3 text-xs text-slate-500">Link expires {{ new Date(quote.expiresAt).toLocaleString('en-MY') }}.</p></div>
                <p v-else class="rounded-xl bg-atlas-50 p-4 text-sm text-slate-700">{{ quote.status === 'ACCEPTED' ? 'Thank you. Your acceptance has been recorded. Your consultant will follow up.' : quote.status === 'DECLINED' ? 'Your response has been recorded.' : 'This quotation link is no longer active. Please contact your travel consultant.' }}</p>
            </div>
        </article>
    </main>
</template>
