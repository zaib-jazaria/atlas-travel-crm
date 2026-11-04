<script setup lang="ts">
import { computed } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/TravelFormLayout.vue';
import type { SharedPageProps } from '../../types';
import { usePage } from '@inertiajs/vue3';

interface Enquiry {
    created_by_id: string | null; createdBy: string | null; created_at: string | null;
    id: string; reference: string; customerName: string; email: string | null; phone: string | null;
    source: string | null; requestedDestination: string | null; requestedTravelDate: string | null;
    travelers: number; notes: string | null; followUpAt: string | null; status: string; assignedToUserId: string;
}

const props = defineProps<{ enquiry: Enquiry | null; team: Array<{ id: string; name: string }> }>();
const page = usePage<SharedPageProps>();
const editing = computed(() => props.enquiry !== null);
function localDateTime(value: string | null | undefined): string {
    if (!value) return '';
    const date = new Date(/(?:Z|[+-]\d{2}:\d{2})$/i.test(value) ? value : `${value.replace(' ', 'T')}Z`);
    return new Intl.DateTimeFormat('en-GB', {
        timeZone: 'Asia/Kuala_Lumpur', day: '2-digit', month: '2-digit', year: 'numeric',
        hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
    }).format(date).replace(',', '');
}
function displayDate(value: string | null | undefined): string {
    if (!value) return '';
    const [year, month, day] = value.slice(0, 10).split('-');
    return `${day}/${month}/${year}`;
}
const form = useForm({
    customerName: props.enquiry?.customerName ?? '',
    email: props.enquiry?.email ?? '',
    phone: props.enquiry?.phone ?? '',
    source: props.enquiry?.source ?? '',
    requestedDestination: props.enquiry?.requestedDestination ?? '',
    requestedTravelDate: displayDate(props.enquiry?.requestedTravelDate),
    travelers: props.enquiry?.travelers ?? 1,
    notes: props.enquiry?.notes ?? '',
    followUpAt: localDateTime(props.enquiry?.followUpAt),
    status: props.enquiry?.status ?? 'NEW',
    assignedToUserId: props.enquiry?.assignedToUserId ?? page.props.auth.user?.id ?? '',
});

function save() {
    if (props.enquiry) form.put(`/travel/enquiries/${props.enquiry.id}`);
    else form.post('/travel/enquiries');
}

function remove() {
    if (props.enquiry && window.confirm('Delete this enquiry?')) {
        router.delete(`/travel/enquiries/${props.enquiry.id}`);
    }
}
</script>

<template>
    <AtlasLayout :busy="form.processing">
        <div class="mx-auto max-w-4xl">
            <p class="mt-2 text-sm text-slate-500">Record the customer request and assign follow-up to a team member.</p>

            <dl v-if="enquiry" class="mt-5 grid gap-4 rounded-xl border border-slate-200 bg-white p-4 text-sm sm:grid-cols-2">
                <div><dt class="font-medium text-slate-500">Created by</dt><dd class="mt-1 text-slate-900">{{ enquiry.createdBy || '—' }}</dd></div>
                <div><dt class="font-medium text-slate-500">Created at</dt><dd class="mt-1 text-slate-900">{{ displayDate(enquiry.created_at) || '—' }}</dd></div>
            </dl>

            <form class="mt-7 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" @submit.prevent="save">
                <div class="grid gap-5 sm:grid-cols-2">
                    <label class="block text-sm font-medium text-slate-700">Customer name *<input v-model="form.customerName" required maxlength="150" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"><span v-if="form.errors.customerName" class="mt-1 block text-red-600">{{ form.errors.customerName }}</span></label>
                    <label class="block text-sm font-medium text-slate-700">Phone<input v-model="form.phone" type="tel" maxlength="30" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"><span v-if="form.errors.phone" class="mt-1 block text-red-600">{{ form.errors.phone }}</span></label>
                    <label class="block text-sm font-medium text-slate-700">Email<input v-model="form.email" type="email" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"><span v-if="form.errors.email" class="mt-1 block text-red-600">{{ form.errors.email }}</span></label>
                    <label class="block text-sm font-medium text-slate-700">Source<input v-model="form.source" maxlength="100" placeholder="WhatsApp, walk-in, website" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"></label>
                    <label class="block text-sm font-medium text-slate-700">Destination<input v-model="form.requestedDestination" maxlength="150" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"></label>
                    <label class="block text-sm font-medium text-slate-700">Preferred travel date<input v-model="form.requestedTravelDate" type="text" inputmode="numeric" placeholder="DD/MM/YYYY" maxlength="10" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"><span v-if="form.errors.requestedTravelDate" class="mt-1 block text-red-600">{{ form.errors.requestedTravelDate }}</span></label>
                    <label class="block text-sm font-medium text-slate-700">Travellers<input v-model.number="form.travelers" type="number" min="1" max="200" required class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"></label>
                    <label class="block text-sm font-medium text-slate-700">Follow up<input v-model="form.followUpAt" type="text" inputmode="numeric" placeholder="DD/MM/YYYY HH:mm" maxlength="16" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"><span v-if="form.errors.followUpAt" class="mt-1 block text-red-600">{{ form.errors.followUpAt }}</span></label>
                    <label class="block text-sm font-medium text-slate-700">Status<select v-model="form.status" class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5"><option v-for="status in ['NEW','CONTACTED','QUOTED','WON','LOST']" :key="status" :value="status">{{ status }}</option></select></label>
                    <label class="block text-sm font-medium text-slate-700">Assigned to<select v-model="form.assignedToUserId" :disabled="page.props.atlas.role === 'CLERK'" class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5"><option v-for="person in team" :key="person.id" :value="person.id">{{ person.name }}</option></select><span v-if="form.errors.assignedToUserId" class="mt-1 block text-red-600">{{ form.errors.assignedToUserId }}</span></label>
                    <label class="block text-sm font-medium text-slate-700 sm:col-span-2">Notes<textarea v-model="form.notes" rows="4" maxlength="10000" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"></textarea></label>
                </div>
                <p v-if="form.errors.enquiry" class="mt-4 text-sm text-red-600">{{ form.errors.enquiry }}</p>
                <div class="mt-6 flex items-center justify-between gap-3 border-t border-slate-200 pt-5">
                    <button v-if="editing" type="button" class="text-sm font-medium text-red-600 hover:underline" @click="remove" aria-label="Delete enquiry" title="Delete enquiry"><svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" class="size-4"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h12M8 6V4h4v2m-7 0 .6 10h6.8L13 6m-4 3v4m2-4v4"/></svg></button><span v-else />
                    <button type="submit" :disabled="form.processing" class="rounded-xl bg-atlas-500 px-5 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600 disabled:opacity-50">{{ form.processing ? 'Saving…' : 'Save enquiry' }}</button>
                </div>
            </form>
        </div>
    </AtlasLayout>
</template>
