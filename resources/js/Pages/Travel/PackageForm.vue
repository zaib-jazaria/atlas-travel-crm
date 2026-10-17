<script setup lang="ts">
import { computed } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';

interface Package {
    id: string; code: string; name: string; destination: string; region: string | null;
    durationDays: number; durationNights: number; listPrice: string; promoPrice: string | null;
    defaultMinPax: number | null; defaultMaxPax: number | null; commissionType: string;
    commissionValue: string; commissionUnit: string; active: boolean;
}
const props = defineProps<{ package: Package | null }>();
const editing = computed(() => props.package !== null);
const form = useForm({
    code: props.package?.code ?? '', name: props.package?.name ?? '', destination: props.package?.destination ?? '', region: props.package?.region ?? '',
    durationDays: props.package?.durationDays ?? 8, durationNights: props.package?.durationNights ?? 7,
    listPrice: props.package?.listPrice ?? '', promoPrice: props.package?.promoPrice ?? '',
    defaultMinPax: props.package?.defaultMinPax ?? '', defaultMaxPax: props.package?.defaultMaxPax ?? '',
    commissionType: props.package?.commissionType ?? 'PERCENT', commissionValue: props.package?.commissionValue ?? '0',
    commissionUnit: props.package?.commissionUnit ?? 'PER_TRAVELER',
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
    <AtlasLayout>
        <div class="mx-auto max-w-4xl">
            <Link href="/modules/travel/packages" class="text-sm font-medium text-atlas-600">← Packages</Link>
            <h1 class="mt-3 text-3xl font-semibold text-slate-950">{{ editing ? 'Edit package' : 'New package' }}</h1>
            <form class="mt-7 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" @submit.prevent="save">
                <div class="grid gap-5 sm:grid-cols-2">
                    <label class="text-sm font-medium text-slate-700">Code *<input v-model="form.code" maxlength="32" required class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"><span v-if="form.errors.code" class="mt-1 block text-red-600">{{ form.errors.code }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Package name *<input v-model="form.name" maxlength="120" required class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"><span v-if="form.errors.name" class="mt-1 block text-red-600">{{ form.errors.name }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Destination *<input v-model="form.destination" maxlength="160" required class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"><span v-if="form.errors.destination" class="mt-1 block text-red-600">{{ form.errors.destination }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Region<input v-model="form.region" maxlength="100" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"></label>
                    <label class="text-sm font-medium text-slate-700">Days<input v-model.number="form.durationDays" type="number" min="1" max="60" required class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"></label>
                    <label class="text-sm font-medium text-slate-700">Nights<input v-model.number="form.durationNights" type="number" min="0" max="59" required class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"></label>
                    <label class="text-sm font-medium text-slate-700">Regular price (MYR) *<input v-model="form.listPrice" type="number" step="0.01" min="0" required class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"><span v-if="form.errors.listPrice" class="mt-1 block text-red-600">{{ form.errors.listPrice }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Promotion price (MYR)<input v-model="form.promoPrice" type="number" step="0.01" min="0" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"><span v-if="form.errors.promoPrice" class="mt-1 block text-red-600">{{ form.errors.promoPrice }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Minimum passengers<input v-model="form.defaultMinPax" type="number" min="1" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"></label>
                    <label class="text-sm font-medium text-slate-700">Maximum passengers<input v-model="form.defaultMaxPax" type="number" min="1" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"><span v-if="form.errors.defaultMaxPax" class="mt-1 block text-red-600">{{ form.errors.defaultMaxPax }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Commission type<select v-model="form.commissionType" class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5"><option value="PERCENT">Percentage</option><option value="FIXED">Fixed amount</option></select></label>
                    <label class="text-sm font-medium text-slate-700">Commission value<input v-model="form.commissionValue" type="number" step="0.0001" min="0" required class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"></label>
                    <label class="text-sm font-medium text-slate-700">Commission applies<select v-model="form.commissionUnit" class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5"><option value="PER_TRAVELER">Per traveller</option><option value="PER_BOOKING">Per booking</option></select></label>
                </div>
                <div class="mt-6 flex items-center justify-between border-t border-slate-200 pt-5">
                    <button v-if="editing && package?.active" type="button" class="text-sm font-medium text-red-600 hover:underline" @click="archive">Archive package</button><span v-else />
                    <button :disabled="form.processing" class="rounded-xl bg-atlas-500 px-5 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600 disabled:opacity-50">Save package</button>
                </div>
            </form>
        </div>
    </AtlasLayout>
</template>
