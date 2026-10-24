<script setup lang="ts">
import { computed } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';
import CustomerFeatureTabs from '@/Components/Finance/CustomerFeatureTabs.vue';

const props = defineProps<{
    kind: string;
    title: string;
    document: Record<string, unknown>;
    party: { name: string; code: string; email: string | null; phone: string | null } | null;
    lines: Array<{ description: string; quantity: string; unitPrice: string; discount: string; taxAmount: string; total: string }>;
    applications: Array<{ number: string; amount: string }>;
    myInvois: null | { status: string; submissions: Array<{ id: string; environment: string; submissionUid: string | null; documentStatus: number | null; errorMessage: string | null; submittedAt: string | null }>; configuredEnvironments: string[] };
}>();
const isInvoice = computed(() => props.kind === 'invoices' || props.kind === 'supplier-bills');
const money = (value: unknown) => {
    const currency = typeof props.document.currency === 'string' && /^[A-Z]{3}$/.test(props.document.currency) ? props.document.currency : 'MYR';
    return new Intl.NumberFormat('en-MY', { style: 'currency', currency }).format(Number(value ?? 0));
};
const date = (value: unknown) => value ? new Date(String(value)).toLocaleDateString('en-MY') : '—';
const isPayment = computed(() => props.kind === 'receipts' || props.kind === 'supplier-payments');
const paymentKind = computed(() => props.kind === 'receipts' ? 'customer' : 'supplier');
const myInvoisForm = useForm({ environment: 'SANDBOX' });
const editForm = useForm({ date: typeof props.document.date === 'string' ? props.document.date.slice(0, 10) : '', method: String(props.document.method ?? 'BANK'), reference: String(props.document.reference ?? ''), notes: String(props.document.notes ?? '') });
function savePaymentDetails() { editForm.put(`/finance/payments/${paymentKind.value}/${String(props.document.id)}`); }
function submitMyInvois() { myInvoisForm.post(`/finance/myinvois/invoices/${String(props.document.id)}/submit`); }
function voidInvoice() {
    if (!window.confirm(`Void invoice ${String(props.document.number)}? This posts a reversing journal entry.`)) return;
    const reason = window.prompt('Enter the reason for voiding this invoice:')?.trim();
    if (reason) router.post(`/finance/invoices/${String(props.document.id)}/void`, { reason });
}
</script>

