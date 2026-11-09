<script setup lang="ts">
import ActionIcon from '../../Components/ActionIcon.vue';
import { computed, ref, watch } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import type { SharedPageProps } from '../../types';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';

interface AccessRecord {
    id: number | string; name: string; email?: string; active?: boolean; display_name?: string;
    description?: string; users_count?: number; permissions_count?: number; roles_count?: number;
    assigned_role?: { display_name: string } | null;
}
const props = withDefaults(defineProps<{ section: 'users' | 'roles' | 'permissions'; search: string; canManage?: boolean; records: { data: AccessRecord[]; total: number; prev_page_url: string | null; next_page_url: string | null } }>(), { canManage: undefined });
const title = computed(() => props.section.charAt(0).toUpperCase() + props.section.slice(1));
const singular = computed(() => props.section === 'users' ? 'user' : props.section === 'roles' ? 'role' : 'permission');
const search = ref(props.search);
watch(() => props.search, (search) => { search.value = search; });
const page = usePage<SharedPageProps>();
const canManage = computed(() => props.canManage ?? page.props.atlas.permissions?.includes(`users.${props.section}.manage`) ?? false);
const sections = computed(() => ['users', 'roles', 'permissions'].filter(section => page.props.atlas.permissions?.some(permission => permission === `users.${section}.view` || permission === `users.${section}.manage`)));
function removeRecord(record: AccessRecord): void {
    if (props.section === 'users' || !window.confirm(`Delete ${record.display_name ?? record.name}?`)) return;
    router.delete(`/users/${props.section}/${record.id}`, { preserveScroll: true });
}
</script>

<template>
    <AtlasLayout>
        <header class="mb-6 flex flex-wrap items-end justify-between gap-4">
            <div><p class="text-sm font-medium text-atlas-600">User administration</p><h1 class="mt-2 text-3xl font-semibold text-slate-950">{{ title }}</h1><p class="mt-2 text-sm text-slate-500">{{ section === 'users' ? 'Manage your company’s accounts and assign one role to each user.' : section === 'roles' ? 'Manage your agency’s roles and the permissions each role grants.' : 'Manage your agency’s permission catalogue and role assignments.' }}</p></div>
            <Link v-if="canManage" :href="`/users/${section}/create`" class="rounded-xl bg-atlas-600 px-5 py-3 text-sm font-semibold text-white shadow-sm hover:bg-atlas-700">Add {{ singular }}</Link>
        </header>
        <nav class="mb-5 flex gap-2" aria-label="User administration"><Link v-for="item in sections" :key="item" :href="`/users/${item}`" class="rounded-lg px-4 py-2 text-sm font-semibold capitalize" :class="section === item ? 'bg-atlas-100 text-atlas-800' : 'text-slate-500 hover:bg-slate-100'">{{ item }}</Link></nav>
        <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <form class="flex flex-wrap items-center gap-3 border-b border-slate-200 p-5" @submit.prevent="router.get(`/users/${section}`, { search }, { preserveState: true, replace: true })">
                <label for="access-search" class="sr-only">Search {{ title }}</label><input id="access-search" v-model="search" type="search" maxlength="100" :placeholder="`Search ${section}…`" class="w-full rounded-xl border border-slate-300 px-4 py-2.5 text-sm sm:max-w-sm"><button class="rounded-xl border border-slate-300 px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">Search</button>
                <button v-if="search || props.search" type="button" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="search = ''; router.get(`/users/${section}`, { search: '' }, { preserveState: true, replace: true })">Clear</button><p class="ml-auto text-xs text-slate-500">{{ records.total }} records</p>
            </form>
            <div class="overflow-x-auto"><table class="min-w-full text-left text-sm">
                <thead class="bg-slate-50 text-slate-500"><tr><th class="px-5 py-3">Name</th><th class="px-5 py-3">{{ section === 'users' ? 'Email' : 'Key' }}</th><th class="px-5 py-3">{{ section === 'users' ? 'Role' : section === 'roles' ? 'Permissions' : 'Roles' }}</th><th v-if="section !== 'permissions'" class="px-5 py-3">{{ section === 'users' ? 'Status' : 'Users' }}</th><th class="px-5 py-3">Action</th></tr></thead>
                <tbody class="divide-y divide-slate-100"><tr v-for="record in records.data" :key="record.id" class="hover:bg-slate-50/60"><td class="px-5 py-4 font-semibold text-slate-900"><Link v-if="section === 'users'" :href="`/users/users/${record.id}`" class="hover:underline">{{ record.name }}</Link><template v-else>{{ record.display_name ?? record.name }}</template></td><td class="px-5 py-4 text-slate-500" :class="section !== 'users' ? 'font-mono text-xs' : ''">{{ section === 'users' ? record.email : record.name }}</td><td class="px-5 py-4">{{ section === 'users' ? record.assigned_role?.display_name ?? 'Unassigned' : section === 'roles' ? record.permissions_count : record.roles_count }}</td><td v-if="section !== 'permissions'" class="px-5 py-4"><span v-if="section === 'users'" class="rounded-full px-2.5 py-1 text-xs font-semibold" :class="record.active ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500'">{{ record.active ? 'Active' : 'Inactive' }}</span><span v-else>{{ record.users_count }}</span></td><td class="px-5 py-4"><Link v-if="canManage" :href="`/users/${section}/${record.id}/edit`" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Edit" title="Edit"><ActionIcon name="edit" /></Link><button v-if="canManage && section !== 'users'" type="button" class="ml-1 inline-flex size-8 items-center justify-center rounded-lg text-red-600 hover:bg-red-50" aria-label="Delete" title="Delete" @click="removeRecord(record)"><ActionIcon name="delete" /></button></td></tr><tr v-if="!records.data.length"><td :colspan="section === 'permissions' ? 4 : 5" class="px-5 py-12 text-center text-slate-500">No {{ section }} found.</td></tr></tbody>
            </table></div>
            <div class="flex justify-between border-t border-slate-200 px-5 py-4 text-sm"><Link v-if="records.prev_page_url" :href="records.prev_page_url" class="font-medium text-atlas-700">← Previous</Link><span v-else /><Link v-if="records.next_page_url" :href="records.next_page_url" class="font-medium text-atlas-700">Next →</Link></div>
        </section>
    </AtlasLayout>
</template>
