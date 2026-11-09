<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { nextTick, ref } from 'vue';
import Layout from './Layout.vue';

const props = defineProps<{
    operator: { name: string };
    agency: { id: string; name: string; code: string; active: boolean; createdAt: string; tin: string | null; brn: string | null; industryCode: string | null; baseCurrency: string };
    userCount: number;
    administrators: { id: string; name: string; email: string; active: boolean; membershipActive: boolean; invitationStatus: 'Pending' | 'Accepted' | 'Expired' | null }[];
}>();

const url = `/platform/agencies/${props.agency.id}`;
const editing = ref(false);
const editButton = ref<HTMLButtonElement | null>(null);
const editPanel = ref<HTMLElement | null>(null);
const profile = useForm({ name: props.agency.name, tin: props.agency.tin ?? '', brn: props.agency.brn ?? '', industryCode: props.agency.industryCode ?? '' });
const status = useForm({ active: props.agency.active });
const invitation = useForm<{ invitation?: string }>({});
const selectedAdministrator = ref<string | null>(null);
const fields = [
    { key: 'name', label: 'Agency name', max: 160 },
    { key: 'tin', label: 'Tax identification number', max: 80 },
    { key: 'brn', label: 'Business registration number', max: 80 },
    { key: 'industryCode', label: 'Industry code', max: 40 },
] as const;

async function startEditing(): Promise<void> {
    profile.defaults({ name: props.agency.name, tin: props.agency.tin ?? '', brn: props.agency.brn ?? '', industryCode: props.agency.industryCode ?? '' });
    profile.resetAndClearErrors();
    editing.value = true;
    await nextTick();
    editPanel.value?.querySelector('input')?.focus();
}

async function closeEditor(): Promise<void> {
    editing.value = false;
    await nextTick();
    editButton.value?.focus();
}

function saveProfile(): void {
    profile.patch(url, { preserveScroll: true, onSuccess: closeEditor });
}

function changeStatus(): void {
    if (props.agency.active && !window.confirm(`Suspend ${props.agency.name}? Agency users will lose workspace access until it is reactivated.`)) {
        return;
    }
    status.active = !props.agency.active;
    status.put(`${url}/status`, { preserveScroll: true });
}

function resendInvitation(id: string): void {
    selectedAdministrator.value = id;
    invitation.clearErrors();
    invitation.post(`${url}/administrators/${id}/invitation/resend`, { preserveScroll: true });
}
</script>

