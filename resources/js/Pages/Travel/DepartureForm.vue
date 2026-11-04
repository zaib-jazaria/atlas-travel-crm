<script setup lang="ts">
import { displayDayMonthYear, submitDayMonthYear } from '../../dateFormat';
import { computed } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/TravelFormLayout.vue';

interface Departure { createdBy: string | null; created_at: string | null; id: string; packageId: string; departureDate: string; returnDate: string; minimumPax: number; maximumPax: number | null; status: string; instructions: string | null }
const props = defineProps<{ departure: Departure | null; packages: Array<{ id: string; name: string; code: string }> }>();
const editing = computed(() => props.departure !== null);
const form = useForm({
    packageId: props.departure?.packageId ?? props.packages[0]?.id ?? '',
    departureDate: displayDayMonthYear(props.departure?.departureDate),
    returnDate: displayDayMonthYear(props.departure?.returnDate),
    minimumPax: props.departure?.minimumPax ?? 15,
    maximumPax: props.departure?.maximumPax ?? '',
    status: props.departure?.status ?? 'OPEN',
    instructions: props.departure?.instructions ?? '',
});
function save() {
    form.transform((data) => ({ ...data, departureDate: submitDayMonthYear(data.departureDate), returnDate: submitDayMonthYear(data.returnDate) }));
    if (props.departure) form.put(`/travel/departures/${props.departure.id}`);
    else form.post('/travel/departures');
}
function remove() {
    if (props.departure && window.confirm('Delete this departure?')) router.delete(`/travel/departures/${props.departure.id}`);
}
</script>

<template>
    <AtlasLayout :busy="form.processing">
        <div class="mx-auto max-w-3xl">
            <dl v-if="departure" class="mt-5 grid gap-4 rounded-xl border border-slate-200 bg-white p-4 text-sm sm:grid-cols-2">
                <div><dt class="font-medium text-slate-500">Created by</dt><dd class="mt-1 text-slate-900">{{ departure.createdBy || '—' }}</dd></div>
                <div><dt class="font-medium text-slate-500">Created at</dt><dd class="mt-1 text-slate-900">{{ displayDayMonthYear(departure.created_at) || '—' }}</dd></div>
            </dl>
            <form class="mt-7 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" @submit.prevent="save">
                <div class="grid gap-5 sm:grid-cols-2">
                    <label class="text-sm font-medium text-slate-700 sm:col-span-2">Package *<select v-model="form.packageId" required class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5"><option v-for="item in packages" :key="item.id" :value="item.id">{{ item.name }} · {{ item.code }}</option></select><span v-if="form.errors.packageId" class="mt-1 block text-red-600">{{ form.errors.packageId }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Departure date *<input v-model="form.departureDate" type="text" inputmode="numeric" placeholder="DD/MM/YYYY" maxlength="10" required class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"><span v-if="form.errors.departureDate" class="mt-1 block text-red-600">{{ form.errors.departureDate }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Return date *<input v-model="form.returnDate" type="text" inputmode="numeric" placeholder="DD/MM/YYYY" maxlength="10" required class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"><span v-if="form.errors.returnDate" class="mt-1 block text-red-600">{{ form.errors.returnDate }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Minimum travellers<input v-model.number="form.minimumPax" type="number" min="1" max="10000" required class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"></label>
                    <label class="text-sm font-medium text-slate-700">Maximum travellers<input v-model="form.maximumPax" type="number" min="1" max="10000" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"><span v-if="form.errors.maximumPax" class="mt-1 block text-red-600">{{ form.errors.maximumPax }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Status<select v-model="form.status" class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5"><option v-for="status in ['PLANNED','OPEN','FULL','CANCELLED','COMPLETED']" :key="status" :value="status">{{ status }}</option></select></label>
                    <label class="text-sm font-medium text-slate-700 sm:col-span-2">Instructions<textarea v-model="form.instructions" rows="4" maxlength="4000" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"></textarea></label>
                </div>
                <p v-if="form.errors.departure" class="mt-4 text-sm text-red-600">{{ form.errors.departure }}</p>
                <div class="mt-6 flex items-center justify-between border-t border-slate-200 pt-5">
                    <button v-if="editing" type="button" class="text-sm font-medium text-red-600 hover:underline" @click="remove" aria-label="Delete departure" title="Delete departure"><svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" class="size-4"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h12M8 6V4h4v2m-7 0 .6 10h6.8L13 6m-4 3v4m2-4v4"/></svg></button><span v-else />
                    <button :disabled="form.processing" class="rounded-xl bg-atlas-500 px-5 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600 disabled:opacity-50">Save departure</button>
                </div>
            </form>
        </div>
    </AtlasLayout>
</template>
