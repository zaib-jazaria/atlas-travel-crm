<script setup lang="ts">
import { usePermissionCheck } from '../../permissionCheck';

const hasPermission = usePermissionCheck();
import { computed } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/TravelFormLayout.vue';
import { displayDayMonthYear, submitDayMonthYear } from '../../dateFormat';

interface Claim {
    createdBy: string | null;
    created_at: string | null;
    id: string;
    employeeId: string;
    claimDate: string;
    category: string;
    description: string;
    amount: string;
    receiptRef: string | null;
    distanceKm: string | null;
    attachmentName: string | null;
    status: string;
    approvalStep: number;
    customValues: Record<string, string>;
}

const props = defineProps<{
    claim: Claim | null;
    employeeLocked: boolean;
    employees: Array<{ id: string; fullName: string; employeeNo: string }>;
    categories: string[];
    mileageCategory: string | null;
    customFields: Array<{ name: string; type: string; required: boolean }>;
    canEdit: boolean;
    canDecide: boolean;
    requiresDecisionReason: boolean;
    canDelete: boolean;
}>();

const editable = computed(() => props.canEdit && (!props.claim || (props.claim.status === 'PENDING' && props.claim.approvalStep === 0)));
const mileage = computed(() => props.mileageCategory !== null && props.mileageCategory.toLowerCase() === form.category.toLowerCase());
const form = useForm({
    employeeId: props.claim?.employeeId ?? props.employees[0]?.id ?? '',
    claimDate: displayDayMonthYear(props.claim?.claimDate ?? new Date().toISOString()),
    category: props.claim?.category ?? props.categories[0] ?? '',
    description: props.claim?.description ?? '',
    amount: props.claim?.amount ?? '',
    receiptRef: props.claim?.receiptRef ?? '',
    distanceKm: props.claim?.distanceKm ?? '',
    customValues: Object.fromEntries(Object.entries(props.claim?.customValues ?? {}).map(([name, value]) => [name, props.customFields.find((field) => field.name === name && field.type === 'date') ? displayDayMonthYear(value) : value])) as Record<string, string>,
    attachment: null as File | null,
});

function save() {
    form.transform((data) => ({ ...data, claimDate: submitDayMonthYear(data.claimDate),
        customValues: Object.fromEntries(Object.entries(data.customValues).map(([name, value]) => [name, props.customFields.find((field) => field.name === name && field.type === 'date') ? submitDayMonthYear(value) : value])),
        ...(props.claim ? { _method: 'put' } : {}),
    }));
    if (props.claim) {
        form.post(`/hr/claims/${props.claim.id}`, { forceFormData: true });
    } else {
        form.post('/hr/claims', { forceFormData: true });
    }
}

function remove() {
    if (props.claim && window.confirm('Remove this pending claim?')) router.delete(`/hr/claims/${props.claim.id}`);
}

function decide(decision: 'APPROVED' | 'REJECTED' | 'RETURNED') {
    const action = decision === 'APPROVED' ? 'Approve' : decision === 'REJECTED' ? 'Reject' : 'Return for changes';
    if (props.claim && window.confirm(`${action} this claim?`)) {
        const reason = decision !== 'APPROVED' && (props.requiresDecisionReason || decision === 'REJECTED') ? window.prompt('Review reason:') : '';
        if (reason === null) return;
        router.post(`/hr/claims/${props.claim.id}/decision`, { decision, reason });
    }
}
</script>

