<script setup lang="ts">
import FormPopup from '../../Components/FormPopup.vue';
import { computed, reactive, ref, watch } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';

type Account = { id: string; code: string; name: string; type: string; active: boolean };
type Branch = { id: string; code: string; name: string };
type JournalLine = { accountCode: string; accountName: string; description: string | null; debit: string; credit: string };
type Journal = { id: string; number: string; date: string; description: string; reference: string | null; status: string; totalDebit: string; totalCredit: string; lines: JournalLine[] };
type TrialLine = { id: string; code: string; name: string; type: string; debit: string; credit: string };
type PageLink = { url: string | null; label: string; active: boolean };
type JournalPage = { data: Journal[]; current_page: number; last_page: number; from: number | null; to: number | null; total: number; links: PageLink[] };
type Filters = { dateMode: 'all' | 'custom' | 'month' | 'year'; from: string | null; to: string | null; documentNumber: string; sortBy: 'date' | 'number' | 'amount'; descending: boolean };

const props = defineProps<{ accounts: Account[]; branches: Branch[]; numberSettings: Array<{ branchId: string | null; editableOnEntry: boolean }>; journals: JournalPage; trialBalance: TrialLine[]; filters: Filters }>();
const showEntryForm = ref(false);
const showImportForm = ref(false);
const selectedIds = ref<string[]>([]);
const expanded = ref('');
const reversing = ref('');
const filters = reactive({ ...props.filters });
watch(() => props.filters, (value) => { Object.assign(filters, value); });
const form = useForm({ date: new Date().toISOString().slice(0, 10), description: '', reference: '', branchId: '', documentNumber: '', lines: [{ accountId: '', debit: '0.00', credit: '0.00', description: '' }, { accountId: '', debit: '0.00', credit: '0.00', description: '' }] });
const importForm = useForm<{ file: File | null }>({ file: null });
const reversal = useForm({ date: new Date().toISOString().slice(0, 10), reason: '' });
const debit = computed(() => form.lines.reduce((sum, line) => sum + Math.round(Number(line.debit || 0) * 100), 0));
const credit = computed(() => form.lines.reduce((sum, line) => sum + Math.round(Number(line.credit || 0) * 100), 0));
const canEditNumber = computed(() => props.numberSettings.find((item) => item.branchId === form.branchId)?.editableOnEntry ?? props.numberSettings.find((item) => item.branchId === null)?.editableOnEntry ?? false);
const visibleSelectedCount = computed(() => props.journals.data.filter((journal) => selectedIds.value.includes(journal.id)).length);
const money = (value: unknown) => Number(value ?? 0).toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const displayDate = (value: string) => new Intl.DateTimeFormat('en-GB').format(new Date(`${value.slice(0, 10)}T12:00:00`));
const pageLabel = (label: string) => label.replace('&laquo;', '‹').replace('&raquo;', '›');

watch(() => props.journals.data, () => { selectedIds.value = []; }, { deep: false });

function addLine(): void {
    form.lines.push({ accountId: '', debit: '0.00', credit: '0.00', description: '' });
}

function removeLine(index: number): void {
    if (form.lines.length > 2) {
        form.lines.splice(index, 1);
    }
}

function postJournal(): void {
    form.post('/finance/journals', { preserveScroll: true, onSuccess: () => { form.reset('description', 'reference', 'documentNumber'); } });
}

function reverseJournal(id: string): void {
    reversal.post(`/finance/journals/${id}/reverse`, { preserveScroll: true, onSuccess: () => { reversing.value = ''; reversal.reset('reason'); } });
}

function retrieve(): void {
    selectedIds.value = [];
    router.get('/finance/journals', {
        dateMode: filters.dateMode,
        from: filters.dateMode === 'custom' ? (filters.from || undefined) : undefined,
        to: filters.dateMode === 'custom' ? (filters.to || undefined) : undefined,
        documentNumber: filters.documentNumber.trim() || undefined,
        sortBy: filters.sortBy,
        descending: filters.descending ? '1' : '0',
    }, { preserveScroll: true, preserveState: true, replace: true });
}

function goToPage(link: PageLink): void {
    if (link.url) {
        selectedIds.value = [];
        router.visit(link.url, { preserveScroll: true, preserveState: true });
    }
}

function toggleVisible(): void {
    const visibleIds = props.journals.data.map((journal) => journal.id);
    const everyVisibleSelected = visibleIds.length > 0 && visibleIds.every((id) => selectedIds.value.includes(id));
    selectedIds.value = everyVisibleSelected ? selectedIds.value.filter((id) => !visibleIds.includes(id)) : [...new Set([...selectedIds.value, ...visibleIds])];
}

