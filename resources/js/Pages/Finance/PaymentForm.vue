<script setup lang="ts">
import { computed } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';

type Party = { id: string; code: string; name: string };
type DocumentRow = { id: string; number: string; date: string; dueDate: string; balance: string; customerId?: string; supplierId?: string };
const props = defineProps<{ kind: 'customer' | 'supplier'; parties: Party[]; documents: DocumentRow[]; today: string }>();
const customer = props.kind === 'customer';
const form = useForm({ partyId: '', documentId: '', date: props.today, amount: '', method: 'BANK', reference: '', notes: '' });
const eligibleDocuments = computed(() => props.documents.filter((item) => (customer ? item.customerId : item.supplierId) === form.partyId));
const selected = computed(() => eligibleDocuments.value.find((item) => item.id === form.documentId));
function selectDocument() { if (selected.value) form.amount = selected.value.balance; }
function submit() { form.post(`/finance/payments/${props.kind}`); }
</script>

<template>
    <AtlasLayout><main class="mx-auto max-w-3xl"><Link href="/modules/finance" class="text-sm font-medium text-atlas-600">← Finance</Link><h1 class="mt-3 text-3xl font-semibold text-slate-950">{{ customer ? 'Record customer payment' : 'Record supplier payment' }}</h1><p class="mt-1 text-sm text-slate-600">Apply the payment to an open document or save it as unapplied cash.</p>
        <form class="mt-6 space-y-5 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" @submit.prevent="submit"><label class="block text-sm font-medium">{{ customer ? 'Customer' : 'Supplier' }} *<select v-model="form.partyId" required class="mt-1 block w-full rounded-xl border border-slate-300 px-3 py-2.5"><option value="">Select {{ customer ? 'customer' : 'supplier' }}</option><option v-for="party in parties" :key="party.id" :value="party.id">{{ party.code }} · {{ party.name }}</option></select></label><label class="block text-sm font-medium">Apply to document<select v-model="form.documentId" class="mt-1 block w-full rounded-xl border border-slate-300 px-3 py-2.5" @change="selectDocument"><option value="">Leave unapplied</option><option v-for="document in eligibleDocuments" :key="document.id" :value="document.id">{{ document.number }} · due {{ document.dueDate.slice(0, 10) }} · {{ Number(document.balance).toFixed(2) }} outstanding</option></select></label>
            <div class="grid gap-4 sm:grid-cols-2"><label class="text-sm font-medium">Date *<input v-model="form.date" required type="date" class="mt-1 block w-full rounded-xl border border-slate-300 px-3 py-2.5"></label><label class="text-sm font-medium">Amount *<input v-model="form.amount" required type="number" min="0.01" step="0.01" :max="selected?.balance" class="mt-1 block w-full rounded-xl border border-slate-300 px-3 py-2.5"></label><label class="text-sm font-medium">Method *<select v-model="form.method" required class="mt-1 block w-full rounded-xl border border-slate-300 px-3 py-2.5"><option>BANK</option><option>CASH</option><option>CHEQUE</option><option>CARD</option><option>EFT</option><option>OTHER</option></select></label><label class="text-sm font-medium">Reference<input v-model="form.reference" maxlength="120" class="mt-1 block w-full rounded-xl border border-slate-300 px-3 py-2.5"></label></div><label class="block text-sm font-medium">Notes<textarea v-model="form.notes" rows="3" maxlength="1000" class="mt-1 block w-full rounded-xl border border-slate-300 px-3 py-2.5"></textarea></label><p v-for="(message, field) in form.errors" :key="field" class="text-sm text-rose-700">{{ message }}</p><div class="flex justify-end"><button :disabled="form.processing || !parties.length" class="rounded-xl bg-atlas-500 px-5 py-2.5 text-sm font-semibold text-white disabled:opacity-50">{{ form.processing ? 'Saving…' : 'Record and post' }}</button></div></form>
    </main></AtlasLayout>
</template>
