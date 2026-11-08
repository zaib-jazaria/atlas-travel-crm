<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/TravelFormLayout.vue';

interface Choice { id: number; name: string; display_name: string }
interface AccessRecord { id: number | string; name: string; email?: string; role_id?: number; active?: boolean; display_name?: string; description?: string | null; permission_ids?: number[]; role_ids?: number[] }
const props = defineProps<{ section: 'users' | 'roles' | 'permissions'; record: AccessRecord | null; roles: Choice[]; permissions: Choice[]; employees?: { id: string; employeeNo: string; fullName: string; email: string | null }[] }>();
const creatingUser = computed(() => props.section === 'users' && props.record === null);
const singular = computed(() => props.section === 'users' ? 'user' : props.section === 'roles' ? 'role' : 'permission');
const builtInRole = computed(() => props.section === 'roles' && ['TICKETING', 'ACCOUNTANT', 'HR', 'ADMIN'].includes(props.record?.name ?? ''));
const fullAccessRole = computed(() => props.section === 'roles' && ['ADMIN'].includes(props.record?.name ?? ''));
const form = useForm({
    employee_id: '',
    name: props.record?.name ?? '', email: props.record?.email ?? '', role_id: props.record?.role_id ?? '', active: props.record?.active ?? true,
    display_name: props.record?.display_name ?? '', description: props.record?.description ?? '',
    permission_ids: props.record?.permission_ids ?? [] as number[],
    role_ids: props.record?.role_ids ?? props.roles.filter(role => ['ADMIN'].includes(role.name)).map(role => role.id),
});
const selectedEmployee = computed(() => props.employees?.find(employee => employee.id === form.employee_id));
watch(selectedEmployee, (employee) => {
    if (!creatingUser.value) return;
    form.name = employee?.fullName ?? '';
    form.email = employee?.email ?? '';
}, { immediate: true });
const permissionSearch = ref('');
const permissionGroups = computed(() => {
    const groups: Record<string, Choice[]> = {};
    for (const permission of props.permissions) {
        if (!`${permission.name} ${permission.display_name}`.toLowerCase().includes(permissionSearch.value.toLowerCase())) continue;
        const group = permission.name.includes('.') ? permission.name.split('.')[0] : 'General';
        (groups[group] ??= []).push(permission);
    }
    return groups;
});
function fieldClass(field: keyof typeof form.errors): string {
    return form.errors[field] ? 'border-red-400 bg-red-50 focus:ring-red-200' : 'border-slate-300 focus:border-atlas-500 focus:ring-atlas-100';
}
function save() {
    if (props.record) form.put(`/users/${props.section}/${props.record.id}`);
    else form.post(`/users/${props.section}`);
}
function selectGroup(permissions: Choice[], selected: boolean) {
    const ids = permissions.map(permission => permission.id);
    form.permission_ids = selected ? [...new Set([...form.permission_ids, ...ids])] : form.permission_ids.filter(id => !ids.includes(id));
}
</script>

