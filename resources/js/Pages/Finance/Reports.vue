<script setup lang="ts">
import { computed, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';

type ReportRow = Record<string, string | number | null>;
const props = defineProps<{ report: string; title: string; rows: ReportRow[]; from: string; to: string; asOf: string }>();
const selected = ref(props.report); const from = ref(props.from); const to = ref(props.to); const asOf = ref(props.asOf);
const columns = computed(() => props.rows.length ? Object.keys(props.rows[0]) : []);
const tableRows = computed(() => props.rows.map((row) => Object.values(row)));
const isPeriodReport = computed(() => ['profit-loss', 'general-ledger'].includes(selected.value));
const exportHref = computed(() => `/finance/reports/export?${new URLSearchParams({ report: selected.value, from: from.value, to: to.value, asOf: asOf.value }).toString()}`);
function loadReport() { router.get('/finance/reports', { report: selected.value, from: from.value, to: to.value, asOf: asOf.value }, { preserveState: true, preserveScroll: true }); }
function label(key: string) { return key.replace(/([a-z])([A-Z])/g, '$1 $2').replace(/^./, (x) => x.toUpperCase()); }
function display(value: string | number | null) { if (value === null || value === '') return '—'; if (typeof value === 'number' && !Number.isInteger(value)) return value.toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); if (typeof value === 'string' && /^\d{4}-\d{2}-\d{2}T/.test(value)) return new Date(value).toLocaleDateString('en-MY'); return String(value); }
</script>

<template>
    <AtlasLayout><main class="mx-auto max-w-7xl"><header class="mb-6"><Link href="/modules/finance" class="text-sm font-medium text-atlas-600">← Finance</Link><h1 class="mt-2 text-3xl font-semibold text-slate-950">Financial reports</h1><p class="mt-1 text-sm text-slate-600">Company-scoped reporting based on posted ledger activity and open receivables/payables.</p></header>
        <form class="mb-5 flex flex-wrap items-end gap-3 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm" @submit.prevent="loadReport"><label class="text-sm font-medium">Report<select v-model="selected" class="mt-1 block min-w-56 rounded-lg border border-slate-300 px-3 py-2"><option value="profit-loss">Profit and loss</option><option value="balance-sheet">Balance sheet</option><option value="trial-balance">Trial balance</option><option value="ar-aging">Accounts receivable aging</option><option value="ap-aging">Accounts payable aging</option><option value="general-ledger">General ledger</option></select></label><label v-if="isPeriodReport" class="text-sm font-medium">From<input v-model="from" type="date" class="mt-1 block rounded-lg border border-slate-300 px-3 py-2"></label><label v-if="isPeriodReport" class="text-sm font-medium">To<input v-model="to" type="date" class="mt-1 block rounded-lg border border-slate-300 px-3 py-2"></label><label v-else class="text-sm font-medium">As of<input v-model="asOf" type="date" class="mt-1 block rounded-lg border border-slate-300 px-3 py-2"></label><button class="rounded-lg bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white">Run report</button><a :href="exportHref" class="rounded-lg border border-slate-300 bg-white px-4 py-2.5 text-sm font-medium">Export CSV</a></form>
        <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm"><div class="border-b border-slate-200 p-5"><h2 class="text-lg font-semibold">{{ title }}</h2><p class="mt-1 text-sm text-slate-500">{{ rows.length.toLocaleString() }} rows</p></div><div class="overflow-x-auto"><table class="min-w-full text-left text-sm"><thead class="bg-slate-50 text-slate-600"><tr><th v-for="column in columns" :key="column" class="whitespace-nowrap px-4 py-3 font-semibold">{{ label(column) }}</th></tr></thead><tbody><tr v-for="(row,index) in tableRows" :key="index" class="border-t border-slate-100"><td v-for="(value,columnIndex) in row" :key="columnIndex" class="whitespace-nowrap px-4 py-3">{{ display(value) }}</td></tr><tr v-if="!rows.length"><td :colspan="Math.max(columns.length,1)" class="px-4 py-12 text-center text-slate-500">No records match this report and date range.</td></tr></tbody></table></div></section>
        <p class="mt-3 text-xs text-slate-500">Reports include posted ledger entries only. Aging reports use current open balances and the selected as-of date for bucket assignment.</p>
    </main></AtlasLayout>
</template>