<template>
    <AtlasLayout :busy="form.processing">
        <div class="mx-auto max-w-4xl">
            <Link href="/modules/hr/claims" class="text-sm font-medium text-atlas-600">← Claims</Link>

            <p v-if="claim" class="mt-2 text-sm text-slate-600">Status: <strong>{{ claim.status }}</strong></p>
            <dl v-if="claim" class="mt-5 grid gap-4 rounded-xl border border-slate-200 bg-white p-4 text-sm sm:grid-cols-2">
                <div><dt class="font-medium text-slate-500">Created by</dt><dd class="mt-1 text-slate-900">{{ claim.createdBy || '—' }}</dd></div>
                <div><dt class="font-medium text-slate-500">Created at</dt><dd class="mt-1 text-slate-900">{{ displayDayMonthYear(claim.created_at) || '—' }}</dd></div>
            </dl>
            <form class="mt-7 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" @submit.prevent="save">
                <div class="grid gap-5 sm:grid-cols-2">
                    <label class="text-sm font-medium text-slate-700">Employee *<select v-model="form.employeeId" :disabled="employeeLocked || !editable" required class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5"><option v-for="employee in employees" :key="employee.id" :value="employee.id">{{ employee.fullName }} · {{ employee.employeeNo }}</option></select><span v-if="employeeLocked && !form.employeeId" class="mt-1 block text-red-600">Your account needs an active employee record before you can submit this form.</span><span v-else-if="form.errors.employeeId" class="mt-1 block text-red-600">{{ form.errors.employeeId }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Claim date *<input v-model="form.claimDate" :disabled="!editable" type="text" inputmode="numeric" placeholder="DD/MM/YYYY" maxlength="10" required class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"><span v-if="form.errors.claimDate" class="mt-1 block text-red-600">{{ form.errors.claimDate }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Category *<select v-if="categories.length" v-model="form.category" :disabled="!editable" required class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5"><option v-for="category in categories" :key="category" :value="category">{{ category }}</option></select><input v-else v-model="form.category" :disabled="!editable" required maxlength="100" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"><span v-if="form.errors.category" class="mt-1 block text-red-600">{{ form.errors.category }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Amount (MYR) *<input v-model="form.amount" :disabled="!editable" type="number" min="0.01" step="0.01" required class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"><span v-if="form.errors.amount" class="mt-1 block text-red-600">{{ form.errors.amount }}</span></label>
                    <label v-if="mileage" class="text-sm font-medium text-slate-700">Distance (km) *<input v-model="form.distanceKm" :disabled="!editable" type="number" min="0.01" step="0.01" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"><span v-if="form.errors.distanceKm" class="mt-1 block text-red-600">{{ form.errors.distanceKm }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Receipt reference<input v-model="form.receiptRef" :disabled="!editable" maxlength="120" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"></label>
                    <label class="text-sm font-medium text-slate-700 sm:col-span-2">Description *<textarea v-model="form.description" :disabled="!editable" rows="3" maxlength="5000" required class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"></textarea><span v-if="form.errors.description" class="mt-1 block text-red-600">{{ form.errors.description }}</span></label>
                    <label v-for="field in customFields" :key="field.name" class="text-sm font-medium text-slate-700">{{ field.name }}{{ field.required ? ' *' : '' }}<input v-model="form.customValues[field.name]" :disabled="!editable" :type="field.type === 'number' ? 'number' : 'text'" :inputmode="field.type === 'date' ? 'numeric' : undefined" :placeholder="field.type === 'date' ? 'DD/MM/YYYY' : undefined" :required="field.required" :maxlength="field.type === 'date' ? 10 : 1000" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"></label>
                    <p v-if="form.errors.customValues" class="text-sm text-red-600 sm:col-span-2">{{ form.errors.customValues }}</p>
                    <label v-if="editable" class="text-sm font-medium text-slate-700 sm:col-span-2">Receipt (PDF, PNG or JPG, up to 3 MB)<input type="file" accept=".pdf,.png,.jpg,.jpeg" class="mt-2 block w-full text-sm" @change="form.attachment = ($event.target as HTMLInputElement).files?.[0] ?? null"><span v-if="form.errors.attachment" class="mt-1 block text-red-600">{{ form.errors.attachment }}</span></label>
                </div>
                <a v-if="claim?.attachmentName" :href="`/hr/claims/${claim.id}/attachment`" class="mt-4 inline-block text-sm font-medium text-atlas-600 underline">Download {{ claim.attachmentName }}</a>
                <p v-if="form.errors.claim" class="mt-4 text-sm text-red-600">{{ form.errors.claim }}</p>
                <div class="mt-6 flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 pt-5">
                    <button v-if="claim && canDelete && editable" type="button" class="text-sm font-medium text-red-600 hover:underline" @click="remove" aria-label="Remove claim" title="Remove claim"><svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" class="size-4"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h12M8 6V4h4v2m-7 0 .6 10h6.8L13 6m-4 3v4m2-4v4"/></svg></button><span v-else />
                    <div class="flex gap-3">
                        <button v-if="canDecide && hasPermission('hr.claims.return')" type="button" class="rounded-xl border border-violet-300 px-4 py-2.5 text-sm font-semibold text-violet-700" @click="decide('RETURNED')">Return</button>
                        <button v-if="canDecide && hasPermission('hr.claims.reject')" type="button" class="rounded-xl border border-red-300 px-4 py-2.5 text-sm font-semibold text-red-700" @click="decide('REJECTED')">Reject</button>
                        <button v-if="canDecide && hasPermission('hr.claims.approve')" type="button" class="rounded-xl border border-atlas-500 px-4 py-2.5 text-sm font-semibold text-atlas-600" @click="decide('APPROVED')">Approve</button>
                        <button v-if="editable" :disabled="form.processing || !form.employeeId" type="submit" class="rounded-xl bg-atlas-500 px-5 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600 disabled:opacity-50">{{ form.processing ? 'Saving…' : 'Save claim' }}</button>
                    </div>
                </div>
            </form>
        </div>
    </AtlasLayout>
</template>