function downloadTemplate(): void {
    const content = [
        'Entry Key,Date,Description,Reference,Account Code,Debit,Credit,Line Description',
        'JV-001,2026-10-01,Example journal,REF-001,1000,100.00,0.00,Example debit line',
        'JV-001,2026-10-01,Example journal,REF-001,4000,0.00,100.00,Example credit line',
    ].join('\r\n');
    const url = URL.createObjectURL(new Blob([content], { type: 'text/csv;charset=utf-8' }));
    const anchor = document.createElement('a');
    anchor.href = url;
    anchor.download = 'journal-entry-template.csv';
    anchor.click();
    URL.revokeObjectURL(url);
}

function chooseImportFile(event: Event): void {
    const target = event.target as HTMLInputElement;
    importForm.file = target.files?.[0] ?? null;
}

function importJournals(): void {
    importForm.post('/finance/journals/import', { forceFormData: true, preserveScroll: true, onSuccess: () => { showImportForm.value = false; importForm.reset(); } });
}

function printEntries(selectedOnly = false): void {
    const rows = selectedOnly ? props.journals.data.filter((journal) => selectedIds.value.includes(journal.id)) : props.journals.data;
    if (!rows.length) {
        return;
    }
    const printWindow = window.open('', '_blank', 'width=1100,height=800');
    if (!printWindow) {
        return;
    }
    const printDocument = printWindow.document;
    printDocument.title = selectedOnly ? 'Selected journal entries' : 'Journal entries';
    const style = printDocument.createElement('style');
    style.textContent = 'body{font:12px Arial,sans-serif;color:#17212b;padding:24px}h1{font-size:20px;margin:0 0 4px}p{color:#536273;margin:0 0 18px}table{border-collapse:collapse;width:100%}th,td{border:1px solid #cbd5e1;padding:7px;text-align:left}th{background:#eef3f4}td:last-child,th:last-child{text-align:right}@media print{body{padding:0}}';
    printDocument.head.append(style);
    const heading = printDocument.createElement('h1');
    heading.textContent = selectedOnly ? 'Selected journal entries' : 'Journal entries';
    const subtitle = printDocument.createElement('p');
    subtitle.textContent = `Printed ${new Intl.DateTimeFormat('en-MY').format(new Date())} · ${rows.length} record(s)`;
    const table = printDocument.createElement('table');
    const head = printDocument.createElement('thead');
    const header = printDocument.createElement('tr');
    ['Date', 'Journal No.', 'Description', 'Status', 'Amount (MYR)'].forEach((label) => {
        const cell = printDocument.createElement('th');
        cell.textContent = label;
        header.append(cell);
    });
    head.append(header);
    const body = printDocument.createElement('tbody');
    rows.forEach((journal) => {
        const row = printDocument.createElement('tr');
        [displayDate(journal.date), journal.number, journal.description, journal.status, money(journal.totalDebit)].forEach((value) => {
            const cell = printDocument.createElement('td');
            cell.textContent = value;
            row.append(cell);
        });
        body.append(row);
    });
    table.append(head, body);
    printDocument.body.append(heading, subtitle, table);
    printDocument.close();
    printWindow.focus();
    printWindow.print();
}
</script>

