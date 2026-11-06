<script setup lang="ts">
import { usePermissionCheck } from '../../permissionCheck';

const hasPermission = usePermissionCheck();
import { computed } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/TravelFormLayout.vue';
import { displayDayMonthYear, submitDayMonthYear } from '../../dateFormat';

interface Leave {
    createdBy: string | null;
    created_at: string | null;
    id: string;
    employeeId: string;
    leaveType: string;
    startDate: string;
    endDate: string;
    reason: string | null;
    attachmentName: string | null;
    status: string;
    approvalStep: number;
}

const props = defineProps<{
    leave: Leave | null;
    employeeLocked: boolean;
    employees: Array<{ id: string; fullName: string; employeeNo: string }>;
    policies: string[];
    canDecide: boolean;
    requiresDecisionReason: boolean;
    canEdit: boolean;
    canDelete: boolean;
}>();

const editing = computed(() => props.leave !== null);
const editable = computed(() => props.canEdit && (!props.leave || (props.leave.status === 'PENDING' && props.leave.approvalStep === 0)));
const form = useForm({
    employeeId: props.leave?.employeeId ?? props.employees[0]?.id ?? '',
    leaveType: props.leave?.leaveType ?? props.policies[0] ?? '',
    startDate: displayDayMonthYear(props.leave?.startDate),
    endDate: displayDayMonthYear(props.leave?.endDate),
    reason: props.leave?.reason ?? '',
    attachment: null as File | null,
});

function save() {
    form.transform((data) => ({ ...data, startDate: submitDayMonthYear(data.startDate), endDate: submitDayMonthYear(data.endDate), ...(props.leave ? { _method: 'put' } : {}) }));
    if (props.leave) {
        form.post(`/hr/leave/${props.leave.id}`, { forceFormData: true });
    } else {
        form.post('/hr/leave', { forceFormData: true });
    }
}

function remove() {
    if (props.leave && window.confirm('Remove this pending leave request?')) {
        router.delete(`/hr/leave/${props.leave.id}`);
    }
}

function decide(decision: 'APPROVED' | 'REJECTED' | 'RETURNED') {
    const action = decision === 'APPROVED' ? 'Approve' : decision === 'REJECTED' ? 'Reject' : 'Return for changes';
    if (props.leave && window.confirm(`${action} this leave request?`)) {
        const reason = decision !== 'APPROVED' && (props.requiresDecisionReason || decision === 'REJECTED') ? window.prompt('Review reason:') : '';
        if (reason === null) return;
        router.post(`/hr/leave/${props.leave.id}/decision`, { decision, reason });
    }
}
</script>

