<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import BrandLogo from '../../Components/BrandLogo.vue';

defineProps<{ operator: { name: string } }>();
const page = usePage<{ flash: { success?: string; status?: string } }>();
</script>

<template>
    <div class="min-h-screen bg-slate-50 text-slate-900">
        <header class="border-b border-slate-200 bg-white">
            <div class="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-4 px-6 py-5">
                <Link href="/platform" class="flex items-center gap-4">
                    <BrandLogo class="w-28" />
                    <span class="rounded-full bg-atlas-50 px-3 py-1 text-xs font-semibold text-atlas-700">Platform Owner</span>
                </Link>
                <div class="flex items-center gap-4 text-sm">
                    <span class="text-slate-600">{{ operator.name }}</span>
                    <Link href="/platform/logout" method="post" as="button" class="rounded-lg border border-slate-300 px-4 py-2 font-medium hover:bg-slate-50">Sign out</Link>
                </div>
            </div>
        </header>
        <main class="mx-auto max-w-6xl px-6 py-10">
            <p v-if="page.props.flash.success" role="status" class="mb-6 rounded-lg bg-emerald-50 p-4 text-sm text-emerald-800">{{ page.props.flash.success }}</p>
            <p v-if="page.props.flash.status" role="status" class="mb-6 rounded-lg bg-amber-50 p-4 text-sm text-amber-900">{{ page.props.flash.status }}</p>
            <slot />
        </main>
    </div>
</template>
