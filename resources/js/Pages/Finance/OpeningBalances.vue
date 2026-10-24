<script setup lang="ts">
import FormPopup from '../../Components/FormPopup.vue';
import ActionIcon from '../../Components/ActionIcon.vue';
import { computed } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import FinanceSettingsTabs from '../../Components/FinanceSettingsTabs.vue';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';

type Account = { id: string; code: string; name: string; type: string };
type Bank = { id: string; name: string; bankName: string | null; glAccountCode: string; currency: string; openingBalance: string | number };
type EntryLine = { accountId: string; debit: string; credit: string; removable: boolean };
type BankLine = { bankId: string; rate: string; debit: string; credit: string };

const props = defineProps<{
    accounts: Account[];
    banks: Bank[];
    branches: Array<{ id: string; code: string; name: string }>;
    fiscalYears: Array<{ year: number; startDate: string; endDate: string }>;
    baseCurrency: string;
}>();

const bankAccountCodes = new Set(props.banks.map((bank) => bank.glAccountCode));
const accountRows = props.accounts
    .filter((account) => !bankAccountCodes.has(account.code))
    .map((account): EntryLine => ({ accountId: account.id, debit: '', credit: '', removable: false }));
const bankRows = props.banks.map((bank): BankLine => {
    const balance = Number(bank.openingBalance);
    return {
        bankId: bank.id,
        rate: '1',
        debit: balance > 0 ? Math.abs(balance).toFixed(2) : '',
        credit: balance < 0 ? Math.abs(balance).toFixed(2) : '',
    };
});
const form = useForm({
    date: props.fiscalYears[0]?.startDate?.slice(0, 10) ?? new Date().toISOString().slice(0, 10),
    reference: 'Opening Balance',
    description: 'Opening balances brought forward',
    branchId: '',
    accounts: accountRows,
    banks: bankRows,
});

function toCents(value: string): bigint {
    const normalized = value.trim() || '0';
    const match = normalized.match(/^(\d+)(?:\.(\d{1,2}))?$/);
    if (!match) return 0n;
    return BigInt(match[1]) * 100n + BigInt((match[2] ?? '').padEnd(2, '0') || '0');
}

function rateToUnits(rate: string): bigint {
    const match = rate.trim().match(/^(\d+)(?:\.(\d{1,8}))?$/);
    if (!match) return 100000000n;
    return BigInt(match[1]) * 100000000n + BigInt((match[2] ?? '').padEnd(8, '0') || '0');
}

function toBaseCents(amount: string, rate: string): bigint {
    const units = rateToUnits(rate);
    return (toCents(amount) * units + 50000000n) / 100000000n;
}

function formatCents(value: bigint): string {
    const whole = value / 100n;
    const fraction = (value % 100n).toString().padStart(2, '0');
    return `${props.baseCurrency} ${whole.toLocaleString('en-MY')}.${fraction}`;
}

const totalDebit = computed(() => form.accounts.reduce((sum, line) => sum + toCents(line.debit), 0n)
    + form.banks.reduce((sum, line) => sum + toBaseCents(line.debit, line.rate), 0n));
const totalCredit = computed(() => form.accounts.reduce((sum, line) => sum + toCents(line.credit), 0n)
    + form.banks.reduce((sum, line) => sum + toBaseCents(line.credit, line.rate), 0n));
const isBalanced = computed(() => totalDebit.value > 0n && totalDebit.value === totalCredit.value);
const accountsById = new Map(props.accounts.map((account) => [account.id, account]));
const banksById = new Map(props.banks.map((bank) => [bank.id, bank]));

function addAccountLine() {
    form.accounts.push({ accountId: '', debit: '', credit: '', removable: true });
}

function removeAccountLine(index: number) {
    if (form.accounts[index]?.removable) form.accounts.splice(index, 1);
}

function submit() {
    form.post('/finance/opening-balances');
}
</script>