<template>
    <Head :title="`${agency.name} | Platform Owner`" />
    <Layout :operator="operator">
        <Link href="/platform" class="text-sm font-medium text-atlas-700 hover:underline">← All agencies</Link>
        <div class="mt-4 flex flex-wrap items-center justify-between gap-4">
            <div>
                <h1 class="text-3xl font-semibold tracking-tight">{{ agency.name }}</h1>
                <p class="mt-2 text-sm text-slate-600">{{ agency.code }} · Created {{ agency.createdAt.slice(0, 10) }} · {{ userCount }} {{ userCount === 1 ? 'user' : 'users' }}</p>
            </div>
            <div class="flex items-center gap-3">
                <span class="rounded-full px-3 py-1 text-sm font-medium" :class="agency.active ? 'bg-emerald-50 text-emerald-800' : 'bg-amber-50 text-amber-900'">{{ agency.active ? 'Active' : 'Suspended' }}</span>
                <button ref="editButton" type="button" :aria-expanded="editing" aria-controls="agency-profile" class="rounded-lg bg-atlas-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-800" @click="startEditing" :disabled="editing">Edit agency</button>
            </div>
        </div>
        <div class="mt-7 grid gap-5 lg:grid-cols-2">
            <section id="agency-profile" ref="editPanel" class="rounded-xl border border-slate-200 bg-white p-6">
                <h2 class="text-lg font-semibold">{{ editing ? 'Edit agency profile' : 'Agency profile' }}</h2>
                <p class="mt-2 text-sm text-slate-600">Agency code <span class="font-mono font-semibold">{{ agency.code }}</span> is fixed and used for sign-in.</p>
                <form v-if="editing" class="mt-4 space-y-4" @submit.prevent="saveProfile">
                    <div v-for="field in fields" :key="field.key">
                        <label :for="field.key" class="block text-sm font-medium">{{ field.label }}</label>
                        <input :id="field.key" v-model="profile[field.key]" :required="field.key === 'name'" :maxlength="field.max" class="mt-1 w-full rounded-lg border-slate-300 text-sm" />
                        <p v-if="profile.errors[field.key]" role="alert" class="mt-1 text-sm text-rose-700">{{ profile.errors[field.key] }}</p>
                    </div>
                    <div class="flex gap-3">
                        <button type="submit" :disabled="profile.processing" class="rounded-lg bg-atlas-700 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{{ profile.processing ? 'Saving…' : 'Save changes' }}</button>
                        <button type="button" :disabled="profile.processing" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold disabled:opacity-50" @click="closeEditor">Cancel</button>
                    </div>
                </form>
                <dl v-else class="mt-4 space-y-4 text-sm">
                    <div v-for="field in fields" :key="field.key">
                        <dt class="font-medium">{{ field.label }}</dt>
                        <dd class="mt-1 break-words text-slate-600">{{ agency[field.key] || '—' }}</dd>
                    </div>
                </dl>
            </section>
            <div class="space-y-5">
                <section class="rounded-xl border border-slate-200 bg-white p-6">
                    <h2 class="text-lg font-semibold">Administrators</h2>
                    <p v-if="!administrators.length" class="mt-3 text-sm text-slate-600">No administrators assigned.</p>
                    <ul v-else class="mt-2 divide-y divide-slate-100">
                        <li v-for="admin in administrators" :key="admin.id" class="flex flex-wrap justify-between gap-2 py-3 text-sm">
                            <div><p class="font-medium">{{ admin.name }}</p><p class="break-all text-slate-600">{{ admin.email }}</p></div>
                            <div class="space-y-1">
                                <p class="text-slate-600">{{ admin.active && admin.membershipActive ? 'Active account' : 'Inactive account' }}</p>
                                <p class="font-medium text-slate-700">{{ admin.invitationStatus ? `Invitation: ${admin.invitationStatus}` : 'No invitation on record' }}</p>
                                <button v-if="agency.active && !admin.active && (admin.invitationStatus === 'Pending' || admin.invitationStatus === 'Expired')" type="button" :disabled="invitation.processing" class="rounded-lg border border-slate-300 px-3 py-1.5 font-semibold text-atlas-700 hover:bg-slate-50 disabled:opacity-50" @click="resendInvitation(admin.id)">
                                    {{ invitation.processing && selectedAdministrator === admin.id ? 'Sending…' : 'Resend invitation' }}
                                </button>
                                <p v-if="selectedAdministrator === admin.id && invitation.errors.invitation" role="alert" class="text-rose-700">{{ invitation.errors.invitation }}</p>
                            </div>
                        </li>
                    </ul>
                </section>
                <section class="rounded-xl border border-slate-200 bg-white p-6">
                    <h2 class="text-lg font-semibold">Workspace access</h2>
                    <p class="mb-4 mt-1 text-sm text-slate-600">Suspension pauses workspace access. Accounts, memberships and business records are retained.</p>
                    <button type="button" :disabled="status.processing" class="rounded-lg border px-4 py-2 text-sm font-semibold disabled:opacity-50" :class="agency.active ? 'border-amber-300 text-amber-900 hover:bg-amber-50' : 'border-emerald-300 text-emerald-900 hover:bg-emerald-50'" @click="changeStatus">{{ agency.active ? 'Suspend agency' : 'Reactivate agency' }}</button>
                    <p v-if="status.errors.active" role="alert" class="mt-2 text-sm text-rose-700">{{ status.errors.active }}</p>
                </section>
            </div>
        </div>
    </Layout>
</template>
