<script setup lang="ts">
import { ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import Layout from './Layout.vue';

type Agency = { id: string; name: string; code: string; active: boolean; createdAt: string };

defineProps<{
    operator: { name: string };
    counts: { total: number; active: number; suspended: number };
    recent: Agency[];
    agencies: { data: Agency[]; prev_page_url: string | null; next_page_url: string | null; current_page: number; last_page: number };
}>();

const showCreate = ref(false);
const form = useForm({ name: '', code: '', admin_name: '', admin_email: '' });
const fields = [
    { key: 'name', label: 'Agency name', type: 'text', max: 160 },
    { key: 'code', label: 'Agency code', type: 'text', max: 100 },
    { key: 'admin_name', label: 'Administrator name', type: 'text', max: 160 },
    { key: 'admin_email', label: 'Administrator email', type: 'email', max: 255 },
] as const;
</script>

<template>
    <Head title="Agencies | Platform Owner" />
    <Layout :operator="operator">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <h1 class="text-3xl font-semibold tracking-tight">Agencies</h1>
                <p class="mt-2 text-sm text-slate-600">Create workspaces and manage agency access.</p>
            </div>
            <button type="button" :aria-expanded="showCreate" aria-controls="create-agency" class="rounded-lg bg-atlas-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-800" @click="showCreate = !showCreate">{{ showCreate ? 'Close form' : 'Create agency' }}</button>
        </div>

        <section v-if="showCreate" id="create-agency" class="mt-6 rounded-xl border border-slate-200 bg-white p-6">
            <h2 class="text-lg font-semibold">Create an agency</h2>
            <p class="mt-1 text-sm text-slate-600">The first administrator receives an email to set their password. Users enter the agency code when signing in.</p>
            <form class="mt-5 grid gap-4 sm:grid-cols-2" @submit.prevent="form.post('/platform/agencies')">
                <div v-for="field in fields" :key="field.key">
                    <label :for="field.key" class="block text-sm font-medium">{{ field.label }}</label>
                    <input :id="field.key" v-model="form[field.key]" :type="field.type" :maxlength="field.max" required
                        :aria-invalid="form.errors[field.key] ? true : undefined"
                        :aria-describedby="form.errors[field.key] ? `${field.key}-error` : undefined"
                        class="mt-1.5 block w-full rounded-lg border border-slate-400 bg-slate-50 px-3 py-2.5 text-sm text-slate-900 focus:border-atlas-700 focus:bg-white focus:ring-2 focus:ring-atlas-700"
                    />
                    <p v-if="form.errors[field.key]" :id="`${field.key}-error`" role="alert" class="mt-1 text-sm text-rose-700">{{ form.errors[field.key] }}</p>
                </div>
                <div class="sm:col-span-2">
                    <button type="submit" :disabled="form.processing" class="rounded-lg bg-atlas-700 px-4 py-2.5 text-sm font-semibold text-white disabled:opacity-50">{{ form.processing ? 'Creating…' : 'Create and invite administrator' }}</button>
                </div>
            </form>
        </section>

        <dl class="mt-7 grid gap-4 sm:grid-cols-3">
            <div v-for="stat in [{ label: 'Total agencies', count: counts.total }, { label: 'Active agencies', count: counts.active }, { label: 'Suspended agencies', count: counts.suspended }]" :key="stat.label" class="rounded-xl border border-slate-200 bg-white p-5">
                <dt class="text-sm font-medium text-slate-600">{{ stat.label }}</dt>
                <dd class="mt-2 text-3xl font-semibold tabular-nums">{{ stat.count }}</dd>
            </div>
        </dl>

        <section class="mt-7 rounded-xl border border-slate-200 bg-white p-5">
            <h2 class="text-base font-semibold">Recently created</h2>
            <p v-if="!recent.length" class="mt-2 text-sm text-slate-500">No agencies yet.</p>
            <ul v-else class="mt-3 flex flex-wrap gap-2">
                <li v-for="agency in recent" :key="agency.id">
                    <Link :href="`/platform/agencies/${agency.id}`" class="inline-flex rounded-lg bg-slate-100 px-3 py-2 text-sm font-medium hover:bg-atlas-50">{{ agency.name }} <span class="ml-2 text-slate-500">{{ agency.createdAt.slice(0, 10) }}</span></Link>
                </li>
            </ul>
        </section>

        <section class="mt-7 overflow-hidden rounded-xl border border-slate-200 bg-white">
            <h2 class="border-b border-slate-200 px-5 py-4 text-base font-semibold">All agencies</h2>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="bg-slate-50 text-slate-600"><tr><th class="p-4">Agency</th><th class="p-4">Code</th><th class="p-4">Status</th><th class="p-4">Created</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr v-for="agency in agencies.data" :key="agency.id">
                            <td class="p-4"><Link :href="`/platform/agencies/${agency.id}`" class="font-semibold text-atlas-700 hover:underline">{{ agency.name }}</Link></td>
                            <td class="p-4 font-mono text-xs">{{ agency.code }}</td>
                            <td class="p-4"><span class="rounded-full px-2.5 py-1 text-xs font-medium" :class="agency.active ? 'bg-emerald-50 text-emerald-800' : 'bg-amber-50 text-amber-900'">{{ agency.active ? 'Active' : 'Suspended' }}</span></td>
                            <td class="whitespace-nowrap p-4">{{ agency.createdAt.slice(0, 10) }}</td>
                        </tr>
                        <tr v-if="!agencies.data.length"><td colspan="4" class="p-6 text-center text-slate-500">No agencies to display.</td></tr>
                    </tbody>
                </table>
            </div>
            <nav v-if="agencies.last_page > 1" aria-label="Agency list pages" class="flex items-center justify-between border-t border-slate-200 p-4 text-sm">
                <span class="text-slate-600">Page {{ agencies.current_page }} of {{ agencies.last_page }}</span>
                <div class="flex gap-4 text-atlas-700">
                    <Link v-if="agencies.prev_page_url" :href="agencies.prev_page_url">Previous</Link>
                    <Link v-if="agencies.next_page_url" :href="agencies.next_page_url">Next</Link>
                </div>
            </nav>
        </section>
    </Layout>
</template>
