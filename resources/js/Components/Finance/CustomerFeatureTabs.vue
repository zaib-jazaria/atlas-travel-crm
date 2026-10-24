<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import type { SharedPageProps } from '@/types';

type CustomerFeature = 'customers' | 'invoices' | 'receipt-payment' | 'credit-note' | 'recurring';

const props = defineProps<{ active: CustomerFeature }>();
const page = usePage<SharedPageProps>();
const tabs: Array<{ key: CustomerFeature; label: string; href: string; permission: string }> = [
    { key: 'customers', label: 'Customers', href: '/modules/finance/customers', permission: 'finance.customers' },
    { key: 'invoices', label: 'Invoices', href: '/modules/finance/invoices', permission: 'finance.invoices' },
    { key: 'receipt-payment', label: 'Receipt Payment', href: '/modules/finance/receipts', permission: 'finance.receipts' },
    { key: 'credit-note', label: 'Credit Note', href: '/finance/adjustments', permission: 'finance.adjustments' },
    { key: 'recurring', label: 'Recurring Invoices', href: '/finance/recurring-invoices', permission: 'finance.recurring' },
];

function canView(permission: string): boolean {
    const permissions = page.props.atlas.permissions;
    return !permissions || permissions.includes(`${permission}.view`) || permissions.includes(`${permission}.manage`);
}
</script>

<template>
    <nav class="mb-5 flex gap-1 overflow-x-auto border-b border-slate-200 print:hidden" aria-label="Customer finance features">
        <Link
            v-for="item in tabs.filter((tab) => canView(tab.permission))"
            :key="item.key"
            :href="item.href"
            class="shrink-0 border-b-2 px-4 py-3 text-sm transition"
            :class="item.key === props.active ? 'border-atlas-500 font-semibold text-atlas-700' : 'border-transparent text-slate-600 hover:border-slate-300 hover:text-slate-900'"
            :aria-current="item.key === props.active ? 'page' : undefined"
        >
            {{ item.label }}
        </Link>
    </nav>
</template>
