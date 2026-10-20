<script setup lang="ts">
import AtlasLayout from '@/Layouts/AtlasLayout.vue';
import { Link } from '@inertiajs/vue3';

type BankAccount = { id: string; name: string; bankName: string | null; accountNumber: string | null; glAccountCode: string; currency: string; openingBalance: number; ledgerBalance: string };
defineProps<{ accounts: BankAccount[] }>();
const money = (value: number | string, currency: string) => new Intl.NumberFormat('en-MY', { style: 'currency', currency }).format(Number(value || 0));
</script>

<template>
    <AtlasLayout>
        <main class="mx-auto max-w-7xl">
            <header class="mb-6"><Link href="/modules/finance" class="text-sm font-medium text-atlas-600">← Finance</Link><h1 class="mt-2 text-3xl font-semibold text-slate-950">Bank reconciliation</h1><p class="mt-1 text-sm text-slate-600">Choose an account to import and reconcile its bank statement against posted ledger entries.</p></header>
            <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <div class="border-b border-slate-200 px-5 py-4"><h2 class="font-semibold text-slate-900">Active cash and bank accounts</h2><p class="mt-1 text-sm text-slate-500">Statement imports are saved so matching can continue later.</p></div>
                <div class="divide-y divide-slate-100">
                    <article v-for="account in accounts" :key="account.id" class="flex flex-wrap items-center justify-between gap-4 px-5 py-4">
                        <div class="min-w-0"><h3 class="font-medium text-slate-900">{{ account.name }} <span class="ml-1 text-xs font-normal text-slate-500">{{ account.currency }}</span></h3><p class="mt-1 text-sm text-slate-500">{{ account.bankName || 'Cash / bank account' }}<span v-if="account.accountNumber"> · {{ account.accountNumber }}</span> · GL {{ account.glAccountCode }}</p><p class="mt-1 text-xs text-slate-500">Ledger balance: {{ money(account.ledgerBalance, account.currency) }}</p></div>
                        <Link :href="`/finance/banks/${account.id}/reconcile`" class="rounded-lg bg-atlas-600 px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-atlas-700 focus:outline-none focus:ring-2 focus:ring-atlas-500 focus:ring-offset-2">Open reconciliation</Link>
                    </article>
                    <div v-if="!accounts.length" class="px-5 py-12 text-center"><h3 class="font-medium text-slate-800">No active accounts yet</h3><p class="mt-1 text-sm text-slate-500">Set up your cash and bank accounts before importing a statement.</p><Link href="/finance/banks" class="mt-4 inline-flex rounded-lg bg-atlas-600 px-4 py-2.5 text-sm font-semibold text-white">Cash and Bank Details</Link></div>
                </div>
            </section>
        </main>
    </AtlasLayout>
</template>