<template>
    <AtlasLayout :busy="form.processing">
        <div class="mx-auto max-w-4xl"><Link :href="`/users/${section}`" class="text-sm font-semibold capitalize text-atlas-700">← {{ section }}</Link>
            <form novalidate class="mt-7 space-y-6 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm sm:p-8" @submit.prevent="save">
                <div v-if="form.hasErrors" role="alert" class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">Please check the highlighted fields below.<p v-for="(message, field) in form.errors" :key="field" class="mt-1">{{ message }}</p></div>
                <div class="grid gap-5 sm:grid-cols-2">
                    <label v-if="creatingUser" class="text-sm font-medium text-slate-700 sm:col-span-2">Employee code *<select v-model="form.employee_id" :aria-invalid="!!form.errors.employee_id" :class="fieldClass('employee_id')" class="mt-2 w-full rounded-xl border bg-white px-3 py-2.5"><option value="">Select an employee code</option><option v-for="employee in employees" :key="employee.id" :value="employee.id">{{ employee.employeeNo }}</option></select><span v-if="form.errors.employee_id" class="mt-1.5 block text-xs text-red-600">{{ form.errors.employee_id }}</span><span v-if="!employees?.length" class="mt-1 block text-xs text-slate-500">No unlinked employees available. Add an employee in HR first.</span><span v-else-if="form.employee_id &amp;&amp; !form.email" class="mt-1 block text-xs text-red-600">Add an email to this employee in HR before sending an invitation.</span></label>
                    <label class="text-sm font-medium text-slate-700">{{ section === 'users' ? 'Full name' : 'Key' }} *<input :value="creatingUser ? selectedEmployee?.fullName ?? '' : form.name" @input="form.name = ($event.target as HTMLInputElement).value" :readonly="builtInRole || creatingUser" :aria-invalid="!!form.errors.name" :class="fieldClass('name')" class="mt-2 w-full rounded-xl border px-3 py-2.5 outline-none focus:ring-2 read-only:bg-slate-50"><span v-if="form.errors.name" class="mt-1.5 block text-xs text-red-600">{{ form.errors.name }}</span><span v-if="section !== 'users'" class="mt-1 block text-xs font-normal text-slate-400">{{ section === 'roles' ? 'Example: SALES_TEAM' : 'Example: travel.packages.view' }}</span></label>
                    <template v-if="section === 'users'">
                        <label class="text-sm font-medium text-slate-700">Email *<input :value="creatingUser ? selectedEmployee?.email ?? '' : form.email" @input="form.email = ($event.target as HTMLInputElement).value" type="email" autocomplete="off" :readonly="creatingUser" :aria-invalid="!!form.errors.email" :class="fieldClass('email')" class="mt-2 w-full rounded-xl border px-3 py-2.5 outline-none focus:ring-2 read-only:bg-slate-50"><span v-if="form.errors.email" class="mt-1.5 block text-xs text-red-600">{{ form.errors.email }}</span></label>
                        <label class="text-sm font-medium text-slate-700">Role *<select v-model="form.role_id" :aria-invalid="!!form.errors.role_id" :class="fieldClass('role_id')" class="mt-2 w-full rounded-xl border bg-white px-3 py-2.5 outline-none focus:ring-2"><option value="">Select a role</option><option v-for="role in roles" :key="role.id" :value="role.id">{{ role.display_name }}</option></select><span v-if="form.errors.role_id" class="mt-1.5 block text-xs text-red-600">{{ form.errors.role_id }}</span></label>
                        <label v-if="record" class="flex items-center gap-3 self-center pt-5 text-sm font-medium"><input v-model="form.active" type="checkbox" class="size-4 accent-atlas-600">Active account</label>
                    </template>
                    <template v-else>
                        <label class="text-sm font-medium text-slate-700">Display name *<input v-model="form.display_name" :aria-invalid="!!form.errors.display_name" :class="fieldClass('display_name')" class="mt-2 w-full rounded-xl border px-3 py-2.5 outline-none focus:ring-2"><span v-if="form.errors.display_name" class="mt-1.5 block text-xs text-red-600">{{ form.errors.display_name }}</span></label>
                        <label class="text-sm font-medium text-slate-700 sm:col-span-2">Description<textarea v-model="form.description" rows="3" :class="fieldClass('description')" class="mt-2 w-full rounded-xl border px-3 py-2.5 outline-none focus:ring-2"></textarea><span v-if="form.errors.description" class="mt-1.5 block text-xs text-red-600">{{ form.errors.description }}</span></label>
                    </template>
                </div>
                <section v-if="section === 'roles'" class="border-t border-slate-200 pt-6"><div class="flex flex-wrap items-center justify-between gap-3"><div><h2 class="text-lg font-semibold">Permissions</h2><p class="mt-1 text-sm text-slate-500">{{ fullAccessRole ? 'All permissions are enabled for Admin. To change grants for another role, open that role from the Roles list.' : `${form.permission_ids.length} permissions selected` }}</p></div><input v-model="permissionSearch" type="search" aria-label="Filter permissions" placeholder="Filter permissions…" class="rounded-xl border border-slate-300 px-3 py-2 text-sm"><button v-if="permissionSearch" type="button" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="permissionSearch = ''">Clear</button></div>
                    <div v-for="(permissionsInGroup, group) in permissionGroups" :key="group" class="mt-4 rounded-xl border border-slate-200 p-4"><div class="mb-3 flex items-center justify-between"><h3 class="text-sm font-semibold capitalize text-slate-800">{{ group }}</h3><div v-if="!fullAccessRole" class="flex gap-3 text-xs font-semibold text-atlas-700"><button type="button" class="cursor-pointer" @click="selectGroup(permissionsInGroup, true)">Select all</button><button type="button" class="cursor-pointer" @click="selectGroup(permissionsInGroup, false)">Clear</button></div></div><div class="grid gap-3 sm:grid-cols-2"><label v-for="permission in permissionsInGroup" :key="permission.id" class="flex items-start gap-2.5 text-sm text-slate-600"><input v-model="form.permission_ids" type="checkbox" :value="permission.id" :disabled="fullAccessRole" class="mt-0.5 size-4 shrink-0 accent-atlas-600"><span>{{ permission.display_name }}<span class="mt-0.5 block font-mono text-[10px] text-slate-400">{{ permission.name }}</span></span></label></div></div><p v-if="form.errors.permission_ids" class="mt-2 text-xs text-red-600">{{ form.errors.permission_ids }}</p>
                </section>
                <section v-if="section === 'permissions'" class="border-t border-slate-200 pt-6"><h2 class="text-lg font-semibold">Assigned roles</h2><p class="mt-1 text-sm text-slate-500">Admin is always included.</p><div class="mt-4 grid gap-3 sm:grid-cols-2"><label v-for="role in roles" :key="role.id" class="flex items-center gap-3 rounded-xl border border-slate-200 p-3 text-sm"><input v-model="form.role_ids" :value="role.id" :disabled="['ADMIN'].includes(role.name)" type="checkbox" class="size-4 accent-atlas-600">{{ role.display_name }}</label></div><p v-if="form.errors.role_ids" class="mt-2 text-xs text-red-600">{{ form.errors.role_ids }}</p></section>
                <footer class="flex justify-end gap-3 pt-5" :class="creatingUser ? '' : 'border-t border-slate-200'"><Link :href="`/users/${section}`" class="rounded-xl border border-slate-300 px-5 py-2.5 text-sm font-semibold text-slate-600">Cancel</Link><button :disabled="form.processing || (creatingUser &amp;&amp; (!form.employee_id || !form.email))" class="rounded-xl bg-atlas-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-atlas-700 disabled:opacity-50">{{ form.processing ? (creatingUser ? 'Sending…' : 'Saving…') : creatingUser ? 'Send request' : 'Save ' + singular }}</button></footer>
            </form>
        </div>
    </AtlasLayout>
</template>
