<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';
import CustomerFeatureTabs from '@/Components/Finance/CustomerFeatureTabs.vue';

type Party = { id: string; code: string; name: string; email: string | null; phone: string | null; taxId: string | null; currency: string; outstanding: string; active: boolean };
const props = defineProps<{ kind: 'customers' | 'suppliers'; title: string; rows: { data: Party[]; prev_page_url: string | null; next_page_url: string | null; total: number } }>();
function archive(id: string) { if (window.confirm(`Archive this ${props.kind === 'customers' ? 'customer' : 'supplier'}?`)) router.delete(`/finance/parties/${props.kind}/${id}`); }
function money(amount: string) { return `RM ${Number(amount || 0).toLocaleString('en-MY', { minimumFractionDigits: 2 })}`; }
</script>

<template>
    <AtlasLayout>
        <CustomerFeatureTabs v-if="kind === 'customers'" active="customers" />
        <header class="mb-6 flex flex-wrap items-end justify-between gap-4"><div><Link href="/modules/finance" class="text-sm font-medium text-atlas-600">← Finance</Link><h1 class="mt-2 text-3xl font-semibold text-slate-950">{{ title }}</h1><p class="mt-1 text-sm text-slate-500">{{ rows.total }} records in this company</p></div><Link :href="`/finance/parties/${kind}/create`" class="rounded-xl bg-atlas-500 px-4 py-2.5 text-sm font-semibold text-white">Add {{ kind === 'customers' ? 'customer' : 'supplier' }}</Link></header>
        <div class="overflow-x-auto rounded-2xl border border-slate-200 bg-white shadow-sm"><table class="min-w-full text-left text-sm"><thead class="bg-slate-50 text-slate-600"><tr><th class="px-5 py-3">Code</th><th class="px-5 py-3">Name</th><th class="px-5 py-3">Contact</th><th class="px-5 py-3">Currency</th><th class="px-5 py-3">Outstanding</th><th class="px-5 py-3">Status</th><th class="px-5 py-3">Actions</th></tr></thead><tbody class="divide-y divide-slate-100"><tr v-for="party in rows.data" :key="party.id"><td class="px-5 py-4 font-medium">{{ party.code }}</td><td class="px-5 py-4">{{ party.name }}<span class="block text-xs text-slate-500">{{ party.taxId || 'No tax ID recorded' }}</span></td><td class="px-5 py-4">{{ party.email || '—' }}<span class="block text-xs text-slate-500">{{ party.phone || '' }}</span></td><td class="px-5 py-4">{{ party.currency }}</td><td class="px-5 py-4">{{ money(party.outstanding) }}</td><td class="px-5 py-4"><span :class="party.active ? 'text-emerald-700' : 'text-slate-500'">{{ party.active ? 'Active' : 'Archived' }}</span></td><td class="whitespace-nowrap px-5 py-4"><Link :href="`/finance/parties/${kind}/${party.id}/edit`" class="font-medium text-atlas-600">Edit</Link><button v-if="party.active" class="ml-4 font-medium text-rose-700" @click="archive(party.id)">Archive</button></td></tr><tr v-if="!rows.data.length"><td colspan="7" class="px-5 py-12 text-center text-slate-500">No records yet.</td></tr></tbody></table><div class="flex justify-between border-t border-slate-200 px-5 py-4 text-sm"><Link v-if="rows.prev_page_url" :href="rows.prev_page_url" class="font-medium text-atlas-600">← Previous</Link><span v-else /><Link v-if="rows.next_page_url" :href="rows.next_page_url" class="font-medium text-atlas-600">Next →</Link></div></div>
    </AtlasLayout>
</template>
