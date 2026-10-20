<script setup lang="ts">
import AtlasLayout from '@/Layouts/AtlasLayout.vue';
import { computed, watch } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';

type Kind = 'PAYMENT' | 'RECEIPT';
type CashBankAccount = { id: string; name: string; bankName: string | null; accountNumber: string | null; glAccountCode: string; currency: string };
type LedgerAccount = { id: string; code: string; name: string; type: string; currency: string };
type Transaction = { id: string; number: string; date: string; amount: string; description: string; method: string; reference: string | null; status: string; cashBankAccountName: string; currency: string; counterpartCode: string; counterpartName: string };
const props = defineProps<{ kind: Kind; cashAccounts: CashBankAccount[]; accounts: LedgerAccount[]; transactions: Transaction[]; today: string }>();
const payment = props.kind === 'PAYMENT';
const title = payment ? 'Cash Payment' : 'Cash Receipt';
const actionName = payment ? 'Record cash payment' : 'Record cash receipt';
const form = useForm({ cashBankAccountId: '', counterpartAccountId: '', date: props.today, amount: '', method: 'CASH', description: '', reference: '' });
const selectedCashAccount = computed(() => props.cashAccounts.find((account) => account.id === form.cashBankAccountId));
const availableAccounts = computed(() => props.accounts.filter((account) => !selectedCashAccount.value || account.currency === selectedCashAccount.value.currency));
const money = (amount: string | number, currency: string) => new Intl.NumberFormat('en-MY', { style: 'currency', currency }).format(Number(amount || 0));
watch(() => form.cashBankAccountId, () => {
    if (!availableAccounts.value.some((account) => account.id === form.counterpartAccountId)) {
        form.counterpartAccountId = '';
    }
});
function submit() {
    form.post(payment ? '/finance/cash-payments' : '/finance/cash-receipts');
}
</script>

