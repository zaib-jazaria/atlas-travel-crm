<script setup lang="ts">
import { ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AtlasLayout from '@/Layouts/AtlasLayout.vue';
import { downloadXlsxTemplate, readXlsxRows } from '@/spreadsheet';
const props = defineProps<{ columns: string[]; branches: Array<{ code: string; name: string; isHeadOffice: boolean }> }>();
const rows = ref<Record<string, string>[]>([]);
const error = ref('');
const processing = ref(false);
const page = usePage();
const errors = () => (page.props.errors ?? {}) as Record<string, string>;
function parseCsv(text: string): string[][] {
  const result: string[][] = []; let row: string[] = []; let cell = ''; let quoted = false;
  for (let i = 0; i < text.length; i++) {
    const ch = text[i];
    if (quoted && ch === '"' && text[i + 1] === '"') { cell += '"'; i++; }
    else if (ch === '"') quoted = !quoted;
    else if (ch === ',' && !quoted) { row.push(cell); cell = ''; }
    else if ((ch === '\n' || ch === '\r') && !quoted) { if (ch === '\r' && text[i + 1] === '\n') i++; row.push(cell); result.push(row); row = []; cell = ''; }
    else cell += ch;
  }
  if (cell || row.length) { row.push(cell); result.push(row); }
  return result.filter((line) => line.some((v) => v.trim() !== ''));
}
async function downloadTemplate() {
  await downloadXlsxTemplate(props.columns, 'atlas-employee-import-template.xlsx');
}
async function selectFile(event: Event) {
  error.value = ''; rows.value = [];
  const file = (event.target as HTMLInputElement).files?.[0]; if (!file) return;
  try {
    const parsed = file.name.toLowerCase().endsWith('.xlsx') ? await readXlsxRows(file, 500) : parseCsv(await file.text());
    const headers = parsed.shift()?.map((h) => h.trim().replace(/^\ufeff/, '')) ?? [];
    if (headers.join('|') !== props.columns.join('|')) throw new Error('The CSV header row does not match the Atlas template. Download a fresh template.');
    rows.value = parsed.map((values) => Object.fromEntries(props.columns.map((column, index) => [column, (values[index] ?? '').trim()])));
    if (rows.value.length > 500) throw new Error('Import up to 500 employees per batch.');
    if (!rows.value.length) throw new Error('The selected file has no employee rows.');
  } catch (e) { error.value = e instanceof Error ? e.message : 'Could not read this CSV file.'; rows.value = []; }
}
function save() {
  processing.value = true;
  router.post('/hr/employees/import', { rows: rows.value }, { preserveScroll: true, onFinish: () => { processing.value = false; }, onSuccess: () => { rows.value = []; } });
}
</script>

<template>
  <Head title="Import employees" />
  <AtlasLayout><main class="space-y-5 text-slate-900"><header><h1 class="font-serif text-3xl font-medium tracking-tight text-slate-950">Employees</h1><p class="mt-1 text-sm text-slate-500">Manage your travel work in Atlas.</p></header>
    <section class="overflow-hidden rounded-xl border border-slate-200 bg-white">
      <nav class="flex border-b border-slate-200 px-4" aria-label="Employee pages"><Link href="/modules/hr/employees" class="border-b-2 border-transparent px-4 py-3 text-sm text-slate-500 transition hover:border-slate-300 hover:text-slate-800">Employee register</Link><Link href="/hr/employees/import" class="border-b-2 border-atlas-500 px-4 py-3 text-sm font-semibold text-atlas-600">Import data</Link></nav>
      <div class="p-4 sm:p-5"><section class="overflow-hidden rounded-lg border border-slate-200"><div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-5 py-4"><div><h2 class="text-sm font-semibold">Import employee data</h2><p class="mt-1 text-xs text-slate-500">Download the XLSX template, review the rows and save them to this company.</p></div><button class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium transition hover:border-atlas-500 hover:text-atlas-700" @click="downloadTemplate">Download XLSX template</button></div><div class="p-5"><p class="text-sm text-slate-500">Dates must use YYYY-MM-DD. Citizenship and country codes use two-letter codes. Branch code can be blank to assign the employee to HQ.</p><input class="mt-4 block text-sm" type="file" accept=".xlsx,.csv" @change="selectFile"/><p v-if="error" class="mt-3 text-sm text-rose-700">{{ error }}</p><p v-for="(message, key) in errors()" :key="key" class="mt-2 text-sm text-rose-700">{{ message }}</p><div v-if="rows.length" class="mt-4"><p class="mb-2 text-sm font-medium">Preview · {{ rows.length }} employee(s)</p><div class="max-h-96 overflow-auto rounded-lg border border-slate-200"><table class="min-w-full text-left text-xs"><thead class="sticky top-0 bg-slate-50"><tr><th v-for="column in columns" :key="column" class="whitespace-nowrap px-3 py-2">{{ column }}</th></tr></thead><tbody><tr v-for="(row, index) in rows" :key="index" class="border-t"><td v-for="column in columns" :key="column" class="whitespace-nowrap px-3 py-2">{{ row[column] || '—' }}</td></tr></tbody></table></div><div class="mt-4 flex justify-end"><button :disabled="processing" class="rounded-lg bg-atlas-700 px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-atlas-950 disabled:opacity-50" @click="save">Validate and save {{ rows.length }} employee(s)</button></div></div></div></section></div>
    </section>
  </main></AtlasLayout>
</template>
