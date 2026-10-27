<script setup lang="ts">
import ActionIcon from '../../Components/ActionIcon.vue';
import { computed, ref } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';

const props = defineProps<{
    module: string;
    resource: string;
    title: string;
    columns: string[];
    rows: { data: Array<Record<string, unknown>>; prev_page_url: string | null; next_page_url: string | null; total: number };
    search: string;
    canCreateEnquiry: boolean;
    canManageBranches: boolean;
    canManagePackages: boolean;
    canManageDepartures: boolean;
    canCreateTraveler: boolean;
    canManageEmployees: boolean;
    canEditTraveler: boolean;
    canCreateBooking: boolean;
    canManageWhatsAppLines: boolean;
    canDecideIds: string[];
    requiresDecisionReason: boolean;
    canDeleteIds: string[];
    attendance: { employeeName: string; open: { id: string; clockIn: string } | null } | null;
}>();

const query = ref(props.search);
const employeeRegister = props.module === 'hr' && props.resource === 'employees';
const attendanceForm = useForm({ note: '', mode: 'WORK', shiftStart: '', shiftEnd: '' });

function submitAttendance() {
    attendanceForm.transform((data) => ({
        ...data,
        shiftStart: data.shiftStart ? new Date(data.shiftStart).toISOString() : '',
        shiftEnd: data.shiftEnd ? new Date(data.shiftEnd).toISOString() : '',
    })).post(props.attendance?.open ? '/hr/attendance/clock-out' : '/hr/attendance/clock-in', {
        onSuccess: () => attendanceForm.reset('note'),
    });
}

function submitSearch() {
    router.get(`/modules/${props.module}/${props.resource}`, { search: query.value }, { preserveState: true, replace: true });
}

function voidInvoice(row: Record<string, unknown>) {
    if (!window.confirm(`Void invoice ${String(row.number ?? '')}? This creates a reversing ledger entry.`)) return;
    const reason = window.prompt('Enter the reason for voiding this invoice:')?.trim();
    if (reason) router.post(`/finance/invoices/${String(row.id)}/void`, { reason });
}

function titleCase(value: string): string {
    return value.replace(/([a-z])([A-Z])/g, '$1 $2').replace(/^./, (letter) => letter.toUpperCase());
}

