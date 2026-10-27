<script setup lang="ts">
import FormPopup from '../../Components/FormPopup.vue';
import ActionIcon from '../../Components/ActionIcon.vue';
import { computed, reactive, ref } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import AtlasLayout from '@/Layouts/AtlasLayout.vue';

type Party = { id: string; name: string };
type Note = { id: string; number: string; date: string; partyName: string; partyId: string; invoiceId: string | null; reason: string | null; total: number; status: string };
type TaxCode = { id: string; code: string; name: string; rate: number };
type Branch = {id:string;code:string;name:string};
type NumberSetting = {documentType:string;branchId:string|null;editableOnEntry:boolean};
const props = defineProps<{ creditNotes: Note[]; debitNotes: Note[]; customers: Party[]; suppliers: Party[]; invoices: any[]; bills: any[]; taxCodes: TaxCode[]; branches: Branch[]; numberSettings:NumberSetting[]; today: string }>();
const page = usePage();
const isCredit = ref(true);
const errorBag = computed(() => (page.props.errors ?? {}) as Record<string, string>);
const form = reactive({ partyId: '', invoiceId: '', branchId: '', documentNumber:'', date: props.today, currency: 'MYR', reason: '', notes: '', lines: [{ description: '', quantity: '1', unitPrice: '0.00', discount: '0.00', taxCodeId: '' }] });
const canEditNumber = computed(() => { const type=isCredit.value?'CN':'DN'; return props.numberSettings.find(item=>item.documentType===type&&item.branchId===form.branchId)?.editableOnEntry??props.numberSettings.find(item=>item.documentType===type&&item.branchId===null)?.editableOnEntry??false; });
const partyList = computed(() => isCredit.value ? props.customers : props.suppliers);
const invoiceList = computed(() => (isCredit.value ? props.invoices : props.bills).filter((i) => i.customerId === form.partyId || i.supplierId === form.partyId));
const noteList = computed(() => isCredit.value ? props.creditNotes : props.debitNotes);
const applicationTargets = reactive<Record<string, string>>({});
function addLine() { form.lines.push({ description: '', quantity: '1', unitPrice: '0.00', discount: '0.00', taxCodeId: '' }); }
function submit() {
  const kind = isCredit.value ? 'credit-notes' : 'debit-notes';
  router.post(`/finance/adjustments/${kind}`, { [isCredit.value ? 'customerId' : 'supplierId']: form.partyId, invoiceId: form.invoiceId || null, branchId: form.branchId || null, documentNumber: form.documentNumber || null, date: form.date, currency: form.currency, reason: form.reason, notes: form.notes, lines: form.lines }, { preserveScroll: true, onSuccess: () => { form.lines = [{ description: '', quantity: '1', unitPrice: '0.00', discount: '0.00', taxCodeId: '' }]; form.reason = ''; form.notes = ''; form.documentNumber = ''; } });
}
function applyNote(note: Note) { const kind = isCredit.value ? 'credit-notes' : 'debit-notes'; router.post(`/finance/adjustments/${kind}/${note.id}/apply`, { invoiceId: applicationTargets[note.id] || note.invoiceId }, { preserveScroll: true }); }
function documentsFor(note: Note) { return (isCredit.value ? props.invoices : props.bills).filter((document) => (isCredit.value ? document.customerId : document.supplierId) === note.partyId); }
</script>

