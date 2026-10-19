<script setup lang="ts">
import { Link, router, useForm } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';

const props = defineProps<{ traveler: { id: string; name: string; email: string | null; phone: string | null; notes: string | null } | null }>();
const form = useForm({
    name: props.traveler?.name ?? '',
    email: props.traveler?.email ?? '',
    phone: props.traveler?.phone ?? '',
    notes: props.traveler?.notes ?? '',
});

function save() {
    if (props.traveler) form.put(`/travel/travellers/${props.traveler.id}`);
    else form.post('/travel/travellers');
}

function remove() {
    if (props.traveler && window.confirm('Remove this traveller?')) router.delete(`/travel/travellers/${props.traveler.id}`);
}
</script>

<template>
    <AtlasLayout>
        <div class="mx-auto max-w-3xl">
            <Link href="/modules/travel/travellers" class="text-sm font-medium text-atlas-600">← Travellers</Link>
            <h1 class="mt-3 text-3xl font-semibold text-slate-950">{{ traveler ? 'Edit traveller' : 'New traveller' }}</h1>
            <form class="mt-7 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" @submit.prevent="save">
                <div class="grid gap-5 sm:grid-cols-2">
                    <label class="text-sm font-medium text-slate-700">Full name *<input v-model="form.name" required maxlength="160" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"><span v-if="form.errors.name" class="mt-1 block text-red-600">{{ form.errors.name }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Phone<input v-model="form.phone" type="tel" maxlength="30" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"><span v-if="form.errors.phone" class="mt-1 block text-red-600">{{ form.errors.phone }}</span></label>
                    <label class="text-sm font-medium text-slate-700 sm:col-span-2">Email<input v-model="form.email" type="email" maxlength="255" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"><span v-if="form.errors.email" class="mt-1 block text-red-600">{{ form.errors.email }}</span></label>
                    <label class="text-sm font-medium text-slate-700 sm:col-span-2">Notes<textarea v-model="form.notes" rows="4" maxlength="10000" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"></textarea></label>
                </div>
                <p v-if="form.errors.traveler" class="mt-4 text-sm text-red-600">{{ form.errors.traveler }}</p>
                <div class="mt-6 flex items-center justify-between gap-3 border-t border-slate-200 pt-5">
                    <button v-if="traveler" type="button" class="text-sm font-medium text-red-600 hover:underline" @click="remove" aria-label="Delete traveller" title="Delete traveller"><svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" class="size-4"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h12M8 6V4h4v2m-7 0 .6 10h6.8L13 6m-4 3v4m2-4v4"/></svg></button><span v-else />
                    <button :disabled="form.processing" type="submit" class="rounded-xl bg-atlas-500 px-5 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600 disabled:opacity-50">Save traveller</button>
                </div>
            </form>
        </div>
    </AtlasLayout>
</template>
