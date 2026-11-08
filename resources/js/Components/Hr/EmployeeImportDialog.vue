<script setup lang="ts">
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import TravelFormDialog from '../Travel/TravelFormDialog.vue';
import { downloadXlsxTemplate, readXlsxRows } from '../../spreadsheet';

const props = defineProps<{ options: { branches: string[]; managers: string[]; logins: string[] } }>();

const fields = [
    { key: 'employeeNo', label: 'Employee ID *' },
    { key: 'fullName', label: 'Full name *' },
    { key: 'employmentStatus', label: 'Employment status *' },
    { key: 'branchCode', label: 'Branch' },
    { key: 'startDate', label: 'Start date' },
    { key: 'endDate', label: 'End date' },
    { key: 'department', label: 'Department' },
    { key: 'jobTitle', label: 'Job title' },
    { key: 'managerName', label: 'Manager' },
    { key: 'userName', label: 'MyAtlas login for clock in/out' },
    { key: 'basicSalary', label: 'Basic monthly salary' },
    { key: 'fixedAllowance', label: 'Fixed monthly allowance' },
    { key: 'identityNumber', label: 'Identity number' },
    { key: 'taxNumber', label: 'Tax number (TIN)' },
    { key: 'epfNumber', label: 'EPF number' },
    { key: 'socsoNumber', label: 'SOCSO number' },
    { key: 'eisNumber', label: 'EIS number' },
    { key: 'citizenship', label: 'Citizenship (2-letter code) *' },
    { key: 'countryCode', label: 'Passport country code' },
    { key: 'passportNumber', label: 'Passport number' },
    { key: 'oldIdentityNumber', label: 'Old identity number' },
    { key: 'dateOfBirth', label: 'Date of birth' },
    { key: 'email', label: 'Email *' },
] as const;

const open = ref(false);
const file = ref<File | null>(null);
const errors = ref<string[]>([]);
const uploading = ref(false);

function downloadTemplate(): Promise<void> {
    return downloadXlsxTemplate(fields.map((field) => field.label), 'employee-bulk-upload-template.xlsx', { 1: '@', 5: 'dd/mm/yyyy', 6: 'dd/mm/yyyy', 22: 'dd/mm/yyyy' }, {
        3: ['Active', 'Inactive'],
        4: ['Head office / no branch', ...props.options.branches],
        9: ['No manager selected', ...props.options.managers],
        10: ['No login linked', ...props.options.logins],
    });
}

function close(): void {
    open.value = false;
    file.value = null;
    errors.value = [];
}

function selectFile(event: Event): void {
    file.value = (event.target as HTMLInputElement).files?.[0] ?? null;
    errors.value = [];
}

function formatError(field: string, message: string): string {
    const match = /^rows\.(\d+)(?:\.([^.]+))?$/.exec(field);
    if (!match) return `File: ${message}`;
    const label = fields.find((column) => column.key === match[2])?.label ?? match[2] ?? 'File';
    return `Row ${Number(match[1]) + 1} · ${label}: ${message.replace(/^Row \d+:\s*/, '')}`;
}

async function upload(): Promise<void> {
    errors.value = [];
    if (!file.value) {
        errors.value = ['File: Choose an XLSX file before continuing.'];
        return;
    }

    uploading.value = true;
    try {
        const rows = await readXlsxRows(file.value, 500, 'dmy');
        const headers = rows.shift()?.map((header) => header.replace(/^\ufeff/, '').trim()) ?? [];
        const mismatch = fields.findIndex((field, index) => headers[index] !== field.label);
        if (mismatch !== -1) {
            throw new Error(`Column ${mismatch + 1} · ${fields[mismatch].label}: expected this header, found “${headers[mismatch] || 'blank'}”. Download a fresh template and try again.`);
        }
        if (headers.length > fields.length) {
            throw new Error(`Column ${fields.length + 1} · ${headers[fields.length]}: remove this extra column or download a fresh template.`);
        }
        const dataRows = rows.filter((row) => row.some((value) => value.trim() !== ''));
        if (!dataRows.length) throw new Error('File: Add at least one employee to the file.');
        const employees = dataRows.map((row) => Object.fromEntries(fields.map((field, index) => [field.key, row[index]?.trim() || null])));
        router.post('/hr/employees/import', { rows: employees }, {
            preserveScroll: true,
            onSuccess: close,
            onError: (validationErrors) => {
                errors.value = Object.entries(validationErrors).map(([field, message]) => formatError(field, String(message)));
            },
            onFinish: () => { uploading.value = false; },
        });
    } catch (error) {
        const message = error instanceof Error ? error.message : 'Could not read this file.';
        errors.value = [message.startsWith('Column ') || message.startsWith('File:') ? message : `File: ${message}`];
        uploading.value = false;
    }
}
</script>

