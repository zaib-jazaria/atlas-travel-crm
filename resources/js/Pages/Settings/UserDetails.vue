<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/TravelFormLayout.vue';

defineProps<{
    record: {
        name: string;
        email: string;
        active: boolean;
        assigned_role: { display_name: string } | null;
    };
}>();
</script>

<template>
    <AtlasLayout>
        <div class="mx-auto max-w-4xl">
            <Link href="/users/users" class="text-sm font-semibold text-atlas-700">← Users</Link>
            <section class="mt-7 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm sm:p-8">
                <h1 class="text-2xl font-semibold text-slate-950">{{ record.name }}</h1>
                <dl class="mt-6 grid gap-5 text-sm sm:grid-cols-3">
                    <div><dt class="font-medium text-slate-500">Email</dt><dd class="mt-1 break-all">{{ record.email }}</dd></div>
                    <div><dt class="font-medium text-slate-500">Role</dt><dd class="mt-1">{{ record.assigned_role?.display_name ?? 'Unassigned' }}</dd></div>
                    <div><dt class="font-medium text-slate-500">Status</dt><dd class="mt-1">{{ record.active ? 'Active' : 'Inactive' }}</dd></div>
                </dl>
            </section>
        </div>
    </AtlasLayout>
</template>
