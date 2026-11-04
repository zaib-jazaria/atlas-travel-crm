<script setup lang="ts">
import { displayDayMonthYear } from '../../dateFormat';
import TravelFormDialog from '../../Components/Travel/TravelFormDialog.vue';
import { ref } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';

interface Day { id: string; dayNumber: number; title: string; description: string; meals: string | null }
interface Component { id: string; type: string; description: string; unitListPrice: string }
const props = defineProps<{
    package: { createdBy: string | null; created_at: string | null; id: string; code: string; name: string; durationDays: number; listPrice: string; currency: string };
    days: Day[];
    components: Component[];
    canEditItinerary: boolean;
    canEditSplit: boolean;
}>();

const base = `/travel/packages/${props.package.id}`;
const showDayForm = ref(false);
const showSplitForm = ref(false);
const editingDay = ref<number | null>(null);
const dayForm = useForm({ dayId: null as string | null, dayNumber: nextDayNumber(), title: '', description: '', meals: '' });
const splitForm = useForm({ components: props.components.map((row) => ({ type: row.type, description: row.description, unitListPrice: String(row.unitListPrice) })) });
const types = ['FLIGHT', 'LAND', 'VISA', 'INSURANCE', 'OTHER'];
const splitTotal = () => splitForm.components.reduce((sum, item) => sum + Number(item.unitListPrice || 0), 0);

function nextDayNumber(): number {
    return props.days.reduce((latest, day) => Math.max(latest, day.dayNumber), 0) + 1;
}
function resetDayForm() {
    showDayForm.value = false;
    editingDay.value = null;
    dayForm.reset();
    dayForm.dayNumber = nextDayNumber();
    dayForm.clearErrors();
}
function editDay(day: Day) {
    showDayForm.value = true;
    dayForm.clearErrors();
    editingDay.value = day.dayNumber;
    Object.assign(dayForm, { dayId: day.id, dayNumber: day.dayNumber, title: day.title, description: day.description, meals: day.meals ?? '' });
}
function componentError(index: number, field: string): string | undefined {
    return (splitForm.errors as Record<string, string>)[`components.${index}.${field}`];
}
function removeComponent(index: number) {
    splitForm.components.splice(index, 1);
    splitForm.clearErrors();
}
function validationClasses(error: string | undefined): string {
    return error
        ? 'border-red-400 bg-red-50 focus:ring-red-200'
        : 'border-slate-300 focus:border-atlas-500 focus:ring-atlas-100';
}
function saveDay() {
    dayForm.post(`${base}/itinerary`, { onSuccess: resetDayForm });
}
function removeDay(id: string) {
    if (window.confirm('Remove this itinerary day?')) router.delete(`${base}/itinerary/${id}`);
}
</script>

