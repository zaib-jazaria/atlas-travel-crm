<script setup lang="ts">
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import type { SharedPageProps } from '@/types';

type CustomerFeature = 'customers' | 'invoices' | 'receipt-payment' | 'credit-note' | 'recurring' | 'sales-order' | 'delivery-order' | 'reports';

const page = usePage<SharedPageProps>();
const tabs: Array<{ key: CustomerFeature; label: string; href: string; permission: string }> = [
    { key: 'customers', label: 'Manage Customer', href: '/finance/parties/customers', permission: 'finance.customers' },
    { key: 'invoices', label: 'Invoices', href: '/modules/finance/invoices', permission: 'finance.invoices' },
    { key: 'receipt-payment', label: 'Receipt Payment', href: '/modules/finance/receipts', permission: 'finance.receipts' },
    { key: 'credit-note', label: 'Credit Note', href: '/finance/adjustments?type=credit', permission: 'finance.adjustments' },
    { key: 'recurring', label: 'Recurring Invoices', href: '/finance/recurring-invoices', permission: 'finance.recurring' },
    { key: 'sales-order', label: 'Sales Order', href: '/finance/orders', permission: 'finance.orders' },
    { key: 'delivery-order', label: 'Delivery Order', href: '/finance/delivery-orders', permission: 'finance.orders' },
    { key: 'reports', label: 'Reports', href: '/finance/reports?scope=customers&report=ar-aging', permission: 'finance.reports' },
];
const active = computed<CustomerFeature | null>(() => {
    const [path, query = ''] = page.url.split('?');
    const orderKind = new URLSearchParams(query).get('kind') ?? 'sales';
    if (path.startsWith('/modules/finance/customers') || path.startsWith('/finance/parties/customers')) return 'customers';
    if (path.startsWith('/modules/finance/invoices') || path.startsWith('/finance/invoices/')) return 'invoices';
    if (path.startsWith('/modules/finance/receipts') || path.startsWith('/finance/receipts/') || path.startsWith('/finance/payments/create/customer') || path.startsWith('/finance/payments/customer/')) return 'receipt-payment';
    if ((path === '/finance/adjustments' || path.startsWith('/finance/adjustments/')) && new URLSearchParams(query).get('type') !== 'debit') return 'credit-note';
    if (path === '/finance/recurring-invoices' || path.startsWith('/finance/recurring-invoices/')) return 'recurring';
    if (path === '/finance/delivery-orders' || path.startsWith('/finance/delivery-orders/')) return 'delivery-order';
    if (path === '/finance/reports' && (new URLSearchParams(query).get('scope') === 'customers' || new URLSearchParams(query).get('report') === 'ar-aging')) return 'reports';
    if ((path === '/finance/orders' || path.startsWith('/finance/orders/')) && orderKind !== 'purchases') return 'sales-order';
    return null;
});

function canView(permission: string): boolean {
    const permissions = page.props.atlas.permissions;
    return !permissions || permissions.includes(`${permission}.view`) || permissions.includes(`${permission}.manage`);
}
</script>

<template>
    <nav v-if="active" class="mb-5 flex gap-1 overflow-x-auto border-b border-slate-200 print:hidden" aria-label="Customer finance features">
        <Link
            v-for="item in tabs.filter((tab) => canView(tab.permission))"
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
