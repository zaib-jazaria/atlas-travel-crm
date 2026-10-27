<script setup lang="ts">
import AtlasLayout from '../../Layouts/AtlasLayout.vue';
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';

type DeliveryOrder = {
    id: string;
    number: string;
    date: string;
    status: string;
    total: number | string;
    customerCode: string;
    customerName: string;
    lines: Array<{ description: string; quantity: number | string }>;
};

const props = defineProps<{ orders: DeliveryOrder[] }>();
const openOrders = computed(() => props.orders.filter((order) => order.status === 'OPEN').length);
const closedOrders = computed(() => props.orders.filter((order) => order.status === 'CLOSED').length);
const cancelledOrders = computed(() => props.orders.filter((order) => order.status === 'CANCELLED').length);
const money = (amount: number | string) => new Intl.NumberFormat('en-MY', { style: 'currency', currency: 'MYR' }).format(Number(amount || 0));
</script>

<template>
    <AtlasLayout>
        <main class="mx-auto max-w-7xl space-y-5">
            <header class="flex flex-wrap items-end justify-between gap-4">
                <div>
                    <Link href="/modules/finance" class="text-sm font-medium text-atlas-600">← Finance</Link>
                    <h1 class="mt-2 text-3xl font-semibold text-slate-950">Delivery Orders</h1>
                    <p class="mt-1 max-w-3xl text-sm text-slate-600">Review customer sales orders for delivery planning. Order details remain managed from Sales Order.</p>
                </div>
                <Link href="/finance/orders" class="rounded-lg bg-atlas-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-700">Open Sales Orders</Link>
            </header>

            <section class="grid gap-3 sm:grid-cols-3" aria-label="Sales order status summary">
                <article class="rounded-xl border border-slate-200 bg-white p-4"><p class="text-sm text-slate-500">Open orders</p><p class="mt-1 text-2xl font-semibold text-slate-900">{{ openOrders }}</p></article>
                <article class="rounded-xl border border-slate-200 bg-white p-4"><p class="text-sm text-slate-500">Closed orders</p><p class="mt-1 text-2xl font-semibold text-slate-900">{{ closedOrders }}</p></article>
                <article class="rounded-xl border border-slate-200 bg-white p-4"><p class="text-sm text-slate-500">Cancelled orders</p><p class="mt-1 text-2xl font-semibold text-slate-900">{{ cancelledOrders }}</p></article>
            </section>

            <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-4 py-3"><div><h2 class="font-semibold text-slate-900">Customer order queue</h2><p class="mt-0.5 text-xs text-slate-500">Latest {{ orders.length }} sales orders for this company</p></div></div>
                <div class="overflow-x-auto">
                    <table class="min-w-full text-left text-sm">
                        <thead class="bg-slate-50 text-xs font-semibold text-slate-600"><tr><th class="px-4 py-3">Sales Order</th><th class="px-4 py-3">Customer</th><th class="px-4 py-3">Order Date</th><th class="px-4 py-3">Items</th><th class="px-4 py-3 text-right">Total</th><th class="px-4 py-3">Status</th><th class="px-4 py-3">Action</th></tr></thead>
                        <tbody class="divide-y divide-slate-100">
                            <tr v-for="order in orders" :key="order.id" class="even:bg-slate-50/50">
                                <td class="whitespace-nowrap px-4 py-3 font-medium text-atlas-700">{{ order.number }}</td>
                                <td class="px-4 py-3">{{ order.customerName }}<span class="block text-xs text-slate-500">{{ order.customerCode }}</span></td>
                                <td class="whitespace-nowrap px-4 py-3">{{ String(order.date).slice(0, 10) }}</td>
                                <td class="min-w-56 px-4 py-3"><span v-for="(line, index) in order.lines.slice(0, 2)" :key="`${order.id}-${index}`" class="block truncate">{{ line.description }} <span class="text-slate-500">× {{ line.quantity }}</span></span><span v-if="order.lines.length > 2" class="text-xs text-slate-500">+ {{ order.lines.length - 2 }} more</span></td>
                                <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums">{{ money(order.total) }}</td>
                                <td class="px-4 py-3"><span class="rounded-full px-2.5 py-1 text-xs font-medium" :class="order.status === 'OPEN' ? 'bg-amber-50 text-amber-800' : order.status === 'CLOSED' ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'">{{ order.status }}</span></td>
                                <td class="whitespace-nowrap px-4 py-3"><Link href="/finance/orders" class="font-medium text-atlas-700 hover:underline">View sales orders</Link></td>
                            </tr>
                            <tr v-if="!orders.length"><td colspan="7" class="px-4 py-12 text-center text-slate-500">No customer sales orders are available yet.</td></tr>
                        </tbody>
                    </table>
                </div>
            </section>
            <p class="text-xs text-slate-500">This page is a delivery planning view of existing sales orders. It does not post inventory movements or mark an order as dispatched.</p>
        </main>
    </AtlasLayout>
</template>
