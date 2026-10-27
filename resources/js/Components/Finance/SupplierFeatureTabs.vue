<script setup lang="ts">
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import type { SharedPageProps } from '@/types';

type SupplierFeature = 'suppliers' | 'supplier-bills' | 'supplier-payments' | 'debit-note' | 'purchase-orders' | 'reports';

const page = usePage<SharedPageProps>();
const tabs: Array<{ key: SupplierFeature; label: string; href: string; permission: string }> = [
    { key: 'suppliers', label: 'Manage Supplier', href: '/finance/parties/suppliers', permission: 'finance.suppliers' },
    { key: 'supplier-bills', label: 'Supplier Bills', href: '/modules/finance/supplier-bills', permission: 'finance.supplier-bills' },
    { key: 'supplier-payments', label: 'Supplier Payments', href: '/modules/finance/supplier-payments', permission: 'finance.supplier-payments' },
    { key: 'debit-note', label: 'Debit Note', href: '/finance/adjustments?type=debit', permission: 'finance.adjustments' },
    { key: 'purchase-orders', label: 'Purchase Order', href: '/finance/orders?kind=purchases', permission: 'finance.orders' },
    { key: 'reports', label: 'Reports', href: '/finance/reports?scope=suppliers&report=ap-aging', permission: 'finance.reports' },
];
const active = computed<SupplierFeature | null>(() => {
    const [path, query = ''] = page.url.split('?');
    if (path.startsWith('/modules/finance/suppliers') || path.startsWith('/finance/parties/suppliers')) return 'suppliers';
    if (path.startsWith('/modules/finance/supplier-bills') || path.startsWith('/finance/supplier-bills/')) return 'supplier-bills';
    if (path.startsWith('/modules/finance/supplier-payments') || path.startsWith('/finance/supplier-payments/') || path.startsWith('/finance/payments/create/supplier') || path.startsWith('/finance/payments/supplier/')) return 'supplier-payments';
    if (path === '/finance/adjustments' && new URLSearchParams(query).get('type') === 'debit') return 'debit-note';
    if ((path === '/finance/orders' || path.startsWith('/finance/orders/')) && new URLSearchParams(query).get('kind') === 'purchases') return 'purchase-orders';
    if (path === '/finance/reports' && (new URLSearchParams(query).get('scope') === 'suppliers' || new URLSearchParams(query).get('report') === 'ap-aging')) return 'reports';
    return null;
});

function canView(permission: string): boolean {
    const permissions = page.props.atlas.permissions;
    return !permissions || permissions.includes(`${permission}.view`) || permissions.includes(`${permission}.manage`);
}
</script>

<template>
    <nav v-if="active" class="mb-5 flex gap-1 overflow-x-auto border-b border-slate-200 print:hidden" aria-label="Supplier finance features">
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