<template>
    <AtlasLayout :busy="form.processing">
        <div class="mx-auto max-w-4xl">
            <Link href="/modules/hr/leave" class="text-sm font-medium text-atlas-600">← Leave requests</Link>

            <p v-if="leave" class="mt-2 text-sm text-slate-600">Status: <strong>{{ leave.status }}</strong></p>

            <dl v-if="leave" class="mt-5 grid gap-4 rounded-xl border border-slate-200 bg-white p-4 text-sm sm:grid-cols-2">
                <div><dt class="font-medium text-slate-500">Created by</dt><dd class="mt-1 text-slate-900">{{ leave.createdBy || '—' }}</dd></div>
                <div><dt class="font-medium text-slate-500">Created at</dt><dd class="mt-1 text-slate-900">{{ displayDayMonthYear(leave.created_at) || '—' }}</dd></div>
            </dl>
            <form class="mt-7 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" @submit.prevent="save">
                <div class="grid gap-5 sm:grid-cols-2">
                    <label class="text-sm font-medium text-slate-700">Employee *
                        <select v-model="form.employeeId" :disabled="employeeLocked || !editable" required class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5">
                            <option v-for="employee in employees" :key="employee.id" :value="employee.id">{{ employee.fullName }} · {{ employee.employeeNo }}</option>
                        </select>
                        <span v-if="employeeLocked && !form.employeeId" class="mt-1 block text-red-600">Your account needs an active employee record before you can submit this form.</span><span v-else-if="form.errors.employeeId" class="mt-1 block text-red-600">{{ form.errors.employeeId }}</span>
                    </label>
                    <label class="text-sm font-medium text-slate-700">Leave type *
                        <select v-if="policies.length" v-model="form.leaveType" :disabled="!editable" required class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5">
                            <option v-for="policy in policies" :key="policy" :value="policy">{{ policy }}</option>
                        </select>
                        <input v-else v-model="form.leaveType" :disabled="!editable" required maxlength="100" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5">
                        <span v-if="form.errors.leaveType" class="mt-1 block text-red-600">{{ form.errors.leaveType }}</span>
                    </label>
                    <label class="text-sm font-medium text-slate-700">Start date *<input v-model="form.startDate" :disabled="!editable" type="text" inputmode="numeric" placeholder="DD/MM/YYYY" maxlength="10" required class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"><span v-if="form.errors.startDate" class="mt-1 block text-red-600">{{ form.errors.startDate }}</span></label>
                    <label class="text-sm font-medium text-slate-700">End date *<input v-model="form.endDate" :disabled="!editable" type="text" inputmode="numeric" placeholder="DD/MM/YYYY" maxlength="10" required class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"><span v-if="form.errors.endDate" class="mt-1 block text-red-600">{{ form.errors.endDate }}</span></label>
                    <label class="text-sm font-medium text-slate-700 sm:col-span-2">Reason<textarea v-model="form.reason" :disabled="!editable" rows="3" maxlength="5000" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"></textarea><span v-if="form.errors.reason" class="mt-1 block text-red-600">{{ form.errors.reason }}</span></label>
                    <label v-if="editable" class="text-sm font-medium text-slate-700 sm:col-span-2">Supporting document (PDF, PNG or JPG, up to 3 MB)<input type="file" accept=".pdf,.png,.jpg,.jpeg" class="mt-2 block w-full text-sm" @change="form.attachment = ($event.target as HTMLInputElement).files?.[0] ?? null"><span v-if="form.errors.attachment" class="mt-1 block text-red-600">{{ form.errors.attachment }}</span></label>
                </div>
                <a v-if="leave?.attachmentName" :href="`/hr/leave/${leave.id}/attachment`" class="mt-4 inline-block text-sm font-medium text-atlas-600 underline">Download {{ leave.attachmentName }}</a>
                <p v-if="form.errors.leave" class="mt-4 text-sm text-red-600">{{ form.errors.leave }}</p>
                <div class="mt-6 flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 pt-5">
                    <button v-if="leave && canDelete && editable" type="button" class="text-sm font-medium text-red-600 hover:underline" @click="remove" aria-label="Remove request" title="Remove request"><svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" class="size-4"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h12M8 6V4h4v2m-7 0 .6 10h6.8L13 6m-4 3v4m2-4v4"/></svg></button><span v-else />
                    <div class="flex gap-3">
                        <button v-if="canDecide && hasPermission('hr.leave.return')" type="button" class="rounded-xl border border-violet-300 px-4 py-2.5 text-sm font-semibold text-violet-700" @click="decide('RETURNED')">Return</button>
                        <button v-if="canDecide && hasPermission('hr.leave.reject')" type="button" class="rounded-xl border border-red-300 px-4 py-2.5 text-sm font-semibold text-red-700" @click="decide('REJECTED')">Reject</button>
                        <button v-if="canDecide && hasPermission('hr.leave.approve')" type="button" class="rounded-xl border border-atlas-500 px-4 py-2.5 text-sm font-semibold text-atlas-600" @click="decide('APPROVED')">Approve</button>
                        <button v-if="editable" :disabled="form.processing || !form.employeeId" type="submit" class="rounded-xl bg-atlas-500 px-5 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600 disabled:opacity-50">{{ form.processing ? 'Saving…' : 'Save request' }}</button>
                    </div>
                </div>
            </form>
        </div>
    </AtlasLayout>
</template>