<template>
    <button type="button" class="inline-flex cursor-pointer items-center gap-2 rounded-xl border border-atlas-200 bg-white px-4 py-2.5 text-sm font-semibold text-atlas-700 shadow-sm transition hover:border-atlas-400 hover:bg-atlas-50" @click="open = true">
        <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="size-4"><path stroke-linecap="round" stroke-linejoin="round" d="M12 16V4m0 0L7.5 8.5M12 4l4.5 4.5M4 16.5v2A1.5 1.5 0 0 0 5.5 20h13a1.5 1.5 0 0 0 1.5-1.5v-2" /></svg>
        Bulk Upload
    </button>
    <TravelFormDialog v-if="open" title="Bulk upload employees" :busy="uploading" @close="close">
        <div class="mx-auto max-w-2xl space-y-6">
            <div class="rounded-2xl bg-atlas-50 p-5 ring-1 ring-atlas-100">
                <p class="text-xs font-semibold uppercase tracking-wider text-atlas-700">Step 1 · Prepare your file</p>
                <h3 class="mt-2 text-lg font-semibold text-slate-950">Download template</h3>
                <button type="button" class="mt-4 inline-flex cursor-pointer items-center gap-2 rounded-xl bg-white px-4 py-2.5 text-sm font-semibold text-atlas-700 ring-1 ring-atlas-200 transition hover:bg-atlas-100" @click="downloadTemplate">Download template</button>
            </div>
            <div>
                <p class="text-xs font-semibold uppercase tracking-wider text-atlas-700">Step 2 · Select your file</p>
                <h3 class="mt-2 text-lg font-semibold text-slate-950">Choose a completed template</h3>
                <label for="employee-upload-file" class="mt-4 flex cursor-pointer flex-col items-center justify-center rounded-2xl border-2 border-dashed border-slate-300 bg-slate-50 px-5 py-8 text-center transition hover:border-atlas-400 hover:bg-atlas-50">
                    <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" class="size-8 text-atlas-600"><path stroke-linecap="round" stroke-linejoin="round" d="M12 16V4m0 0L7.5 8.5M12 4l4.5 4.5M4 18v2h16v-2" /></svg>
                    <span class="mt-3 text-sm font-semibold text-slate-800">{{ file?.name ?? 'Click to choose an XLSX file' }}</span>
                    <input id="employee-upload-file" type="file" accept=".xlsx" class="sr-only" @change="selectFile">
                </label>
                <div v-if="errors.length" role="alert" class="mt-3 rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800">
                    <ul class="max-h-56 list-disc space-y-2 overflow-y-auto overscroll-contain pl-5 pr-2"><li v-for="(error, index) in errors" :key="index" class="leading-5">{{ error }}</li></ul>
                </div>
            </div>
            <div class="flex justify-end border-t border-slate-200 pt-5"><button type="button" :disabled="uploading" class="cursor-pointer rounded-xl bg-atlas-600 px-5 py-2.5 text-sm font-semibold text-white transition hover:bg-atlas-700 disabled:cursor-wait disabled:opacity-60" @click="upload">{{ uploading ? 'Uploading…' : 'Upload' }}</button></div>
        </div>
    </TravelFormDialog>
</template>
