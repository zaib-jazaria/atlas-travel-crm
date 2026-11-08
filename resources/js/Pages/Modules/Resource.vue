<script setup lang="ts">
import { usePermissionCheck } from '../../permissionCheck';

const hasPermission = usePermissionCheck();
import ActionIcon from '../../Components/ActionIcon.vue';
import { computed, ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';
import TravelFormDialog from '../../Components/Travel/TravelFormDialog.vue';
import PackageImportDialog from '../../Components/Travel/PackageImportDialog.vue';
import EmployeeImportDialog from '../../Components/Hr/EmployeeImportDialog.vue';
import LeaveImportDialog from '../../Components/Hr/LeaveImportDialog.vue';
import ClaimImportDialog from '../../Components/Hr/ClaimImportDialog.vue';
import { downloadXlsxTemplate, readXlsxRows } from '../../spreadsheet';
import { displayDayMonthYear } from '../../dateFormat';

const props = defineProps<{
    module: string;
    resource: string;
    title: string;
    columns: string[];
    rows: { data: Array<Record<string, unknown>>; prev_page_url: string | null; next_page_url: string | null; total: number };
    search: string;
    attention: string | null;
    attendanceFilters: { employeeId: string; date: string; view: string };
    attendanceEmployees: { id: string; name: string }[];
    attendanceView: string;
    absentEmployees: { id: string; employeeNo: string; name: string }[];
    canViewPayroll: boolean;
    canCreateEnquiry: boolean;
    enquiryAssigneeEmails: string[];
    canManageBranches: boolean;
    canManagePackages: boolean;
    canManageDepartures: boolean;
    canCreateTraveler: boolean;
    canManageEmployees: boolean;
    canBulkUploadLeave: boolean;
    leaveImportOptions: { employees: string[]; types: string[] };
    canBulkUploadClaims: boolean;
    claimImportOptions: { employees: string[]; categories: string[]; mileageCategory: string | null; customFields: Array<{ name: string; type: string; required: boolean }> };
    employeeImportOptions: { branches: string[]; managers: string[]; logins: string[] };
    canEditTraveler: boolean;
    canCreateBooking: boolean;
    canManageWhatsAppLines: boolean;
    canDecideIds: string[];
    canEditIds: string[];
    canDecideAttendanceIds: string[];
    requiresDecisionReason: boolean;
    canDeleteIds: string[];
    attendance: { employeeName: string | null; canManageEmployees: boolean; open: { id: string; clockIn: string } | null } | null;
}>();

const query = ref(props.search);
watch(() => props.search, (search) => { query.value = search; });
const attendanceFilters = ref({ ...props.attendanceFilters });
const employeeRegister = props.module === 'hr' && props.resource === 'employees';
const enquiryUploadOpen = ref(false);
const enquiryUploadFile = ref<File | null>(null);
const enquiryUploadErrors = ref<string[]>([]);
const enquiryUploadChecking = ref(false);
type ListingAction = { kind: 'decision' | 'attendance' | 'delete' | 'void' | 'terminate'; id: string; label: string; decision?: 'APPROVED' | 'REJECTED' | 'RETURNED' };
const pendingAction = ref<ListingAction | null>(null);
const actionReason = ref('');
const actionError = ref('');
const actionBusy = ref(false);
const actionRequiresReason = computed(() => pendingAction.value?.kind === 'void'
    || (pendingAction.value?.kind === 'attendance' && pendingAction.value?.decision === 'REJECTED')
    || (pendingAction.value?.kind === 'decision' && pendingAction.value?.decision !== 'APPROVED'
        && (props.requiresDecisionReason || pendingAction.value?.decision === 'REJECTED')));

function openAction(action: ListingAction): void {
    pendingAction.value = action;
    actionReason.value = '';
    actionError.value = '';
}

function closeAction(): void {
    if (!actionBusy.value) pendingAction.value = null;
}

function confirmAction(): void {
    const action = pendingAction.value;
    if (!action || actionBusy.value) return;
    if (actionRequiresReason.value && !actionReason.value.trim()) {
        actionError.value = 'Enter a reason to continue.';
        return;
    }
    actionError.value = '';
    actionBusy.value = true;
    const options = {
        preserveScroll: true,
        onSuccess: () => { pendingAction.value = null; },
        onError: (errors: Record<string, string>) => { actionError.value = Object.values(errors).join(' ') || 'The action could not be completed.'; },
        onFinish: () => { actionBusy.value = false; },
    };
    if (action.kind === 'terminate') {
        router.post(`/hr/employees/${action.id}/terminate`, {}, options);
    } else if (action.kind === 'delete') {
        router.delete(`/hr/${props.resource}/${action.id}`, options);
    } else if (action.kind === 'void') {
        router.post(`/finance/invoices/${action.id}/void`, { reason: actionReason.value.trim() }, options);
    } else if (action.kind === 'attendance') {
        router.post(`/hr/attendance/${action.id}/decision`, { decision: action.decision, reason: actionReason.value.trim() }, options);
    } else {
        router.post(`/hr/${props.resource}/${action.id}/decision`, { decision: action.decision, reason: actionReason.value.trim() }, options);
    }
}
const enquiryTemplateColumns = ['Customer name *', 'Phone', 'Email', 'Source', 'Destination', 'Preferred travel date', 'Travellers *', 'Follow up', 'Status *', 'assignedToEmail', 'Notes'];
const enquiryColumnLabels: Record<string, string> = {
    customerName: 'Customer name *', phone: 'Phone', email: 'Email', source: 'Source',
    requestedDestination: 'Destination', requestedTravelDate: 'Preferred travel date',
    travelers: 'Travellers *', followUpAt: 'Follow up', status: 'Status *',
    assignedToEmail: 'assignedToEmail', assignedToUserId: 'assignedToEmail', notes: 'Notes',
};

function formatEnquiryUploadError(field: string, message: string): string {
    const rowField = /^rows\.(\d+)(?:\.([^.]+))?$/.exec(field);
    if (!rowField) return `File: ${message}`;
    const rowNumber = Number(rowField[1]) + 1;
    const column = rowField[2] ? (enquiryColumnLabels[rowField[2]] ?? rowField[2]) : 'File';
    return `Row ${rowNumber} · ${column}: ${message.replace(/^Row \d+:\s*/, '')}`;
}

function closeEnquiryUpload(): void {
    enquiryUploadOpen.value = false;
    enquiryUploadFile.value = null;
    enquiryUploadErrors.value = [];
}

function selectEnquiryUpload(event: Event): void {
    enquiryUploadFile.value = (event.target as HTMLInputElement).files?.[0] ?? null;
    enquiryUploadErrors.value = [];
}

async function uploadEnquiries(): Promise<void> {
    enquiryUploadErrors.value = [];
    if (!enquiryUploadFile.value) {
        enquiryUploadErrors.value = ['File: Choose an XLSX file before continuing.'];
        return;
    }

    enquiryUploadChecking.value = true;
    try {
        const rows = await readXlsxRows(enquiryUploadFile.value, 500, 'dmy');
        const headers = rows.shift()?.map((header) => header.replace(/^\ufeff/, '').trim()) ?? [];
        const mismatchedColumn = enquiryTemplateColumns.findIndex((column, index) => headers[index] !== column);
        if (mismatchedColumn !== -1) {
            throw new Error(`Column ${mismatchedColumn + 1} · ${enquiryTemplateColumns[mismatchedColumn]}: expected this header, found “${headers[mismatchedColumn] || 'blank'}”. Download a fresh template and try again.`);
        }
        if (headers.length > enquiryTemplateColumns.length) {
            throw new Error(`Column ${enquiryTemplateColumns.length + 1} · ${headers[enquiryTemplateColumns.length]}: remove this extra column or download a fresh template.`);
        }
        const dataRows = rows.filter((row) => row.some((value) => value.trim() !== ''));
        if (dataRows.length === 0) {
            throw new Error('File: Add at least one enquiry to the file.');
        }
        const missingCustomer = dataRows.findIndex((row) => !row[0]?.trim());
        if (missingCustomer !== -1) {
            throw new Error(`Row ${missingCustomer + 1} · Customer name *: Enter a customer name.`);
        }
        const values = dataRows.map((row) => ({
            customerName: row[0]?.trim() ?? '',
            phone: row[1]?.trim() || null,
            email: row[2]?.trim() || null,
            source: row[3]?.trim() || null,
            requestedDestination: row[4]?.trim() || null,
            requestedTravelDate: row[5]?.trim() || null,
            travelers: row[6]?.trim() || null,
            followUpAt: row[7]?.trim() || null,
            status: row[8]?.trim().toUpperCase() || null,
            assignedToEmail: row[9]?.trim() || null,
            notes: row[10]?.trim() || null,
        }));
        router.post('/travel/enquiries/import', { rows: values }, {
            preserveScroll: true,
            onSuccess: closeEnquiryUpload,
            onError: (errors) => {
                const entries = Object.entries(errors);
                const rowErrors = entries.filter(([field]) => /^rows\.\d+\./.test(field));
                enquiryUploadErrors.value = (rowErrors.length ? rowErrors : entries)
                    .filter(([, message]) => !/^\d+ enquiry errors? found in upload\.?$/i.test(String(message).trim()))
                    .map(([field, message]) => formatEnquiryUploadError(field, String(message)));
                enquiryUploadChecking.value = false;
            },
            onFinish: () => { enquiryUploadChecking.value = false; },
        });
    } catch (error) {
        const message = error instanceof Error ? error.message : 'Could not read this file.';
        enquiryUploadErrors.value = [message.startsWith('Row ') || message.startsWith('Column ') || message.startsWith('File:') ? message : `File: ${message}`];
        enquiryUploadChecking.value = false;
    }
}
function submitSearch() {
    router.get(`/modules/${props.module}/${props.resource}`, { search: query.value, attention: props.attention || undefined }, { preserveState: true, replace: true });
}

function submitAttendanceFilters() {
    router.get('/modules/hr/attendance', attendanceFilters.value, { preserveState: true, replace: true });
}

function clearAttendanceFilters() {
    attendanceFilters.value = { employeeId: '', date: '', view: props.attendanceView };
    submitAttendanceFilters();
}

function openAttendanceView(view: string) {
    attendanceFilters.value.view = view;
    router.get('/modules/hr/attendance', attendanceFilters.value, { preserveState: true, replace: true });
}

const attentionLabel = computed(() => ({
    overdue: 'Showing overdue invoices with an outstanding balance.',
    einvoice: 'Showing invoices that need e-Invoice submission or correction.',
    pending: `Showing pending ${props.resource === 'leave' ? 'leave requests' : props.resource === 'claims' ? 'claims' : 'records'} for review.`,
    'below-minimum': 'Showing upcoming departures below their minimum passenger count.',
    'sync-error': 'Showing bookings with a finance synchronisation error.',
} as Record<string, string>)[props.attention ?? ''] ?? '');

function voidInvoice(row: Record<string, unknown>) {
    openAction({ kind: 'void', id: String(row.id), label: `Void invoice ${String(row.number ?? '')}` });
}

function titleCase(value: string): string {
    return value.replaceAll('_', ' ').replace(/([a-z])([A-Z])/g, '$1 $2').replace(/^./, (letter) => letter.toUpperCase());
}

function display(value: unknown, column?: string): string {
    if (employeeRegister && column === 'employmentStatus') return value === 'TERMINATED' ? 'Inactive' : 'Active';
    if (value === null || value === undefined || value === '') return '—';
    if ((column === 'requestedTravelDate' || column === 'created_at' || (props.module === 'travel' && props.resource === 'departures' && ['departureDate', 'returnDate'].includes(column ?? '')) || (employeeRegister && ['startDate', 'endDate', 'dateOfBirth'].includes(column ?? ''))
        || (props.module === 'hr' && ['leave', 'claims'].includes(props.resource) && ['startDate', 'endDate', 'claimDate', 'createdAt'].includes(column ?? '')))
        && typeof value === 'string' && /^\d{4}-\d{2}-\d{2}/.test(value)) {
        return displayDayMonthYear(value);
    }
    if (typeof value === 'boolean') return value ? 'Yes' : 'No';
    if (typeof value === 'string' && /^\d{4}-\d{2}-\d{2}T/.test(value)) return new Date(value).toLocaleDateString('en-MY');
    return String(value);
}

function statusClass(value: unknown): string {
    const status = String(value ?? '').toUpperCase();
    if (['REJECTED', 'DECLINED', 'VOID'].includes(status)) return 'bg-rose-50 text-rose-700 ring-rose-200';
    if (['APPROVED', 'PAID', 'CONFIRMED'].includes(status)) return 'bg-emerald-50 text-emerald-700 ring-emerald-200';
    if (['RETURNED', 'CHANGES_REQUESTED'].includes(status)) return 'bg-violet-50 text-violet-700 ring-violet-200';
    if (['PENDING', 'DRAFT', 'PROCESSING'].includes(status)) return 'bg-amber-50 text-amber-800 ring-amber-200';
    return 'bg-slate-100 text-slate-700 ring-slate-200';
}

function decide(row: Record<string, unknown>, decision: 'APPROVED' | 'REJECTED' | 'RETURNED') {
    const verb = decision === 'APPROVED' ? 'Approve' : decision === 'REJECTED' ? 'Reject' : 'Return';
    openAction({ kind: 'decision', id: String(row.id), decision,
        label: `${verb} this ${props.resource === 'leave' ? 'leave request' : 'claim'}` });
}

function decideAttendance(row: Record<string, unknown>, decision: 'APPROVED' | 'REJECTED') {
    openAction({ kind: 'attendance', id: String(row.id), decision,
        label: `${decision === 'APPROVED' ? 'Approve' : 'Reject'} this completed attendance record` });
}
</script>

<template>
    <AtlasLayout>
        <header class="mb-6 flex flex-wrap items-end justify-between gap-4">
            <div>
                <template v-if="employeeRegister">
                    <h1 class="font-serif text-3xl font-medium tracking-tight text-slate-950">Employees</h1>
                    <p class="mt-1 text-sm text-slate-500">Manage your travel work in Atlas.</p>
                </template>
                <template v-else>
                    <Link :href="`/modules/${module}`" class="text-sm font-medium text-atlas-600 hover:text-atlas-700">← {{ titleCase(module) }}</Link>
                    <h1 class="mt-2 text-3xl font-semibold tracking-tight text-slate-950">{{ title }}</h1>
                    <p class="mt-1 text-sm text-slate-500">{{ module === 'hr' && resource === 'attendance' && attendanceView === 'absent' ? `${absentEmployees.length.toLocaleString()} employees with no clock-in record` : `${rows.total.toLocaleString()} records in this company` }}</p>
                </template>
            </div>
            <div v-if="canCreateEnquiry" class="flex flex-wrap items-center gap-2">
                <button type="button" class="inline-flex cursor-pointer items-center gap-2 rounded-xl border border-atlas-200 bg-white px-4 py-2.5 text-sm font-semibold text-atlas-700 shadow-sm transition hover:border-atlas-400 hover:bg-atlas-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500" @click="enquiryUploadOpen = true">
                    <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="size-4"><path stroke-linecap="round" stroke-linejoin="round" d="M12 16V4m0 0L7.5 8.5M12 4l4.5 4.5M4 16.5v2A1.5 1.5 0 0 0 5.5 20h13a1.5 1.5 0 0 0 1.5-1.5v-2" /></svg>
                    Bulk Upload
                </button>
                <Link href="/travel/enquiries/create" class="rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600">New enquiry</Link>
            </div>
            <Link v-if="canManageBranches" href="/settings/branches/create" class="rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600">New branch</Link>
            <div v-if="canManagePackages" class="flex flex-wrap items-center gap-2">
                <PackageImportDialog />
                <Link href="/travel/packages/create" class="rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600">New package</Link>
            </div>
            <Link v-if="canManageDepartures" href="/travel/departures/create" class="rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600">New departure</Link>
            <Link v-if="canCreateTraveler" href="/travel/travellers/create" class="rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600">New traveller</Link>
            <Link v-if="canCreateBooking" href="/travel/bookings/create" class="rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600">New booking</Link>
            <Link v-if="canManageWhatsAppLines" href="/settings/whatsapp-lines/create" class="rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600">New WhatsApp line</Link>
            <Link v-if="canManageEmployees && !employeeRegister" href="/hr/employees/create" class="rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600">Add employee</Link>
            <Link v-if="module === 'finance' && ['invoices', 'supplier-bills'].includes(resource)" :href="`/finance/${resource}/create`" class="rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600">{{ resource === 'invoices' ? 'New invoice' : 'New supplier bill' }}</Link>
            <Link v-if="module === 'finance' && resource === 'receipts'" href="/finance/payments/create/customer" class="rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600">Record receipt payment</Link>
            <Link v-if="module === 'finance' && resource === 'supplier-payments'" href="/finance/payments/create/supplier" class="rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600">Record supplier payment</Link>
            <div v-if="module === 'hr' && resource === 'leave'" class="flex flex-wrap items-center gap-2">
                <LeaveImportDialog v-if="canBulkUploadLeave" :options="leaveImportOptions" />
                <Link v-if="hasPermission('hr.leave.manage')" href="/hr/leave/create" class="rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600">Apply for leave</Link>
            </div>
            <div v-if="module === 'hr' && resource === 'claims'" class="flex flex-wrap items-center gap-2">
                <ClaimImportDialog v-if="canBulkUploadClaims" :options="claimImportOptions" />
                <Link v-if="hasPermission('hr.claims.manage')" href="/hr/claims/create" class="rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600">Submit claim</Link>
            </div>
        </header>
        <div v-if="attentionLabel" class="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
            <span>{{ attentionLabel }}</span>
            <Link :href="`/modules/${module}/${resource}`" class="font-semibold text-atlas-700 hover:underline">Show all records</Link>
        </div>

        <form v-if="resource !== 'attendance'" class="mb-5 flex max-w-lg gap-2" @submit.prevent="submitSearch">
            <label for="resource-search" class="sr-only">Search {{ title }}</label>
            <input id="resource-search" v-model="query" type="search" placeholder="Search this list" class="min-w-0 flex-1 rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm focus:border-atlas-500 focus:outline-none">
            <button type="submit" class="rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-medium hover:border-atlas-500">Search</button>
            <button v-if="query || search" type="button" class="rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-medium hover:border-atlas-500" @click="query = ''; submitSearch()">Clear</button>
        </form>

        <section v-if="employeeRegister" class="overflow-hidden rounded-xl border border-slate-200 bg-white">
            <nav class="flex gap-1 overflow-x-auto border-b border-slate-200" aria-label="Employee pages">
                <Link href="/modules/hr/employees" class="shrink-0 border-b-2 border-atlas-500 px-4 py-3 text-sm font-semibold text-atlas-600">Employee register</Link>
            </nav>
            <div class="p-4 sm:p-5">
                <div class="flex flex-wrap items-center justify-between gap-4 rounded-t-lg border border-slate-200 px-5 py-4">
                    <div><h2 class="text-sm font-semibold text-slate-900">Employee register</h2><p class="mt-1 text-xs text-slate-500">Records are kept under the current Atlas company.</p></div>
                    <div v-if="canManageEmployees" class="flex flex-wrap items-center gap-2">
                        <EmployeeImportDialog :options="employeeImportOptions" />
                        <Link href="/hr/employees/create" class="inline-flex items-center gap-2 rounded-lg bg-atlas-700 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-atlas-950 focus:outline-none focus:ring-2 focus:ring-atlas-500 focus:ring-offset-2"><span aria-hidden="true">＋</span> Add new</Link>
                    </div>
                </div>
                <div v-if="rows.total === 0" class="flex min-h-40 flex-col items-center justify-center rounded-b-lg border border-t-0 border-slate-200 px-5 py-8 text-center">
                    <span class="mb-2 grid size-9 place-items-center rounded-lg bg-emerald-50 text-lg text-emerald-800" aria-hidden="true">✈</span>
                    <p class="text-xs font-semibold text-slate-800">{{ search ? 'No employees match your search' : 'No records yet' }}</p>
                    <p class="mt-1 text-xs text-slate-500">{{ search ? 'Change or clear the search above to see employees.' : 'Add the first record to set up this company.' }}</p>
                </div>
                <div v-else class="mt-4">
                    <p class="mb-3 text-sm text-slate-500">{{ rows.total.toLocaleString() }} employees in this company</p>
                </div>
            </div>
        </section>



        <section v-if="module === 'hr' && resource === 'attendance'" class="mb-5 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:p-5">
            <h2 class="mb-3 text-sm font-semibold text-slate-900">Filter data</h2>
            <form class="grid gap-3 sm:grid-cols-2 xl:grid-cols-[minmax(220px,1fr)_minmax(180px,1fr)_auto]" @submit.prevent="submitAttendanceFilters">
                <label class="text-xs font-medium text-slate-600">Employee
                    <select v-model="attendanceFilters.employeeId" class="mt-1 block h-10 w-full rounded-lg border border-slate-300 bg-white px-3 text-sm text-slate-800 focus:border-atlas-500 focus:outline-none">
                        <option value="">All employees</option><option v-for="employee in attendanceEmployees" :key="employee.id" :value="employee.id">{{ employee.name }}</option>
                    </select>
                </label>
                <label class="text-xs font-medium text-slate-600">Date
                    <input v-model="attendanceFilters.date" type="date" class="mt-1 block h-10 w-full rounded-lg border border-slate-300 bg-white px-3 text-sm text-slate-800 focus:border-atlas-500 focus:outline-none">
                </label>
                <div class="flex items-end gap-2">
                    <button type="submit" class="h-10 rounded-lg bg-atlas-600 px-4 text-sm font-semibold text-white hover:bg-atlas-700">Filter</button>
                    <button type="button" class="h-10 rounded-lg border border-slate-300 px-3 text-sm font-medium text-slate-700 hover:bg-slate-50" title="Clear filters" @click="clearAttendanceFilters">Reset</button>
                    <button type="button" class="grid size-10 place-items-center rounded-lg border border-slate-300 text-slate-700 hover:bg-slate-50" aria-label="Refresh attendance" title="Refresh attendance" @click="router.reload()">⟳</button>
                </div>
            </form>
        </section>

        <nav v-if="module === 'hr' && resource === 'attendance'" class="mb-5 flex gap-1 overflow-x-auto border-b border-slate-200" aria-label="Attendance views">
            <button v-for="tab in [{ id: 'today', label: `Today's Attendance` }, { id: 'absent', label: 'Absent' }, { id: 'ot-request', label: 'OT Request' }, { id: 'ot-form', label: 'OT Form' }]" :key="tab.id" type="button" class="shrink-0 border-b-2 px-4 py-3 text-sm transition" :class="attendanceView === tab.id ? 'border-atlas-500 font-semibold text-atlas-700' : 'border-transparent text-slate-600 hover:border-slate-300 hover:text-slate-900'" :aria-current="attendanceView === tab.id ? 'page' : undefined" @click="openAttendanceView(tab.id)">{{ tab.label }}</button>
        </nav>

        <section v-if="attendance && !attendance.employeeName" class="mb-5 flex flex-wrap items-center justify-between gap-4 rounded-2xl border border-amber-200 bg-amber-50 p-5">
            <div>
                <h2 class="font-semibold text-slate-900">Clock in/out is not linked to this login</h2>
                <p class="mt-1 max-w-2xl text-sm text-slate-700">Clock actions are tied to an employee record so attendance is recorded for the right person. Link this login to its employee record in HR first.</p>
            </div>
            <Link v-if="attendance.canManageEmployees" href="/modules/hr/employees" class="shrink-0 rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600">Open Employees</Link>
            <p v-else class="text-sm font-medium text-slate-700">Please ask your HR administrator to link your employee account.</p>
        </section>

        <section v-if="module === 'hr' && resource === 'attendance' && attendanceView === 'absent'" class="mb-5 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <div class="border-b border-slate-200 px-5 py-4"><h2 class="font-semibold text-slate-900">No clock-in record for {{ attendanceFilters.date || 'today' }}</h2><p class="mt-1 text-sm text-slate-500">This list identifies active employees without a clock-in record. Check the roster and approved leave before treating it as a confirmed absence.</p></div>
            <div v-if="absentEmployees.length" class="divide-y divide-slate-100">
                <div v-for="employee in absentEmployees" :key="employee.id" class="flex items-center justify-between gap-4 px-5 py-3 text-sm"><span class="font-medium text-slate-800">{{ employee.name }}</span><span class="text-slate-500">{{ employee.employeeNo }}</span></div>
            </div>
            <p v-else class="px-5 py-10 text-center text-sm text-slate-500">All active employees have a clock-in record for this date.</p>
        </section>

        <section v-if="module === 'hr' && resource === 'attendance' && attendanceView === 'ot-request'" class="mb-5 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
            Overtime hours are included automatically for payroll. This list highlights completed sessions above the configured standard hours; only unusually long sessions (over 12 hours) need manager review.
        </section>

        <section v-if="module === 'hr' && resource === 'attendance' && attendanceView === 'ot-form'" class="mb-5 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
            <h2 class="text-lg font-semibold text-slate-900">Overtime figures are entered through Payroll</h2>
            <p class="mt-2 max-w-2xl text-sm text-slate-600">MyAtlas calculates indicative overtime from approved attendance records. Review the hours and enter the authorized overtime amount in the payroll period; attendance alone does not add overtime pay.</p>
            <Link v-if="canViewPayroll" href="/hr/payroll" class="mt-4 inline-flex rounded-lg bg-atlas-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-700">Open Payroll</Link>
            <p v-else class="mt-4 text-sm text-slate-600">Ask a payroll administrator to review and enter overtime figures.</p>
        </section>

        <div v-if="(!employeeRegister || rows.total > 0) && (module !== 'hr' || resource !== 'attendance' || ['today', 'ot-request'].includes(attendanceView))" class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-left text-sm">
                    <thead class="bg-slate-50 text-slate-600">
                        <tr><th v-for="column in columns" :key="column" scope="col" class="whitespace-nowrap px-5 py-3 font-semibold">{{ employeeRegister && column === 'employmentStatus' ? 'Status' : column === 'requestedTravelDate' ? 'Preferred travel date' : titleCase(column) }}</th><th v-if="resource === 'enquiries' || canManageBranches || resource === 'packages' || resource === 'departures' || canEditTraveler || canCreateBooking || canManageWhatsAppLines || canManageEmployees || module === 'finance' || resource === 'leave' || resource === 'claims' || (module === 'hr' && resource === 'attendance' && attendanceView === 'ot-request')" scope="col" class="px-5 py-3 font-semibold">{{ module === 'hr' && resource === 'attendance' ? 'Review' : 'Action' }}</th></tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr v-for="row in rows.data" :key="String(row.id)" class="hover:bg-slate-50">
                            <td v-for="column in columns" :key="column" class="max-w-xs truncate px-5 py-4 text-slate-800" :title="display(row[column], column)"><span v-if="column === 'status' || (employeeRegister && column === 'employmentStatus')" class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold ring-1 ring-inset" :class="employeeRegister && column === 'employmentStatus' ? (row[column] === 'TERMINATED' ? 'bg-slate-100 text-slate-600 ring-slate-200' : 'bg-emerald-50 text-emerald-700 ring-emerald-200') : statusClass(row[column])">{{ display(row[column], column) }}</span><template v-else>{{ display(row[column], column) }}</template></td>
                            <td v-if="resource === 'enquiries'" class="whitespace-nowrap px-5 py-4"><Link :href="`/travel/enquiries/${row.id}/edit`" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Edit" title="Edit"><ActionIcon name="edit" /></Link></td>
                            <td v-if="canManageBranches" class="whitespace-nowrap px-5 py-4"><Link :href="`/settings/branches/${row.id}/edit`" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Edit" title="Edit"><ActionIcon name="edit" /></Link></td>
                            <td v-if="resource === 'packages'" class="whitespace-nowrap px-5 py-4"><Link :href="`/travel/packages/${row.id}/details`" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Details" title="Details"><ActionIcon name="view" /></Link><Link v-if="canManagePackages" :href="`/travel/packages/${row.id}/edit`" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Edit" title="Edit"><ActionIcon name="edit" /></Link></td>
                            <td v-if="resource === 'departures'" class="whitespace-nowrap px-5 py-4"><Link :href="`/travel/departures/${row.id}/operations`" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Tour load" title="Tour load"><ActionIcon name="activity" /></Link><Link :href="`/travel/departures/${row.id}/rooms`" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Rooms" title="Rooms"><ActionIcon name="rooms" /></Link><Link v-if="canManageDepartures" :href="`/travel/departures/${row.id}/edit`" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Edit" title="Edit"><ActionIcon name="edit" /></Link></td>
                            <td v-if="canEditTraveler" class="whitespace-nowrap px-5 py-4"><Link :href="`/travel/travellers/${row.id}/edit`" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Edit" title="Edit"><ActionIcon name="edit" /></Link></td>
                            <td v-if="canCreateBooking" class="whitespace-nowrap px-5 py-4"><Link :href="`/travel/bookings/${row.id}/edit`" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Edit" title="Edit"><ActionIcon name="edit" /></Link><Link v-if="row.status === 'CONFIRMED'" :href="`/travel/bookings/${row.id}/passengers`" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Passengers" title="Passengers"><ActionIcon name="people" /></Link></td>
                            <td v-if="canManageWhatsAppLines" class="whitespace-nowrap px-5 py-4"><Link :href="`/settings/whatsapp-lines/${row.id}/edit`" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Edit" title="Edit"><ActionIcon name="edit" /></Link></td>
                            <td v-if="canManageEmployees" class="whitespace-nowrap px-5 py-4"><Link :href="`/hr/employees/${row.id}/edit`" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Edit" title="Edit"><ActionIcon name="edit" /></Link><button v-if="row.employmentStatus !== 'TERMINATED'" type="button" title="Terminate employee" aria-label="Terminate employee" class="inline-flex size-8 cursor-pointer items-center justify-center rounded-lg text-rose-600 hover:bg-rose-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rose-500" @click="openAction({ kind: 'terminate', id: String(row.id), label: `Terminate ${String(row.fullName)}` })"><ActionIcon name="pause" /></button></td>
                            <td v-if="module === 'finance'" class="whitespace-nowrap px-5 py-4"><Link :href="`/finance/${resource}/${row.id}`" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Details" title="Details"><ActionIcon name="view" /></Link><template v-if="resource === 'invoices'"><Link v-if="row.status === 'ISSUED' && row.einvoiceStatus === 'NOT_SUBMITTED' && Number(row.paid ?? 0) === 0" :href="`/finance/invoices/${row.id}/edit`" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Edit" title="Edit"><ActionIcon name="edit" /></Link><a :href="`/finance/invoices/${row.id}/pdf`" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Print PDF" title="Print PDF"><ActionIcon name="download" /></a><button v-if="row.status === 'ISSUED' && row.einvoiceStatus === 'NOT_SUBMITTED' && Number(row.paid ?? 0) === 0" type="button" @click="voidInvoice(row)" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-rose-600 hover:bg-rose-50 hover:text-rose-700" aria-label="Void" title="Void"><ActionIcon name="reject" /></button></template></td>
                            <td v-if="module === 'hr' && ['leave', 'claims'].includes(resource)" class="whitespace-nowrap px-5 py-4"><div class="flex items-center gap-1.5"><Link v-if="canEditIds.includes(String(row.id))" :href="`/hr/${resource}/${row.id}/edit`" :aria-label="`Edit ${resource === 'leave' ? 'leave request' : 'claim'}`" title="Edit" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700"><ActionIcon name="edit" /></Link><Link v-else :href="`/hr/${resource}/${row.id}/edit`" :aria-label="`View ${resource === 'leave' ? 'leave request' : 'claim'}`" title="View" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700"><ActionIcon name="view" /></Link><template v-if="canDecideIds.includes(String(row.id))"><button v-if="hasPermission(`hr.${resource}.approve`)" type="button" :aria-label="`Approve ${resource === 'leave' ? 'leave request' : 'claim'}`" title="Approve" @click="decide(row, 'APPROVED')" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-emerald-600 hover:bg-emerald-50 hover:text-emerald-700"><ActionIcon name="approve" /></button><button v-if="hasPermission(`hr.${resource}.reject`)" type="button" :aria-label="`Reject ${resource === 'leave' ? 'leave request' : 'claim'}`" title="Reject" @click="decide(row, 'REJECTED')" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-rose-600 hover:bg-rose-50 hover:text-rose-700"><ActionIcon name="reject" /></button><button v-if="hasPermission(`hr.${resource}.return`)" type="button" :aria-label="`Return ${resource === 'leave' ? 'leave request' : 'claim'} for changes`" title="Return for changes" @click="decide(row, 'RETURNED')" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700"><ActionIcon name="return" /></button></template><button v-if="canDeleteIds.includes(String(row.id))" type="button" :aria-label="`Delete ${resource === 'leave' ? 'leave request' : 'claim'}`" title="Delete draft request" @click="openAction({ kind: 'delete', id: String(row.id), label: `Delete this ${resource === 'leave' ? 'leave request' : 'claim'}` })" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-rose-600 hover:bg-rose-50 hover:text-rose-700"><ActionIcon name="delete" /></button></div></td>
                            <td v-if="module === 'hr' && resource === 'attendance' && attendanceView === 'ot-request'" class="whitespace-nowrap px-5 py-4"><div v-if="canDecideAttendanceIds.includes(String(row.id))" class="flex items-center gap-1.5"><button v-if="hasPermission('hr.attendance.approve')" type="button" title="Approve long session for payroll" aria-label="Approve long attendance session for payroll" @click="decideAttendance(row, 'APPROVED')" class="inline-flex cursor-pointer size-8 items-center justify-center rounded-lg text-emerald-600 hover:bg-emerald-50"><ActionIcon name="approve" /></button><button v-if="hasPermission('hr.attendance.reject')" type="button" title="Reject long session" aria-label="Reject long attendance session" @click="decideAttendance(row, 'REJECTED')" class="inline-flex cursor-pointer size-8 items-center justify-center rounded-lg text-rose-600 hover:bg-rose-50"><ActionIcon name="reject" /></button></div><span v-else class="text-xs text-slate-400">Payroll ready</span></td>
                        </tr>
                        <tr v-if="rows.data.length === 0"><td :colspan="columns.length + (resource === 'enquiries' || canManageBranches || resource === 'packages' || resource === 'departures' || canEditTraveler || canCreateBooking || canManageWhatsAppLines || canManageEmployees || module === 'finance' || resource === 'leave' || resource === 'claims' || (module === 'hr' && resource === 'attendance' && attendanceView === 'ot-request') ? 1 : 0)" class="px-5 py-12 text-center text-slate-500">No records found.</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="flex justify-between border-t border-slate-200 px-5 py-4 text-sm">
                <Link v-if="rows.prev_page_url" :href="rows.prev_page_url" class="font-medium text-atlas-600">← Previous</Link><span v-else />
                <Link v-if="rows.next_page_url" :href="rows.next_page_url" class="font-medium text-atlas-600">Next →</Link>
            </div>
        </div>
        <TravelFormDialog v-if="enquiryUploadOpen" title="Bulk upload enquiries" :busy="enquiryUploadChecking" @close="closeEnquiryUpload">
            <div class="mx-auto max-w-2xl space-y-6">
                <div class="rounded-2xl bg-atlas-50 p-5 ring-1 ring-atlas-100">
                    <p class="text-xs font-semibold uppercase tracking-wider text-atlas-700">Step 1 · Prepare your file</p>
                    <h3 class="mt-2 text-lg font-semibold text-slate-950">Download template</h3>
                    <button type="button" class="mt-4 inline-flex cursor-pointer items-center gap-2 rounded-xl bg-white px-4 py-2.5 text-sm font-semibold text-atlas-700 ring-1 ring-atlas-200 transition hover:bg-atlas-100" @click="downloadXlsxTemplate(enquiryTemplateColumns, 'enquiry-bulk-upload-template.xlsx', { 6: 'dd/mm/yyyy', 8: 'dd/mm/yyyy hh:mm' }, { 9: ['NEW', 'CONTACTED', 'QUOTED', 'WON', 'LOST'], 10: enquiryAssigneeEmails })">
                        <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="size-4"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v11m0 0 4-4m-4 4-4-4M4 18v2h16v-2" /></svg>
                        Download template
                    </button>
                </div>
                <div>
                    <p class="text-xs font-semibold uppercase tracking-wider text-atlas-700">Step 2 · Select your file</p>
                    <h3 class="mt-2 text-lg font-semibold text-slate-950">Choose a completed template</h3>
                    <label for="enquiry-upload-file" class="mt-4 flex cursor-pointer flex-col items-center justify-center rounded-2xl border-2 border-dashed border-slate-300 bg-slate-50 px-5 py-8 text-center transition hover:border-atlas-400 hover:bg-atlas-50">
                        <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" class="size-8 text-atlas-600"><path stroke-linecap="round" stroke-linejoin="round" d="M12 16V4m0 0L7.5 8.5M12 4l4.5 4.5M4 16.5v2A1.5 1.5 0 0 0 5.5 20h13a1.5 1.5 0 0 0 1.5-1.5v-2" /></svg>
                        <span class="mt-3 text-sm font-semibold text-slate-800">{{ enquiryUploadFile?.name ?? 'Click to choose an XLSX file' }}</span>
                        <span class="mt-1 text-xs text-slate-500">The file stays in this browser while you check it.</span>
                        <input id="enquiry-upload-file" type="file" accept=".xlsx" class="sr-only" @change="selectEnquiryUpload">
                    </label>
                    <div v-if="enquiryUploadErrors.length" role="alert" class="mt-3 rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800">
                        <ul class="max-h-56 list-disc space-y-2 overflow-y-auto overscroll-contain pl-5 pr-2">
                            <li v-for="(error, index) in enquiryUploadErrors" :key="index" class="leading-5">{{ error }}</li>
                        </ul>
                    </div>
                </div>
                <div class="flex justify-end border-t border-slate-200 pt-5">
                    <button type="button" :disabled="enquiryUploadChecking" class="cursor-pointer rounded-xl bg-atlas-600 px-5 py-2.5 text-sm font-semibold text-white transition hover:bg-atlas-700 disabled:cursor-wait disabled:opacity-60" @click="uploadEnquiries">{{ enquiryUploadChecking ? 'Uploading…' : 'Upload' }}</button>
                </div>
            </div>
        </TravelFormDialog>
        <TravelFormDialog v-if="pendingAction" :title="pendingAction.label" :busy="actionBusy" compact @close="closeAction">
            <form class="mx-auto max-w-lg space-y-5" @submit.prevent="confirmAction">
                <p v-if="pendingAction.kind === 'terminate'" class="rounded-xl bg-rose-50 p-3 text-sm text-rose-900">This employee will become inactive. Their linked user account will be disabled, blocking login and access. Pending invitations will be revoked.</p>
                <p v-if="pendingAction.kind === 'void'" class="rounded-xl bg-amber-50 p-3 text-sm text-amber-900">Voiding an invoice creates a reversing ledger entry.</p>
                <label v-if="!['delete', 'terminate'].includes(pendingAction.kind) && pendingAction.decision !== 'APPROVED'" class="block text-sm font-medium text-slate-700">
                    Reason{{ actionRequiresReason ? ' *' : ' (optional)' }}
                    <textarea v-model="actionReason" :required="actionRequiresReason" rows="3" maxlength="5000" class="mt-2 block w-full rounded-xl border border-slate-300 px-3 py-2.5 focus:border-atlas-500 focus:outline-none" placeholder="Enter a reason" />
                </label>
                <p v-if="actionError" role="alert" class="rounded-xl bg-rose-50 p-3 text-sm text-rose-700">{{ actionError }}</p>
                <div class="flex justify-end gap-3">
                    <button type="button" :disabled="actionBusy" class="cursor-pointer rounded-xl border border-slate-300 px-5 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50" @click="closeAction">Cancel</button>
                    <button type="submit" :disabled="actionBusy" class="cursor-pointer rounded-xl px-5 py-2.5 text-sm font-semibold text-white disabled:opacity-50" :class="pendingAction.decision === 'REJECTED' || ['delete', 'void', 'terminate'].includes(pendingAction.kind) ? 'bg-rose-600 hover:bg-rose-700' : 'bg-atlas-600 hover:bg-atlas-700'">{{ actionBusy ? 'Saving…' : 'Confirm' }}</button>
                </div>
            </form>
        </TravelFormDialog>
    </AtlasLayout>
</template>
