<script setup lang="ts">
import { Link } from '@inertiajs/vue3';

defineProps<{ active: 'cash-payment' | 'cash-receipt' | 'transfer-fund' | 'reconciliation' | 'cash-bank-details' }>();

const tabs = [
    { key: 'cash-payment', label: 'Cash Payment', href: '/finance/cash-payments' },
    { key: 'cash-receipt', label: 'Cash Receipt', href: '/finance/cash-receipts' },
    { key: 'transfer-fund', label: 'Transfer Fund', href: '/finance/transfers' },
    { key: 'reconciliation', label: 'Bank Reconciliation', href: '/finance/bank-reconciliation' },
    { key: 'cash-bank-details', label: 'Cash and Bank Details', href: '/finance/banks' },
] as const;
</script>

<template>
    <nav class="mb-5 flex gap-1 overflow-x-auto border-b border-slate-200 print:hidden" aria-label="Bank features">
        <Link
            v-for="item in tabs"
            :key="item.key"
            :href="item.href"
            class="shrink-0 border-b-2 px-4 py-3 text-sm transition"
            :class="item.key === active ? 'border-atlas-500 font-semibold text-atlas-700' : 'border-transparent text-slate-600 hover:border-slate-300 hover:text-slate-900'"
            :aria-current="item.key === active ? 'page' : undefined"
        >
            {{ item.label }}
        </Link>
    </nav>
</template>
