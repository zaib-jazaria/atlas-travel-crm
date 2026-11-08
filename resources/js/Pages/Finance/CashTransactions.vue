<script setup lang="ts">
import FormPopup from '../../Components/FormPopup.vue';
import AtlasLayout from '@/Layouts/AtlasLayout.vue';
import BankFeatureTabs from '@/Components/Finance/BankFeatureTabs.vue';
import { computed, ref, watch } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';

type Kind = 'PAYMENT' | 'RECEIPT';
type CashBankAccount = { id: string; name: string; bankName: string | null; accountNumber: string | null; glAccountCode: string; currency: string };
type LedgerAccount = { id: string; code: string; name: string; type: string; currency: string };
type Transaction = { id: string; number: string; date: string; amount: string; description: string; method: string; reference: string | null; status: string; cashBankAccountName: string; currency: string; counterpartCode: string; counterpartName: string };
const props = defineProps<{ kind: Kind; cashAccounts: CashBankAccount[]; accounts: LedgerAccount[]; transactions: Transaction[]; today: string }>();
const payment = props.kind === 'PAYMENT';
const title = payment ? 'List of Cash Payments' : 'List of Cash Receipts';
const actionName = payment ? 'New Cash Payment' : 'New Cash Receipt';
const showForm = ref(false);
const selectedIds = ref<string[]>([]);
const accountFilter = ref('ALL');
const dateFrom = ref(`${props.today.slice(0, 7)}-01`);
const dateTo = ref(props.today);
const numberFilter = ref('');
const sortBy = ref<'date' | 'number' | 'amount'>('date');
const descending = ref(true);
const pageNumber = ref(1);
const pageSize = 14;
const form = useForm({ cashBankAccountId: '', counterpartAccountId: '', date: props.today, amount: '', method: 'CASH', description: '', reference: '' });
const selectedCashAccount = computed(() => props.cashAccounts.find((account) => account.id === form.cashBankAccountId));
const availableAccounts = computed(() => props.accounts.filter((account) => !selectedCashAccount.value || account.currency === selectedCashAccount.value.currency));
const money = (amount: string | number, currency: string) => new Intl.NumberFormat('en-MY', { style: 'currency', currency }).format(Number(amount || 0));
const displayDate = (value: string) => new Intl.DateTimeFormat('en-GB').format(new Date(`${value.slice(0, 10)}T12:00:00`));
const filtered = computed(() => props.transactions.filter((transaction) => {
    const date = transaction.date.slice(0, 10);
    return (accountFilter.value === 'ALL' || props.cashAccounts.find((a) => a.name === transaction.cashBankAccountName)?.id === accountFilter.value)
        && (!dateFrom.value || date >= dateFrom.value) && (!dateTo.value || date <= dateTo.value)
        && (!numberFilter.value || transaction.number.toLowerCase().includes(numberFilter.value.toLowerCase()));
}).sort((a, b) => {
    const compare = sortBy.value === 'date' ? a.date.localeCompare(b.date) : sortBy.value === 'amount' ? Number(a.amount) - Number(b.amount) : a.number.localeCompare(b.number);
    return descending.value ? -compare : compare;
}));
const pages = computed(() => Math.max(1, Math.ceil(filtered.value.length / pageSize)));
const visibleTransactions = computed(() => filtered.value.slice((pageNumber.value - 1) * pageSize, pageNumber.value * pageSize));
const allVisibleSelected = computed(() => visibleTransactions.value.length > 0 && visibleTransactions.value.every((item) => selectedIds.value.includes(item.id)));
watch(() => form.cashBankAccountId, () => {
    if (!availableAccounts.value.some((account) => account.id === form.counterpartAccountId)) form.counterpartAccountId = '';
});
watch([accountFilter, dateFrom, dateTo, numberFilter, sortBy, descending], () => { pageNumber.value = 1; });
function toggleAll() {
    const visible = visibleTransactions.value.map((item) => item.id);
    selectedIds.value = allVisibleSelected.value ? selectedIds.value.filter((id) => !visible.includes(id)) : [...new Set([...selectedIds.value, ...visible])];
}
function submit() { form.post(payment ? '/finance/cash-payments' : '/finance/cash-receipts', { onSuccess: () => { showForm.value = false; form.reset('amount', 'description', 'reference', 'counterpartAccountId'); } }); }
function printTransactions(selectedOnly = false) {
    const rows = (selectedOnly ? filtered.value.filter((item) => selectedIds.value.includes(item.id)) : filtered.value);
    const printWindow = window.open('', '_blank', 'width=1100,height=800');
    if (!printWindow) return;
    const document = printWindow.document;
    document.title = title;
    const style = document.createElement('style');
    style.textContent = 'body{font:12px Arial,sans-serif;color:#17212b;padding:24px}h1{font-size:20px;margin:0 0 4px}p{color:#536273;margin:0 0 18px}table{border-collapse:collapse;width:100%}th,td{border:1px solid #cbd5e1;padding:7px;text-align:left}th{background:#eef3f4}td:last-child,th:last-child{text-align:right}@media print{body{padding:0}}';
    document.head.append(style);
    const heading = document.createElement('h1');
    heading.textContent = title;
    const subtitle = document.createElement('p');
    subtitle.textContent = `Printed ${new Intl.DateTimeFormat('en-MY').format(new Date())} · ${rows.length} record(s)`;
    const table = document.createElement('table');
    const head = document.createElement('thead');
    const header = document.createElement('tr');
    const columns = ['Date', payment ? 'Payment No.' : 'Receipt No.', payment ? 'Pay To' : 'Receive From', 'Method', 'Reference', 'Account Code', payment ? 'Pay From' : 'Deposit To', 'Currency', 'Amount'];
    columns.forEach((label) => { const cell = document.createElement('th'); cell.textContent = label; header.append(cell); });
    head.append(header);
    const body = document.createElement('tbody');
    rows.forEach((item) => {
        const row = document.createElement('tr');
        [displayDate(item.date), item.number, item.description, item.method, item.reference || '—', item.counterpartCode, item.cashBankAccountName, item.currency, money(item.amount, item.currency)].forEach((value) => { const cell = document.createElement('td'); cell.textContent = value; row.append(cell); });
        body.append(row);
    });
    table.append(head, body);
    document.body.append(heading, subtitle, table);
    document.close();
    printWindow.focus();
    printWindow.print();
}
function printListing() { printTransactions(); }
function printSelected() { printTransactions(true); }
</script>

