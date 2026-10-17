<script setup lang="ts">
import AtlasLayout from '../../Layouts/AtlasLayout.vue';
import type { SharedPageProps } from '../../types';
import { Link, usePage } from '@inertiajs/vue3';

defineProps<{ module: string; title: string; description: string; resources: Array<{ key: string; label: string; count: number }> }>();

const page = usePage<SharedPageProps>();
</script>

<template>
    <AtlasLayout>
        <header class="mb-8 rounded-3xl bg-gradient-to-br from-slate-950 via-slate-900 to-atlas-950 p-7 text-white sm:p-9">
            <Link href="/dashboard" class="text-sm text-atlas-100 hover:text-white">← Overview</Link>
            <p class="mt-8 text-sm font-medium text-atlas-100">{{ page.props.atlas.company?.name }}</p>
            <h1 class="mt-2 text-3xl font-semibold tracking-tight">{{ title }}</h1>
            <p class="mt-2 max-w-2xl text-sm leading-6 text-slate-300">{{ description }}</p>
        </header>

        <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <Link v-if="module === 'travel'" href="/travel/reminders" class="rounded-2xl border border-atlas-100 bg-atlas-50 p-5 shadow-sm transition hover:border-atlas-500"><p class="text-sm text-slate-500">Travel reminders</p><p class="mt-3 text-xl font-semibold text-slate-950">Follow-ups and deadlines</p><p class="mt-2 text-sm font-medium text-atlas-600">Open reminders →</p></Link>
            <Link v-if="module === 'travel'" href="/travel/commissions" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm transition hover:border-atlas-500"><p class="text-sm text-slate-500">Commissions</p><p class="mt-3 text-xl font-semibold text-slate-950">Sales incentives</p><p class="mt-2 text-sm font-medium text-atlas-600">Review commissions →</p></Link>
            <Link v-if="module === 'travel'" href="/travel/payments" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm transition hover:border-atlas-500"><p class="text-sm text-slate-500">Travel payments</p><p class="mt-3 text-xl font-semibold text-slate-950">Deposits and receipts</p><p class="mt-2 text-sm font-medium text-atlas-600">Open payments →</p></Link>
            <Link v-if="module === 'travel'" href="/travel/whatsapp" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm transition hover:border-atlas-500"><p class="text-sm text-slate-500">WhatsApp</p><p class="mt-3 text-xl font-semibold text-slate-950">Lead inbox</p><p class="mt-2 text-sm font-medium text-atlas-600">Open conversations →</p></Link>
            <Link v-for="resource in resources" :key="resource.key" :href="`/modules/${module}/${resource.key}`" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm transition hover:border-atlas-500 hover:shadow-md">
                <p class="text-sm text-slate-500">{{ resource.label }}</p>
                <p class="mt-3 text-3xl font-semibold tabular-nums text-slate-950">{{ resource.count.toLocaleString() }}</p>
                <p class="mt-2 text-sm font-medium text-atlas-600">Open listing →</p>
            </Link>
        </section>

    </AtlasLayout>
</template>
