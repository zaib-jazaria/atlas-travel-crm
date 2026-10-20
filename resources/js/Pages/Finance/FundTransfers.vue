<script setup lang="ts">
import AtlasLayout from '@/Layouts/AtlasLayout.vue';
import { Link, useForm } from '@inertiajs/vue3';

type BankAccount = { id: string; name: string; bankName: string | null; glAccountCode: string; currency: string };
type FundTransfer = { id: string; number: string; date: string; amount: number; description: string; status: string; sourceName: string; destinationName: string; currency: string };
const props = defineProps<{ accounts: BankAccount[]; transfers: FundTransfer[]; today: string }>();
const form = useForm({ sourceBankAccountId: '', destinationBankAccountId: '', date: props.today, amount: '', description: '', reference: '' });
const money = (value: number, currency: string) => new Intl.NumberFormat('en-MY', { style: 'currency', currency }).format(Number(value || 0));
function submit() {
    form.post('/finance/transfers');
}
</script>

<template>
    <AtlasLayout>
        <main class="mx-auto max-w-7xl">
            <header class="mb-6">
                <Link href="/modules/finance" class="text-sm font-medium text-atlas-600">← Finance</Link>
                <h1 class="mt-2 text-3xl font-semibold text-slate-950">Transfer fund</h1>
                <p class="mt-1 text-sm text-slate-600">Move funds between this company’s cash and bank accounts. Each transfer posts balanced ledger entries.</p>
            </header>

            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
                <div class="mb-5"><h2 class="text-lg font-semibold text-slate-900">New transfer</h2><p class="mt-1 text-sm text-slate-500">Transfers are limited to accounts in the same currency.</p></div>
                <form class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3" @submit.prevent="submit">
                    <label class="text-sm font-medium text-slate-700">From account *
                        <select v-model="form.sourceBankAccountId" required class="mt-1 block w-full rounded-lg border-slate-300 px-3 py-2.5 focus:border-atlas-500 focus:ring-atlas-500"><option value="">Choose source account</option><option v-for="account in accounts" :key="account.id" :value="account.id">{{ account.name }} · {{ account.currency }}</option></select>
                    </label>
                    <label class="text-sm font-medium text-slate-700">To account *
                        <select v-model="form.destinationBankAccountId" required class="mt-1 block w-full rounded-lg border-slate-300 px-3 py-2.5 focus:border-atlas-500 focus:ring-atlas-500"><option value="">Choose destination account</option><option v-for="account in accounts.filter((account) => account.id !== form.sourceBankAccountId && (!form.sourceBankAccountId || account.currency === accounts.find((source) => source.id === form.sourceBankAccountId)?.currency))" :key="account.id" :value="account.id">{{ account.name }} · {{ account.currency }}</option></select>
                    </label>
                    <label class="text-sm font-medium text-slate-700">Transfer date *<input v-model="form.date" type="date" required class="mt-1 block w-full rounded-lg border-slate-300 px-3 py-2.5 focus:border-atlas-500 focus:ring-atlas-500"></label>
                    <label class="text-sm font-medium text-slate-700">Amount *<input v-model="form.amount" type="number" min="0.01" step="0.01" required class="mt-1 block w-full rounded-lg border-slate-300 px-3 py-2.5 focus:border-atlas-500 focus:ring-atlas-500"></label>
                    <label class="text-sm font-medium text-slate-700 lg:col-span-2">Description *<input v-model="form.description" maxlength="500" required placeholder="For example, move cash to operating account" class="mt-1 block w-full rounded-lg border-slate-300 px-3 py-2.5 focus:border-atlas-500 focus:ring-atlas-500"></label>
                    <label class="text-sm font-medium text-slate-700 sm:col-span-2 lg:col-span-3">Reference<input v-model="form.reference" maxlength="120" class="mt-1 block w-full rounded-lg border-slate-300 px-3 py-2.5 focus:border-atlas-500 focus:ring-atlas-500"></label>
                    <div class="sm:col-span-2 lg:col-span-3">
                        <p v-if="accounts.length < 2" class="mb-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">Add at least two active Cash and Bank Details accounts before recording a transfer.</p>
                        <p v-for="(error, field) in form.errors" :key="field" class="mt-1 text-sm text-rose-700">{{ error }}</p>
                        <button :disabled="form.processing || accounts.length < 2" class="mt-2 rounded-lg bg-atlas-600 px-5 py-2.5 text-sm font-semibold text-white transition hover:bg-atlas-700 focus:outline-none focus:ring-2 focus:ring-atlas-500 focus:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50">{{ form.processing ? 'Posting transfer…' : 'Record transfer' }}</button>
                    </div>
                </form>
            </section>

            <section class="mt-6 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <div class="border-b border-slate-200 px-5 py-4"><h2 class="font-semibold text-slate-900">Recent fund transfers</h2><p class="mt-1 text-sm text-slate-500">Latest 100 transfers recorded by this company.</p></div>
                <div class="overflow-x-auto"><table class="min-w-full text-left text-sm"><thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500"><tr><th class="px-4 py-3">Date / transfer no.</th><th class="px-4 py-3">From</th><th class="px-4 py-3">To</th><th class="px-4 py-3">Description</th><th class="px-4 py-3 text-right">Amount</th><th class="px-4 py-3">Status</th></tr></thead><tbody><tr v-for="transfer in transfers" :key="transfer.id" class="border-t border-slate-100"><td class="px-4 py-3"><span class="block">{{ transfer.date.slice(0, 10) }}</span><span class="font-mono text-xs text-slate-500">{{ transfer.number }}</span></td><td class="px-4 py-3">{{ transfer.sourceName }}</td><td class="px-4 py-3">{{ transfer.destinationName }}</td><td class="px-4 py-3">{{ transfer.description }}<span v-if="transfer.reference" class="mt-0.5 block text-xs text-slate-500">Ref: {{ transfer.reference }}</span></td><td class="px-4 py-3 text-right font-medium tabular-nums">{{ money(Number(transfer.amount), transfer.currency) }}</td><td class="px-4 py-3"><span class="rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-medium text-emerald-700">{{ transfer.status }}</span></td></tr><tr v-if="!transfers.length"><td colspan="6" class="px-4 py-10 text-center text-slate-500">No fund transfers have been recorded.</td></tr></tbody></table></div>
            </section>
        </main>
    </AtlasLayout>
</template>