function display(value: unknown): string {
    if (value === null || value === undefined || value === '') return '—';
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
    const action = decision === 'APPROVED' ? 'approve' : decision === 'REJECTED' ? 'reject' : 'return';
    if (window.confirm(`${action[0].toUpperCase()}${action.slice(1)} this ${resource === 'leave' ? 'leave request' : 'claim'}?`)) {
        const reason = props.requiresDecisionReason || decision === 'REJECTED'
            ? window.prompt('Review reason:') : '';
        if (reason === null) return;
        router.post(`/hr/${resource}/${String(row.id)}/decision`, { decision, reason });
    }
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
                    <p class="mt-1 text-sm text-slate-500">{{ rows.total.toLocaleString() }} records in this company</p>
                </template>
            </div>
            <Link v-if="canCreateEnquiry" href="/travel/enquiries/create" class="rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600">New enquiry</Link>
            <Link v-if="canManageBranches" href="/settings/branches/create" class="rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600">New branch</Link>
            <Link v-if="canManagePackages" href="/travel/packages/create" class="rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600">New package</Link>
            <Link v-if="canManageDepartures" href="/travel/departures/create" class="rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600">New departure</Link>
            <Link v-if="canCreateTraveler" href="/travel/travellers/create" class="rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600">New traveller</Link>
            <Link v-if="canCreateBooking" href="/travel/bookings/create" class="rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600">New booking</Link>
            <Link v-if="canManageWhatsAppLines" href="/settings/whatsapp-lines/create" class="rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600">New WhatsApp line</Link>
            <Link v-if="canManageEmployees && !employeeRegister" href="/hr/employees/create" class="rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600">Add employee</Link>
            <Link v-if="canManageEmployees && !employeeRegister" href="/hr/employees/import" class="rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700">Import employees</Link>
            <Link v-if="module === 'finance' && ['invoices', 'supplier-bills'].includes(resource)" :href="`/finance/${resource}/create`" class="rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600">{{ resource === 'invoices' ? 'New invoice' : 'New supplier bill' }}</Link>
            <Link v-if="module === 'finance' && resource === 'receipts'" href="/finance/payments/create/customer" class="rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600">Record receipt payment</Link>
            <Link v-if="module === 'finance' && resource === 'supplier-payments'" href="/finance/payments/create/supplier" class="rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600">Record supplier payment</Link>
            <Link v-if="module === 'hr' && resource === 'leave'" href="/hr/leave/create" class="rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600">Apply for leave</Link>
            <Link v-if="module === 'hr' && resource === 'claims'" href="/hr/claims/create" class="rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600">Submit claim</Link>
        </header>

        <section v-if="employeeRegister" class="overflow-hidden rounded-xl border border-slate-200 bg-white">
            <nav class="flex gap-1 overflow-x-auto border-b border-slate-200" aria-label="Employee pages">
                <Link href="/modules/hr/employees" class="shrink-0 border-b-2 border-atlas-500 px-4 py-3 text-sm font-semibold text-atlas-600">Employee register</Link>
                <Link v-if="canManageEmployees" href="/hr/employees/import" class="shrink-0 border-b-2 border-transparent px-4 py-3 text-sm text-slate-500 transition hover:border-slate-300 hover:text-slate-800">Import data</Link>
            </nav>
            <div class="p-4 sm:p-5">
                <div class="flex flex-wrap items-center justify-between gap-4 rounded-t-lg border border-slate-200 px-5 py-4">
                    <div><h2 class="text-sm font-semibold text-slate-900">Employee register</h2><p class="mt-1 text-xs text-slate-500">Records are kept under the current Atlas company.</p></div>
                    <Link v-if="canManageEmployees" href="/hr/employees/create" class="inline-flex items-center gap-2 rounded-lg bg-atlas-700 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-atlas-950 focus:outline-none focus:ring-2 focus:ring-atlas-500 focus:ring-offset-2"><span aria-hidden="true">＋</span> Add new</Link>
                </div>
                <div v-if="rows.total === 0" class="flex min-h-40 flex-col items-center justify-center rounded-b-lg border border-t-0 border-slate-200 px-5 py-8 text-center">
                    <span class="mb-2 grid size-9 place-items-center rounded-lg bg-emerald-50 text-lg text-emerald-800" aria-hidden="true">✈</span>
                    <p class="text-xs font-semibold text-slate-800">No records yet</p>
                    <p class="mt-1 text-xs text-slate-500">Add the first record to set up this company.</p>
                </div>
                <div v-else class="mt-4">
                    <p class="mb-3 text-sm text-slate-500">{{ rows.total.toLocaleString() }} employees in this company</p>
                </div>
            </div>
        </section>

        <form v-if="!employeeRegister || rows.total > 0" class="mb-5 flex max-w-lg gap-2" @submit.prevent="submitSearch">
            <label for="resource-search" class="sr-only">Search {{ title }}</label>
            <input id="resource-search" v-model="query" type="search" placeholder="Search this list" class="min-w-0 flex-1 rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm focus:border-atlas-500 focus:outline-none">
            <button type="submit" class="rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-medium hover:border-atlas-500">Search</button>
        </form>

        <form v-if="attendance" class="mb-5 rounded-2xl border border-atlas-100 bg-atlas-50 p-5" @submit.prevent="submitAttendance">
            <p class="font-semibold text-slate-900">{{ attendance.employeeName }}</p>
            <p class="mt-1 text-sm text-slate-600">{{ attendance.open ? `Clocked in at ${new Date(attendance.open.clockIn).toLocaleString('en-MY')}` : 'Ready to clock in on this computer' }}</p>
            <label class="mt-4 block text-sm font-medium text-slate-700">Note<input v-model="attendanceForm.note" maxlength="500" class="mt-2 w-full max-w-lg rounded-xl border border-slate-300 bg-white px-3 py-2"></label>
            <div v-if="!attendance.open" class="mt-3 flex flex-wrap gap-3">
                <label class="text-sm font-medium text-slate-700">Shift start<input v-model="attendanceForm.shiftStart" type="datetime-local" class="mt-1 block rounded-xl border border-slate-300 bg-white px-3 py-2"></label>
                <label class="text-sm font-medium text-slate-700">Shift end<input v-model="attendanceForm.shiftEnd" type="datetime-local" class="mt-1 block rounded-xl border border-slate-300 bg-white px-3 py-2"></label>
            </div>
            <p v-if="attendanceForm.errors.note || attendanceForm.errors.attendance || attendanceForm.errors.shiftStart" class="mt-2 text-sm text-red-600">{{ attendanceForm.errors.note || attendanceForm.errors.attendance || attendanceForm.errors.shiftStart }}</p>
            <button :disabled="attendanceForm.processing" class="mt-4 rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600 disabled:opacity-50">{{ attendance.open ? 'Clock out' : 'Clock in' }}</button>
        </form>

        <div v-if="!employeeRegister || rows.total > 0" class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-left text-sm">
                    <thead class="bg-slate-50 text-slate-600">
                        <tr><th v-for="column in columns" :key="column" scope="col" class="whitespace-nowrap px-5 py-3 font-semibold">{{ titleCase(column) }}</th><th v-if="resource === 'enquiries' || canManageBranches || resource === 'packages' || resource === 'departures' || canEditTraveler || canCreateBooking || canManageWhatsAppLines || canManageEmployees || module === 'finance' || resource === 'leave' || resource === 'claims'" scope="col" class="px-5 py-3 font-semibold">Action</th></tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr v-for="row in rows.data" :key="String(row.id)" class="hover:bg-slate-50">
                            <td v-for="column in columns" :key="column" class="max-w-xs truncate px-5 py-4 text-slate-800" :title="display(row[column])"><span v-if="column === 'status'" class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold ring-1 ring-inset" :class="statusClass(row[column])">{{ display(row[column]) }}</span><template v-else>{{ display(row[column]) }}</template></td>
                            <td v-if="resource === 'enquiries'" class="whitespace-nowrap px-5 py-4"><Link :href="`/travel/enquiries/${row.id}/edit`" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Edit" title="Edit"><ActionIcon name="edit" /></Link></td>
                            <td v-if="canManageBranches" class="whitespace-nowrap px-5 py-4"><Link :href="`/settings/branches/${row.id}/edit`" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Edit" title="Edit"><ActionIcon name="edit" /></Link></td>
                            <td v-if="resource === 'packages'" class="whitespace-nowrap px-5 py-4"><Link :href="`/travel/packages/${row.id}/details`" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Details" title="Details"><ActionIcon name="view" /></Link><Link v-if="canManagePackages" :href="`/travel/packages/${row.id}/edit`" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Edit" title="Edit"><ActionIcon name="edit" /></Link></td>
                            <td v-if="resource === 'departures'" class="whitespace-nowrap px-5 py-4"><Link :href="`/travel/departures/${row.id}/operations`" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Tour load" title="Tour load"><ActionIcon name="activity" /></Link><Link :href="`/travel/departures/${row.id}/rooms`" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Rooms" title="Rooms"><ActionIcon name="rooms" /></Link><Link v-if="canManageDepartures" :href="`/travel/departures/${row.id}/edit`" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Edit" title="Edit"><ActionIcon name="edit" /></Link></td>
                            <td v-if="canEditTraveler" class="whitespace-nowrap px-5 py-4"><Link :href="`/travel/travellers/${row.id}/edit`" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Edit" title="Edit"><ActionIcon name="edit" /></Link></td>
                            <td v-if="canCreateBooking" class="whitespace-nowrap px-5 py-4"><Link :href="`/travel/bookings/${row.id}/edit`" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Edit" title="Edit"><ActionIcon name="edit" /></Link><Link v-if="row.status === 'CONFIRMED'" :href="`/travel/bookings/${row.id}/passengers`" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Passengers" title="Passengers"><ActionIcon name="people" /></Link></td>
                            <td v-if="canManageWhatsAppLines" class="whitespace-nowrap px-5 py-4"><Link :href="`/settings/whatsapp-lines/${row.id}/edit`" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Edit" title="Edit"><ActionIcon name="edit" /></Link></td>
                            <td v-if="canManageEmployees" class="whitespace-nowrap px-5 py-4"><Link :href="`/hr/employees/${row.id}/edit`" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Edit" title="Edit"><ActionIcon name="edit" /></Link></td>
                            <td v-if="module === 'finance'" class="whitespace-nowrap px-5 py-4"><Link :href="`/finance/${resource}/${row.id}`" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Details" title="Details"><ActionIcon name="view" /></Link><template v-if="resource === 'invoices'"><Link v-if="row.status === 'ISSUED' && row.einvoiceStatus === 'NOT_SUBMITTED' && Number(row.paid ?? 0) === 0" :href="`/finance/invoices/${row.id}/edit`" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Edit" title="Edit"><ActionIcon name="edit" /></Link><a :href="`/finance/invoices/${row.id}/pdf`" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Print PDF" title="Print PDF"><ActionIcon name="download" /></a><button v-if="row.status === 'ISSUED' && row.einvoiceStatus === 'NOT_SUBMITTED' && Number(row.paid ?? 0) === 0" type="button" @click="voidInvoice(row)" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-rose-600 hover:bg-rose-50 hover:text-rose-700" aria-label="Void" title="Void"><ActionIcon name="reject" /></button></template></td>
                            <td v-if="module === 'hr' && ['leave', 'claims'].includes(resource)" class="whitespace-nowrap px-5 py-4"><div class="flex items-center gap-1.5"><Link :href="`/hr/${resource}/${row.id}/edit`" :aria-label="`Edit ${resource === 'leave' ? 'leave request' : 'claim'}`" title="Edit" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700"><ActionIcon name="edit" /></Link><template v-if="canDecideIds.includes(String(row.id))"><button type="button" :aria-label="`Approve ${resource === 'leave' ? 'leave request' : 'claim'}`" title="Approve" @click="decide(row, 'APPROVED')" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-emerald-600 hover:bg-emerald-50 hover:text-emerald-700"><ActionIcon name="approve" /></button><button type="button" :aria-label="`Reject ${resource === 'leave' ? 'leave request' : 'claim'}`" title="Reject" @click="decide(row, 'REJECTED')" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-rose-600 hover:bg-rose-50 hover:text-rose-700"><ActionIcon name="reject" /></button><button type="button" :aria-label="`Return ${resource === 'leave' ? 'leave request' : 'claim'} for changes`" title="Return for changes" @click="decide(row, 'RETURNED')" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700"><ActionIcon name="return" /></button></template><button v-if="canDeleteIds.includes(String(row.id))" type="button" :aria-label="`Delete ${resource === 'leave' ? 'leave request' : 'claim'}`" title="Delete draft request" @click="router.delete(`/hr/${resource}/${String(row.id)}`, { onBefore: () => window.confirm(`Delete this ${resource === 'leave' ? 'leave request' : 'claim'}?`) })" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-rose-600 hover:bg-rose-50 hover:text-rose-700"><ActionIcon name="delete" /></button></div></td>
                        </tr>
                        <tr v-if="rows.data.length === 0"><td :colspan="columns.length + (resource === 'enquiries' || canManageBranches || resource === 'packages' || resource === 'departures' || canEditTraveler || canCreateBooking || canManageWhatsAppLines || canManageEmployees || module === 'finance' || resource === 'leave' || resource === 'claims' ? 1 : 0)" class="px-5 py-12 text-center text-slate-500">No records found.</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="flex justify-between border-t border-slate-200 px-5 py-4 text-sm">
                <Link v-if="rows.prev_page_url" :href="rows.prev_page_url" class="font-medium text-atlas-600">← Previous</Link><span v-else />
                <Link v-if="rows.next_page_url" :href="rows.next_page_url" class="font-medium text-atlas-600">Next →</Link>
            </div>
        </div>
    </AtlasLayout>
</template>
