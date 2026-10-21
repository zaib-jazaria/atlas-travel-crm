<script setup lang="ts">
import { ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { readXlsxRows } from '@/spreadsheet';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';

type Tab = { key: string; label: string };
type PayrollRun = { id: string; year: number; month: number; status: string };
type PayrollRow = Record<string, string> & { employeeNo: string };

const props = defineProps<{
    section: 'payroll';
    tab: string;
    title: string;
    tabLabel: string;
    tabs: Tab[];
    runs: PayrollRun[];
    selectedRunId: string | null;
    canManage: boolean;
}>();

const lineFields = ['grossWages', 'epfEmployee', 'epfEmployer', 'socsoEmployee', 'socsoEmployer', 'eisEmployee', 'eisEmployer', 'pcb', 'cp38', 'skbbkEmployee'] as const;
const batchRows = ref<PayrollRow[]>([]);
const batchError = ref('');
const batchForm = useForm<{ rows: PayrollRow[] }>({ rows: [] });
const selectedRunId = ref(props.selectedRunId ?? '');

function parseCsvLine(source: string): string[] {
    const values: string[] = [];
    let value = '';
    let quoted = false;
    for (let index = 0; index < source.length; index++) {
        const char = source[index];
        if (char === '"' && source[index + 1] === '"' && quoted) { value += '"'; index++; }
        else if (char === '"') quoted = !quoted;
        else if (char === ',' && !quoted) { values.push(value.trim()); value = ''; }
        else value += char;
    }
    values.push(value.trim());
    return values;
}

async function readRecords(file: File): Promise<{ headers: string[]; records: string[][] }> {
    const rows = file.name.toLowerCase().endsWith('.xlsx')
        ? await readXlsxRows(file, 1000)
        : (await file.text()).split(/\r?\n/).filter((row) => row.trim() !== '').map(parseCsvLine);
    const headers = (rows.shift() ?? []).map((header) => header.replace(/^\uFEFF/, '').trim());
    return { headers, records: rows };
}

async function previewFile(event: Event) {
    batchRows.value = [];
    batchError.value = '';
    const file = (event.target as HTMLInputElement).files?.[0];
    if (!file) return;
    try {
        const { headers, records } = await readRecords(file);
        const required = ['employeeNo', ...lineFields];
        if (required.some((name) => !headers.includes(name))) throw new Error(`Required columns: ${required.join(', ')}`);
        batchRows.value = records
            .map((cells) => Object.fromEntries(headers.map((header, index) => [header, cells[index] ?? ''])) as PayrollRow)
            .filter((row) => String(row.employeeNo ?? '').trim() !== '');
        if (!batchRows.value.length) throw new Error('No employee rows found in the file.');
    } catch (error) {
        batchError.value = error instanceof Error ? error.message : 'Could not read this file.';
    }
}

function downloadTemplate() {
    const content = `${['employeeNo', ...lineFields].join(',')}\r\n`;
    const url = URL.createObjectURL(new Blob([content], { type: 'text/csv' }));
    const anchor = document.createElement('a');
    anchor.href = url;
    anchor.download = 'atlas-payroll-template.csv';
    anchor.click();
    URL.revokeObjectURL(url);
}

function saveBatch() {
    if (!selectedRunId.value || !batchRows.value.length) return;
    batchForm.rows = batchRows.value;
    batchForm.post(`/hr/payroll/periods/${selectedRunId.value}/import`, {
        preserveScroll: true,
        onSuccess: () => { batchRows.value = []; batchForm.reset(); },
    });
}
</script>

<template>
    <AtlasLayout>
        <Head :title="`${title} · ${tabLabel}`" />
        <div class="mx-auto max-w-6xl space-y-6">
            <header>
                <p class="text-sm font-medium text-slate-500">HR Settings</p>
                <h1 class="mt-1 text-2xl font-semibold tracking-tight text-slate-900">{{ title }}</h1>
                <p class="mt-1 text-sm text-slate-500">Configure payroll imports for {{ $page.props.atlas.company?.name }}.</p>
            </header>

            <nav class="flex flex-wrap gap-1 border-b border-slate-200" aria-label="Payroll settings sections">
                <Link v-for="item in tabs" :key="item.key" :href="`/hr/settings/${section}/${item.key}`" class="border-b-2 px-4 py-3 text-sm transition" :class="item.key === tab ? 'border-atlas-500 font-semibold text-atlas-700' : 'border-transparent text-slate-600 hover:border-slate-300 hover:text-slate-900'">{{ item.label }}</Link>
            </nav>

            <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
                <div class="flex flex-wrap items-start justify-between gap-4 border-b border-slate-200 px-6 py-5">
                    <div>
                        <h2 class="text-lg font-semibold text-slate-900">Batch import payroll figures</h2>
                        <p class="mt-1 text-sm text-slate-500">Upload and preview rows before saving. Amounts must be reviewed calculations.</p>
                    </div>
                    <button type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium text-slate-700 transition hover:bg-slate-50" @click="downloadTemplate">Download CSV template</button>
                </div>

                <div class="space-y-5 p-6">
                    <label class="block max-w-md text-sm font-medium text-slate-700">Draft payroll period
                        <select v-model="selectedRunId" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 text-sm focus:border-atlas-500 focus:outline-none focus:ring-2 focus:ring-atlas-200">
                            <option value="" disabled>Select a draft period</option>
                            <option v-for="run in runs" :key="run.id" :value="run.id">{{ run.year }}-{{ String(run.month).padStart(2, '0') }}</option>
                        </select>
                    </label>

                    <div v-if="runs.length" class="rounded-lg border border-slate-200 p-4">
                        <label class="block text-sm font-medium text-slate-700">Choose payroll figures file
                            <input class="mt-2 block w-full text-sm file:mr-4 file:rounded-lg file:border-0 file:bg-atlas-50 file:px-4 file:py-2 file:font-medium file:text-atlas-700 hover:file:bg-atlas-100" type="file" accept=".xlsx,.csv" @change="previewFile">
                        </label>
                    </div>
                    <p v-else class="rounded-lg bg-slate-50 p-4 text-sm text-slate-600">There are no draft payroll periods available. Create a payroll period before importing figures.</p>

                    <p v-if="batchError" class="rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700" role="alert">{{ batchError }}</p>
                    <div v-if="Object.keys(batchForm.errors).length" class="rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700" role="alert"><p v-for="(message, key) in batchForm.errors" :key="key">{{ message }}</p></div>

                    <div v-if="batchRows.length" class="space-y-3">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <p class="text-sm font-medium text-slate-800">Preview: {{ batchRows.length }} employees</p>
                            <button type="button" :disabled="batchForm.processing || !selectedRunId" class="rounded-lg bg-atlas-600 px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-atlas-700 disabled:cursor-not-allowed disabled:opacity-60" @click="saveBatch">{{ batchForm.processing ? 'Saving…' : 'Save imported figures' }}</button>
                        </div>
                        <div class="max-h-96 overflow-auto rounded-lg border border-slate-200">
                            <table class="min-w-full text-left text-xs">
                                <thead class="sticky top-0 bg-slate-50 text-slate-600"><tr><th v-for="field in ['employeeNo', ...lineFields]" :key="field" class="whitespace-nowrap px-3 py-2 font-semibold">{{ field }}</th></tr></thead>
                                <tbody class="divide-y divide-slate-100"><tr v-for="(row, index) in batchRows" :key="index"><td v-for="field in ['employeeNo', ...lineFields]" :key="field" class="whitespace-nowrap px-3 py-2 text-slate-700">{{ row[field] }}</td></tr></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </section>
        </div>
    </AtlasLayout>
</template>
