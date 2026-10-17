<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';

type Reminder = { id: string; kind: string; title: string; detail: string | null; targetType: string; targetId: string; dueAt: string };
defineProps<{ reminders: Reminder[]; canClose: boolean }>();
function target(row: Reminder) { if (row.targetType === 'BOOKING') return `/travel/bookings/${row.targetId}/edit`; if (row.targetType === 'ENQUIRY') return `/travel/enquiries/${row.targetId}/edit`; return `/travel/departures/${row.targetId}/operations`; }
</script>

<template>
    <AtlasLayout><div class="mx-auto max-w-5xl"><Link href="/modules/travel" class="text-sm font-medium text-atlas-600">← Travel</Link><h1 class="mt-3 text-3xl font-semibold text-slate-950">Travel reminders</h1><p class="mt-1 text-sm text-slate-600">Enquiry follow-ups, quotation replies, passenger documents, payments and allotment deadlines.</p><div class="mt-6 space-y-3"><article v-for="row in reminders" :key="row.id" class="flex flex-wrap items-center justify-between gap-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm"><div><p class="text-xs font-semibold uppercase tracking-wide text-atlas-600">{{ row.kind.replaceAll('_', ' ') }} · {{ new Date(row.dueAt).toLocaleDateString('en-MY') }}</p><h2 class="mt-1 font-semibold text-slate-900">{{ row.title }}</h2><p class="mt-1 text-sm text-slate-600">{{ row.detail }}</p></div><div class="flex gap-3 text-sm"><Link :href="target(row)" class="rounded-xl border border-atlas-200 px-3 py-2 font-semibold text-atlas-700">Open</Link><button v-if="canClose" class="rounded-xl bg-atlas-500 px-3 py-2 font-semibold text-white" @click="router.post(`/travel/reminders/${row.id}/close`)">Done</button></div></article><p v-if="!reminders.length" class="rounded-2xl border border-dashed border-slate-300 p-8 text-center text-slate-500">No open reminders.</p></div></div></AtlasLayout>
</template>