<template>
    <AtlasLayout>
        <div class="mx-auto max-w-5xl">
            <CustomerFeatureTabs v-if="kind === 'invoices'" active="invoices" />
            <CustomerFeatureTabs v-else-if="kind === 'receipts'" active="receipt-payment" />
            <Link :href="`/modules/finance/${kind}`" class="text-sm font-medium text-atlas-600">← {{ title }}s</Link>
            <div class="mt-3 flex flex-wrap items-center justify-between gap-3">
                <div><p class="text-sm font-medium text-atlas-600">{{ title }}</p><h1 class="mt-1 text-3xl font-semibold text-slate-950">{{ document.number }}</h1></div>
                <div class="flex flex-wrap items-center gap-2"><span class="rounded-full bg-atlas-50 px-4 py-2 text-sm font-semibold text-atlas-700">{{ document.status }}</span>
                    <a v-if="kind === 'invoices'" :href="`/finance/invoices/${String(document.id)}/pdf`" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700 hover:border-atlas-500">Print PDF</a>
                    <Link v-if="kind === 'invoices' && document.status === 'ISSUED' && myInvois?.status === 'NOT_SUBMITTED' && applications.length === 0" :href="`/finance/invoices/${String(document.id)}/edit`" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700 hover:border-atlas-500">Edit</Link>
                    <button v-if="kind === 'invoices' && document.status === 'ISSUED' && myInvois?.status === 'NOT_SUBMITTED' && applications.length === 0" type="button" class="rounded-lg border border-rose-200 bg-white px-3 py-2 text-sm font-semibold text-rose-700 hover:bg-rose-50" @click="voidInvoice">Void</button>
                </div>
            </div>
            <div class="mt-7 grid gap-4 md:grid-cols-2">
                <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                    <h2 class="font-semibold text-slate-950">{{ kind.startsWith('supplier') ? 'Supplier' : 'Customer' }}</h2>
                    <p class="mt-3 text-lg font-medium text-slate-900">{{ party?.name ?? 'Unknown' }}</p>
                    <p class="mt-1 text-sm text-slate-500">{{ party?.code }}</p>
                    <p v-if="party?.email" class="mt-2 text-sm text-slate-600">{{ party.email }}</p>
                    <p v-if="party?.phone" class="text-sm text-slate-600">{{ party.phone }}</p>
                </section>
                <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                    <h2 class="font-semibold text-slate-950">Document summary</h2>
                    <dl class="mt-3 grid grid-cols-2 gap-3 text-sm">
                        <dt class="text-slate-500">Date</dt><dd class="text-right font-medium">{{ date(document.date) }}</dd>
                        <template v-if="isInvoice"><dt class="text-slate-500">Due date</dt><dd class="text-right font-medium">{{ date(document.dueDate) }}</dd><dt class="text-slate-500">Total</dt><dd class="text-right font-medium">{{ money(document.total) }}</dd><dt class="text-slate-500">Paid</dt><dd class="text-right font-medium">{{ money(document.paid) }}</dd><dt class="text-slate-500">Balance</dt><dd class="text-right font-semibold text-atlas-700">{{ money(document.balance) }}</dd></template>
                        <template v-else><dt class="text-slate-500">Amount</dt><dd class="text-right font-semibold text-atlas-700">{{ money(document.amount) }}</dd><dt class="text-slate-500">Method</dt><dd class="text-right font-medium">{{ document.method }}</dd><dt class="text-slate-500">Reference</dt><dd class="text-right font-medium">{{ document.reference ?? '—' }}</dd></template>
                    </dl>
                </section>
            </div>
            <section v-if="lines.length" class="mt-5 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <h2 class="border-b border-slate-200 px-6 py-4 font-semibold">Items</h2>
                <div class="overflow-x-auto"><table class="min-w-full text-left text-sm"><thead class="bg-slate-50 text-slate-600"><tr><th class="px-5 py-3">Description</th><th class="px-5 py-3 text-right">Quantity</th><th class="px-5 py-3 text-right">Unit price</th><th class="px-5 py-3 text-right">Tax</th><th class="px-5 py-3 text-right">Total</th></tr></thead><tbody><tr v-for="(line, index) in lines" :key="index" class="border-t border-slate-100"><td class="px-5 py-3">{{ line.description }}</td><td class="px-5 py-3 text-right">{{ line.quantity }}</td><td class="px-5 py-3 text-right">{{ money(line.unitPrice) }}</td><td class="px-5 py-3 text-right">{{ money(line.taxAmount) }}</td><td class="px-5 py-3 text-right font-medium">{{ money(line.total) }}</td></tr></tbody></table></div>
            </section>
            <section v-if="applications.length" class="mt-5 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                <h2 class="font-semibold">{{ isInvoice ? 'Payments applied' : 'Applied to invoices' }}</h2>
                <div v-for="application in applications" :key="application.number" class="mt-3 flex justify-between border-t border-slate-100 pt-3 text-sm"><span>{{ application.number }}</span><span class="font-medium">{{ money(application.amount) }}</span></div>
            </section>
            <section v-if="kind === 'invoices' && myInvois" class="mt-5 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                <div class="flex flex-wrap items-start justify-between gap-4"><div><h2 class="font-semibold">MyInvois e-Invoice</h2><p class="mt-1 text-sm text-slate-500">Status: <strong>{{ myInvois.status }}</strong></p></div><Link href="/finance/myinvois" class="text-sm font-medium text-atlas-700">Integration setup</Link></div>
                <form class="mt-4 flex flex-wrap items-end gap-3" @submit.prevent="submitMyInvois"><label class="text-sm font-medium">Environment<select v-model="myInvoisForm.environment" class="mt-1 block rounded-lg border border-slate-300 px-3 py-2"><option v-for="environment in myInvois.configuredEnvironments" :key="environment" :value="environment">{{ environment }}</option></select></label><button :disabled="myInvoisForm.processing || !myInvois.configuredEnvironments.length" class="rounded-lg bg-atlas-600 px-4 py-2.5 text-sm font-semibold text-white disabled:opacity-50">Submit invoice</button><p v-if="!myInvois.configuredEnvironments.length" class="text-sm text-slate-500">Set up an active environment before submitting.</p></form>
                <p v-for="(error, key) in myInvoisForm.errors" :key="key" class="mt-2 text-sm text-rose-700">{{ error }}</p>
                <div v-if="myInvois.submissions.length" class="mt-4 divide-y divide-slate-100 rounded-xl border border-slate-200"><div v-for="submission in myInvois.submissions" :key="submission.id" class="flex flex-wrap items-center justify-between gap-3 p-3 text-sm"><div><strong>{{ submission.environment }}</strong><span class="ml-2 text-slate-500">{{ submission.submissionUid ?? 'Submission request recorded' }}</span><p v-if="submission.errorMessage" class="mt-1 max-w-2xl text-xs text-rose-700">{{ submission.errorMessage }}</p></div><button v-if="submission.submissionUid" type="button" class="rounded-lg border border-slate-300 px-3 py-2 font-medium" @click="router.post(`/finance/myinvois/submissions/${submission.id}/refresh`)">Refresh status</button></div></div>
            </section>
            <form v-if="isPayment" class="mt-5 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" @submit.prevent="savePaymentDetails"><h2 class="font-semibold">Edit payment details</h2><p class="mt-1 text-sm text-slate-500">Posted accounting values stay unchanged. Correct an amount by reversing and recording a replacement receipt/payment.</p><div class="mt-4 grid gap-4 sm:grid-cols-2"><label class="text-sm font-medium">Payment date<input v-model="editForm.date" type="date" required class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label><label class="text-sm font-medium">Method<select v-model="editForm.method" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"><option value="CASH">Cash</option><option value="BANK">Bank</option><option value="CHEQUE">Cheque</option><option value="CARD">Card</option><option value="EFT">EFT</option><option value="OTHER">Other</option></select></label><label class="text-sm font-medium">Reference<input v-model="editForm.reference" maxlength="120" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label><label class="text-sm font-medium sm:col-span-2">Notes<textarea v-model="editForm.notes" maxlength="1000" rows="2" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></textarea></label></div><div v-for="(error,field) in editForm.errors" :key="field" class="mt-2 text-sm text-rose-700">{{ error }}</div><button :disabled="editForm.processing" class="mt-4 rounded-lg bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white">Save payment changes</button></form>
            <p v-if="document.notes" class="mt-5 rounded-2xl border border-slate-200 bg-white p-6 text-sm text-slate-700">{{ document.notes }}</p>
        </div>
    </AtlasLayout>
</template>