<template>
  <Head title="Credit and debit notes" />
  <AtlasLayout>
    <main class="mx-auto max-w-7xl space-y-5 text-slate-900">
      <header><h1 class="text-3xl font-semibold tracking-tight text-slate-950">Credit & debit notes</h1><p class="mt-1 text-sm text-slate-500">Record customer credits and supplier adjustments in the shared finance ledger.</p></header>
      <label v-if="canEditNumber" class="block max-w-md text-sm font-medium">Document number override<input v-model="form.documentNumber" maxlength="80" pattern="[A-Za-z0-9][A-Za-z0-9._/-]{0,79}" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"><span class="mt-1 block text-xs text-slate-500">Leave blank to use the next automatic number.</span></label>
      <div class="flex gap-2"><button class="rounded-lg px-4 py-2 text-sm font-medium" :class="isCredit ? 'bg-atlas-600 text-white' : 'border border-slate-300 bg-white'" @click="isCredit = true">Credit notes</button><button class="rounded-lg px-4 py-2 text-sm font-medium" :class="!isCredit ? 'bg-atlas-600 text-white' : 'border border-slate-300 bg-white'" @click="isCredit = false">Debit notes</button></div>
      <FormPopup title="Issue credit or debit note" :busy="false"><section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="font-semibold">Issue {{ isCredit ? 'credit note' : 'debit note' }}</h2>
        <div class="mt-4 grid gap-4 md:grid-cols-3">
          <label class="text-sm">{{ isCredit ? 'Customer' : 'Supplier' }}<select v-model="form.partyId" class="mt-1 w-full rounded-lg border-slate-300"><option value="">Select {{ isCredit ? 'customer' : 'supplier' }}</option><option v-for="p in partyList" :key="p.id" :value="p.id">{{ p.name }}</option></select></label>
          <label class="text-sm">Linked {{ isCredit ? 'invoice' : 'bill' }}<select v-model="form.invoiceId" class="mt-1 w-full rounded-lg border-slate-300"><option value="">No linked document</option><option v-for="i in invoiceList" :key="i.id" :value="i.id">{{ i.number }} · balance {{ Number(i.balance).toFixed(2) }}</option></select></label>
          <label class="text-sm">Date<input v-model="form.date" type="date" class="mt-1 w-full rounded-lg border-slate-300" /></label>
          <label v-if="props.branches.length" class="text-sm">Branch sequence<select v-model="form.branchId" class="mt-1 w-full rounded-lg border-slate-300"><option value="">Company default</option><option v-for="branch in props.branches" :key="branch.id" :value="branch.id">{{branch.code}} · {{branch.name}}</option></select></label>
        </div>
        <div class="mt-4 grid gap-3 md:grid-cols-[2fr_1fr_1fr_1fr_1.5fr]"><div v-for="(line, index) in form.lines" :key="index" class="contents"><label class="text-xs">Description<input v-model="line.description" class="mt-1 w-full rounded-lg border-slate-300" /></label><label class="text-xs">Qty<input v-model="line.quantity" type="number" min="0.0001" step="0.0001" class="mt-1 w-full rounded-lg border-slate-300" /></label><label class="text-xs">Unit price<input v-model="line.unitPrice" type="number" min="0" step="0.0001" class="mt-1 w-full rounded-lg border-slate-300" /></label><label class="text-xs">Discount<input v-model="line.discount" type="number" min="0" step="0.01" class="mt-1 w-full rounded-lg border-slate-300" /></label><label class="text-xs">Tax code<select v-model="line.taxCodeId" class="mt-1 w-full rounded-lg border-slate-300"><option value="">No tax</option><option v-for="tax in taxCodes" :key="tax.id" :value="tax.id">{{ tax.code }} · {{ (Number(tax.rate) * 100).toFixed(2) }}%</option></select></label></div></div>
        <div class="mt-4 flex flex-wrap justify-between gap-3"><button class="rounded-lg border border-slate-300 px-3 py-2 text-sm" @click="addLine">Add line</button><div class="flex gap-3"><input v-model="form.reason" placeholder="Reason" class="rounded-lg border-slate-300"/><button class="rounded-lg bg-atlas-600 px-5 py-2 text-sm font-semibold text-white hover:bg-atlas-700" @click="submit">Issue {{ isCredit ? 'credit' : 'debit' }} note</button></div></div>
        <p v-for="(message, key) in errorBag" :key="key" class="mt-2 text-sm text-red-600">{{ message }}</p>
      </section></FormPopup>
      <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm"><div class="border-b border-slate-200 p-5 font-semibold">{{ isCredit ? 'Credit notes' : 'Debit notes' }}</div><div class="overflow-x-auto"><table class="w-full text-left text-sm"><thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr><th class="p-3">Number</th><th class="p-3">Date</th><th class="p-3">{{ isCredit ? 'Customer' : 'Supplier' }}</th><th class="p-3">Reason</th><th class="p-3 text-right">Total</th><th class="p-3">Status</th><th class="p-3">Apply</th></tr></thead><tbody><tr v-for="n in noteList" :key="n.id" class="border-t border-slate-100"><td class="p-3 font-medium">{{ n.number }}</td><td class="p-3">{{ n.date }}</td><td class="p-3">{{ n.partyName }}</td><td class="p-3">{{ n.reason || '—' }}</td><td class="p-3 text-right">RM {{ Number(n.total).toFixed(2) }}</td><td class="p-3">{{ n.status }}</td><td class="p-3"><div v-if="n.status==='ISSUED'" class="flex gap-2"><select v-model="applicationTargets[n.id]" class="max-w-48 rounded border-slate-300 text-xs"><option value="">Select {{ isCredit ? 'invoice' : 'bill' }}</option><option v-for="document in documentsFor(n)" :key="document.id" :value="document.id">{{ document.number }} · RM {{ Number(document.balance).toFixed(2) }}</option></select><button type="button" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle text-slate-600 transition hover:bg-atlas-50 hover:text-atlas-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40" :disabled="!(applicationTargets[n.id] || n.invoiceId)" aria-label="Apply full amount" title="Apply full amount" @click="applyNote(n)"><ActionIcon name="payment" /></button></div><span v-else-if="n.status==='APPLIED'">Applied</span><span v-else>—</span></td></tr><tr v-if="!noteList.length"><td colspan="7" class="p-8 text-center text-slate-500">No notes recorded.</td></tr></tbody></table></div></section>
    </main>
  </AtlasLayout>
</template>
