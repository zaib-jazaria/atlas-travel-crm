<script setup lang="ts">
import { ref } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';

type Room = { id: string; label: string; type: string; capacity: number; notes: string | null };
const props = defineProps<{ departure: { id: string; departureDate: string; returnDate: string }; rooms: Room[]; occupancy: Record<string, { id: string; fullName: string; reference: string }[]>; canManage: boolean }>();
const editingId = ref<string | null>(null);
const form = useForm({ label: '', type: 'TWIN', capacity: 2, notes: '' });
function edit(row: Room) { editingId.value = row.id; Object.assign(form, { label: row.label, type: row.type, capacity: row.capacity, notes: row.notes ?? '' }); }
function save() { const path = `/travel/departures/${props.departure.id}/rooms`; const options = { onSuccess: () => { editingId.value = null; form.reset(); } }; if (editingId.value) form.put(`${path}/${editingId.value}`, options); else form.post(path, options); }
function remove(id: string) { if (window.confirm('Remove this empty room?')) router.delete(`/travel/departures/${props.departure.id}/rooms/${id}`); }
</script>

<template>
    <AtlasLayout>
        <div class="mx-auto max-w-5xl"><Link href="/modules/travel/departures" class="text-sm font-medium text-atlas-600">← Departures</Link><h1 class="mt-3 text-3xl font-semibold text-slate-950">Rooming plan</h1><p class="mt-1 text-sm text-slate-600">{{ departure.departureDate.slice(0, 10) }} to {{ departure.returnDate.slice(0, 10) }}</p>
            <div class="mt-6 grid gap-4 sm:grid-cols-2"><article v-for="room in rooms" :key="room.id" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm"><div class="flex items-start justify-between"><div><h2 class="text-lg font-semibold">{{ room.label }}</h2><p class="text-sm text-slate-500">{{ room.type }} · {{ (occupancy[room.id] ?? []).length }}/{{ room.capacity }} occupied</p></div><div v-if="canManage" class="flex gap-3 text-sm"><button class="text-atlas-600" @click="edit(room)">Edit</button><button class="text-red-600" @click="remove(room.id)">Delete</button></div></div><ul v-if="occupancy[room.id]?.length" class="mt-4 space-y-2 border-t border-slate-100 pt-4 text-sm"><li v-for="passenger in occupancy[room.id]" :key="passenger.id">{{ passenger.fullName }} <span class="text-slate-400">· {{ passenger.reference }}</span></li></ul><p v-else class="mt-4 border-t border-slate-100 pt-4 text-sm text-slate-500">No passengers assigned.</p></article><p v-if="!rooms.length" class="rounded-2xl border border-dashed border-slate-300 p-8 text-slate-500">No rooms planned yet.</p></div>
            <form v-if="canManage" class="mt-6 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" @submit.prevent="save"><h2 class="text-lg font-semibold">{{ editingId ? 'Edit room' : 'Add room' }}</h2><div class="mt-4 grid gap-4 sm:grid-cols-3"><label class="text-sm font-medium">Room label<input v-model="form.label" required maxlength="80" class="mt-1 block w-full rounded-xl border border-slate-300 px-3 py-2"></label><label class="text-sm font-medium">Type<select v-model="form.type" class="mt-1 block w-full rounded-xl border border-slate-300 px-3 py-2"><option>SINGLE</option><option>TWIN</option><option>TRIPLE</option><option>QUAD</option><option>OTHER</option></select></label><label class="text-sm font-medium">Capacity<input v-model.number="form.capacity" required type="number" min="1" max="8" class="mt-1 block w-full rounded-xl border border-slate-300 px-3 py-2"></label><label class="text-sm font-medium sm:col-span-3">Notes<textarea v-model="form.notes" maxlength="1000" class="mt-1 block w-full rounded-xl border border-slate-300 px-3 py-2"></textarea></label></div><p v-if="Object.keys(form.errors).length" class="mt-4 text-sm text-red-600">{{ Object.values(form.errors).join(' · ') }}</p><div class="mt-5 flex gap-3"><button :disabled="form.processing" class="rounded-xl bg-atlas-500 px-5 py-2.5 text-sm font-semibold text-white disabled:opacity-50">{{ editingId ? 'Save room' : 'Add room' }}</button><button v-if="editingId" type="button" class="text-sm text-slate-600" @click="editingId = null; form.reset()">Cancel</button></div></form>
        </div>
    </AtlasLayout>
</template>
