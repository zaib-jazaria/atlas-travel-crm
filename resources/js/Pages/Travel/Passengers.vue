<script setup lang="ts">
import TravelFormDialog from '../../Components/Travel/TravelFormDialog.vue';
import ActionIcon from '../../Components/ActionIcon.vue';
import { ref } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';
import { confirmAction } from '../../confirmAction';

type Passenger = { id: string; fullName: string; category: string; gender: string | null; dateOfBirth: string | null; nationality: string | null; visaStatus: string; passportChecked: boolean; visaDocsChecked: boolean; ticketChecked: boolean; notes: string | null; roomId: string | null };
const props = defineProps<{ booking: { id: string; reference: string; status: string; travelers: number }; passengers: Passenger[]; rooms: { id: string; label: string; type: string; capacity: number }[]; canManage: boolean }>();
const showPassengerForm = ref(false);
const editingId = ref<string | null>(null);
const form = useForm({ fullName: '', category: 'ADULT', gender: '', dateOfBirth: '', nationality: '', visaStatus: 'NOT_REQUIRED', passportChecked: false, visaDocsChecked: false, ticketChecked: false, notes: '', roomId: '' });
function edit(row: Passenger) {
    showPassengerForm.value = true;
    form.clearErrors();
    editingId.value = row.id;
    Object.assign(form, { fullName: row.fullName, category: row.category, gender: row.gender ?? '', dateOfBirth: row.dateOfBirth?.slice(0, 10) ?? '', nationality: row.nationality ?? '', visaStatus: row.visaStatus, passportChecked: row.passportChecked, visaDocsChecked: row.visaDocsChecked, ticketChecked: row.ticketChecked, notes: row.notes ?? '', roomId: row.roomId ?? '' });
}
function save() {
    const path = `/travel/bookings/${props.booking.id}/passengers`;
    form.transform((data) => ({ ...data, dateOfBirth: data.dateOfBirth || null, nationality: data.nationality || null, roomId: data.roomId || null }));
    const options = { onSuccess: () => { editingId.value = null; form.reset(); showPassengerForm.value = false; } };
    if (editingId.value) form.put(`${path}/${editingId.value}`, options);
    else form.post(path, options);
}
async function remove(id: string) {
    if (await confirmAction('Remove this passenger record?')) router.delete(`/travel/bookings/${props.booking.id}/passengers/${id}`);
}
</script>

