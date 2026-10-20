<script setup lang="ts">
import { computed, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';

type ReportRow = Record<string, string | number | null>;
type ReportFilters = { from: string; to: string; asOf: string; suppressZero: boolean; includePrevious: boolean; accountFrom: string; accountTo: string; groupDays: number; timeBrackets: number };
const props = defineProps<{ report: string; title: string; rows: ReportRow[]; from: string; to: string; asOf: string; currency: string; filters: ReportFilters; totals: Record<string, string>; companyName: string }>();
const selected = ref(props.report);
const filters = ref<ReportFilters>({ ...props.filters });
const isPeriodReport = computed(() => ['profit-loss', 'general-ledger', 'general-ledger-summary', 'trial-balance', 'cash-flow'].includes(selected.value));
const isLedgerReport = computed(() => ['general-ledger', 'general-ledger-summary', 'trial-balance'].includes(selected.value));
const isAgingReport = computed(() => ['ar-aging', 'ap-aging'].includes(selected.value));
const columns = computed(() => props.rows.length ? Object.keys(props.rows[0]) : []);
const tableRows = computed(() => props.rows.map((row) => Object.values(row)));
const query = computed(() => {
    const params = new URLSearchParams({ report: selected.value, from: filters.value.from, to: filters.value.to, asOf: filters.value.asOf, suppressZero: filters.value.suppressZero ? '1' : '0', includePrevious: filters.value.includePrevious ? '1' : '0', accountFrom: filters.value.accountFrom, accountTo: filters.value.accountTo, groupDays: String(filters.value.groupDays), timeBrackets: String(filters.value.timeBrackets) });
    return params.toString();
});
const pdfHref = computed(() => `/finance/reports/pdf?${query.value}`);
const csvHref = computed(() => `/finance/reports/export?${query.value}`);
const columnLabels: Record<string, string> = { accountCode: 'Code', accountName: 'Name', openingBalance: 'Opening balance', netChange: 'Net change', closingBalance: 'Closing balance', partyCode: 'Code', partyName: 'Name', daysPastDue: 'Days past due', journalNumber: 'Journal no.', journalDescription: 'Journal description', lineDescription: 'Line description' };
function label(key: string) { return columnLabels[key] || key.replace(/([a-z])([A-Z])/g, '$1 $2').replace(/^./, (x) => x.toUpperCase()); }
function isMoneyColumn(key: string) { return /^(amount|debit|credit|balance|openingBalance|netChange|closingBalance|current|days\d+to\d+|over\d+)/i.test(key); }
function numeric(value: string | number | null) { if (typeof value === 'number') return value; if (typeof value === 'string' && /^-?\d+(\.\d+)?$/.test(value)) return Number(value); return null; }
function formatMoney(value: string | number | null) { const amount = numeric(value); if (amount === null) return value === null || value === '' ? '—' : String(value); const formatted = new Intl.NumberFormat('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Math.abs(amount)); return amount < 0 ? `(${props.currency} ${formatted})` : `${props.currency} ${formatted}`; }
function display(value: string | number | null, key: string) {
    if (value === null || value === '') return '—';
    if (isMoneyColumn(key)) return formatMoney(value);
    if (typeof value === 'string' && /^\d{4}-\d{2}-\d{2}(T.*)?$/.test(value)) return new Date(value).toLocaleDateString('en-MY');
    return String(value);
}
function loadReport() { window.location.assign(`/finance/reports?${query.value}`); }
function totalFor(key: string) { return props.totals[key] ?? null; }
async function downloadExcel() {
    const { default: ExcelJS } = await import('exceljs');
    const workbook = new ExcelJS.Workbook();
    const worksheet = workbook.addWorksheet(props.title.slice(0, 31));
    worksheet.addRow([props.companyName]);
    worksheet.addRow([props.title]);
    worksheet.addRow([isPeriodReport.value ? `${filters.value.from} to ${filters.value.to}` : `As of ${filters.value.asOf}`]);
    worksheet.addRow([]);
    const header = worksheet.addRow(columns.value.map(label));
    header.font = { bold: true, color: { argb: 'FFFFFFFF' } };
    header.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF087E86' } };
    props.rows.forEach((row) => worksheet.addRow(columns.value.map((key) => {
        const value = row[key];
        if (isMoneyColumn(key)) return numeric(value) ?? String(value ?? '');
        return value ?? '';
    })));
    if (Object.keys(props.totals).length) {
        const totalRow = worksheet.addRow(columns.value.map((key, index) => index === 0 ? 'Total' : numeric(totalFor(key)) ?? ''));
        totalRow.font = { bold: true };
    }
    worksheet.columns.forEach((column) => { column.width = Math.min(42, Math.max(14, ...worksheet.getColumn(column.number).values.map((value) => String(value ?? '').length + 2))); });
    worksheet.views = [{ state: 'frozen', ySplit: 5 }];
    const buffer = await workbook.xlsx.writeBuffer();
    const blob = new Blob([buffer], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = `${props.title.toLowerCase().replace(/[^a-z0-9]+/g, '-')}.xlsx`;
    link.click();
    URL.revokeObjectURL(url);
}
</script>

<template>
    <AtlasLayout>
        <main class="mx-auto max-w-7xl space-y-5">
            <header>
                <Link href="/modules/finance" class="text-sm font-medium text-atlas-600">← Finance</Link>
                <h1 class="mt-2 text-3xl font-semibold text-slate-950">Financial reports</h1>
                <p class="mt-1 text-sm text-slate-600">Review posted transactions, account balances, and outstanding customer or supplier documents.</p>
            </header>

            <form class="space-y-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" @submit.prevent="loadReport">
                <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
                    <label class="text-sm font-medium text-slate-700">Report
                        <select v-model="selected" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5">
                            <option value="general-ledger-summary">General ledger summary</option>
                            <option value="general-ledger">General ledger listing</option>
                            <option value="trial-balance">Trial balance</option>
                            <option value="profit-loss">Profit &amp; Loss</option>
                            <option value="balance-sheet">Balance sheet</option>
                            <option value="cash-flow">Cash flow statement</option>
                            <option value="ar-aging">Customer aging summary</option>
                            <option value="ap-aging">Supplier aging summary</option>
                        </select>
                    </label>
                    <template v-if="isPeriodReport">
                        <label class="text-sm font-medium text-slate-700">From<input v-model="filters.from" type="date" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2.5"></label>
                        <label class="text-sm font-medium text-slate-700">To<input v-model="filters.to" type="date" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2.5"></label>
                    </template>
                    <label v-else class="text-sm font-medium text-slate-700">As of<input v-model="filters.asOf" type="date" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2.5"></label>
                    <template v-if="isLedgerReport">
                        <label class="text-sm font-medium text-slate-700">Account from<input v-model="filters.accountFrom" type="text" placeholder="First account code" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2.5"></label>
                        <label class="text-sm font-medium text-slate-700">Account to<input v-model="filters.accountTo" type="text" placeholder="Last account code" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2.5"></label>
                    </template>
                    <template v-if="isAgingReport">
                        <label class="text-sm font-medium text-slate-700">Group by
                            <select v-model.number="filters.groupDays" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5"><option :value="30">30 days</option><option :value="60">60 days</option><option :value="90">90 days</option></select>
                        </label>
                        <label class="text-sm font-medium text-slate-700">Age brackets
                            <select v-model.number="filters.timeBrackets" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5"><option v-for="count in [3, 4, 6, 8, 12]" :key="count" :value="count">{{ count }} brackets</option></select>
                        </label>
                    </template>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-4">
                    <div class="flex flex-wrap gap-x-6 gap-y-2 text-sm text-slate-600">
                        <label class="inline-flex items-center gap-2"><input v-model="filters.suppressZero" type="checkbox" class="rounded border-slate-300 text-atlas-600 focus:ring-atlas-500">Suppress zero balances</label>
                        <label v-if="selected === 'trial-balance'" class="inline-flex items-center gap-2"><input v-model="filters.includePrevious" type="checkbox" class="rounded border-slate-300 text-atlas-600 focus:ring-atlas-500">Include previous periods</label>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <button type="button" class="rounded-lg bg-atlas-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-700" @click="loadReport">Retrieve report</button>
                        <button type="button" class="rounded-lg border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50" @click="downloadExcel">Print to Excel</button>
                        <a :href="pdfHref" class="rounded-lg border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">Print to PDF</a>
                        <a :href="csvHref" class="rounded-lg border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">CSV</a>
                    </div>
                </div>
            </form>

            <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <div class="flex flex-wrap items-start justify-between gap-3 border-b border-slate-200 px-5 py-4">
                    <div><p class="text-xs font-semibold uppercase tracking-wide text-atlas-700">{{ companyName }}</p><h2 class="mt-1 text-xl font-semibold text-slate-900">{{ title }}</h2><p class="mt-1 text-sm text-slate-500">{{ isPeriodReport ? `${filters.from} to ${filters.to}` : `As of ${filters.asOf}` }} · {{ rows.length.toLocaleString() }} rows</p></div>
                    <span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-medium text-slate-600">{{ currency }}</span>
                </div>
                <div class="max-h-[62vh] overflow-auto">
                    <table class="min-w-full text-left text-sm">
                        <thead class="sticky top-0 z-10 bg-slate-50 text-xs uppercase tracking-wide text-slate-600"><tr><th v-for="column in columns" :key="column" class="whitespace-nowrap px-4 py-3 font-semibold">{{ label(column) }}</th></tr></thead>
                        <tbody>
                            <tr v-for="(row,index) in tableRows" :key="index" class="border-t border-slate-100 even:bg-slate-50/50">
                                <td v-for="(value,columnIndex) in row" :key="columnIndex" class="whitespace-nowrap px-4 py-3" :class="isMoneyColumn(columns[columnIndex]) ? 'text-right tabular-nums' : ''">{{ display(value, columns[columnIndex]) }}</td>
                            </tr>
                            <tr v-if="!rows.length"><td :colspan="Math.max(columns.length,1)" class="px-4 py-14 text-center text-slate-500">No records match the selected dates and filters.</td></tr>
                        </tbody>
                        <tfoot v-if="Object.keys(totals).length" class="sticky bottom-0 bg-slate-100 font-semibold text-slate-800"><tr><td v-for="(column,index) in columns" :key="column" class="whitespace-nowrap px-4 py-3" :class="isMoneyColumn(column) ? 'text-right tabular-nums' : ''">{{ index === 0 ? 'Total' : totals[column] ? display(totals[column], column) : '' }}</td></tr></tfoot>
                    </table>
                </div>
            </section>
            <p class="text-xs text-slate-500">Reports use posted ledger entries. Aging balances are reconstructed as of the selected date using posted receipts/payments and issued/applied credit or debit notes.</p>
        </main>
    </AtlasLayout>
</template>