<template>
    <AtlasLayout>
        <Link href="/modules/travel/packages" class="text-sm font-medium text-atlas-600">← Packages</Link>
        <h1 class="mt-3 text-3xl font-semibold text-slate-950">{{ package.name }}</h1>
        <p class="mt-1 text-sm text-slate-600">{{ package.code }} · {{ package.durationDays }} days · {{ package.currency }} {{ package.listPrice }} per traveller</p>
        <dl  class="mt-5 grid gap-4 rounded-xl border border-slate-200 bg-white p-4 text-sm sm:grid-cols-2">
                <div><dt class="font-medium text-slate-500">Created by</dt><dd class="mt-1 text-slate-900">{{ package.createdBy || '—' }}</dd></div>
                <div><dt class="font-medium text-slate-500">Created at</dt><dd class="mt-1 text-slate-900">{{ displayDayMonthYear(package.created_at) || '—' }}</dd></div>
            </dl>
            <section class="mt-7 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
            <h2 class="text-xl font-semibold text-slate-950">Itinerary</h2>
            <div v-for="day in days" :key="day.id" class="mt-4 rounded-xl border border-slate-200 p-4">
                <div class="flex items-start justify-between gap-3"><div><p class="font-semibold text-slate-900">Day {{ day.dayNumber }} · {{ day.title }}</p><p class="mt-2 whitespace-pre-line text-sm text-slate-600">{{ day.description }}</p><p v-if="day.meals" class="mt-2 text-xs text-slate-500">Meals: {{ day.meals }}</p></div><div v-if="canEditItinerary" class="flex gap-3 text-sm"><button class="text-atlas-600" @click="editDay(day)">Edit</button><button class="text-red-600" @click="removeDay(day.id)" aria-label="Delete record" title="Delete record"><svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" class="size-4"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h12M8 6V4h4v2m-7 0 .6 10h6.8L13 6m-4 3v4m2-4v4"/></svg></button></div></div>
            </div>
            <p v-if="!days.length" class="mt-4 text-sm text-slate-500">No itinerary days yet.</p>
            <button v-if="canEditItinerary" type="button" class="mt-5 rounded-xl bg-atlas-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-700" @click="resetDayForm(); showDayForm = true">＋ Add itinerary day</button><TravelFormDialog v-if="canEditItinerary && showDayForm" :title="editingDay ? 'Edit itinerary day' : 'Add itinerary day'" :busy="dayForm.processing" @close="resetDayForm"><form novalidate class="mt-6 grid gap-3 border-t border-slate-200 pt-5 sm:grid-cols-2" @submit.prevent="saveDay">
                <p v-if="dayForm.hasErrors" role="alert" class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700 sm:col-span-2">Please check the highlighted fields below and try again.</p>
                <label class="text-sm">Day number<input v-model.number="dayForm.dayNumber" readonly aria-readonly="true" required type="number" min="1" :max="package.durationDays" :aria-invalid="!!dayForm.errors.dayNumber" :aria-describedby="dayForm.errors.dayNumber ? 'itinerary-dayNumber-error' : undefined" :class="validationClasses(dayForm.errors.dayNumber)" class="mt-1 w-full cursor-default rounded-xl border bg-slate-50 text-slate-600 outline-none focus:ring-2 px-3 py-2"><span v-if="dayForm.errors.dayNumber" id="itinerary-dayNumber-error" class="mt-1.5 block text-xs font-normal text-red-600">{{ dayForm.errors.dayNumber }}</span></label>
                <label class="text-sm">Title<input v-model="dayForm.title" required maxlength="160" :aria-invalid="!!dayForm.errors.title" :aria-describedby="dayForm.errors.title ? 'itinerary-title-error' : undefined" :class="validationClasses(dayForm.errors.title)" class="mt-1 w-full rounded-xl border outline-none focus:ring-2 px-3 py-2"><span v-if="dayForm.errors.title" id="itinerary-title-error" class="mt-1.5 block text-xs font-normal text-red-600">{{ dayForm.errors.title }}</span></label>
                <label class="text-sm sm:col-span-2">Description<textarea v-model="dayForm.description" required rows="3" :aria-invalid="!!dayForm.errors.description" :aria-describedby="dayForm.errors.description ? 'itinerary-description-error' : undefined" :class="validationClasses(dayForm.errors.description)" class="mt-1 w-full rounded-xl border outline-none focus:ring-2 px-3 py-2"></textarea><span v-if="dayForm.errors.description" id="itinerary-description-error" class="mt-1.5 block text-xs font-normal text-red-600">{{ dayForm.errors.description }}</span></label>
                <label class="text-sm sm:col-span-2">Meals<input v-model="dayForm.meals" :aria-invalid="!!dayForm.errors.meals" :aria-describedby="dayForm.errors.meals ? 'itinerary-meals-error' : undefined" :class="validationClasses(dayForm.errors.meals)" class="mt-1 w-full rounded-xl border outline-none focus:ring-2 px-3 py-2"><span v-if="dayForm.errors.meals" id="itinerary-meals-error" class="mt-1.5 block text-xs font-normal text-red-600">{{ dayForm.errors.meals }}</span></label>
                <div class="flex gap-3 sm:col-span-2"><button :disabled="dayForm.processing" class="rounded-xl bg-atlas-500 px-4 py-2 text-sm font-semibold text-white hover:bg-atlas-600 disabled:opacity-50">{{ dayForm.processing ? 'Saving…' : editingDay ? 'Update day' : 'Add day' }}</button><button v-if="editingDay" type="button" class="text-sm text-slate-600" @click="resetDayForm">Cancel</button></div>
            </form></TravelFormDialog>
        </section>
        <section class="mt-7 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
            <h2 class="text-xl font-semibold text-slate-950">Finance invoice components</h2>
            <p class="mt-1 text-sm text-slate-500">Split the regular package price into flight, land and other components. The total must equal {{ package.currency }} {{ package.listPrice }}.</p>
            <button v-if="canEditSplit" type="button" class="mt-5 rounded-xl bg-atlas-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-700" @click="splitForm.clearErrors(); showSplitForm = true">Edit invoice components</button><TravelFormDialog v-if="canEditSplit && showSplitForm" title="Edit invoice components" :busy="splitForm.processing" @close="showSplitForm = false"><form novalidate class="mt-5 space-y-3" @submit.prevent="splitForm.put(`${base}/invoice-components`, { onSuccess: () => showSplitForm = false })">
                <p v-if="splitForm.hasErrors" role="alert" class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">Please check the highlighted fields below and try again.</p>
                <div v-for="(component, index) in splitForm.components" :key="index" class="grid items-end gap-3 sm:grid-cols-[9rem_1fr_10rem_auto]">
                    <label class="text-sm">Type<select v-model="component.type" :aria-invalid="!!componentError(index, 'type')" :aria-describedby="componentError(index, 'type') ? `component-${index}-type-error` : undefined" :class="validationClasses(componentError(index, 'type'))" class="mt-1 w-full rounded-xl border outline-none focus:ring-2 px-3 py-2"><option v-for="type in types" :key="type">{{ type }}</option></select><span v-if="componentError(index, 'type')" :id="`component-${index}-type-error`" class="mt-1.5 block text-xs font-normal text-red-600">{{ componentError(index, 'type') }}</span></label>
                    <label class="text-sm">Description<input v-model="component.description" required minlength="2" :aria-invalid="!!componentError(index, 'description')" :aria-describedby="componentError(index, 'description') ? `component-${index}-description-error` : undefined" :class="validationClasses(componentError(index, 'description'))" class="mt-1 w-full rounded-xl border outline-none focus:ring-2 px-3 py-2"><span v-if="componentError(index, 'description')" :id="`component-${index}-description-error`" class="mt-1.5 block text-xs font-normal text-red-600">{{ componentError(index, 'description') }}</span></label>
                    <label class="text-sm">Unit price<input v-model="component.unitListPrice" required type="number" min="0.01" step="0.01" :aria-invalid="!!componentError(index, 'unitListPrice')" :aria-describedby="componentError(index, 'unitListPrice') ? `component-${index}-unitListPrice-error` : undefined" :class="validationClasses(componentError(index, 'unitListPrice'))" class="mt-1 w-full rounded-xl border outline-none focus:ring-2 px-3 py-2"><span v-if="componentError(index, 'unitListPrice')" :id="`component-${index}-unitListPrice-error`" class="mt-1.5 block text-xs font-normal text-red-600">{{ componentError(index, 'unitListPrice') }}</span></label>
                    <button type="button" class="pb-2 text-sm text-red-600" @click="removeComponent(index)" aria-label="Remove item" title="Remove item"><svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" class="size-4"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h12M8 6V4h4v2m-7 0 .6 10h6.8L13 6m-4 3v4m2-4v4"/></svg></button>
                </div>
                <div class="flex flex-wrap items-center gap-4 pt-2"><button type="button" class="text-sm font-medium text-atlas-600" @click="splitForm.components.push({ type: 'OTHER', description: '', unitListPrice: '' })">+ Add component</button><p class="text-sm font-medium">Total: {{ package.currency }} {{ splitTotal().toFixed(2) }}</p></div>
                <p v-if="splitForm.errors.components" role="alert" class="text-xs text-red-600">{{ splitForm.errors.components }}</p>
                <button :disabled="splitForm.processing" class="rounded-xl bg-atlas-500 px-4 py-2 text-sm font-semibold text-white hover:bg-atlas-600 disabled:opacity-50">{{ splitForm.processing ? 'Saving…' : 'Save split' }}</button>
            </form></TravelFormDialog>
            <div v-else class="mt-4 space-y-2 text-sm"><p v-for="component in components" :key="component.id">{{ component.type }} · {{ component.description }} · {{ package.currency }} {{ component.unitListPrice }}</p><p v-if="!components.length" class="text-slate-500">No component split configured.</p></div>
        </section>
    </AtlasLayout>
</template>
