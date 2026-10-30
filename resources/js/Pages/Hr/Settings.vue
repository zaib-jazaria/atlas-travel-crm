<script setup lang="ts">
import FormPopup from '../../Components/FormPopup.vue';
import ActionIcon from '../../Components/ActionIcon.vue';
import { computed } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';

type Settings = Record<string, any>;
type Tab = { key: string; label: string };
type Supervisor = { id: string; name: string; email: string };

const props = defineProps<{
    section: 'leave' | 'payroll' | 'claims' | 'attendance';
    tab: string;
    title: string;
    tabLabel: string;
    tabs: Tab[];
    settings: Settings;
    supervisors: Supervisor[];
}>();

const form = useForm<Settings>({ ...props.settings });
const monthNames = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
const weekdays = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
const approvalTab = computed(() => props.tab === 'approval');

function submit() {
    form.put(`/hr/settings/${props.section}/${props.tab}`, { preserveScroll: true });
}

function addRow(key: string, row: Settings) {
    form[key].push({ ...row });
}

function removeRow(key: string, index: number) {
    form[key].splice(index, 1);
}
</script>

<template>
    <AtlasLayout>
        <Head :title="`${title} · ${tabLabel}`" />
        <div class="mx-auto max-w-6xl space-y-6">
            <header>
                <p class="text-sm font-medium text-slate-500">HR Settings</p>
                <h1 class="mt-1 text-2xl font-semibold tracking-tight text-slate-900">{{ title }}</h1>
                <p class="mt-1 text-sm text-slate-500">Configure {{ tabLabel.toLowerCase() }} for {{ $page.props.atlas.company?.name }}.</p>
            </header>

            <nav class="flex gap-1 overflow-x-auto border-b border-slate-200" aria-label="HR settings sections">
                <Link v-for="item in tabs" :key="item.key" :href="`/hr/settings/${section}/${item.key}`" class="shrink-0 border-b-2 px-4 py-3 text-sm transition" :class="item.key === tab ? 'border-atlas-500 font-semibold text-atlas-700' : 'border-transparent text-slate-600 hover:border-slate-300 hover:text-slate-900'">{{ item.label }}</Link>
            </nav>

            <FormPopup title="Edit settings" :busy="form.processing"><form class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm" @submit.prevent="submit">
                <div class="border-b border-slate-200 px-6 py-5">
                    <h2 class="text-lg font-semibold text-slate-900">{{ tabLabel }}</h2>
                    <p class="mt-1 text-sm text-slate-500">Changes are saved to this company’s HR settings.</p>
                </div>

                <div class="space-y-7 p-6">
                    <template v-if="approvalTab">
                        <label class="flex items-center gap-3 text-sm font-semibold text-slate-800">
                            <input v-model="form.enabled" type="checkbox" class="size-4 rounded border-slate-300 text-atlas-600 focus:ring-atlas-500">
                            Enable approval workflow
                        </label>
                        <section class="space-y-3">
                            <h3 class="text-sm font-semibold text-slate-800">Supervisors</h3>
                            <p class="text-sm text-slate-500">Choose active users in this company who can supervise requests.</p>
                            <div class="grid gap-2 sm:grid-cols-2">
                                <label v-for="person in supervisors" :key="person.id" class="flex items-center gap-3 rounded-lg border border-slate-200 px-3 py-2.5 text-sm hover:bg-slate-50">
                                    <input v-model="form.supervisors" type="checkbox" :value="person.id" class="size-4 rounded border-slate-300 text-atlas-600 focus:ring-atlas-500">
                                    <span><span class="block font-medium text-slate-800">{{ person.name }}</span><span class="block text-xs text-slate-500">{{ person.email }}</span></span>
                                </label>
                                <p v-if="supervisors.length === 0" class="text-sm text-slate-500">No active company users are available.</p>
                            </div>
                        </section>
                        <section class="space-y-3">
                            <div class="flex items-center justify-between"><div><h3 class="text-sm font-semibold text-slate-800">Approval steps</h3><p class="text-sm text-slate-500">Requests move through these roles in order.</p></div><button type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="addRow('steps', { role: 'ADMIN' })">+ Add step</button></div>
                            <div v-for="(step, index) in form.steps" :key="index" class="flex items-center gap-3">
                                <span class="w-20 text-sm text-slate-500">Step {{ index + 1 }}</span>
                                <select v-model="step.role" class="w-full max-w-sm rounded-lg border-slate-300 text-sm focus:border-atlas-500 focus:ring-atlas-500"><option value="DIRECT_MANAGER">Direct Manager</option><option value="ADMIN">HR Admin</option><option value="OWNER">Owner</option></select>
                                <button v-if="form.steps.length > 1" type="button" class="text-sm text-rose-600 hover:text-rose-700" @click="removeRow('steps', index)" aria-label="Remove item" title="Remove item"><svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" class="size-4"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h12M8 6V4h4v2m-7 0 .6 10h6.8L13 6m-4 3v4m2-4v4"/></svg></button>
                            </div>
                        </section>
                        <label class="flex items-center gap-3 text-sm text-slate-700"><input v-model="form.requireReason" type="checkbox" class="size-4 rounded border-slate-300 text-atlas-600 focus:ring-atlas-500">Require a reason when approving or rejecting</label>
                    </template>

                    <template v-else-if="section === 'leave' && tab === 'general'">
                        <div class="grid gap-x-8 gap-y-5 md:grid-cols-2">
                            <label class="field-label">Company leave year starts in<select v-model.number="form.yearStartMonth" class="field-input"><option v-for="(month, index) in monthNames" :key="month" :value="index + 1">{{ month }}</option></select></label>
                            <label class="field-label">Shared calendar visibility<select v-model="form.sharedCalendar" class="field-input"><option value="EVERYONE">Show everyone</option><option value="DEPARTMENT">Department only</option><option value="NOBODY">Private</option></select></label>
                            <label class="field-label md:col-span-2">Custom message shown when applying<textarea v-model="form.customMessage" rows="3" class="field-input" /></label>
                        </div>
                        <div class="space-y-4 border-t border-slate-200 pt-5">
                            <h3 class="text-sm font-semibold text-slate-800">Email notifications and leave options</h3>
                            <label class="check-row"><input v-model="form.notifyEmployee" type="checkbox" class="check-box">Email employees when an admin withdraws their leave</label>
                            <label class="check-row"><input v-model="form.notifyManager" type="checkbox" class="check-box">Email direct managers when an admin withdraws an employee’s leave</label>
                            <label class="check-row"><input v-model="form.includeTerminated" type="checkbox" class="check-box">Include terminated employees in leave reports</label>
                            <label class="check-row"><input v-model="form.allowCarryForwardRequest" type="checkbox" class="check-box">Allow employees to request use of next year’s leave balance</label>
                        </div>
                    </template>

                    <template v-else-if="section === 'leave' && tab === 'policies'">
                        <section class="space-y-3">
                            <div class="flex items-center justify-between"><div><h3 class="font-semibold text-slate-900">Leave policies</h3><p class="text-sm text-slate-500">Define the leave types available to employees.</p></div><button type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium hover:bg-slate-50" @click="addRow('policies', { name: '', entitlementDays: 0, attachmentRequired: false, enabled: true })">+ Add policy</button></div>
                            <div class="overflow-x-auto rounded-lg border border-slate-200"><table class="w-full min-w-[650px] text-left text-sm"><thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-600"><tr><th class="px-4 py-3">Name</th><th class="px-4 py-3">Entitlement (days)</th><th class="px-4 py-3">Attachment</th><th class="px-4 py-3">Enabled</th><th class="px-4 py-3">Actions</th></tr></thead><tbody><tr v-for="(policy, index) in form.policies" :key="index" class="border-t border-slate-100"><td class="px-4 py-3"><input v-model="policy.name" class="field-input !mt-0" /></td><td class="px-4 py-3"><input v-model.number="policy.entitlementDays" type="number" min="0" step="0.5" class="field-input !mt-0 max-w-36" /></td><td class="px-4 py-3"><input v-model="policy.attachmentRequired" type="checkbox" class="check-box"></td><td class="px-4 py-3"><input v-model="policy.enabled" type="checkbox" class="check-box"></td><td class="px-4 py-3"><button v-if="form.policies.length > 1" type="button" @click="removeRow('policies', index)" aria-label="Remove item" title="Remove item" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-rose-600 hover:bg-rose-50 hover:text-rose-700"><ActionIcon name="delete" /></button></td></tr></tbody></table></div>
                        </section>
                        <section class="grid gap-5 border-t border-slate-200 pt-5 md:grid-cols-2">
                            <label class="field-label">Entitlement calculation<select v-model="form.accrualBasis" class="field-input"><option value="accrual">Accrual on pro-rata basis</option><option value="full">Full entitlement on pro-rata basis</option><option value="first-year-accrual">Pro-rata first year, full entitlement following year</option></select></label>
                            <label class="field-label">Minimum notice (days)<input v-model.number="form.minimumNoticeDays" type="number" min="0" max="365" class="field-input"></label>
                            <label class="field-label">Pro-rata rounding<select v-model="form.roundingDirection" class="field-input"><option value="down">Round down</option><option value="up">Round up</option></select></label>
                            <label class="field-label">Rounding unit<select v-model.number="form.roundingUnit" class="field-input"><option :value="0.5">Half day</option><option :value="1">Full day</option></select></label>
                        </section>
                    </template>

                    <template v-else-if="section === 'payroll' && tab === 'general'">
                        <div class="grid gap-5 md:grid-cols-2">
                            <label class="field-label">Payroll form signatory<select v-model="form.signatoryUserId" class="field-input"><option value="">Select a company user</option><option v-for="person in supervisors" :key="person.id" :value="person.id">{{ person.name }} · {{ person.email }}</option></select></label>
                            <label class="field-label">Standard working hours per day<input v-model.number="form.standardHours" type="number" min="1" max="24" step="0.25" class="field-input"></label>
                        </div>
                        <section class="space-y-4 border-t border-slate-200 pt-5"><h3 class="text-sm font-semibold text-slate-800">Payroll report options</h3><label class="check-row"><input v-model="form.showZeroNetPay" type="checkbox" class="check-box">Show zero net pay in payroll reports</label><label class="check-row"><input v-model="form.showSignature" type="checkbox" class="check-box">Show signatory signature in payroll reports</label></section>
                        <section class="space-y-4 border-t border-slate-200 pt-5"><h3 class="text-sm font-semibold text-slate-800">Human Resource Development Fund (HRDF)</h3><label class="check-row"><input v-model="form.hrdfApplicable" type="checkbox" class="check-box">HRDF is applicable</label><label class="field-label max-w-xs">Contribution percentage<input v-model.number="form.hrdfPercent" type="number" min="0" max="100" step="0.01" class="field-input"></label></section>
                        <section class="space-y-4 border-t border-slate-200 pt-5"><label class="check-row"><input v-model="form.asnbApplicable" type="checkbox" class="check-box">Amanah Saham Nasional Berhad (ASNB) is applicable</label><label class="field-label max-w-xs">Payroll cycles per month<select v-model.number="form.cyclesPerMonth" class="field-input"><option :value="1">One cycle</option><option :value="2">Two cycles</option></select></label></section>
                    </template>

                    <template v-else-if="section === 'payroll' && tab === 'statutory'">
                        <p class="text-sm text-slate-600">Employer identifiers used for Malaysian payroll and statutory filings. These company details are managed here by HR.</p>
                        <section class="grid gap-5 md:grid-cols-2"><label class="field-label">LHDN employer number<input v-model="form.lhdnEmployerNumber" maxlength="40" class="field-input" placeholder="Employer E number"></label><label class="field-label">EPF / KWSP employer number<input v-model="form.epfEmployerNumber" maxlength="40" class="field-input"></label><label class="field-label">PERKESO / SOCSO employer code<input v-model="form.socsoEmployerCode" maxlength="40" class="field-input"></label></section>
                    </template>

                    <template v-else-if="section === 'payroll' && tab === 'epf'">
                        <div class="space-y-4"><h3 class="text-sm font-semibold text-slate-800">EPF employer rate</h3><label class="check-row"><input v-model="form.employerRateMode" type="radio" value="standard" class="radio-box">Standard employer EPF rate</label><label class="check-row"><input v-model="form.employerRateMode" type="radio" value="additional" class="radio-box">Add percentage on top of the normal employer rate</label><label class="check-row"><input v-model="form.employerRateMode" type="radio" value="fixed" class="radio-box">Fixed rate for staff with salary RM5,000 and above</label><label class="field-label max-w-xs">Employer add-on percentage<div class="flex items-center gap-2"><input v-model.number="form.employerAddOnPercent" type="number" min="0" max="100" step="0.01" class="field-input"><span>%</span></div></label></div>
                        <section class="space-y-4 border-t border-slate-200 pt-5"><h3 class="text-sm font-semibold text-slate-800">EPF additional contribution</h3><label class="check-row"><input v-model="form.voluntaryExcessMethod" type="radio" value="table-minimum" class="radio-box">Use EPF table minimum amount plus voluntary excess</label><label class="check-row"><input v-model="form.voluntaryExcessMethod" type="radio" value="percentage" class="radio-box">Calculate from gross salary and voluntary percentage</label></section>
                    </template>

                    <template v-else-if="section === 'payroll' && tab === 'overtime'">
                        <section class="grid gap-5 md:grid-cols-3"><label class="field-label">Normal rate (× salary)<input v-model.number="form.normalRate" type="number" min="0" max="10" step="0.1" class="field-input"></label><label class="field-label">Public holiday rate<input v-model.number="form.publicHolidayRate" type="number" min="0" max="10" step="0.1" class="field-input"></label><label class="field-label">Extra rate<input v-model.number="form.extraRate" type="number" min="0" max="10" step="0.1" class="field-input"></label></section>
                        <section class="space-y-3 border-t border-slate-200 pt-5"><div class="flex items-center justify-between"><h3 class="text-sm font-semibold text-slate-800">Custom overtime rates</h3><button type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-sm hover:bg-slate-50" @click="addRow('customRates', { name: '', rate: 1 })">+ Add custom rate</button></div><div v-for="(rate, index) in form.customRates" :key="index" class="flex max-w-2xl gap-3"><input v-model="rate.name" placeholder="Rate name" class="field-input !mt-0"><input v-model.number="rate.rate" type="number" min="0" max="10" step="0.1" placeholder="Multiplier" class="field-input !mt-0 max-w-36"><button type="button" class="text-sm text-rose-600" @click="removeRow('customRates', index)" aria-label="Remove item" title="Remove item"><svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" class="size-4"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h12M8 6V4h4v2m-7 0 .6 10h6.8L13 6m-4 3v4m2-4v4"/></svg></button></div></section>
                        <section class="grid gap-5 border-t border-slate-200 pt-5 md:grid-cols-2"><label class="field-label">Working days in a month<input v-model.number="form.workingDaysPerMonth" type="number" min="1" max="31" class="field-input"></label><label class="field-label">Wage basis<select v-model="form.wagesBasis" class="field-input"><option value="salary-allowance">Basic salary + allowance</option><option value="basic-salary">Basic salary only</option></select></label><label class="field-label">Compensation rounding<select v-model="form.rounding" class="field-input"><option value="up">Round up</option><option value="none">No rounding</option><option value="down">Round down</option></select></label></section>
                    </template>

                    <template v-else-if="section === 'payroll' && tab === 'payslip'">
                        <label class="field-label max-w-lg">Payslip format<select v-model="form.format" class="field-input"><option value="A4_NO_YTD">A4 sized without YTD (Portrait)</option><option value="A4_YTD">A4 sized with YTD (Portrait)</option></select></label>
                        <div class="space-y-4 border-t border-slate-200 pt-5"><label class="check-row"><input v-model="form.enableSignature" type="checkbox" class="check-box">Enable signature in payslip</label><label class="check-row"><input v-model="form.showOvertime" type="checkbox" class="check-box">Show overtime details</label><label class="check-row"><input v-model="form.showLeaveBalance" type="checkbox" class="check-box">Show annual leave balance</label><label class="check-row"><input v-model="form.includePaymentDate" type="checkbox" class="check-box">Include payment date</label><label class="check-row"><input v-model="form.includeCutoffPeriod" type="checkbox" class="check-box">Include cut-off period date</label><label class="check-row"><input v-model="form.showEpfAddon" type="checkbox" class="check-box">Show extra contribution (EPF employer)</label><label class="check-row"><input v-model="form.showHrdf" type="checkbox" class="check-box">Show HRDF</label><label class="check-row"><input v-model="form.showRemarks" type="checkbox" class="check-box">Show remarks / extra note</label><label class="check-row"><input v-model="form.includeRecommendationEmail" type="checkbox" class="check-box">Include product recommendation messages in payslip email</label></div>
                        <fieldset class="space-y-3 border-t border-slate-200 pt-5"><legend class="text-sm font-semibold text-slate-800">All payslips in one PDF</legend><label class="check-row"><input v-model="form.allPayslipsDelivery" type="radio" value="email" class="radio-box">Send to requested Payroll Admin’s email address</label><label class="check-row"><input v-model="form.allPayslipsDelivery" type="radio" value="profile" class="radio-box">Store under the requested Payroll Admin’s profile</label></fieldset>
                    </template>

                    <template v-else-if="section === 'claims' && tab === 'general'">
                        <section class="space-y-4"><label class="check-row"><input v-model="form.requireAttachment" type="checkbox" class="check-box">Require an attachment for claims</label><label class="check-row"><input v-model="form.mileageEnabled" type="checkbox" class="check-box">Allow mileage claims</label><div v-if="form.mileageEnabled" class="grid gap-5 md:grid-cols-2"><label class="field-label">Mileage category<input v-model="form.mileageCategory" class="field-input"></label><label class="field-label">Rate per kilometre (RM)<input v-model.number="form.mileageRate" type="number" min="0" step="0.01" class="field-input"></label></div><label class="field-label max-w-xs">Monthly claim cutoff day<input v-model.number="form.limitCutoffDay" type="number" min="1" max="28" class="field-input"></label></section>
                        <section class="space-y-3 border-t border-slate-200 pt-5"><div class="flex items-center justify-between"><div><h3 class="font-semibold text-slate-900">Claim categories and limits</h3><p class="text-sm text-slate-500">Set transaction, monthly, and yearly limits in RM. Use 0 for no limit.</p></div><button type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-sm hover:bg-slate-50" @click="addRow('categories', { name: '', transactionLimit: 0, monthlyLimit: 0, yearlyLimit: 0, enabled: true })">+ Add category</button></div><div v-for="(category, index) in form.categories" :key="index" class="grid gap-3 rounded-lg border border-slate-200 p-4 md:grid-cols-5"><label class="field-label">Category<input v-model="category.name" class="field-input"></label><label class="field-label">Per transaction<input v-model.number="category.transactionLimit" type="number" min="0" step="0.01" class="field-input"></label><label class="field-label">Monthly limit<input v-model.number="category.monthlyLimit" type="number" min="0" step="0.01" class="field-input"></label><label class="field-label">Yearly limit<input v-model.number="category.yearlyLimit" type="number" min="0" step="0.01" class="field-input"></label><div class="flex items-end justify-between pb-2"><label class="flex items-center gap-2 text-sm"><input v-model="category.enabled" type="checkbox" class="check-box">Enabled</label><button v-if="form.categories.length > 1" type="button" class="text-sm text-rose-600" @click="removeRow('categories', index)" aria-label="Remove item" title="Remove item"><svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" class="size-4"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h12M8 6V4h4v2m-7 0 .6 10h6.8L13 6m-4 3v4m2-4v4"/></svg></button></div></div></section>
                    </template>

                    <template v-else-if="section === 'claims' && tab === 'fields'">
                        <section class="space-y-3"><div class="flex items-center justify-between"><div><h3 class="font-semibold text-slate-900">Custom claim fields</h3><p class="text-sm text-slate-500">Add information employees need to provide with a claim.</p></div><button type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-sm hover:bg-slate-50" @click="addRow('fields', { name: '', type: 'text', required: false, enabled: true })">+ Add field</button></div><div v-for="(field, index) in form.fields" :key="index" class="grid gap-3 rounded-lg border border-slate-200 p-4 md:grid-cols-4"><label class="field-label">Field name<input v-model="field.name" class="field-input"></label><label class="field-label">Type<select v-model="field.type" class="field-input"><option value="text">Text</option><option value="number">Number</option><option value="date">Date</option></select></label><label class="flex items-end gap-2 pb-2 text-sm"><input v-model="field.required" type="checkbox" class="check-box">Required</label><div class="flex items-end justify-between pb-2"><label class="flex items-center gap-2 text-sm"><input v-model="field.enabled" type="checkbox" class="check-box">Enabled</label><button type="button" class="text-sm text-rose-600" @click="removeRow('fields', index)" aria-label="Remove item" title="Remove item"><svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" class="size-4"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h12M8 6V4h4v2m-7 0 .6 10h6.8L13 6m-4 3v4m2-4v4"/></svg></button></div></div><p v-if="form.fields.length === 0" class="rounded-lg bg-slate-50 p-5 text-sm text-slate-500">No custom fields configured.</p></section>
                    </template>

                    <template v-else-if="section === 'attendance' && tab === 'general'">
                        <section class="space-y-4"><p class="text-sm text-slate-600">Standard sessions and ordinary overtime are approved automatically. Only sessions longer than 12 hours need a manager’s review.</p><label class="check-row"><input v-model="form.allowManualEntry" type="checkbox" class="check-box">Allow HR to enter attendance manually</label><div class="grid gap-5 md:grid-cols-2"><label class="field-label">Standard hours per working day<input v-model.number="form.standardHours" type="number" min="1" max="24" step="0.25" class="field-input"></label><label class="field-label">Time rounding<select v-model.number="form.timeRoundingMinutes" class="field-input"><option :value="0">No rounding</option><option :value="5">5 minutes</option><option :value="10">10 minutes</option><option :value="15">15 minutes</option><option :value="30">30 minutes</option></select></label></div></section>
                        <fieldset class="space-y-3 border-t border-slate-200 pt-5"><legend class="text-sm font-semibold text-slate-800">Weekly rest days</legend><label v-for="(day, index) in weekdays" :key="day" class="mr-4 inline-flex items-center gap-2 text-sm text-slate-700"><input v-model="form.weekendDays" type="checkbox" :value="index" class="check-box">{{ day }}</label></fieldset>
                    </template>

                    <template v-else-if="section === 'attendance' && tab === 'rules'">
                        <p class="text-sm text-slate-600">Set the permitted clock-in and clock-out windows. Leave a time empty to allow clocking at any time.</p><div class="grid gap-5 md:grid-cols-2"><label class="field-label">Clock-in starts<input v-model="form.clockInStart" type="time" class="field-input"></label><label class="field-label">Clock-in ends<input v-model="form.clockInEnd" type="time" class="field-input"></label><label class="field-label">Clock-out starts<input v-model="form.clockOutStart" type="time" class="field-input"></label><label class="field-label">Clock-out ends<input v-model="form.clockOutEnd" type="time" class="field-input"></label><label class="field-label">Late grace period (minutes)<input v-model.number="form.lateGraceMinutes" type="number" min="0" max="240" class="field-input"></label></div><section class="space-y-4 border-t border-slate-200 pt-5"><label class="check-row"><input v-model="form.requireNoteForManualEntry" type="checkbox" class="check-box">Require a note for manual attendance entries</label><label class="check-row"><input v-model="form.allowRemoteClockIn" type="checkbox" class="check-box">Allow remote clock-in</label></section>
                    </template>
                </div>

                <div v-if="Object.keys(form.errors).length" class="mx-6 mb-4 rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700">Please review the highlighted values and try saving again.<ul class="mt-1 list-inside list-disc"><li v-for="(message, key) in form.errors" :key="key">{{ message }}</li></ul></div>
                <footer class="flex items-center justify-between border-t border-slate-200 bg-slate-50 px-6 py-4"><span class="text-xs text-slate-500">Changes apply to this company only.</span><button type="submit" :disabled="form.processing" class="rounded-lg bg-atlas-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-atlas-700 focus:outline-none focus:ring-2 focus:ring-atlas-500 focus:ring-offset-2 disabled:cursor-wait disabled:opacity-60">{{ form.processing ? 'Saving…' : 'Save' }}</button></footer>
            </form></FormPopup>
        </div>
    </AtlasLayout>
</template>

<style scoped>
@reference "../../../css/app.css";

.field-label { @apply flex flex-col gap-2 text-sm font-medium text-slate-700; }
.field-input { @apply mt-1 w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-atlas-500 focus:ring-atlas-500; }
.check-row { @apply flex items-center gap-3 text-sm text-slate-700; }
.check-box { @apply size-4 rounded border-slate-300 text-atlas-600 focus:ring-atlas-500; }
.radio-box { @apply size-4 border-slate-300 text-atlas-600 focus:ring-atlas-500; }
</style>