<template>
    <AtlasLayout>
        <main class="mx-auto max-w-7xl">
            <header class="mb-6">
                <Link href="/modules/finance" class="text-sm font-medium text-atlas-600">← Finance</Link>
                <h1 class="mt-2 text-3xl font-semibold text-slate-950">{{ title }}</h1>
                <p class="mt-1 text-sm text-slate-600">{{ payment ? 'Record a direct payment from a cash or bank account to a ledger account.' : 'Record money received into a cash or bank account from a ledger account.' }} These entries are independent from customer receipts and supplier payments.</p>
            </header>

            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
                <div class="mb-5"><h2 class="text-lg font-semibold text-slate-900">{{ actionName }}</h2><p class="mt-1 text-sm text-slate-500">The transaction and balanced journal entry are saved together.</p></div>
                <form class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3" @submit.prevent="submit">
                    <label class="text-sm font-medium text-slate-700">Cash or bank account *
                        <select v-model="form.cashBankAccountId" required class="mt-1 block w-full rounded-lg border-slate-300 px-3 py-2.5 focus:border-atlas-500 focus:ring-atlas-500"><option value="">Choose account</option><option v-for="account in cashAccounts" :key="account.id" :value="account.id">{{ account.name }} · {{ account.currency }}{{ account.bankName ? ` · ${account.bankName}` : '' }}</option></select>
                    </label>
                    <label class="text-sm font-medium text-slate-700">{{ payment ? 'Expense or other account' : 'Income or other account' }} *
                        <select v-model="form.counterpartAccountId" required class="mt-1 block w-full rounded-lg border-slate-300 px-3 py-2.5 focus:border-atlas-500 focus:ring-atlas-500"><option value="">Choose ledger account</option><option v-for="account in availableAccounts" :key="account.id" :value="account.id">{{ account.code }} · {{ account.name }} · {{ account.type }}</option></select>
                    </label>
                    <label class="text-sm font-medium text-slate-700">Date *<input v-model="form.date" type="date" required class="mt-1 block w-full rounded-lg border-slate-300 px-3 py-2.5 focus:border-atlas-500 focus:ring-atlas-500"></label>
                    <label class="text-sm font-medium text-slate-700">Amount *<input v-model="form.amount" type="number" min="0.01" step="0.01" required class="mt-1 block w-full rounded-lg border-slate-300 px-3 py-2.5 focus:border-atlas-500 focus:ring-atlas-500"></label>
                    <label class="text-sm font-medium text-slate-700">Method *<select v-model="form.method" required class="mt-1 block w-full rounded-lg border-slate-300 px-3 py-2.5 focus:border-atlas-500 focus:ring-atlas-500"><option value="CASH">Cash</option><option value="BANK">Bank</option><option value="CHEQUE">Cheque</option><option value="CARD">Card</option><option value="EFT">EFT</option><option value="OTHER">Other</option></select></label>
                    <label class="text-sm font-medium text-slate-700">Reference<input v-model="form.reference" maxlength="120" class="mt-1 block w-full rounded-lg border-slate-300 px-3 py-2.5 focus:border-atlas-500 focus:ring-atlas-500"></label>
                    <label class="text-sm font-medium text-slate-700 sm:col-span-2 lg:col-span-3">Description *<input v-model="form.description" maxlength="500" required class="mt-1 block w-full rounded-lg border-slate-300 px-3 py-2.5 focus:border-atlas-500 focus:ring-atlas-500"></label>
                    <div class="sm:col-span-2 lg:col-span-3">
                        <p v-if="!cashAccounts.length" class="mb-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">Add an active account in Cash and Bank Details before recording this transaction.</p>
                        <p v-if="!availableAccounts.length && cashAccounts.length" class="mb-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">Add an active ledger account in the same currency as the selected cash or bank account.</p>
                        <p v-for="(error, field) in form.errors" :key="field" class="mt-1 text-sm text-rose-700">{{ error }}</p>
                        <button :disabled="form.processing || !cashAccounts.length || !availableAccounts.length" class="mt-2 rounded-lg bg-atlas-600 px-5 py-2.5 text-sm font-semibold text-white transition hover:bg-atlas-700 focus:outline-none focus:ring-2 focus:ring-atlas-500 focus:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50">{{ form.processing ? 'Posting…' : actionName }}</button>
                    </div>
                </form>
            </section>

            <section class="mt-6 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <div class="border-b border-slate-200 px-5 py-4"><h2 class="font-semibold text-slate-900">Recent {{ payment ? 'cash payments' : 'cash receipts' }}</h2><p class="mt-1 text-sm text-slate-500">Latest 100 standalone {{ payment ? 'payments' : 'receipts' }} for this company.</p></div>
                <div class="overflow-x-auto"><table class="min-w-full text-left text-sm"><thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500"><tr><th class="px-4 py-3">Date / number</th><th class="px-4 py-3">Cash or bank account</th><th class="px-4 py-3">Ledger account</th><th class="px-4 py-3">Description</th><th class="px-4 py-3">Method</th><th class="px-4 py-3 text-right">Amount</th><th class="px-4 py-3">Status</th></tr></thead><tbody><tr v-for="transaction in transactions" :key="transaction.id" class="border-t border-slate-100"><td class="px-4 py-3"><span class="block">{{ transaction.date.slice(0, 10) }}</span><span class="font-mono text-xs text-slate-500">{{ transaction.number }}</span></td><td class="px-4 py-3">{{ transaction.cashBankAccountName }}</td><td class="px-4 py-3">{{ transaction.counterpartCode }} · {{ transaction.counterpartName }}</td><td class="px-4 py-3">{{ transaction.description }}<span v-if="transaction.reference" class="mt-0.5 block text-xs text-slate-500">Ref: {{ transaction.reference }}</span></td><td class="px-4 py-3">{{ transaction.method }}</td><td class="px-4 py-3 text-right font-medium tabular-nums">{{ money(transaction.amount, transaction.currency) }}</td><td class="px-4 py-3"><span class="rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-medium text-emerald-700">{{ transaction.status }}</span></td></tr><tr v-if="!transactions.length"><td colspan="7" class="px-4 py-10 text-center text-slate-500">No {{ payment ? 'cash payments' : 'cash receipts' }} have been recorded.</td></tr></tbody></table></div>
            </section>
        </main>
    </AtlasLayout>
</template>