<template>
    <Head title="Opening balances" />
    <AtlasLayout>
        <main class="mx-auto max-w-7xl space-y-5 text-slate-900">
            <header>
                <a href="/modules/finance" class="text-sm font-medium text-atlas-600">← Finance</a>
                <h1 class="mt-2 font-serif text-3xl font-medium tracking-tight text-slate-950">Chart of Accounts - Opening Balance</h1>
            </header>

            <FinanceSettingsTabs active="opening-balances" />

            <FormPopup title="Edit opening balances" :busy="form.processing"><form class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm" @submit.prevent="submit">
                <section class="grid gap-4 border-b border-slate-200 bg-slate-50/70 p-4 sm:grid-cols-2 xl:grid-cols-4">
                    <label class="text-sm font-medium text-slate-700">As Of *
                        <input v-model="form.date" required type="date" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-atlas-500 focus:outline-none focus:ring-2 focus:ring-atlas-100">
                        <span v-if="!props.fiscalYears.length" class="mt-1 block text-xs text-rose-700">Create an open fiscal year before posting opening balances.</span>
                    </label>
                    <label class="text-sm font-medium text-slate-700">Ref. No. *
                        <input v-model="form.reference" required maxlength="120" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-atlas-500 focus:outline-none focus:ring-2 focus:ring-atlas-100">
                    </label>
                    <label class="text-sm font-medium text-slate-700 sm:col-span-2">Description
                        <input v-model="form.description" maxlength="500" placeholder="Opening balances brought forward" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-atlas-500 focus:outline-none focus:ring-2 focus:ring-atlas-100">
                    </label>
                    <label v-if="props.branches.length" class="text-sm font-medium text-slate-700 sm:col-span-2 xl:col-span-4">Branch
                        <select v-model="form.branchId" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-atlas-500 focus:outline-none focus:ring-2 focus:ring-atlas-100">
                            <option value="">Company default</option>
                            <option v-for="branch in props.branches" :key="branch.id" :value="branch.id">{{ branch.code }} · {{ branch.name }}</option>
                        </select>
                    </label>
                </section>

                <section class="p-4 sm:p-5">
                    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h2 class="font-semibold text-slate-900">Chart of accounts</h2>
                            <p class="mt-1 text-xs text-slate-500">Enter an opening debit or credit for each account. Bank-linked accounts are entered in the bank section below.</p>
                        </div>
                        <button type="button" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-atlas-700 transition hover:bg-atlas-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500" @click="addAccountLine">Add line</button>
                    </div>
                    <div class="max-h-72 overflow-auto rounded-lg border border-slate-200">
                        <table class="min-w-[850px] w-full text-left text-sm">
                            <thead class="sticky top-0 z-10 bg-slate-100 text-xs font-semibold uppercase tracking-wide text-slate-600">
                                <tr><th class="px-3 py-2.5">Account code</th><th class="px-3 py-2.5">Account name</th><th class="px-3 py-2.5">Account type</th><th class="px-3 py-2.5 text-right">Debit ({{ props.baseCurrency }})</th><th class="px-3 py-2.5 text-right">Credit ({{ props.baseCurrency }})</th><th class="w-12 px-2 py-2.5"><span class="sr-only">Actions</span></th></tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                <tr v-for="(line, index) in form.accounts" :key="`${line.accountId}-${index}`" class="align-middle hover:bg-slate-50/70">
                                    <td class="min-w-36 px-3 py-2 font-mono text-xs text-slate-700">
                                        <template v-if="line.removable">
                                            <select v-model="line.accountId" required aria-label="Account code" class="w-full rounded-md border border-slate-300 bg-white px-2 py-2 font-sans text-sm focus:border-atlas-500 focus:outline-none focus:ring-2 focus:ring-atlas-100">
                                                <option value="">Select account</option>
                                                <option v-for="account in props.accounts.filter((item) => !bankAccountCodes.has(item.code))" :key="account.id" :value="account.id">{{ account.code }}</option>
                                            </select>
                                        </template>
                                        <template v-else>{{ accountsById.get(line.accountId)?.code }}</template>
                                    </td>
                                    <td class="min-w-48 px-3 py-2 font-medium text-slate-800">{{ accountsById.get(line.accountId)?.name ?? (line.removable ? 'Select an account' : '—') }}</td>
                                    <td class="min-w-36 px-3 py-2 text-slate-600">{{ accountsById.get(line.accountId)?.type ?? '—' }}</td>
                                    <td class="px-3 py-2"><input v-model="line.debit" inputmode="decimal" aria-label="Debit amount" placeholder="0.00" class="w-full min-w-32 rounded-md border border-slate-300 px-2.5 py-2 text-right tabular-nums focus:border-atlas-500 focus:outline-none focus:ring-2 focus:ring-atlas-100" @input="line.credit = line.debit ? '' : line.credit"></td>
                                    <td class="px-3 py-2"><input v-model="line.credit" inputmode="decimal" aria-label="Credit amount" placeholder="0.00" class="w-full min-w-32 rounded-md border border-slate-300 px-2.5 py-2 text-right tabular-nums focus:border-atlas-500 focus:outline-none focus:ring-2 focus:ring-atlas-100" @input="line.debit = line.credit ? '' : line.debit"></td>
                                    <td class="px-2 py-2 text-center">
                                        <button v-if="line.removable" type="button"  :aria-label="`Remove account line ${index + 1}`" title="Remove line" @click="removeAccountLine(index)" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-rose-600 hover:bg-rose-50 hover:text-rose-700"><ActionIcon name="delete" /></button>
                                    </td>
                                </tr>
                                <tr v-if="!form.accounts.length"><td colspan="6" class="px-4 py-8 text-center text-sm text-slate-500">No active ledger accounts are available.</td></tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <section class="border-t border-slate-200 p-4 sm:p-5">
                    <div class="mb-3">
                        <h2 class="font-semibold text-slate-900">Bank opening balances</h2>
                        <p class="mt-1 text-xs text-slate-500">Foreign-currency balances are converted to {{ props.baseCurrency }} using the exchange rate entered here.</p>
                    </div>
                    <div class="max-h-64 overflow-auto rounded-lg border border-slate-200">
                        <table class="min-w-[950px] w-full text-left text-sm">
                            <thead class="sticky top-0 z-10 bg-slate-100 text-xs font-semibold uppercase tracking-wide text-slate-600">
                                <tr><th class="px-3 py-2.5">Account code</th><th class="px-3 py-2.5">Bank name</th><th class="px-3 py-2.5">Currency</th><th class="px-3 py-2.5 text-right">Rate</th><th class="px-3 py-2.5 text-right">Debit</th><th class="px-3 py-2.5 text-right">Credit</th><th class="px-3 py-2.5 text-right">Debit ({{ props.baseCurrency }})</th><th class="px-3 py-2.5 text-right">Credit ({{ props.baseCurrency }})</th></tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                <tr v-for="line in form.banks" :key="line.bankId" class="hover:bg-slate-50/70">
                                    <td class="whitespace-nowrap px-3 py-2 font-mono text-xs text-slate-700">{{ banksById.get(line.bankId)?.glAccountCode }}</td>
                                    <td class="min-w-40 px-3 py-2 font-medium text-slate-800">{{ banksById.get(line.bankId)?.bankName || banksById.get(line.bankId)?.name }}</td>
                                    <td class="px-3 py-2 text-slate-600">{{ banksById.get(line.bankId)?.currency }}</td>
                                    <td class="px-3 py-2"><input v-model="line.rate" required inputmode="decimal" aria-label="Exchange rate" class="w-24 rounded-md border border-slate-300 px-2 py-2 text-right tabular-nums focus:border-atlas-500 focus:outline-none focus:ring-2 focus:ring-atlas-100"></td>
                                    <td class="px-3 py-2"><input v-model="line.debit" inputmode="decimal" aria-label="Bank debit amount" placeholder="0.00" class="w-28 rounded-md border border-slate-300 px-2 py-2 text-right tabular-nums focus:border-atlas-500 focus:outline-none focus:ring-2 focus:ring-atlas-100" @input="line.credit = line.debit ? '' : line.credit"></td>
                                    <td class="px-3 py-2"><input v-model="line.credit" inputmode="decimal" aria-label="Bank credit amount" placeholder="0.00" class="w-28 rounded-md border border-slate-300 px-2 py-2 text-right tabular-nums focus:border-atlas-500 focus:outline-none focus:ring-2 focus:ring-atlas-100" @input="line.debit = line.credit ? '' : line.debit"></td>
                                    <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums text-slate-700">{{ formatCents(toBaseCents(line.debit, line.rate)) }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums text-slate-700">{{ formatCents(toBaseCents(line.credit, line.rate)) }}</td>
                                </tr>
                                <tr v-if="!form.banks.length"><td colspan="8" class="px-4 py-8 text-center text-sm text-slate-500">No active bank accounts. Add bank accounts in Finance first.</td></tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <section class="flex flex-wrap items-center justify-end gap-6 border-t border-slate-200 bg-slate-50 px-4 py-4 sm:px-5">
                    <div class="text-right text-sm"><span class="font-semibold text-slate-700">Total debit ({{ props.baseCurrency }})</span><span class="ml-3 min-w-32 font-mono font-semibold tabular-nums text-slate-900">{{ formatCents(totalDebit) }}</span></div>
                    <div class="text-right text-sm"><span class="font-semibold text-slate-700">Total credit ({{ props.baseCurrency }})</span><span class="ml-3 min-w-32 font-mono font-semibold tabular-nums text-slate-900">{{ formatCents(totalCredit) }}</span></div>
                </section>

                <footer class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 bg-white px-4 py-4 sm:px-5">
                    <p v-if="form.errors.lines || form.errors.accounts || form.errors.banks" class="text-sm text-rose-700">{{ form.errors.lines || form.errors.accounts || form.errors.banks }}</p>
                    <p v-else-if="form.errors.date || form.errors.reference || form.errors.description" class="text-sm text-rose-700">{{ form.errors.date || form.errors.reference || form.errors.description }}</p>
                    <p v-else-if="!isBalanced" class="text-sm text-slate-500">Enter equal debit and credit totals to save the opening journal.</p>
                    <p v-else class="text-sm font-medium text-emerald-700">Debits and credits are balanced.</p>
                    <button type="submit" :disabled="form.processing || !props.fiscalYears.length || !isBalanced" class="ml-auto rounded-lg bg-atlas-700 px-5 py-2.5 text-sm font-semibold text-white transition hover:bg-atlas-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50">{{ form.processing ? 'Saving…' : 'Save opening balance' }}</button>
                </footer>
            </form></FormPopup>
        </main>
    </AtlasLayout>
</template>
