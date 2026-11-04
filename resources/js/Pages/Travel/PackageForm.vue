<script setup lang="ts">
import { displayDayMonthYear } from '../../dateFormat';
import { computed, watch } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/TravelFormLayout.vue';

interface Package {
    createdBy: string | null; created_at: string | null; id: string; code: string; name: string; destination: string; region: string | null;
    durationDays: number; durationNights: number; listPrice: string; childWithBedListPrice?: string | null;
    childWithoutBedListPrice?: string | null; infantListPrice?: string | null; singleListPrice?: string | null; promoPrice: string | null;
    defaultMinPax: number | null; defaultMaxPax: number | null; commissionType: string;
    commissionValue: string; commissionUnit: string; active: boolean;
}
const props = defineProps<{ package: Package | null }>();
const editing = computed(() => props.package !== null);
const form = useForm({
    code: props.package?.code ?? '', name: props.package?.name ?? '', destination: props.package?.destination ?? '', region: props.package?.region ?? '',
    durationDays: props.package?.durationDays ?? 8, durationNights: props.package?.durationNights ?? 7,
    listPrice: props.package?.listPrice ?? '',
    childWithBedListPrice: props.package?.childWithBedListPrice ?? props.package?.listPrice ?? '',
    childWithoutBedListPrice: props.package?.childWithoutBedListPrice ?? props.package?.listPrice ?? '',
    infantListPrice: props.package?.infantListPrice ?? props.package?.listPrice ?? '',
    singleListPrice: props.package?.singleListPrice ?? props.package?.listPrice ?? '',
    promoPrice: props.package?.promoPrice ?? '',
    defaultMinPax: props.package?.defaultMinPax ?? '', defaultMaxPax: props.package?.defaultMaxPax ?? '',
    commissionType: props.package?.commissionType ?? 'PERCENT', commissionValue: props.package?.commissionValue ?? '0',
    commissionUnit: props.package?.commissionUnit ?? 'PER_TRAVELER',
});
const passengerPriceRows = [
    { label: 'Adult', field: 'listPrice' },
    { label: 'Child with Bed', field: 'childWithBedListPrice' },
    { label: 'Child without bed', field: 'childWithoutBedListPrice' },
    { label: 'Infant', field: 'infantListPrice' },
    { label: 'Single', field: 'singleListPrice' },
] as const;
const childPriceFields = ['childWithBedListPrice', 'childWithoutBedListPrice', 'infantListPrice', 'singleListPrice'] as const;
watch(() => form.listPrice, (value, previous) => {
    for (const field of childPriceFields) {
        if (form[field] === '' || (previous !== undefined && form[field] === previous)) {
            form[field] = value;
        }
    }
});
function save() {
    if (props.package) form.put(`/travel/packages/${props.package.id}`);
    else form.post('/travel/packages');
}
function archive() {
    if (props.package && window.confirm('Archive this package? Existing bookings will remain.')) router.delete(`/travel/packages/${props.package.id}`);
}
</script>