<template>
    <AtlasLayout>
        <div class="mx-auto max-w-5xl">
            <Link href="/modules/travel/bookings" class="text-sm font-medium text-atlas-600">← Bookings</Link>
            <h1 class="mt-3 text-3xl font-semibold text-slate-950">Passengers · {{ booking.reference }}</h1>
            <p class="mt-1 text-sm text-slate-600">{{ passengers.length }} of {{ booking.travelers }} passenger records · {{ booking.status }}</p>
            <div class="mt-6 overflow-x-auto rounded-2xl border border-slate-200 bg-white shadow-sm"><table class="min-w-full text-left text-sm"><thead class="bg-slate-50 text-slate-600"><tr><th class="px-4 py-3">Name</th><th class="px-4 py-3">Category</th><th class="px-4 py-3">Visa</th><th class="px-4 py-3">Checks</th><th class="px-4 py-3">Room</th><th v-if="canManage" class="px-4 py-3">Action</th></tr></thead><tbody class="divide-y divide-slate-100"><tr v-for="row in passengers" :key="row.id"><td class="px-4 py-3 font-medium">{{ row.fullName }}</td><td class="px-4 py-3">{{ row.category }}</td><td class="px-4 py-3">{{ row.visaStatus }}</td><td class="px-4 py-3">{{ [row.passportChecked && 'Passport', row.visaDocsChecked && 'Visa docs', row.ticketChecked && 'Ticket'].filter(Boolean).join(', ') || 'Pending' }}</td><td class="px-4 py-3">{{ rooms.find((room) => room.id === row.roomId)?.label ?? '—' }}</td><td v-if="canManage" class="whitespace-nowrap px-4 py-3"><button @click="edit(row)" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" type="button" aria-label="Edit" title="Edit"><ActionIcon name="edit" /></button><button @click="remove(row.id)" aria-label="Delete record" title="Delete record" class="inline-flex cursor-pointer size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-rose-600 hover:bg-rose-50 hover:text-rose-700" type="button"><ActionIcon name="delete" /></button></td></tr><tr v-if="!passengers.length"><td :colspan="canManage ? 6 : 5" class="px-4 py-8 text-center text-slate-500">No passenger records yet.</td></tr></tbody></table></div>
            <button v-if="canManage" type="button" class="mt-5 rounded-xl bg-atlas-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-700" @click="editingId = null; form.reset(); form.clearErrors(); showPassengerForm = true">＋ Add passenger</button><TravelFormDialog v-if="canManage && showPassengerForm" :title="editingId ? 'Edit passenger' : 'Add passenger'" :busy="form.processing" @close="showPassengerForm = false"><form class="mt-6 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" @submit.prevent="save"><h2 class="text-lg font-semibold">{{ editingId ? 'Edit passenger' : 'Add passenger' }}</h2><div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-3"><label class="text-sm font-medium">Full name *<input v-model="form.fullName" required maxlength="160" class="mt-1 block w-full rounded-xl border border-slate-300 px-3 py-2"></label><label class="text-sm font-medium">Category<select v-model="form.category" class="mt-1 block w-full rounded-xl border border-slate-300 px-3 py-2"><option>ADULT</option><option>CHILD</option><option>INFANT</option></select></label><label class="text-sm font-medium">Date of birth<input v-model="form.dateOfBirth" type="date" class="mt-1 block w-full rounded-xl border border-slate-300 px-3 py-2"></label><label class="text-sm font-medium">Gender<input v-model="form.gender" maxlength="20" class="mt-1 block w-full rounded-xl border border-slate-300 px-3 py-2"></label><label class="text-sm font-medium">Nationality (2-letter code)<input v-model="form.nationality" maxlength="2" class="mt-1 block w-full rounded-xl border border-slate-300 px-3 py-2"></label><label class="text-sm font-medium">Visa status<select v-model="form.visaStatus" class="mt-1 block w-full rounded-xl border border-slate-300 px-3 py-2"><option>NOT_REQUIRED</option><option>PENDING_DOCS</option><option>SUBMITTED</option><option>APPROVED</option><option>REJECTED</option></select></label><label class="text-sm font-medium">Room<select v-model="form.roomId" class="mt-1 block w-full rounded-xl border border-slate-300 px-3 py-2"><option value="">Not assigned</option><option v-for="room in rooms" :key="room.id" :value="room.id">{{ room.label }} · {{ room.type }} · {{ room.capacity }} beds</option></select></label><label class="flex items-center gap-2 text-sm"><input v-model="form.passportChecked" type="checkbox" class="accent-atlas-500">Passport checked</label><label class="flex items-center gap-2 text-sm"><input v-model="form.visaDocsChecked" type="checkbox" class="accent-atlas-500">Visa documents checked</label><label class="flex items-center gap-2 text-sm"><input v-model="form.ticketChecked" type="checkbox" class="accent-atlas-500">Ticket checked</label><label class="text-sm font-medium sm:col-span-2">Notes<textarea v-model="form.notes" maxlength="2000" rows="2" class="mt-1 block w-full rounded-xl border border-slate-300 px-3 py-2"></textarea></label></div><div v-if="Object.keys(form.errors).length" class="mt-4 text-sm text-red-600"><p v-for="(message, field) in form.errors" :key="field">{{ field }}: {{ message }}</p></div><div class="mt-5 flex gap-3"><button :disabled="form.processing" class="rounded-xl bg-atlas-500 px-5 py-2.5 text-sm font-semibold text-white disabled:opacity-50">{{ editingId ? 'Save changes' : 'Add passenger' }}</button><button v-if="editingId" type="button" class="text-sm text-slate-600" @click="editingId = null; form.reset(); showPassengerForm = false">Cancel</button></div></form></TravelFormDialog>
        </div>
    </AtlasLayout>
</template>
