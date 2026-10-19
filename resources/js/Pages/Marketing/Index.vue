<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';
</script>

<template>
    <AtlasLayout>
        <Head title="Atlas Marketing" />

        <header class="mb-6">
            <p class="text-xs font-semibold uppercase tracking-[0.16em] text-atlas-600">Workspace</p>
            <h1 class="mt-2 text-3xl font-semibold tracking-tight text-slate-950">Atlas Marketing</h1>
            <p class="mt-2 max-w-2xl text-sm leading-6 text-slate-600">Plan and manage travel marketing work for your agency.</p>
        </header>

        <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm sm:p-8">
            <div class="flex items-start gap-4">
                <span class="grid size-11 shrink-0 place-items-center rounded-xl bg-atlas-50 text-atlas-700" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" class="size-5"><path d="m3 11 18-5v12L3 13v-2Z"/><path d="M11.6 15.4 13 21l-4-1-1.2-5.8M21 10a4 4 0 0 1 0 4"/></svg>
                </span>
                <div>
                    <h2 class="text-base font-semibold text-slate-900">Marketing workspace</h2>
                    <p class="mt-1 max-w-2xl text-sm leading-6 text-slate-600">This is the starting point for your travel promotions and marketing content.</p>
                </div>
            </div>
        </section>
    </AtlasLayout>
</template>