<template>
    <AtlasLayout :busy="form.processing">
        <div class="mx-auto max-w-4xl">
            <dl v-if="package" class="mt-5 grid gap-4 rounded-xl border border-slate-200 bg-white p-4 text-sm sm:grid-cols-2">
                <div><dt class="font-medium text-slate-500">Created by</dt><dd class="mt-1 text-slate-900">{{ package.createdBy || '—' }}</dd></div>
                <div><dt class="font-medium text-slate-500">Created at</dt><dd class="mt-1 text-slate-900">{{ displayDayMonthYear(package.created_at) || '—' }}</dd></div>
            </dl>
            <form novalidate class="mt-7 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" @submit.prevent="save">
                <p v-if="form.hasErrors" role="alert" class="mb-5 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">Please check the highlighted fields below and try again.</p>
                <div class="grid gap-5 sm:grid-cols-2">
                    <label class="text-sm font-medium text-slate-700">Code *<input v-model="form.code" maxlength="32" required :aria-invalid="!!form.errors.code" :aria-describedby="form.errors.code ? 'package-code-error' : undefined" :class="form.errors.code ? 'border-red-400 bg-red-50 focus:ring-red-200' : 'border-slate-300 focus:border-atlas-500 focus:ring-atlas-100'" class="mt-2 w-full rounded-xl border outline-none focus:ring-2 px-3 py-2.5"><span v-if="form.errors.code" id="package-code-error" class="mt-1.5 block text-xs font-normal text-red-600">{{ form.errors.code }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Package name *<input v-model="form.name" maxlength="120" required :aria-invalid="!!form.errors.name" :aria-describedby="form.errors.name ? 'package-name-error' : undefined" :class="form.errors.name ? 'border-red-400 bg-red-50 focus:ring-red-200' : 'border-slate-300 focus:border-atlas-500 focus:ring-atlas-100'" class="mt-2 w-full rounded-xl border outline-none focus:ring-2 px-3 py-2.5"><span v-if="form.errors.name" id="package-name-error" class="mt-1.5 block text-xs font-normal text-red-600">{{ form.errors.name }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Destination *<input v-model="form.destination" maxlength="160" required :aria-invalid="!!form.errors.destination" :aria-describedby="form.errors.destination ? 'package-destination-error' : undefined" :class="form.errors.destination ? 'border-red-400 bg-red-50 focus:ring-red-200' : 'border-slate-300 focus:border-atlas-500 focus:ring-atlas-100'" class="mt-2 w-full rounded-xl border outline-none focus:ring-2 px-3 py-2.5"><span v-if="form.errors.destination" id="package-destination-error" class="mt-1.5 block text-xs font-normal text-red-600">{{ form.errors.destination }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Region<input v-model="form.region" maxlength="100" :aria-invalid="!!form.errors.region" :aria-describedby="form.errors.region ? 'package-region-error' : undefined" :class="form.errors.region ? 'border-red-400 bg-red-50 focus:ring-red-200' : 'border-slate-300 focus:border-atlas-500 focus:ring-atlas-100'" class="mt-2 w-full rounded-xl border outline-none focus:ring-2 px-3 py-2.5"><span v-if="form.errors.region" id="package-region-error" class="mt-1.5 block text-xs font-normal text-red-600">{{ form.errors.region }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Days *<input v-model.number="form.durationDays" type="number" min="1" max="60" required :aria-invalid="!!form.errors.durationDays" :aria-describedby="form.errors.durationDays ? 'package-durationDays-error' : undefined" :class="form.errors.durationDays ? 'border-red-400 bg-red-50 focus:ring-red-200' : 'border-slate-300 focus:border-atlas-500 focus:ring-atlas-100'" class="mt-2 w-full rounded-xl border outline-none focus:ring-2 px-3 py-2.5"><span v-if="form.errors.durationDays" id="package-durationDays-error" class="mt-1.5 block text-xs font-normal text-red-600">{{ form.errors.durationDays }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Nights *<input v-model.number="form.durationNights" type="number" min="0" max="59" required :aria-invalid="!!form.errors.durationNights" :aria-describedby="form.errors.durationNights ? 'package-durationNights-error' : undefined" :class="form.errors.durationNights ? 'border-red-400 bg-red-50 focus:ring-red-200' : 'border-slate-300 focus:border-atlas-500 focus:ring-atlas-100'" class="mt-2 w-full rounded-xl border outline-none focus:ring-2 px-3 py-2.5"><span v-if="form.errors.durationNights" id="package-durationNights-error" class="mt-1.5 block text-xs font-normal text-red-600">{{ form.errors.durationNights }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Adult promotion price (MYR)<input v-model="form.promoPrice" type="number" step="0.01" min="0" :aria-invalid="!!form.errors.promoPrice" :aria-describedby="form.errors.promoPrice ? 'package-promoPrice-error' : undefined" :class="form.errors.promoPrice ? 'border-red-400 bg-red-50 focus:ring-red-200' : 'border-slate-300 focus:border-atlas-500 focus:ring-atlas-100'" class="mt-2 w-full rounded-xl border outline-none focus:ring-2 px-3 py-2.5"><span v-if="form.errors.promoPrice" id="package-promoPrice-error" class="mt-1.5 block text-xs font-normal text-red-600">{{ form.errors.promoPrice }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Minimum passengers<input v-model="form.defaultMinPax" type="number" min="1" :aria-invalid="!!form.errors.defaultMinPax" :aria-describedby="form.errors.defaultMinPax ? 'package-defaultMinPax-error' : undefined" :class="form.errors.defaultMinPax ? 'border-red-400 bg-red-50 focus:ring-red-200' : 'border-slate-300 focus:border-atlas-500 focus:ring-atlas-100'" class="mt-2 w-full rounded-xl border outline-none focus:ring-2 px-3 py-2.5"><span v-if="form.errors.defaultMinPax" id="package-defaultMinPax-error" class="mt-1.5 block text-xs font-normal text-red-600">{{ form.errors.defaultMinPax }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Maximum passengers<input v-model="form.defaultMaxPax" type="number" min="1" :aria-invalid="!!form.errors.defaultMaxPax" :aria-describedby="form.errors.defaultMaxPax ? 'package-defaultMaxPax-error' : undefined" :class="form.errors.defaultMaxPax ? 'border-red-400 bg-red-50 focus:ring-red-200' : 'border-slate-300 focus:border-atlas-500 focus:ring-atlas-100'" class="mt-2 w-full rounded-xl border outline-none focus:ring-2 px-3 py-2.5"><span v-if="form.errors.defaultMaxPax" id="package-defaultMaxPax-error" class="mt-1.5 block text-xs font-normal text-red-600">{{ form.errors.defaultMaxPax }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Commission type *<select v-model="form.commissionType" :aria-invalid="!!form.errors.commissionType" :aria-describedby="form.errors.commissionType ? 'package-commissionType-error' : undefined" :class="form.errors.commissionType ? 'border-red-400 bg-red-50 focus:ring-red-200' : 'border-slate-300 focus:border-atlas-500 focus:ring-atlas-100'" class="mt-2 w-full rounded-xl border outline-none focus:ring-2 bg-white px-3 py-2.5"><option value="PERCENT">Percentage</option><option value="FIXED">Fixed amount</option></select><span v-if="form.errors.commissionType" id="package-commissionType-error" class="mt-1.5 block text-xs font-normal text-red-600">{{ form.errors.commissionType }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Commission value *<input v-model="form.commissionValue" type="number" step="0.0001" min="0" required :aria-invalid="!!form.errors.commissionValue" :aria-describedby="form.errors.commissionValue ? 'package-commissionValue-error' : undefined" :class="form.errors.commissionValue ? 'border-red-400 bg-red-50 focus:ring-red-200' : 'border-slate-300 focus:border-atlas-500 focus:ring-atlas-100'" class="mt-2 w-full rounded-xl border outline-none focus:ring-2 px-3 py-2.5"><span v-if="form.errors.commissionValue" id="package-commissionValue-error" class="mt-1.5 block text-xs font-normal text-red-600">{{ form.errors.commissionValue }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Commission applies *<select v-model="form.commissionUnit" :aria-invalid="!!form.errors.commissionUnit" :aria-describedby="form.errors.commissionUnit ? 'package-commissionUnit-error' : undefined" :class="form.errors.commissionUnit ? 'border-red-400 bg-red-50 focus:ring-red-200' : 'border-slate-300 focus:border-atlas-500 focus:ring-atlas-100'" class="mt-2 w-full rounded-xl border outline-none focus:ring-2 bg-white px-3 py-2.5"><option value="PER_TRAVELER">Per traveller</option><option value="PER_BOOKING">Per booking</option></select><span v-if="form.errors.commissionUnit" id="package-commissionUnit-error" class="mt-1.5 block text-xs font-normal text-red-600">{{ form.errors.commissionUnit }}</span></label>
                </div>
                <section class="mt-6 overflow-hidden rounded-xl border border-slate-200" aria-labelledby="package-passenger-prices-title">
                    <div class="border-b border-slate-200 bg-slate-50 px-4 py-3">
                        <h2 id="package-passenger-prices-title" class="text-sm font-semibold text-slate-800">Passenger list prices (MYR)</h2>
                        <p class="mt-1 text-xs font-normal text-slate-500">Set the regular package price for each passenger category. New categories follow the adult list price until you change them.</p>
                    </div>
                    <div class="grid grid-cols-[minmax(0,1fr)_minmax(150px,.65fr)] gap-x-4 bg-white px-4 py-2 text-[11px] font-semibold uppercase tracking-wide text-slate-500"><span>Passenger type</span><span>List price (MYR)</span></div>
                    <div v-for="row in passengerPriceRows" :key="row.field" class="grid grid-cols-[minmax(0,1fr)_minmax(150px,.65fr)] items-center gap-x-4 border-t border-slate-100 px-4 py-2.5">
                        <label :for="`package-price-${row.field}`" class="text-sm font-medium text-slate-700">{{ row.label }}</label>
                        <div>
                            <input :id="`package-price-${row.field}`" v-model="form[row.field]" type="number" step="0.01" min="0" :required="row.field === 'listPrice'" :aria-invalid="!!form.errors[row.field]" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-atlas-500 focus:ring-2 focus:ring-atlas-100" :class="form.errors[row.field] ? 'border-red-400 bg-red-50 focus:ring-red-200' : ''">
                            <span v-if="form.errors[row.field]" class="mt-1 block text-xs font-normal text-red-600">{{ form.errors[row.field] }}</span>
                        </div>
                    </div>
                </section>
                <div class="mt-6 flex items-center justify-between border-t border-slate-200 pt-5">
                    <button v-if="editing && package?.active" type="button" class="text-sm font-medium text-red-600 hover:underline" @click="archive">Archive package</button><span v-else />
                    <button :disabled="form.processing" class="rounded-xl bg-atlas-500 px-5 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600 disabled:opacity-50">{{ form.processing ? 'Saving…' : 'Save package' }}</button>
                </div>
            </form>
        </div>
    </AtlasLayout>
</template>