<template>
    <AtlasLayout>
        <main class="w-full space-y-5 text-slate-900">
            <header class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <Link href="/modules/finance" class="text-sm font-medium text-atlas-600">← Finance</Link>
                    <h1 class="mt-1 text-3xl font-semibold tracking-tight text-slate-950">List of Journal Entries</h1>
                    <p class="mt-1 text-sm text-slate-500">Review, print, import, and post company journal entries.</p>
                </div>
                <button type="button" class="rounded-lg bg-atlas-700 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-atlas-800" @click="showEntryForm = true">New Journal Entry</button>
            </header>

            <section class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-6">
                    <label class="text-xs font-medium text-slate-600">Doc. Date
                        <select v-model="filters.dateMode" class="mt-1 block h-10 w-full rounded-lg border-slate-300 bg-white text-sm">
                            <option value="all">All dates</option><option value="custom">Custom</option><option value="month">This month</option><option value="year">This year</option>
                        </select>
                    </label>
                    <label class="text-xs font-medium text-slate-600">From
                        <input v-model="filters.from" type="date" :disabled="filters.dateMode !== 'custom'" class="mt-1 block h-10 w-full rounded-lg border-slate-300 text-sm disabled:bg-slate-100">
                    </label>
                    <label class="text-xs font-medium text-slate-600">To
                        <input v-model="filters.to" type="date" :disabled="filters.dateMode !== 'custom'" class="mt-1 block h-10 w-full rounded-lg border-slate-300 text-sm disabled:bg-slate-100">
                    </label>
                    <label class="text-xs font-medium text-slate-600">Doc. No.
                        <input v-model="filters.documentNumber" type="search" placeholder="Search journal number" class="mt-1 block h-10 w-full rounded-lg border-slate-300 text-sm">
                    </label>
                    <button v-if="filters.documentNumber || props.filters.documentNumber" type="button" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="filters.documentNumber = ''; retrieve()">Clear</button>
                    <label class="text-xs font-medium text-slate-600">Sort by
                        <select v-model="filters.sortBy" class="mt-1 block h-10 w-full rounded-lg border-slate-300 bg-white text-sm"><option value="date">Date</option><option value="number">Journal number</option><option value="amount">Amount</option></select>
                    </label>
                    <div class="flex flex-col justify-end gap-2">
                        <label class="flex items-center gap-2 text-xs text-slate-600"><input v-model="filters.descending" type="checkbox" class="rounded border-slate-300 text-atlas-700 focus:ring-atlas-600">In descending order</label>
                        <button type="button" class="h-10 rounded-lg bg-atlas-700 px-4 text-sm font-semibold text-white hover:bg-atlas-800" @click="retrieve">Retrieve</button>
                    </div>
                </div>
            </section>

            <FormPopup v-if="showEntryForm" initially-open @close="showEntryForm = false" title="New Journal Entry" :busy="form.processing">
                <section class="max-h-[82vh] overflow-y-auto rounded-xl border border-slate-200 bg-white shadow-sm">
                    <div class="border-b border-slate-200 px-5 py-4"><h2 class="font-semibold text-slate-900">Post journal entry</h2><p class="mt-1 text-sm text-slate-500">Entries must be in an open fiscal year and balance to the sen.</p></div>
                    <form class="space-y-3 p-5" @submit.prevent="postJournal">
                        <label v-if="canEditNumber" class="block text-sm font-medium">Document number override<input v-model="form.documentNumber" maxlength="80" pattern="[A-Za-z0-9][A-Za-z0-9._/-]{0,79}" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"><span class="mt-1 block text-xs text-slate-500">Leave blank to use the next automatic number.</span></label>
                        <div class="grid gap-3 sm:grid-cols-3">
                            <label class="text-sm font-medium">Date<input v-model="form.date" type="date" required class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                            <label class="text-sm font-medium">Reference<input v-model="form.reference" maxlength="120" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                            <label class="text-sm font-medium">Branch sequence<select v-model="form.branchId" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Company default</option><option v-for="branch in props.branches" :key="branch.id" :value="branch.id">{{ branch.code }} · {{ branch.name }}</option></select></label>
                        </div>
                        <label class="block text-sm font-medium">Description<input v-model="form.description" required maxlength="500" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                        <div v-for="(line, index) in form.lines" :key="index" class="grid gap-2 rounded-lg border border-slate-200 p-3 sm:grid-cols-12">
                            <label class="text-xs font-medium sm:col-span-5">Account<select v-model="line.accountId" required class="mt-1 block w-full rounded border border-slate-300 px-2 py-2"><option value="">Select account</option><option v-for="account in props.accounts.filter((item) => item.active)" :key="account.id" :value="account.id">{{ account.code }} · {{ account.name }}</option></select></label>
                            <label class="text-xs font-medium sm:col-span-2">Debit<input v-model="line.debit" type="number" min="0" step="0.01" required class="mt-1 block w-full rounded border border-slate-300 px-2 py-2"></label>
                            <label class="text-xs font-medium sm:col-span-2">Credit<input v-model="line.credit" type="number" min="0" step="0.01" required class="mt-1 block w-full rounded border border-slate-300 px-2 py-2"></label>
                            <label class="text-xs font-medium sm:col-span-2">Line note<input v-model="line.description" maxlength="300" class="mt-1 block w-full rounded border border-slate-300 px-2 py-2"></label>
                            <button type="button" class="self-end justify-self-center pb-2 text-rose-700 disabled:opacity-40 sm:col-span-1" :disabled="form.lines.length <= 2" aria-label="Remove line" title="Remove line" @click="removeLine(index)">Remove</button>
                        </div>
                        <button type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-sm" @click="addLine">Add line</button>
                        <div class="flex justify-between border-t pt-3 text-sm font-semibold"><span>Debits RM {{ (debit / 100).toFixed(2) }}</span><span>Credits RM {{ (credit / 100).toFixed(2) }}</span></div>
                        <p v-if="debit !== credit" class="text-sm text-amber-700">Journal is not balanced.</p>
                        <p v-for="(error, key) in form.errors" :key="key" class="text-sm text-rose-700">{{ error }}</p>
                        <div class="flex justify-end"><button :disabled="form.processing || debit !== credit" class="rounded-lg bg-atlas-700 px-4 py-2.5 text-sm font-semibold text-white disabled:opacity-50">{{ form.processing ? 'Posting…' : 'Post balanced journal' }}</button></div>
                    </form>
                </section>
            </FormPopup>

            <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
                <div class="overflow-x-auto">
                    <table class="min-w-[900px] w-full text-left text-sm">
                        <thead class="bg-slate-100 text-xs font-semibold text-slate-700"><tr><th class="w-10 px-3 py-3"><input type="checkbox" aria-label="Select visible journal entries" :checked="props.journals.data.length > 0 && props.journals.data.every((journal) => selectedIds.includes(journal.id))" @change="toggleVisible"></th><th class="px-3 py-3">Date</th><th class="px-3 py-3">Journal No.</th><th class="px-3 py-3">Description</th><th class="px-3 py-3">Status</th><th class="px-3 py-3 text-right">Amount (MYR)</th><th class="px-3 py-3 text-right">Action</th></tr></thead>
                        <tbody>
                            <template v-for="journal in props.journals.data" :key="journal.id">
                                <tr class="border-t border-slate-100 hover:bg-slate-50">
                                    <td class="px-3 py-2.5"><input v-model="selectedIds" type="checkbox" :value="journal.id" :aria-label="`Select ${journal.number}`"></td>
                                    <td class="whitespace-nowrap px-3 py-2.5">{{ displayDate(journal.date) }}</td>
                                    <td class="px-3 py-2.5"><button type="button" class="font-medium text-atlas-700 underline-offset-2 hover:underline" @click="expanded = expanded === journal.id ? '' : journal.id">{{ journal.number }}</button></td>
                                    <td class="px-3 py-2.5">{{ journal.description }}<span v-if="journal.reference" class="ml-2 text-xs text-slate-500">Ref: {{ journal.reference }}</span></td>
                                    <td class="px-3 py-2.5"><span class="rounded-full px-2 py-1 text-xs font-medium" :class="journal.status === 'POSTED' ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700'">{{ journal.status }}</span></td>
                                    <td class="px-3 py-2.5 text-right font-medium tabular-nums">{{ money(journal.totalDebit) }}</td>
                                    <td class="px-3 py-2.5 text-right"><button v-if="journal.status === 'POSTED'" type="button" class="font-medium text-rose-700 hover:underline" @click="reversing = reversing === journal.id ? '' : journal.id">Reverse</button><span v-else class="text-slate-400">—</span></td>
                                </tr>
                                <tr v-if="expanded === journal.id" class="border-t border-slate-100 bg-slate-50"><td colspan="7" class="p-0"><div class="overflow-x-auto p-3"><table class="w-full min-w-[600px] text-left text-xs"><thead class="text-slate-500"><tr><th class="px-2 py-2">Account</th><th class="px-2 py-2">Line description</th><th class="px-2 py-2 text-right">Debit</th><th class="px-2 py-2 text-right">Credit</th></tr></thead><tbody><tr v-for="(line, index) in journal.lines" :key="index" class="border-t border-slate-200"><td class="px-2 py-2">{{ line.accountCode }} · {{ line.accountName }}</td><td class="px-2 py-2">{{ line.description || '—' }}</td><td class="px-2 py-2 text-right">{{ money(line.debit) }}</td><td class="px-2 py-2 text-right">{{ money(line.credit) }}</td></tr></tbody></table></div></td></tr>
                                <tr v-if="reversing === journal.id" class="border-t border-slate-100"><td colspan="7" class="p-0"><FormPopup initially-open @close="reversing = ''" title="Reverse journal" :busy="reversal.processing"><form class="grid gap-3 bg-rose-50 p-4 sm:grid-cols-3" @submit.prevent="reverseJournal(journal.id)"><label class="text-sm">Reversal date<input v-model="reversal.date" type="date" required class="mt-1 block w-full rounded border px-2 py-2"></label><label class="text-sm sm:col-span-2">Reason<input v-model="reversal.reason" required maxlength="500" class="mt-1 block w-full rounded border px-2 py-2"></label><p v-for="(error, key) in reversal.errors" :key="key" class="text-sm text-rose-700">{{ error }}</p><button :disabled="reversal.processing" class="rounded-lg bg-rose-700 px-3 py-2 text-sm font-semibold text-white">Post reversal entry</button></form></FormPopup></td></tr>
                            </template>
                            <tr v-if="!props.journals.data.length"><td colspan="7" class="px-4 py-12 text-center text-sm text-slate-500">No journal entries match these filters.</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 bg-slate-50 px-4 py-3 text-xs text-slate-600">
                    <span>Displaying {{ props.journals.from ?? 0 }}–{{ props.journals.to ?? 0 }} of {{ props.journals.total }}</span>
                    <div class="flex items-center gap-1"><button v-for="(link, index) in props.journals.links" :key="index" type="button" :disabled="!link.url" class="min-w-8 rounded border px-2.5 py-1.5 disabled:cursor-not-allowed disabled:opacity-40" :class="link.active ? 'border-atlas-700 bg-atlas-700 text-white' : 'border-slate-300 bg-white hover:bg-slate-100'" @click="goToPage(link)">{{ pageLabel(link.label) }}</button></div>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 bg-slate-100 p-3 print:hidden">
                    <div class="flex flex-wrap gap-2"><button type="button" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="printEntries()">Print listing</button><button type="button" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="showImportForm = true">Import Journal Entry</button><button type="button" class="px-2 py-2 text-sm font-medium text-atlas-700 underline" @click="downloadTemplate">(Template)</button></div>
                    <div class="flex flex-wrap gap-2"><button type="button" :disabled="visibleSelectedCount === 0" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 disabled:opacity-40" @click="printEntries(true)">Print selected record(s) · {{ visibleSelectedCount }}</button><button type="button" class="rounded-lg bg-atlas-700 px-4 py-2 text-sm font-semibold text-white hover:bg-atlas-800" @click="showEntryForm = true">New Journal Entry</button></div>
                </div>
            </section>

            <FormPopup v-if="showImportForm" initially-open @close="showImportForm = false" title="Import Journal Entries" :busy="importForm.processing">
                <form class="space-y-4 rounded-xl border border-slate-200 bg-white p-5" @submit.prevent="importJournals">
                    <div><h2 class="font-semibold text-slate-900">Import journal entries</h2><p class="mt-1 text-sm text-slate-500">Use one row per account line. Repeat the same Entry Key, date, description, and reference for each line in a journal. Every entry must balance and use active account codes.</p></div>
                    <button type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium text-atlas-700 hover:bg-slate-50" @click="downloadTemplate">Download template</button>
                    <label class="block text-sm font-medium">CSV file<input type="file" accept=".csv,text/csv" required class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2" @change="chooseImportFile"></label>
                    <p v-for="(error, key) in importForm.errors" :key="key" class="text-sm text-rose-700">{{ error }}</p>
                    <div class="flex justify-end"><button :disabled="importForm.processing || !importForm.file" class="rounded-lg bg-atlas-700 px-4 py-2.5 text-sm font-semibold text-white disabled:opacity-50">{{ importForm.processing ? 'Importing…' : 'Import entries' }}</button></div>
                </form>
            </FormPopup>

            <details class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
                <summary class="cursor-pointer px-5 py-4 font-semibold text-slate-900">Trial balance <span class="ml-2 text-sm font-normal text-slate-500">Posted journals only</span></summary>
                <div class="overflow-x-auto border-t border-slate-200"><table class="min-w-full text-left text-sm"><thead class="bg-slate-50 text-xs font-semibold text-slate-600"><tr><th class="px-4 py-3">Code</th><th class="px-4 py-3">Account</th><th class="px-4 py-3">Type</th><th class="px-4 py-3 text-right">Debit</th><th class="px-4 py-3 text-right">Credit</th></tr></thead><tbody><tr v-for="row in props.trialBalance" :key="row.id" class="border-t border-slate-100"><td class="px-4 py-3 font-mono">{{ row.code }}</td><td class="px-4 py-3">{{ row.name }}</td><td class="px-4 py-3">{{ row.type }}</td><td class="px-4 py-3 text-right">{{ money(row.debit) }}</td><td class="px-4 py-3 text-right">{{ money(row.credit) }}</td></tr><tr v-if="!props.trialBalance.length"><td colspan="5" class="px-4 py-8 text-center text-slate-500">No account balances to display yet.</td></tr></tbody></table></div>
            </details>
        </main>
    </AtlasLayout>
</template>
