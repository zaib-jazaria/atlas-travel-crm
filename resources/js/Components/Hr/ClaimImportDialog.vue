<script setup lang="ts">
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import TravelFormDialog from '../Travel/TravelFormDialog.vue';
import { downloadXlsxTemplate, readXlsxRows } from '../../spreadsheet';

type CustomField = { name: string; type: string; required: boolean };
const props = defineProps<{ options: { employees: string[]; categories: string[]; mileageCategory: string | null; customFields: CustomField[] } }>();
const fields = computed(() => [
    { key: 'employee', label: 'Employee *' }, { key: 'claimDate', label: 'Claim date *' },
    { key: 'category', label: 'Category *' }, { key: 'amount', label: 'Amount (MYR) *' },
    { key: 'distanceKm', label: 'Distance (km)' }, { key: 'receiptRef', label: 'Receipt reference' },
    { key: 'description', label: 'Description *' },
    ...props.options.customFields.map((field) => ({ key: `customValues.${field.name}`, label: `${field.name}${field.required ? ' *' : ''}` })),
]);
const open = ref(false);
const file = ref<File | null>(null);
const errors = ref<string[]>([]);
const uploading = ref(false);

function close(): void { open.value = false; file.value = null; errors.value = []; }
function selectFile(event: Event): void { file.value = (event.target as HTMLInputElement).files?.[0] ?? null; errors.value = []; }
function downloadTemplate(): Promise<void> {
    const formats: Record<number, string> = { 2: 'dd/mm/yyyy' };
    props.options.customFields.forEach((field, index) => { if (field.type === 'date') formats[index + 8] = 'dd/mm/yyyy'; });
    return downloadXlsxTemplate(fields.value.map((field) => field.label), 'claim-bulk-upload-template.xlsx', formats,
        { 1: props.options.employees, 3: props.options.categories });
}
function formatError(field: string, message: string): string {
    const match = /^rows\.(\d+)(?:\.(.+))?$/.exec(field);
    if (!match) return `File: ${message}`;
    const label = fields.value.find((column) => column.key === match[2])?.label ?? match[2] ?? 'File';
    return `Row ${Number(match[1]) + 1} · ${label}: ${message.replace(/^Row \d+:\s*/, '')}`;
}
async function upload(): Promise<void> {
    errors.value = [];
    if (!file.value) { errors.value = ['File: Choose an XLSX file before continuing.']; return; }
    uploading.value = true;
    try {
        const rows = await readXlsxRows(file.value, 500, 'dmy');
        const headers = rows.shift()?.map((header) => header.replace(/^\ufeff/, '').trim()) ?? [];
        const mismatch = fields.value.findIndex((field, index) => headers[index] !== field.label);
        if (mismatch !== -1) throw new Error(`Column ${mismatch + 1} · ${fields.value[mismatch].label}: expected this header, found “${headers[mismatch] || 'blank'}”. Download a fresh template and try again.`);
        if (headers.length > fields.value.length) throw new Error(`Column ${fields.value.length + 1} · ${headers[fields.value.length]}: remove this extra column or download a fresh template.`);
        const dataRows = rows.filter((row) => row.some((value) => value.trim() !== ''));
        if (!dataRows.length) throw new Error('File: Add at least one claim to the file.');
        const requests = dataRows.map((row) => {
            const claim: Record<string, string | null | Record<string, string | null>> = { customValues: {} };
            fields.value.forEach((field, index) => {
                const value = row[index]?.trim() || null;
                if (field.key.startsWith('customValues.')) (claim.customValues as Record<string, string | null>)[field.key.slice(13)] = value;
                else claim[field.key] = value;
            });
            return claim;
        });
        router.post('/hr/claims/import', { rows: requests }, {
            preserveScroll: true, onSuccess: close,
            onError: (validationErrors) => { errors.value = Object.entries(validationErrors).map(([field, message]) => formatError(field, String(message))); },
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
    <TravelFormDialog v-if="open" title="Bulk upload claims" :busy="uploading" @close="close">
        <div class="mx-auto max-w-2xl space-y-6">
            <div class="rounded-2xl bg-atlas-50 p-5 ring-1 ring-atlas-100">
                <p class="text-xs font-semibold uppercase tracking-wider text-atlas-700">Step 1 · Prepare your file</p>
                <h3 class="mt-2 text-lg font-semibold text-slate-950">Download template</h3>
                <button type="button" class="mt-4 inline-flex cursor-pointer items-center gap-2 rounded-xl bg-white px-4 py-2.5 text-sm font-semibold text-atlas-700 ring-1 ring-atlas-200 transition hover:bg-atlas-100" @click="downloadTemplate">Download template</button>
            </div>
            <div>
                <p class="text-xs font-semibold uppercase tracking-wider text-atlas-700">Step 2 · Select your file</p>
                <h3 class="mt-2 text-lg font-semibold text-slate-950">Choose a completed template</h3>
                <label for="claim-upload-file" class="mt-4 flex cursor-pointer flex-col items-center justify-center rounded-2xl border-2 border-dashed border-slate-300 bg-slate-50 px-5 py-8 text-center transition hover:border-atlas-400 hover:bg-atlas-50">
                    <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" class="size-8 text-atlas-600"><path stroke-linecap="round" stroke-linejoin="round" d="M12 16V4m0 0L7.5 8.5M12 4l4.5 4.5M4 18v2h16v-2" /></svg>
                    <span class="mt-3 text-sm font-semibold text-slate-800">{{ file?.name ?? 'Click to choose an XLSX file' }}</span>
                    <input id="claim-upload-file" type="file" accept=".xlsx" class="sr-only" @change="selectFile">
                </label>
                <div v-if="errors.length" role="alert" class="mt-3 rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800">
                    <ul class="max-h-56 list-disc space-y-2 overflow-y-auto overscroll-contain pl-5 pr-2"><li v-for="(error, index) in errors" :key="index" class="leading-5">{{ error }}</li></ul>
                </div>
            </div>
            <div class="flex justify-end border-t border-slate-200 pt-5"><button type="button" :disabled="uploading" class="cursor-pointer rounded-xl bg-atlas-600 px-5 py-2.5 text-sm font-semibold text-white transition hover:bg-atlas-700 disabled:cursor-wait disabled:opacity-60" @click="upload">{{ uploading ? 'Uploading…' : 'Upload' }}</button></div>
        </div>
    </TravelFormDialog>
</template>
