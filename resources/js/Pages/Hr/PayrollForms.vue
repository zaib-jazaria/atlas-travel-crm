<script setup lang="ts">
import ActionIcon from '../../Components/ActionIcon.vue';
import { computed, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';

type FormType = { key: string; label: string };
type Employee = {
    id: string; employeeNo: string; fullName: string; taxNumber: string | null; identityNumber: string | null;
    employmentStatus: string; startDate: string | null; endDate: string | null; grossWages: number;
    employeeEpf: number; employeeSocso: number; employeeEis: number; pcb: number; cp38: number; paidMonths: number;
    annualParticularsReviewed: boolean;
};
type EaData = { employee: Employee; formEA: { employer: Record<string, string | null>; remuneration: Record<string, string>; deductions: Record<string, string> } };

const props = defineProps<{
    section: 'forms'; tab: string; title: string; tabLabel: string; tabs: FormType[];
    formTypes: FormType[]; form: string; year: number; currentYear: number; runs: Array<{ id: string; month: number; status: string }>;
    employees: Employee[]; employer: Record<string, string | null> | null;
    filings: Record<string, { status: string; filedAt: string | null; receiptReference: string | null }>;
    canManage: boolean;
}>();

const today = new Date();
const issueDate = ref(`${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`);
const language = ref('English');
const eaPreview = ref<EaData | null>(null);
const previewError = ref('');
const previewLoading = ref(false);
const approvedMonths = computed(() => new Set(props.runs.filter((run) => run.status === 'APPROVED').map((run) => run.month)).size);
const allMonthsApproved = computed(() => approvedMonths.value === 12);
const activeFormLabel = computed(() => props.formTypes.find((item) => item.key === props.form)?.label ?? 'Forms');
const employeeRows = computed(() => {
    if (props.form === 'cp22') return props.employees.filter((employee) => employee.startDate?.startsWith(`${props.year}-`));
    if (props.form === 'cp22a') return props.employees.filter((employee) => employee.endDate?.startsWith(`${props.year}-`) && employee.employmentStatus.toUpperCase() !== 'ACTIVE');
    if (props.form === 'cp22b') return [];
    return props.employees;
});
const employeeCount = computed(() => props.employees.filter((employee) => employee.grossWages > 0).length);
const newJoiners = computed(() => props.employees.filter((employee) => employee.startDate?.startsWith(`${props.year}-`)).length);
const terminations = computed(() => props.employees.filter((employee) => employee.endDate?.startsWith(`${props.year}-`)).length);
const employeesWithPcb = computed(() => props.employees.filter((employee) => employee.pcb > 0).length);
const filingStatus = computed(() => props.filings.FORM_E?.status ?? 'PREPARING');

function setFilters(form = props.form, year = props.year) {
    router.get('/hr/settings/forms/forms', { form, year }, { preserveScroll: true, preserveState: true });
}

function money(value: number | string | null | undefined) {
    return Number(value ?? 0).toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

async function previewEmployee(employeeId: string) {
    previewError.value = '';
    eaPreview.value = null;
    previewLoading.value = true;
    try {
        const response = await fetch(`/hr/payroll/years/${props.year}/form-ea`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const payload = await response.json();
        if (!response.ok) throw new Error(payload.message ?? 'EA data is not ready yet.');
        eaPreview.value = (payload.employees as EaData[]).find((item) => item.employee.id === employeeId) ?? null;
        if (!eaPreview.value) throw new Error('No annual Form EA data is available for this employee.');
    } catch (error) {
        previewError.value = error instanceof Error ? error.message : 'Unable to load the Form EA preview.';
    } finally {
        previewLoading.value = false;
    }
}

function printPreview() {
    window.print();
}
</script>

<template>
    <AtlasLayout>
        <Head :title="`${title} · Forms`" />
        <div class="mx-auto max-w-7xl space-y-6">
            <header>
                <p class="text-sm font-medium text-slate-500">HR Settings</p>
                <h1 class="mt-1 text-2xl font-semibold tracking-tight text-slate-900">Forms</h1>
                <p class="mt-1 max-w-3xl text-sm text-slate-500">Review yearly payroll statements and employee tax notifications using this company’s payroll records.</p>
            </header>

            <nav class="flex gap-1 overflow-x-auto border-b border-slate-200" aria-label="HR statutory forms">
                <Link v-for="item in tabs" :key="item.key" :href="`/hr/settings/forms/${item.key}`" class="shrink-0 border-b-2 px-4 py-3 text-sm transition" :class="item.key === tab ? 'border-atlas-500 font-semibold text-atlas-700' : 'border-transparent text-slate-600 hover:border-slate-300 hover:text-slate-900'">{{ item.label }}</Link>
            </nav>

            <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <div class="border-b border-slate-200 px-5 py-5 sm:px-6">
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <div><h2 class="text-xl font-semibold text-slate-900">{{ activeFormLabel }}</h2><p class="mt-1 text-sm text-slate-500">Select a statutory form to review its data and preparation status.</p></div>
                        <a href="https://mytax.hasil.gov.my/" target="_blank" rel="noreferrer" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Open MyTax ↗</a>
                    </div>
                    <nav class="mt-5 flex gap-2 overflow-x-auto pb-1" aria-label="Statutory form types">
                        <button v-for="item in formTypes" :key="item.key" type="button" class="shrink-0 rounded-full px-4 py-2 text-sm font-medium transition" :class="item.key === form ? 'bg-atlas-700 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'" :aria-current="item.key === form ? 'page' : undefined" @click="setFilters(item.key)">{{ item.label }}</button>
                    </nav>
                </div>

                <div class="space-y-5 p-5 sm:p-6">
                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <label class="text-sm font-medium text-slate-700">{{ ['cp21','cp22','cp22a','cp22b'].includes(form) ? 'Select year' : 'Remuneration year' }}
                            <select :value="year" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 focus:border-atlas-500 focus:outline-none focus:ring-2 focus:ring-atlas-200" @change="setFilters(form, Number(($event.target as HTMLSelectElement).value))">
                                <option v-for="optionYear in [currentYear + 1, currentYear, currentYear - 1, currentYear - 2, currentYear - 3]" :key="optionYear" :value="optionYear">{{ optionYear }}</option>
                            </select>
                        </label>
                        <label v-if="form === 'ea' || form === 'pcb2'" class="text-sm font-medium text-slate-700">Issue date
                            <input v-model="issueDate" type="date" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2.5 focus:border-atlas-500 focus:outline-none focus:ring-2 focus:ring-atlas-200">
                        </label>
                        <label v-if="form === 'ea'" class="text-sm font-medium text-slate-700">Statement language
                            <select v-model="language" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 focus:border-atlas-500 focus:outline-none focus:ring-2 focus:ring-atlas-200"><option>English</option><option>Malay</option></select>
                        </label>
                        <div class="flex items-end"><span class="inline-flex items-center rounded-full px-3 py-2 text-xs font-semibold" :class="allMonthsApproved ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-800'">{{ approvedMonths }} of 12 payroll periods approved</span></div>
                    </div>

                    <div v-if="!employer" class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">Complete the company profile and LHDN employer number under Company Profile before preparing employer forms.</div>
                    <div v-else class="grid gap-3 rounded-xl bg-slate-50 p-4 text-sm sm:grid-cols-3"><div><span class="block text-xs font-medium uppercase tracking-wide text-slate-500">Employer</span><span class="mt-1 block font-semibold text-slate-900">{{ employer.name }}</span></div><div><span class="block text-xs font-medium uppercase tracking-wide text-slate-500">Employer number</span><span class="mt-1 block font-semibold text-slate-900">{{ employer.lhdnEmployerNumber || 'Not set' }}</span></div><div><span class="block text-xs font-medium uppercase tracking-wide text-slate-500">Filing status</span><span class="mt-1 block font-semibold text-slate-900">{{ filingStatus }}</span></div></div>

                    <template v-if="form === 'ea'">
                        <div class="flex flex-wrap items-start justify-between gap-3"><div><h3 class="font-semibold text-slate-900">Yearly EA tax forms</h3><p class="mt-1 text-sm text-slate-500">Review the annual payroll totals before preparing employee remuneration statements.</p></div><a href="https://www.hasil.gov.my/en/majikan/tanggungjawab-majikan/" target="_blank" rel="noreferrer" class="text-sm font-medium text-atlas-700 underline">EA / employer guide ↗</a></div>
                        <div class="overflow-x-auto rounded-xl border border-slate-200"><table class="min-w-full text-left text-sm"><thead class="bg-slate-50 text-slate-600"><tr><th class="px-4 py-3">Employee</th><th class="px-4 py-3">Tax number</th><th class="px-4 py-3 text-right">Gross remuneration</th><th class="px-4 py-3 text-right">PCB / CP38</th><th class="px-4 py-3">Payroll data</th><th class="px-4 py-3">Actions</th></tr></thead><tbody class="divide-y divide-slate-100"><tr v-for="employee in employees" :key="employee.id"><td class="px-4 py-3"><span class="font-medium text-slate-900">{{ employee.fullName }}</span><span class="block text-xs text-slate-500">{{ employee.employeeNo }}</span></td><td class="px-4 py-3 text-slate-600">{{ employee.taxNumber || employee.identityNumber || 'Missing' }}</td><td class="whitespace-nowrap px-4 py-3 text-right">RM {{ money(employee.grossWages) }}</td><td class="whitespace-nowrap px-4 py-3 text-right">RM {{ money(employee.pcb + employee.cp38) }}</td><td class="px-4 py-3"><span class="rounded-full px-2.5 py-1 text-xs font-medium" :class="employee.paidMonths === 12 && allMonthsApproved ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-800'">{{ employee.paidMonths }}/12 approved months</span></td><td class="px-4 py-3"><button type="button"  :disabled="previewLoading || !allMonthsApproved" @click="previewEmployee(employee.id)" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" :aria-label="previewLoading ? 'Loading…' : 'Preview data'" :title="previewLoading ? 'Loading…' : 'Preview data'"><ActionIcon name="view" /></button></td></tr><tr v-if="employees.length === 0"><td colspan="6" class="px-4 py-8 text-center text-slate-500">No employees are available in this company.</td></tr></tbody></table></div>
                        <p class="text-xs text-slate-500">HASiL requires employers to provide EA/EC statements by the last day of February in the following year. Atlas displays reviewed payroll data; final statements should be checked against the current HASiL format.</p>
                    </template>

                    <template v-else-if="form === 'form-e'">
                        <div class="flex flex-wrap items-center justify-between gap-3"><div><h3 class="font-semibold text-slate-900">Form E · Employer return</h3><p class="mt-1 text-sm text-slate-500">Annual summary based on approved payroll and employee records.</p></div><a href="https://mytax.hasil.gov.my/" target="_blank" rel="noreferrer" class="rounded-lg bg-atlas-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-800">Continue in MyTax ↗</a></div>
                        <div class="overflow-x-auto rounded-xl border border-slate-200"><table class="min-w-full text-left text-sm"><thead class="bg-slate-50 text-slate-600"><tr><th class="px-4 py-3">Employer’s no.</th><th class="px-4 py-3">Employer</th><th class="px-4 py-3 text-right">Remuneration year</th></tr></thead><tbody><tr><td class="px-4 py-3 font-medium">{{ employer?.lhdnEmployerNumber || 'Not set' }}</td><td class="px-4 py-3">{{ employer?.name || 'Company profile required' }}</td><td class="px-4 py-3 text-right">{{ year }}</td></tr></tbody></table></div>
                        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4"><div v-for="metric in [{label:'Employees with payroll',value:employeeCount},{label:'New joined employees',value:newJoiners},{label:'Terminated employees',value:terminations},{label:'Employees with PCB',value:employeesWithPcb}]" :key="metric.label" class="rounded-xl border border-slate-200 p-4"><p class="text-sm text-slate-500">{{ metric.label }}</p><p class="mt-1 text-2xl font-semibold text-slate-900">{{ metric.value }}</p></div></div>
                        <div class="overflow-x-auto rounded-xl border border-slate-200"><table class="min-w-full text-left text-sm"><thead class="bg-slate-50 text-slate-600"><tr><th class="px-4 py-3">Employee</th><th class="px-4 py-3">Income tax no.</th><th class="px-4 py-3">NRIC / passport</th><th class="px-4 py-3 text-right">Gross pay</th><th class="px-4 py-3 text-right">Employee EPF</th><th class="px-4 py-3 text-right">PCB / CP38</th></tr></thead><tbody class="divide-y divide-slate-100"><tr v-for="employee in employees.filter((item) => item.grossWages > 0)" :key="employee.id"><td class="px-4 py-3 font-medium">{{ employee.fullName }}<span class="block text-xs font-normal text-slate-500">{{ employee.employeeNo }}</span></td><td class="px-4 py-3">{{ employee.taxNumber || '—' }}</td><td class="px-4 py-3">{{ employee.identityNumber || '—' }}</td><td class="whitespace-nowrap px-4 py-3 text-right">RM {{ money(employee.grossWages) }}</td><td class="whitespace-nowrap px-4 py-3 text-right">RM {{ money(employee.employeeEpf) }}</td><td class="whitespace-nowrap px-4 py-3 text-right">RM {{ money(employee.pcb + employee.cp38) }}</td></tr><tr v-if="employeeCount === 0"><td colspan="6" class="px-4 py-8 text-center text-slate-500">No approved annual payroll figures are available for {{ year }}.</td></tr></tbody></table></div>
                        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-atlas-100 bg-atlas-50 p-4"><p class="text-sm text-atlas-900">Form E is submitted through e-Filing. The annual CP8D data export is available for the currently supported remuneration year (2025).</p><a v-if="year === 2025" :href="`/hr/payroll/years/${year}/exports/cp8d`" class="rounded-lg border border-atlas-200 bg-white px-3 py-2 text-sm font-medium text-atlas-800 hover:bg-atlas-100">Download CP8D TXT</a><span v-else class="text-xs text-atlas-800">CP8D file export is not enabled for this year.</span></div>
                    </template>

                    <template v-else-if="form === 'pcb2'">
                        <div><h3 class="font-semibold text-slate-900">PCB2(II) annual statements</h3><p class="mt-1 text-sm text-slate-500">Year-to-date monthly tax deductions from approved payroll records.</p></div>
                        <div class="overflow-x-auto rounded-xl border border-slate-200"><table class="min-w-full text-left text-sm"><thead class="bg-slate-50 text-slate-600"><tr><th class="px-4 py-3">Employee</th><th class="px-4 py-3">Tax number</th><th class="px-4 py-3 text-right">PCB</th><th class="px-4 py-3 text-right">CP38</th><th class="px-4 py-3 text-right">Total deductions</th><th class="px-4 py-3">Periods</th></tr></thead><tbody class="divide-y divide-slate-100"><tr v-for="employee in employees" :key="employee.id"><td class="px-4 py-3 font-medium">{{ employee.fullName }}<span class="block text-xs font-normal text-slate-500">{{ employee.employeeNo }}</span></td><td class="px-4 py-3">{{ employee.taxNumber || '—' }}</td><td class="whitespace-nowrap px-4 py-3 text-right">RM {{ money(employee.pcb) }}</td><td class="whitespace-nowrap px-4 py-3 text-right">RM {{ money(employee.cp38) }}</td><td class="whitespace-nowrap px-4 py-3 text-right font-semibold">RM {{ money(employee.pcb + employee.cp38) }}</td><td class="px-4 py-3">{{ employee.paidMonths }}/12</td></tr><tr v-if="!employees.length"><td colspan="6" class="px-4 py-8 text-center text-slate-500">No employees are available in this company.</td></tr></tbody></table></div>
                        <p class="text-xs text-slate-500">Issue date: {{ issueDate }}. Review monthly PCB/CP38 against the amounts remitted before issuing an annual statement.</p>
                    </template>

                    <template v-else-if="form === 'cp22'">
                        <div><h3 class="font-semibold text-slate-900">CP22 · Notification of new employee</h3><p class="mt-1 text-sm text-slate-500">New employees recorded with a start date in {{ year }}.</p></div>
                        <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">CP22 notifications for eligible new employees are submitted through e-CP22 on MyTax within 30 days of employment commencement.</div>
                        <div class="overflow-x-auto rounded-xl border border-slate-200"><table class="min-w-full text-left text-sm"><thead class="bg-slate-50 text-slate-600"><tr><th class="px-4 py-3">Employee</th><th class="px-4 py-3">Tax / identity number</th><th class="px-4 py-3">Start date</th><th class="px-4 py-3">Payroll status</th></tr></thead><tbody class="divide-y divide-slate-100"><tr v-for="employee in employeeRows" :key="employee.id"><td class="px-4 py-3 font-medium">{{ employee.fullName }}<span class="block text-xs font-normal text-slate-500">{{ employee.employeeNo }}</span></td><td class="px-4 py-3">{{ employee.taxNumber || employee.identityNumber || 'Missing' }}</td><td class="px-4 py-3">{{ employee.startDate || '—' }}</td><td class="px-4 py-3">{{ employee.paidMonths }}/12 months</td></tr><tr v-if="!employeeRows.length"><td colspan="4" class="px-4 py-8 text-center text-slate-500">No employees started in {{ year }}.</td></tr></tbody></table></div>
                        <a href="https://mytax.hasil.gov.my/" target="_blank" rel="noreferrer" class="inline-flex rounded-lg bg-atlas-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-800">Open e-CP22 in MyTax ↗</a>
                    </template>

                    <template v-else-if="form === 'cp22a' || form === 'cp22b'">
                        <div><h3 class="font-semibold text-slate-900">{{ form === 'cp22a' ? 'CP22A · Private sector cessation' : 'CP22B · Public sector cessation' }}</h3><p class="mt-1 text-sm text-slate-500">Employees with a recorded termination date in {{ year }}.</p></div>
                        <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">Confirm the employee’s sector and whether notice is required for the circumstances. Atlas does not currently store public/private sector classification, so termination records must be checked before selecting CP22A or CP22B. Notices are submitted through e-SPC on MyTax; Atlas does not submit tax-clearance applications.</div>
                        <div class="overflow-x-auto rounded-xl border border-slate-200"><table class="min-w-full text-left text-sm"><thead class="bg-slate-50 text-slate-600"><tr><th class="px-4 py-3">Employee</th><th class="px-4 py-3">Tax / identity number</th><th class="px-4 py-3">Termination date</th><th class="px-4 py-3">Payroll status</th></tr></thead><tbody class="divide-y divide-slate-100"><tr v-for="employee in employeeRows" :key="employee.id"><td class="px-4 py-3 font-medium">{{ employee.fullName }}<span class="block text-xs font-normal text-slate-500">{{ employee.employeeNo }}</span></td><td class="px-4 py-3">{{ employee.taxNumber || employee.identityNumber || 'Missing' }}</td><td class="px-4 py-3">{{ employee.endDate || '—' }}</td><td class="px-4 py-3">{{ employee.employmentStatus }}</td></tr><tr v-if="!employeeRows.length"><td colspan="4" class="px-4 py-8 text-center text-slate-500">{{ form === 'cp22b' ? 'No public-sector employee classification is available in Atlas.' : `No termination records in ${year}.` }}</td></tr></tbody></table></div>
                        <a href="https://mytax.hasil.gov.my/" target="_blank" rel="noreferrer" class="inline-flex rounded-lg bg-atlas-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-800">Open e-SPC in MyTax ↗</a>
                    </template>

                    <template v-else>
                        <div><h3 class="font-semibold text-slate-900">CP21 · Employee leaving Malaysia</h3><p class="mt-1 text-sm text-slate-500">Track tax-clearance preparation for employees who expect to leave Malaysia for more than three months.</p></div>
                        <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">Atlas employee profiles do not currently record an expected departure date or period abroad, so this page cannot identify CP21 cases automatically. Add and verify the required employee and travel particulars before preparing a notice.</div>
                        <div class="rounded-xl border border-slate-200 p-5"><h4 class="font-medium text-slate-900">Submission checklist</h4><ul class="mt-3 list-inside list-disc space-y-2 text-sm text-slate-600"><li>Confirm the employee is leaving Malaysia for more than three months.</li><li>Prepare the required supporting documents and tax particulars.</li><li>Submit the CP21 notice to the relevant HASiL office / MyTax workflow.</li></ul><a href="https://mytax.hasil.gov.my/" target="_blank" rel="noreferrer" class="mt-4 inline-flex rounded-lg bg-atlas-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-800">Open MyTax ↗</a></div>
                    </template>
                </div>
            </section>

            <div v-if="previewError" class="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800" role="alert">{{ previewError }}</div>
            <section v-if="eaPreview" class="print-area rounded-2xl border border-atlas-200 bg-white p-5 shadow-sm sm:p-7">
                <div class="flex flex-wrap items-start justify-between gap-3"><div><p class="text-xs font-semibold uppercase tracking-wider text-atlas-700">EA preview · {{ language }}</p><h2 class="mt-1 text-xl font-semibold text-slate-900">Statement of remuneration</h2><p class="mt-1 text-sm text-slate-500">Year ended 31 December {{ year }} · Issue date {{ issueDate }}</p></div><button type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="printPreview">Print / Save as PDF</button></div>
                <div class="mt-5 grid gap-5 border-y border-slate-200 py-5 sm:grid-cols-2"><div><p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Employee</p><p class="mt-1 font-semibold">{{ eaPreview.employee.fullName }}</p><p class="text-sm text-slate-600">{{ eaPreview.employee.employeeNo }} · {{ eaPreview.employee.taxNumber || eaPreview.employee.identityNumber }}</p></div><div><p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Employer</p><p class="mt-1 font-semibold">{{ eaPreview.formEA.employer.name }}</p><p class="text-sm text-slate-600">Employer no. {{ eaPreview.formEA.employer.employerNumber }}</p></div></div>
                <div class="mt-5 grid gap-3 sm:grid-cols-2"><div v-for="(amount, label) in eaPreview.formEA.remuneration" :key="label" class="flex items-center justify-between border-b border-slate-100 py-2 text-sm"><span class="text-slate-600">{{ label }}</span><span class="font-medium">RM {{ money(amount) }}</span></div><div v-for="(amount, label) in eaPreview.formEA.deductions" :key="label" class="flex items-center justify-between border-b border-slate-100 py-2 text-sm"><span class="text-slate-600">{{ label }}</span><span class="font-medium">RM {{ money(amount) }}</span></div></div>
            </section>
        </div>
    </AtlasLayout>
</template>

<style>
@media print {
    body * { visibility: hidden !important; }
    .print-area, .print-area * { visibility: visible !important; }
    .print-area { position: absolute; inset: 0; width: 100%; border: 0 !important; box-shadow: none !important; }
    .print-area button { display: none !important; }
}
</style>
