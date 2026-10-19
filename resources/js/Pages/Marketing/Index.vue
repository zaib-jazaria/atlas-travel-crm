<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';

const packageDescription = ref('');
const wordCount = computed(() => packageDescription.value.trim().split(/\s+/).filter(Boolean).length);
const previewTitle = computed(() => packageDescription.value.split(/\r?\n/).map((line) => line.trim()).find(Boolean) || 'Your next journey');
const previewDescription = computed(() => packageDescription.value.trim() || 'Your package description will appear here. Add the destination, travel dates, highlights and what is included to shape the first page of your package.');

function clearDescription(): void {
    packageDescription.value = '';
}
</script>

<template>
    <AtlasLayout>
        <Head title="Atlas Marketing" />

        <div class="mx-auto max-w-[1500px]">
            <header class="mb-7 flex flex-wrap items-end justify-between gap-4">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-[0.18em] text-atlas-700">Marketing studio</p>
                    <h1 class="mt-2 text-3xl font-semibold tracking-tight text-slate-950 sm:text-4xl">Create a travel package</h1>
                    <p class="mt-2 max-w-2xl text-sm leading-6 text-slate-600">Describe the trip you want to promote and preview how its package document could look.</p>
                </div>
                <span class="inline-flex items-center gap-2 rounded-full border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-600 shadow-sm">
                    <span class="size-2 rounded-full bg-amber-400" aria-hidden="true"></span>
                    Draft workspace
                </span>
            </header>

            <div class="grid items-start gap-5 xl:grid-cols-[minmax(0,1.05fr)_minmax(420px,0.95fr)]">
                <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" aria-labelledby="package-brief-heading">
                    <div class="flex flex-wrap items-start justify-between gap-3 border-b border-slate-100 px-5 py-5 sm:px-6">
                        <div>
                            <div class="flex items-center gap-2.5">
                                <span class="grid size-9 place-items-center rounded-xl bg-atlas-50 text-atlas-700" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" class="size-[18px]"><path d="M4 5h16M4 10h16M4 15h10M4 20h7"/></svg>
                                </span>
                                <h2 id="package-brief-heading" class="text-base font-semibold text-slate-900">Package description</h2>
                            </div>
                            <p class="mt-2 max-w-xl text-sm leading-5 text-slate-500">Write naturally. Include the places, dates, experiences and travel details you want customers to see.</p>
                        </div>
                        <button type="button" class="rounded-lg px-3 py-2 text-sm font-medium text-slate-500 transition hover:bg-slate-50 hover:text-slate-800 focus:outline-none focus:ring-2 focus:ring-atlas-500" :disabled="!packageDescription" @click="clearDescription">Clear</button>
                    </div>

                    <div class="p-5 sm:p-6">
                        <label for="package-description" class="mb-2 block text-sm font-medium text-slate-800">What should this package include?</label>
                        <textarea
                            id="package-description"
                            v-model="packageDescription"
                            rows="15"
                            maxlength="6000"
                            placeholder="Example: A 6-day autumn journey through Istanbul and Cappadocia for small groups. Include two nights in a cave hotel, a sunrise balloon viewing, guided city walks, daily breakfast, airport transfers and an optional pottery workshop. Travel dates are flexible..."
                            class="min-h-[340px] w-full resize-y rounded-xl border border-slate-300 bg-white px-4 py-4 text-sm leading-7 text-slate-800 shadow-inner shadow-slate-950/[0.02] outline-none transition placeholder:text-slate-400 focus:border-atlas-500 focus:ring-4 focus:ring-atlas-500/10 sm:min-h-[440px]"
                        ></textarea>
                        <div class="mt-3 flex flex-wrap items-center justify-between gap-2 text-xs text-slate-500">
                            <span>Tip: mention who the trip is for and what makes it special.</span>
                            <span>{{ wordCount }} words · {{ packageDescription.length.toLocaleString() }}/6,000</span>
                        </div>

                        <div class="mt-5 flex items-start gap-3 rounded-xl border border-atlas-100 bg-atlas-50/70 px-4 py-3.5">
                            <span class="mt-0.5 text-atlas-700" aria-hidden="true">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" class="size-4"><circle cx="12" cy="12" r="9"/><path d="M12 11v5m0-8h.01"/></svg>
                            </span>
                            <p class="text-xs leading-5 text-slate-600">Your description updates the preview as you type. AI package design and PDF export can be connected in a later step.</p>
                        </div>
                    </div>
                </section>

                <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" aria-labelledby="package-preview-heading">
                    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-5 sm:px-6">
                        <div>
                            <div class="flex items-center gap-2.5">
                                <span class="grid size-9 place-items-center rounded-xl bg-slate-100 text-slate-700" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" class="size-[18px]"><path d="M7 3h7l5 5v13H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z"/><path d="M14 3v6h5M9 13h6m-6 4h6"/></svg>
                                </span>
                                <div>
                                    <h2 id="package-preview-heading" class="text-base font-semibold text-slate-900">Package PDF preview</h2>
                                    <p class="mt-0.5 text-xs text-slate-500">Live document preview</p>
                                </div>
                            </div>
                        </div>
                        <span class="rounded-md border border-slate-200 bg-slate-50 px-2.5 py-1 text-[10px] font-semibold uppercase tracking-[0.12em] text-slate-500">A4 · Page 1</span>
                    </div>

                    <div class="bg-slate-100/80 p-4 sm:p-6">
                        <article class="mx-auto min-h-[500px] max-w-[440px] overflow-hidden bg-white shadow-[0_8px_28px_rgba(15,23,42,0.12)] sm:min-h-[590px]" aria-label="Travel package document preview">
                            <div class="relative flex min-h-[190px] flex-col justify-between overflow-hidden bg-gradient-to-br from-[#063b4b] via-[#087b83] to-[#5bc4bb] px-7 py-6 text-white sm:min-h-[230px] sm:px-9 sm:py-8">
                                <div class="absolute -right-14 -top-20 size-64 rounded-full border border-white/15"></div>
                                <div class="absolute -bottom-28 right-12 size-64 rounded-full border border-white/15"></div>
                                <div class="relative flex items-center justify-between gap-4">
                                    <div>
                                        <p class="text-[10px] font-bold uppercase tracking-[0.22em] text-white/75">Atlas · Travel collection</p>
                                        <div class="mt-3 h-px w-12 bg-white/60"></div>
                                    </div>
                                    <span class="grid size-9 place-items-center rounded-full border border-white/30 bg-white/10" aria-hidden="true">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" class="size-5"><circle cx="12" cy="12" r="9"/><path d="m15.5 8.5-2.1 4.9-4.9 2.1 2.1-4.9 4.9-2.1Z"/></svg>
                                    </span>
                                </div>
                                <div class="relative max-w-[300px]">
                                    <p class="mb-2 text-[9px] font-semibold uppercase tracking-[0.2em] text-white/75">A journey made for you</p>
                                    <h3 class="line-clamp-3 text-2xl font-semibold leading-tight tracking-tight sm:text-[28px]">{{ previewTitle }}</h3>
                                </div>
                            </div>

                            <div class="px-7 py-6 sm:px-9 sm:py-8">
                                <div class="flex items-center gap-2 text-[9px] font-bold uppercase tracking-[0.18em] text-atlas-700">
                                    <span class="h-px w-5 bg-atlas-500"></span>
                                    Your travel story
                                </div>
                                <p class="mt-3 whitespace-pre-line text-xs leading-6 text-slate-600">{{ previewDescription }}</p>

                                <div class="mt-6 grid grid-cols-2 gap-3">
                                    <div class="rounded-lg bg-slate-50 p-3">
                                        <p class="text-[8px] font-bold uppercase tracking-[0.12em] text-slate-400">Destination</p>
                                        <p class="mt-1.5 text-[10px] font-semibold text-slate-700">From your description</p>
                                    </div>
                                    <div class="rounded-lg bg-slate-50 p-3">
                                        <p class="text-[8px] font-bold uppercase tracking-[0.12em] text-slate-400">Experience</p>
                                        <p class="mt-1.5 text-[10px] font-semibold text-slate-700">Curated for travellers</p>
                                    </div>
                                </div>

                                <div class="mt-7 border-t border-slate-100 pt-4">
                                    <p class="text-[8px] font-bold uppercase tracking-[0.16em] text-slate-400">Package highlights</p>
                                    <div class="mt-3 space-y-2.5">
                                        <div class="flex items-center gap-2"><span class="size-1.5 rounded-full bg-atlas-500"></span><span class="h-2 w-3/4 rounded bg-slate-100"></span></div>
                                        <div class="flex items-center gap-2"><span class="size-1.5 rounded-full bg-atlas-500"></span><span class="h-2 w-2/3 rounded bg-slate-100"></span></div>
                                        <div class="flex items-center gap-2"><span class="size-1.5 rounded-full bg-atlas-500"></span><span class="h-2 w-1/2 rounded bg-slate-100"></span></div>
                                    </div>
                                </div>

                                <div class="mt-8 flex items-center justify-between border-t border-slate-100 pt-4">
                                    <span class="text-[8px] font-semibold uppercase tracking-[0.13em] text-slate-400">Travel with Atlas</span>
                                    <span class="text-[8px] text-slate-400">Package preview</span>
                                </div>
                            </div>
                        </article>
                        <p class="mx-auto mt-3 max-w-[440px] text-center text-[11px] text-slate-500">Preview layout only. Final package details and PDF export will be added with the package design workflow.</p>
                    </div>
                </section>
            </div>
        </div>
    </AtlasLayout>
</template>