<template>
    <AtlasLayout>
        <main class="w-full">
            <BankFeatureTabs :active="payment ? 'cash-payment' : 'cash-receipt'" />
            <header class="mb-5 flex flex-wrap items-end justify-between gap-3 print:hidden">
                <div><Link href="/modules/finance" class="text-sm font-medium text-atlas-600">← Finance</Link><h1 class="mt-1 text-3xl font-semibold text-slate-950">{{ title }}</h1><p class="mt-1 text-sm text-slate-600">Standalone {{ payment ? 'payments from' : 'receipts into' }} a cash or bank account.</p></div>
                <button type="button" class="rounded-lg bg-atlas-700 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-atlas-800" @click="showForm = !showForm">{{ showForm ? 'Close entry' : actionName }}</button>
            </header>

            <section class="mb-3 rounded-xl border border-slate-200 bg-white p-4 shadow-sm print:hidden">
                <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-6">
                    <label class="text-xs font-medium text-slate-600">{{ payment ? 'Pay From' : 'Deposit To' }}<select v-model="accountFilter" class="mt-1 block h-10 w-full rounded-lg border-slate-300 bg-white text-sm"><option value="ALL">All accounts</option><option v-for="account in cashAccounts" :key="account.id" :value="account.id">{{ account.name }}</option></select></label>
                    <label class="text-xs font-medium text-slate-600">Document date · From<input v-model="dateFrom" type="date" class="mt-1 block h-10 w-full rounded-lg border-slate-300 text-sm"></label>
                    <label class="text-xs font-medium text-slate-600">To<input v-model="dateTo" type="date" class="mt-1 block h-10 w-full rounded-lg border-slate-300 text-sm"></label>
                    <label class="text-xs font-medium text-slate-600">Document No.<input v-model="numberFilter" type="search" placeholder="Search number" class="mt-1 block h-10 w-full rounded-lg border-slate-300 text-sm"></label>
                    <button v-if="numberFilter" type="button" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="numberFilter = ''">Clear</button>
                    <label class="text-xs font-medium text-slate-600">Sort by<select v-model="sortBy" class="mt-1 block h-10 w-full rounded-lg border-slate-300 bg-white text-sm"><option value="date">Date</option><option value="number">Document number</option><option value="amount">Amount</option></select></label>
                    <div class="flex flex-col justify-end gap-2"><label class="flex items-center gap-2 text-xs text-slate-600"><input v-model="descending" type="checkbox" class="rounded border-slate-300 text-atlas-700 focus:ring-atlas-600">Descending order</label><button type="button" class="h-10 rounded-lg bg-atlas-700 px-4 text-sm font-semibold text-white hover:bg-atlas-800" @click="pageNumber = 1">Retrieve</button></div>
                </div>
            </section>

            <FormPopup v-if="showForm" initially-open @close="showForm = false" title="Record cash transaction" :busy="form.processing"><section class="mb-4 rounded-xl border border-slate-200 bg-white shadow-sm print:hidden">
                <div class="border-b border-slate-200 px-5 py-4"><h2 class="font-semibold text-slate-900">{{ actionName }}</h2><p class="mt-1 text-sm text-slate-500">Post a direct transaction and its balanced journal entry.</p></div>
                <form class="grid gap-4 p-5 sm:grid-cols-2 xl:grid-cols-3" @submit.prevent="submit">
                    <label class="text-sm font-medium text-slate-700">{{ payment ? 'Pay from' : 'Deposit to' }} *<select v-model="form.cashBankAccountId" required class="mt-1 block w-full rounded-lg border-slate-300 px-3 py-2.5"><option value="">Choose account</option><option v-for="account in cashAccounts" :key="account.id" :value="account.id">{{ account.name }} · {{ account.currency }}{{ account.bankName ? ` · ${account.bankName}` : '' }}</option></select></label>
                    <label class="text-sm font-medium text-slate-700">{{ payment ? 'Pay to account' : 'Receive from account' }} *<select v-model="form.counterpartAccountId" required class="mt-1 block w-full rounded-lg border-slate-300 px-3 py-2.5"><option value="">Choose ledger account</option><option v-for="account in availableAccounts" :key="account.id" :value="account.id">{{ account.code }} · {{ account.name }}</option></select></label>
                    <label class="text-sm font-medium text-slate-700">Date *<input v-model="form.date" type="date" required class="mt-1 block w-full rounded-lg border-slate-300 px-3 py-2.5"></label>
                    <label class="text-sm font-medium text-slate-700">Amount *<input v-model="form.amount" type="number" min="0.01" step="0.01" required class="mt-1 block w-full rounded-lg border-slate-300 px-3 py-2.5"></label>
                    <label class="text-sm font-medium text-slate-700">Payment method *<select v-model="form.method" required class="mt-1 block w-full rounded-lg border-slate-300 px-3 py-2.5"><option value="CASH">Cash</option><option value="BANK">Bank</option><option value="CHEQUE">Cheque</option><option value="CARD">Card</option><option value="EFT">EFT</option><option value="OTHER">Other</option></select></label>
                    <label class="text-sm font-medium text-slate-700">Cheque / reference number<input v-model="form.reference" maxlength="120" class="mt-1 block w-full rounded-lg border-slate-300 px-3 py-2.5"></label>
                    <label class="text-sm font-medium text-slate-700 sm:col-span-2 xl:col-span-3">{{ payment ? 'Pay to' : 'Receive from' }} / Description *<input v-model="form.description" maxlength="500" required class="mt-1 block w-full rounded-lg border-slate-300 px-3 py-2.5"></label>
                    <div class="sm:col-span-2 xl:col-span-3"><p v-if="!cashAccounts.length" class="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">Add an active account in Cash and Bank Details before recording this transaction.</p><p v-for="(error, field) in form.errors" :key="field" class="mt-1 text-sm text-rose-700">{{ error }}</p><div class="mt-2 flex justify-end gap-2"><button type="button" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700" @click="showForm = false">Cancel</button><button :disabled="form.processing || !cashAccounts.length || !availableAccounts.length" class="rounded-lg bg-atlas-700 px-5 py-2 text-sm font-semibold text-white disabled:opacity-50">{{ form.processing ? 'Posting…' : `Save ${payment ? 'payment' : 'receipt'}` }}</button></div></div>
                </form>
            </section></FormPopup>

            <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
                <div class="overflow-x-auto"><table class="min-w-[980px] w-full text-left text-sm">
                    <thead class="bg-slate-100 text-xs font-semibold text-slate-700"><tr><th class="w-10 px-3 py-3"><input type="checkbox" aria-label="Select all visible transactions" :checked="allVisibleSelected" @change="toggleAll"></th><th class="px-3 py-3">Date</th><th class="px-3 py-3">{{ payment ? 'Payment No.' : 'Receipt No.' }}</th><th class="px-3 py-3">{{ payment ? 'Pay To' : 'Receive From' }}</th><th class="px-3 py-3">Payment Method</th><th class="px-3 py-3">Cheque No.</th><th class="px-3 py-3">Account Code</th><th class="px-3 py-3">{{ payment ? 'Pay From' : 'Deposit To' }}</th><th class="px-3 py-3">Currency</th><th class="px-3 py-3 text-right">Amount</th></tr></thead>
                    <tbody><tr v-for="transaction in visibleTransactions" :key="transaction.id" class="border-t border-slate-100 hover:bg-slate-50"><td class="px-3 py-2.5"><input v-model="selectedIds" type="checkbox" :value="transaction.id" :aria-label="`Select ${transaction.number}`"></td><td class="whitespace-nowrap px-3 py-2.5">{{ displayDate(transaction.date) }}</td><td class="px-3 py-2.5"><span class="font-medium text-atlas-700">{{ transaction.number }}</span></td><td class="px-3 py-2.5">{{ transaction.description }}</td><td class="px-3 py-2.5">{{ transaction.method }}</td><td class="px-3 py-2.5">{{ transaction.reference || '—' }}</td><td class="px-3 py-2.5 font-mono text-xs">{{ transaction.counterpartCode }}</td><td class="px-3 py-2.5">{{ transaction.cashBankAccountName }}</td><td class="px-3 py-2.5">{{ transaction.currency }}</td><td class="px-3 py-2.5 text-right font-medium tabular-nums">{{ money(transaction.amount, transaction.currency) }}</td></tr><tr v-if="!visibleTransactions.length"><td colspan="10" class="px-4 py-12 text-center text-sm text-slate-500">No {{ payment ? 'cash payments' : 'cash receipts' }} match this search.</td></tr></tbody>
                </table></div>
                <div class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 bg-slate-50 px-4 py-3 text-xs text-slate-600"><span>Displaying {{ filtered.length ? (pageNumber - 1) * pageSize + 1 : 0 }}–{{ Math.min(pageNumber * pageSize, filtered.length) }} of {{ filtered.length }}</span><div class="flex items-center gap-2"><button :disabled="pageNumber <= 1" class="rounded border border-slate-300 bg-white px-2.5 py-1.5 disabled:opacity-40" @click="pageNumber--">Previous</button><span>Page {{ pageNumber }} of {{ pages }}</span><button :disabled="pageNumber >= pages" class="rounded border border-slate-300 bg-white px-2.5 py-1.5 disabled:opacity-40" @click="pageNumber++">Next</button></div></div>
                <div class="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 bg-slate-100 p-3 print:hidden"><button class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="printListing">Print listing</button><div class="flex gap-2"><button :disabled="!selectedIds.length" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 disabled:opacity-40" @click="printSelected">Print selected record(s) · {{ selectedIds.length }}</button><button class="rounded-lg bg-atlas-700 px-4 py-2 text-sm font-semibold text-white hover:bg-atlas-800" @click="showForm = true">{{ actionName }}</button></div></div>
            </section>
        </main>
    </AtlasLayout>
</template>
