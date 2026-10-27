<script setup lang="ts">
import { Link } from '@inertiajs/vue3';

defineProps<{ active: 'company' | 'documents' | 'accounts' | 'opening-balances' }>();

const tabs = [
    { id: 'company', label: 'Company settings', href: '/finance/settings/company' },
    { id: 'documents', label: 'Document numbers', href: '/finance/settings' },
    { id: 'accounts', label: 'Chart of accounts', href: '/finance/settings/chart-of-accounts' },
    { id: 'opening-balances', label: 'Opening balances', href: '/finance/settings/opening-balances' },
] as const;
</script>

<template>
    <nav class="mb-5 flex gap-1 overflow-x-auto border-b border-slate-200" aria-label="Finance settings">
        <div class="flex min-w-max gap-1">
            <Link
                v-for="tab in tabs"
                :key="tab.id"
                :href="tab.href"
                class="border-b-2 px-4 py-3 text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2"
                :class="active === tab.id
                    ? 'border-atlas-700 text-atlas-700'
                    : 'border-transparent text-slate-500 hover:border-slate-300 hover:text-slate-800'"
                :aria-current="active === tab.id ? 'page' : undefined"
            >
                {{ tab.label }}
            </Link>
        </div>
    </nav>
</template>
