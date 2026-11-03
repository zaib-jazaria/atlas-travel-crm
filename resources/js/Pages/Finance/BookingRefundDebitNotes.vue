<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';
import { displayDayMonthYear } from '../../dateFormat';

type SupplierNote = { id: string; number: string; date: string; total: string; currency: string; status: string; reason: string | null; supplierName: string; billNumber: string | null };
defineProps<{ supplierNotes: SupplierNote[] }>();
const money = (amount: string, currency: string): string => `${currency} ${Number(amount).toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
</script>

<template>
    <AtlasLayout>
        <main class="w-full space-y-6">
            <header>
                <Link href="/modules/finance" class="text-sm font-medium text-atlas-600 hover:text-atlas-700">← Finance</Link>
                <h1 class="mt-2 text-3xl font-semibold text-slate-950">Debit Notes</h1>
                <p class="mt-1 text-sm text-slate-600">Supplier debit notes</p>
            </header>
            <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-5 py-4">
                    <h2 class="text-lg font-semibold text-slate-900">Supplier debit notes</h2>
                    <Link href="/finance/adjustments?type=debit" class="cursor-pointer text-sm font-semibold text-atlas-700 hover:underline">Manage supplier debit notes →</Link>
                </div>
                <div class="overflow-x-auto"><table class="min-w-full text-left text-sm">
                    <thead class="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-600"><tr><th class="px-5 py-3">Debit note</th><th class="px-5 py-3">Date</th><th class="px-5 py-3">Supplier</th><th class="px-5 py-3">Bill</th><th class="px-5 py-3">Amount</th><th class="px-5 py-3">Status</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr v-for="note in supplierNotes" :key="note.id" class="hover:bg-slate-50"><td class="px-5 py-4 font-semibold">{{ note.number }}</td><td class="px-5 py-4">{{ displayDayMonthYear(note.date) }}</td><td class="px-5 py-4">{{ note.supplierName }}</td><td class="px-5 py-4">{{ note.billNumber || '—' }}</td><td class="px-5 py-4">{{ money(note.total, note.currency) }}</td><td class="px-5 py-4">{{ note.status }}</td></tr>
                        <tr v-if="!supplierNotes.length"><td colspan="6" class="px-5 py-10 text-center text-slate-500">No supplier debit notes recorded yet.</td></tr>
                    </tbody>
                </table></div>
            </section>
        </main>
    </AtlasLayout>
</template>
