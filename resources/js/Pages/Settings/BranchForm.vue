<script setup lang="ts">
import { computed } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';

interface Branch { id: string; code: string; name: string; isHeadOffice: boolean; active: boolean; phone: string | null; email: string | null; address: string | null }
const props = defineProps<{ branch: Branch | null }>();
const editing = computed(() => props.branch !== null);
const form = useForm({
    code: props.branch?.code ?? '', name: props.branch?.name ?? '', isHeadOffice: props.branch?.isHeadOffice ?? false,
    active: props.branch?.active ?? true, phone: props.branch?.phone ?? '', email: props.branch?.email ?? '', address: props.branch?.address ?? '',
});
function save() {
    if (props.branch) form.put(`/settings/branches/${props.branch.id}`);
    else form.post('/settings/branches');
}
function archive() {
    if (props.branch && window.confirm('Archive this branch? Its employee history will remain.')) router.delete(`/settings/branches/${props.branch.id}`);
}
</script>

<template>
    <AtlasLayout>
        <div class="mx-auto max-w-3xl">
            <Link href="/modules/settings/branches" class="text-sm font-medium text-atlas-600">← Branches</Link>
            <h1 class="mt-3 text-3xl font-semibold text-slate-950">{{ editing ? 'Edit branch' : 'New branch' }}</h1>
            <form class="mt-7 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" @submit.prevent="save">
                <div class="grid gap-5 sm:grid-cols-2">
                    <label class="text-sm font-medium text-slate-700">Code *<input v-model="form.code" maxlength="32" required class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"><span v-if="form.errors.code" class="mt-1 block text-red-600">{{ form.errors.code }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Branch name *<input v-model="form.name" maxlength="150" required class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"><span v-if="form.errors.name" class="mt-1 block text-red-600">{{ form.errors.name }}</span></label>
                    <label class="text-sm font-medium text-slate-700">Phone<input v-model="form.phone" maxlength="40" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"></label>
                    <label class="text-sm font-medium text-slate-700">Email<input v-model="form.email" type="email" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"></label>
                    <label class="text-sm font-medium text-slate-700 sm:col-span-2">Address<textarea v-model="form.address" maxlength="1000" rows="3" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2.5"></textarea></label>
                    <label class="flex items-center gap-3 text-sm font-medium text-slate-700"><input v-model="form.isHeadOffice" type="checkbox" class="size-4 accent-atlas-500">Head office</label>
                    <label class="flex items-center gap-3 text-sm font-medium text-slate-700"><input v-model="form.active" type="checkbox" class="size-4 accent-atlas-500">Active</label>
                </div>
                <p v-if="form.errors.branch" class="mt-4 text-sm text-red-600">{{ form.errors.branch }}</p>
                <div class="mt-6 flex items-center justify-between border-t border-slate-200 pt-5">
                    <button v-if="editing && !branch?.isHeadOffice" type="button" class="text-sm font-medium text-red-600 hover:underline" @click="archive">Archive branch</button><span v-else />
                    <button :disabled="form.processing" class="rounded-xl bg-atlas-500 px-5 py-2.5 text-sm font-semibold text-white hover:bg-atlas-600 disabled:opacity-50">Save branch</button>
                </div>
            </form>
        </div>
    </AtlasLayout>
</template>
