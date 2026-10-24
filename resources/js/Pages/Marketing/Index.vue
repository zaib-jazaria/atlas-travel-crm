<script setup lang="ts">
import FormPopup from '../../Components/FormPopup.vue';
import { computed, ref } from 'vue';
import { Head } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';

interface ItineraryDay {
    day: number;
    title: string;
    activities: string[];
    meals: string[];
    schedule_provided: boolean;
}

interface OrganizedPackage {
    package_name: string;
    destination: string;
    country: string;
    duration_days: number;
    duration_nights: number;
    airline: string;
    flight_included: boolean;
    itinerary: ItineraryDay[];
    inclusions: string[];
    exclusions: string[];
    details_to_confirm: string[];
}

const packageDescription = ref('');
const packageData = ref<OrganizedPackage | null>(null);
const parsedDescription = ref('');
const parsing = ref(false);
const errorMessage = ref('');
const facebookCopy = ref('');
const instagramCopy = ref('');
const whatsappCopy = ref('');
const generatedImageUrl = ref('');
const remainingImageBudget = ref<number | null>(null);
const copiedChannel = ref('');
const wordCount = computed(() => packageDescription.value.trim().split(/\s+/).filter(Boolean).length);
const previewTitle = computed(() => packageData.value?.package_name || 'Your next journey');
const previewDescription = computed(() => packageData.value
    ? [packageData.value.destination, packageData.value.country].filter(Boolean).join(', ') || 'Destination to be confirmed'
    : packageDescription.value.trim() || 'Organize your description to preview the destination, flight and itinerary.');
const hasUnorganizedChanges = computed(() => packageData.value !== null && parsedDescription.value !== packageDescription.value);

async function organizeBrief(): Promise<void> {
    parsing.value = true;
    errorMessage.value = '';
    try {
        const csrfToken = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content;
        const response = await fetch('/marketing/materials/generate', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
            },
            body: JSON.stringify({ description: packageDescription.value }),
        });
        const result = await response.json();
        if (!response.ok) {
            throw new Error(result.message || Object.values(result.errors ?? {}).flat()[0] || 'We could not organize this package. Please try again.');
        }
        packageData.value = result.package as OrganizedPackage;
        facebookCopy.value = result.facebook_ad_copy as string;
        instagramCopy.value = result.instagram_caption as string;
        whatsappCopy.value = result.whatsapp_blast_copy as string;
        generatedImageUrl.value = result.image_url as string;
        remainingImageBudget.value = Number(result.budget_remaining_myr);
        parsedDescription.value = packageDescription.value;
    } catch (error) {
        errorMessage.value = error instanceof Error ? error.message : 'We could not organize this package. Please try again.';
    } finally {
        parsing.value = false;
    }
}

function clearDescription(): void {
    packageDescription.value = '';
    packageData.value = null;
    parsedDescription.value = '';
    facebookCopy.value = '';
    instagramCopy.value = '';
    whatsappCopy.value = '';
    generatedImageUrl.value = '';
    remainingImageBudget.value = null;
    errorMessage.value = '';
}

async function copyCopy(channel: string, value: string): Promise<void> {
    try {
        await navigator.clipboard.writeText(value);
        copiedChannel.value = channel;
        window.setTimeout(() => { copiedChannel.value = ''; }, 1800);
    } catch {
        errorMessage.value = 'Copying is unavailable in this browser. Select and copy the text instead.';
    }
}

function updateList(key: 'inclusions' | 'exclusions', value: string): void {
    if (packageData.value) {
        packageData.value[key] = value.split(/\r?\n/).map((item) => item.trim()).filter(Boolean);
    }
}

function updateActivities(day: ItineraryDay, value: string): void {
    day.activities = value.split(/\r?\n/).map((item) => item.trim()).filter(Boolean);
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
                    <p class="mt-2 max-w-2xl text-sm leading-6 text-slate-600">Describe the trip in your own words. Atlas will organize the details for your team to review.</p>
                </div>
                <span class="inline-flex items-center gap-2 rounded-full border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-600 shadow-sm">
                    <span class="size-2 rounded-full" :class="packageData ? 'bg-emerald-500' : 'bg-amber-400'" aria-hidden="true"></span>
                    {{ packageData ? 'Ready for review' : 'Draft workspace' }}
                </span>
            </header>

            <div class="grid items-start gap-5 xl:grid-cols-[minmax(0,1.05fr)_minmax(420px,0.95fr)]">
                <div class="space-y-5">
                    <FormPopup title="Create marketing package" :busy="parsing"><section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" aria-labelledby="package-brief-heading">
                        <div class="flex flex-wrap items-start justify-between gap-3 border-b border-slate-100 px-5 py-5 sm:px-6">
                            <div>
                                <div class="flex items-center gap-2.5">
                                    <span class="grid size-9 place-items-center rounded-xl bg-atlas-50 text-atlas-700" aria-hidden="true">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" class="size-[18px]"><path d="M4 5h16M4 10h16M4 15h10M4 20h7"/></svg>
                                    </span>
                                    <h2 id="package-brief-heading" class="text-base font-semibold text-slate-900">Package description</h2>
                                </div>
                                <p class="mt-2 max-w-xl text-sm leading-5 text-slate-500">Include destinations, duration, flights, daily activities, meals and anything included in the trip.</p>
                            </div>
                            <button type="button" class="rounded-lg px-3 py-2 text-sm font-medium text-slate-500 transition hover:bg-slate-50 hover:text-slate-800 focus:outline-none focus:ring-2 focus:ring-atlas-500 disabled:cursor-not-allowed disabled:opacity-40" :disabled="!packageDescription" @click="clearDescription">Clear</button>
                        </div>

                        <div class="p-5 sm:p-6">
                            <label for="package-description" class="mb-2 block text-sm font-medium text-slate-800">What should this package include?</label>
                            <textarea
                                id="package-description"
                                v-model="packageDescription"
                                rows="12"
                                maxlength="6000"
                                placeholder="Example: Bali, Indonesia, 3 days and 2 nights. AirAsia flights included. Day 1: breakfast, visit the caves, lunch there and evening tea. Day 2: visit the castle..."
                                class="min-h-[290px] w-full resize-y rounded-xl border border-slate-300 bg-white px-4 py-4 text-sm leading-7 text-slate-800 shadow-inner shadow-slate-950/[0.02] outline-none transition placeholder:text-slate-400 focus:border-atlas-500 focus:ring-4 focus:ring-atlas-500/10 sm:min-h-[350px]"
                            ></textarea>
                            <div class="mt-3 flex flex-wrap items-center justify-between gap-2 text-xs text-slate-500">
                                <span>Only details from your description will be organized; unknowns are flagged for review.</span>
                                <span>{{ wordCount }} words · {{ packageDescription.length.toLocaleString() }}/6,000</span>
                            </div>

                            <div v-if="errorMessage" role="alert" class="mt-4 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">{{ errorMessage }}</div>
                            <div v-if="hasUnorganizedChanges" class="mt-4 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">The description changed. Organize it again to refresh the extracted details.</div>

                            <div class="mt-5 flex flex-wrap items-center justify-between gap-3">
                                <span class="text-xs text-slate-500">Your team reviews every extracted detail before use.</span>
                                <button type="button" :disabled="parsing || packageDescription.trim().length < 20" class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-atlas-700 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-atlas-800 focus:outline-none focus:ring-4 focus:ring-atlas-500/20 disabled:cursor-not-allowed disabled:opacity-55" @click="organizeBrief">
                                    <svg v-if="parsing" class="size-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4Z"/></svg>
                                    <svg v-else viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" class="size-4" aria-hidden="true"><path d="m12 3 1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8L12 3Z"/><path d="m19 16 .9 2.1L22 19l-2.1.9L19 22l-.9-2.1L16 19l2.1-.9L19 16Z"/></svg>
                                    {{ parsing ? 'Organizing package…' : packageData ? 'Organize again' : 'Organize package' }}
                                </button>
                            </div>
                        </div>
                    </section></FormPopup>

                    <section v-if="packageData" class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" aria-labelledby="marketing-copy-heading">
                        <div class="border-b border-slate-100 px-5 py-4 sm:px-6">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <h2 id="marketing-copy-heading" class="text-base font-semibold text-slate-900">Social media materials</h2>
                                    <p class="mt-1 text-sm text-slate-500">Review and edit the copy before sharing it with customers.</p>
                                </div>
                                <span v-if="remainingImageBudget !== null" class="rounded-full bg-atlas-50 px-3 py-1.5 text-xs font-medium text-atlas-800">RM {{ remainingImageBudget.toFixed(2) }} image allowance remaining this month</span>
                            </div>
                        </div>
                        <div class="grid gap-5 p-5 sm:p-6 lg:grid-cols-[minmax(0,1fr)_minmax(230px,0.8fr)]">
                            <div class="space-y-4">
                                <div>
                                    <div class="mb-1.5 flex items-center justify-between gap-3"><label for="facebook-copy" class="text-sm font-semibold text-slate-800">Facebook post</label><button type="button" class="text-xs font-semibold text-atlas-700 hover:text-atlas-900 focus:outline-none focus:underline" @click="copyCopy('Facebook', facebookCopy)">{{ copiedChannel === 'Facebook' ? 'Copied' : 'Copy text' }}</button></div>
                                    <textarea id="facebook-copy" v-model="facebookCopy" rows="5" maxlength="5000" class="w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm leading-6 text-slate-800 outline-none focus:border-atlas-500 focus:ring-2 focus:ring-atlas-500/15"></textarea>
                                </div>
                                <div>
                                    <div class="mb-1.5 flex items-center justify-between gap-3"><label for="instagram-copy" class="text-sm font-semibold text-slate-800">Instagram caption</label><button type="button" class="text-xs font-semibold text-atlas-700 hover:text-atlas-900 focus:outline-none focus:underline" @click="copyCopy('Instagram', instagramCopy)">{{ copiedChannel === 'Instagram' ? 'Copied' : 'Copy text' }}</button></div>
                                    <textarea id="instagram-copy" v-model="instagramCopy" rows="4" maxlength="3000" class="w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm leading-6 text-slate-800 outline-none focus:border-atlas-500 focus:ring-2 focus:ring-atlas-500/15"></textarea>
                                </div>
                                <div>
                                    <div class="mb-1.5 flex items-center justify-between gap-3"><label for="whatsapp-copy" class="text-sm font-semibold text-slate-800">WhatsApp message</label><button type="button" class="text-xs font-semibold text-atlas-700 hover:text-atlas-900 focus:outline-none focus:underline" @click="copyCopy('WhatsApp', whatsappCopy)">{{ copiedChannel === 'WhatsApp' ? 'Copied' : 'Copy text' }}</button></div>
                                    <textarea id="whatsapp-copy" v-model="whatsappCopy" rows="3" maxlength="2000" class="w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm leading-6 text-slate-800 outline-none focus:border-atlas-500 focus:ring-2 focus:ring-atlas-500/15"></textarea>
                                </div>
                            </div>
                            <div>
                                <h3 class="mb-2 text-sm font-semibold text-slate-800">Campaign image</h3>
                                <div class="overflow-hidden rounded-xl border border-slate-200 bg-slate-50">
                                    <img v-if="generatedImageUrl" :src="generatedImageUrl" :alt="`Generated travel campaign image for ${packageData.package_name || packageData.destination || 'the package'}`" class="aspect-square w-full object-cover" loading="lazy">
                                    <div v-else class="grid aspect-square place-items-center p-6 text-center text-sm text-slate-500">Your generated travel image will appear here.</div>
                                </div>
                                <a v-if="generatedImageUrl" :href="generatedImageUrl" class="mt-3 inline-flex min-h-10 w-full items-center justify-center rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700 transition hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-atlas-500/30" download>Download campaign image</a>
                                <p class="mt-2 text-xs leading-5 text-slate-500">AI-generated artwork may need a final brand and accuracy review before publishing.</p>
                            </div>
                        </div>
                    </section>

                    <FormPopup v-if="packageData" title="Edit package details" :busy="parsing"><section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" aria-labelledby="package-review-heading">
                        <div class="border-b border-slate-100 px-5 py-4 sm:px-6">
                            <h2 id="package-review-heading" class="text-base font-semibold text-slate-900">Review and edit extracted details</h2>
                            <p class="mt-1 text-sm text-slate-500">Check each field before the package is used in a customer document.</p>
                        </div>
                        <div class="grid gap-4 p-5 sm:grid-cols-2 sm:p-6">
                            <label class="text-sm font-medium text-slate-700">Package name<input v-model="packageData.package_name" maxlength="160" class="mt-1.5 w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm outline-none focus:border-atlas-500 focus:ring-2 focus:ring-atlas-500/15"></label>
                            <label class="text-sm font-medium text-slate-700">Destination<input v-model="packageData.destination" maxlength="160" class="mt-1.5 w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm outline-none focus:border-atlas-500 focus:ring-2 focus:ring-atlas-500/15"></label>
                            <label class="text-sm font-medium text-slate-700">Country<input v-model="packageData.country" maxlength="100" class="mt-1.5 w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm outline-none focus:border-atlas-500 focus:ring-2 focus:ring-atlas-500/15"></label>
                            <label class="text-sm font-medium text-slate-700">Airline<input v-model="packageData.airline" maxlength="120" placeholder="Not specified" class="mt-1.5 w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm outline-none focus:border-atlas-500 focus:ring-2 focus:ring-atlas-500/15"></label>
                            <label class="text-sm font-medium text-slate-700">Days<input v-model.number="packageData.duration_days" type="number" min="0" max="60" class="mt-1.5 w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm outline-none focus:border-atlas-500 focus:ring-2 focus:ring-atlas-500/15"></label>
                            <label class="text-sm font-medium text-slate-700">Nights<input v-model.number="packageData.duration_nights" type="number" min="0" max="59" class="mt-1.5 w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm outline-none focus:border-atlas-500 focus:ring-2 focus:ring-atlas-500/15"></label>
                            <label class="flex items-center gap-2 text-sm font-medium text-slate-700 sm:col-span-2"><input v-model="packageData.flight_included" type="checkbox" class="size-4 rounded border-slate-300 text-atlas-700 focus:ring-atlas-500"> Flight included</label>
                        </div>
                        <div class="space-y-4 border-t border-slate-100 p-5 sm:p-6">
                            <h3 class="text-sm font-semibold text-slate-800">Daily itinerary</h3>
                            <div v-for="(day, index) in packageData.itinerary" :key="`${day.day}-${index}`" class="rounded-xl border border-slate-200 p-4">
                                <div class="mb-3 flex items-center justify-between gap-3">
                                    <p class="text-sm font-semibold text-slate-800">Day {{ day.day }} <span v-if="!day.schedule_provided" class="font-normal text-slate-500">· Schedule to be confirmed</span></p>
                                    <button type="button" class="rounded-md p-2 text-slate-400 hover:bg-rose-50 hover:text-rose-700 focus:outline-none focus:ring-2 focus:ring-rose-500" :aria-label="`Remove day ${day.day}`" @click="packageData.itinerary.splice(index, 1)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" class="size-4"><path d="M4 7h16M10 11v6m4-6v6M5 7l1 14h12l1-14M9 7V4h6v3"/></svg></button>
                                </div>
                                <label class="block text-xs font-medium text-slate-600">Day heading<input v-model="day.title" maxlength="160" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-atlas-500 focus:ring-2 focus:ring-atlas-500/15"></label>
                                <label class="mt-3 block text-xs font-medium text-slate-600">Activities, one per line<textarea :value="day.activities.join('\n')" rows="3" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm leading-6 outline-none focus:border-atlas-500 focus:ring-2 focus:ring-atlas-500/15" @input="updateActivities(day, ($event.target as HTMLTextAreaElement).value)"></textarea></label>
                                <p v-if="day.meals.length" class="mt-2 text-xs text-slate-600"><span class="font-semibold">Meals:</span> {{ day.meals.join(', ') }}</p>
                            </div>
                            <button type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-atlas-500" @click="packageData.itinerary.push({ day: (packageData.itinerary.at(-1)?.day ?? 0) + 1, title: '', activities: [], meals: [], schedule_provided: true })">+ Add day</button>

                            <div class="grid gap-4 sm:grid-cols-2">
                                <label class="text-xs font-medium text-slate-600">Inclusions, one per line<textarea :value="packageData.inclusions.join('\n')" rows="4" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm leading-6 outline-none focus:border-atlas-500 focus:ring-2 focus:ring-atlas-500/15" @input="updateList('inclusions', ($event.target as HTMLTextAreaElement).value)"></textarea></label>
                                <label class="text-xs font-medium text-slate-600">Exclusions, one per line<textarea :value="packageData.exclusions.join('\n')" rows="4" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm leading-6 outline-none focus:border-atlas-500 focus:ring-2 focus:ring-atlas-500/15" @input="updateList('exclusions', ($event.target as HTMLTextAreaElement).value)"></textarea></label>
                            </div>
                            <div v-if="packageData.details_to_confirm.length" class="rounded-xl border border-amber-200 bg-amber-50 p-4">
                                <h3 class="text-sm font-semibold text-amber-950">Details to confirm</h3>
                                <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-amber-900"><li v-for="(detail, index) in packageData.details_to_confirm" :key="index">{{ detail }}</li></ul>
                            </div>
                        </div>
                    </section></FormPopup>
                </div>

                <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" aria-labelledby="package-preview-heading">
                    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-5 sm:px-6">
                        <div class="flex items-center gap-2.5">
                            <span class="grid size-9 place-items-center rounded-xl bg-slate-100 text-slate-700" aria-hidden="true">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" class="size-[18px]"><path d="M7 3h7l5 5v13H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z"/><path d="M14 3v6h5M9 13h6m-6 4h6"/></svg>
                            </span>
                            <div>
                                <h2 id="package-preview-heading" class="text-base font-semibold text-slate-900">Package document preview</h2>
                                <p class="mt-0.5 text-xs text-slate-500">Updates as you review the details</p>
                            </div>
                        </div>
                        <span class="rounded-md border border-slate-200 bg-slate-50 px-2.5 py-1 text-[10px] font-semibold uppercase tracking-[0.12em] text-slate-500">A4 preview</span>
                    </div>

                    <div class="bg-slate-100/80 p-4 sm:p-6">
                        <article class="mx-auto min-h-[500px] max-w-[440px] overflow-hidden bg-white shadow-[0_8px_28px_rgba(15,23,42,0.12)] sm:min-h-[590px]" aria-label="Travel package document preview">
                            <div class="relative flex min-h-[190px] flex-col justify-between overflow-hidden bg-gradient-to-br from-[#063b4b] via-[#087b83] to-[#5bc4bb] px-7 py-6 text-white sm:min-h-[230px] sm:px-9 sm:py-8">
                                <div class="absolute -right-14 -top-20 size-64 rounded-full border border-white/15"></div>
                                <div class="absolute -bottom-28 right-12 size-64 rounded-full border border-white/15"></div>
                                <div class="relative flex items-center justify-between gap-4">
                                    <div><p class="text-[10px] font-bold uppercase tracking-[0.22em] text-white/75">Atlas · Travel collection</p><div class="mt-3 h-px w-12 bg-white/60"></div></div>
                                    <span class="grid size-9 place-items-center rounded-full border border-white/30 bg-white/10" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" class="size-5"><circle cx="12" cy="12" r="9"/><path d="m15.5 8.5-2.1 4.9-4.9 2.1 2.1-4.9 4.9-2.1Z"/></svg></span>
                                </div>
                                <div class="relative max-w-[300px]"><p class="mb-2 text-[9px] font-semibold uppercase tracking-[0.2em] text-white/75">A journey made for you</p><h3 class="line-clamp-3 text-2xl font-semibold leading-tight tracking-tight sm:text-[28px]">{{ previewTitle }}</h3></div>
                            </div>

                            <div class="px-7 py-6 sm:px-9 sm:py-8">
                                <div class="flex items-center gap-2 text-[9px] font-bold uppercase tracking-[0.18em] text-atlas-700"><span class="h-px w-5 bg-atlas-500"></span>Journey overview</div>
                                <p class="mt-3 text-xs leading-6 text-slate-600">{{ previewDescription }}</p>
                                <div v-if="packageData" class="mt-5 grid grid-cols-2 gap-3">
                                    <div class="rounded-lg bg-slate-50 p-3"><p class="text-[8px] font-bold uppercase tracking-[0.12em] text-slate-400">Duration</p><p class="mt-1.5 text-[10px] font-semibold text-slate-700">{{ packageData.duration_days ? `${packageData.duration_days} days` : 'To confirm' }}<span v-if="packageData.duration_nights"> · {{ packageData.duration_nights }} nights</span></p></div>
                                    <div class="rounded-lg bg-slate-50 p-3"><p class="text-[8px] font-bold uppercase tracking-[0.12em] text-slate-400">Flight</p><p class="mt-1.5 text-[10px] font-semibold text-slate-700">{{ packageData.flight_included ? packageData.airline || 'Included' : 'To confirm' }}</p></div>
                                </div>
                                <div v-if="packageData?.itinerary.length" class="mt-6 border-t border-slate-100 pt-4">
                                    <p class="text-[8px] font-bold uppercase tracking-[0.16em] text-slate-400">Day by day</p>
                                    <div v-for="day in packageData.itinerary" :key="day.day" class="mt-3 border-l-2 border-atlas-500/50 pl-3">
                                        <p class="text-[10px] font-semibold text-slate-800">Day {{ day.day }}<span v-if="day.title"> · {{ day.title }}</span></p>
                                        <p v-if="day.activities.length" class="mt-1 whitespace-pre-line text-[9px] leading-4 text-slate-600">{{ day.activities.join(' · ') }}</p>
                                        <p v-else class="mt-1 text-[9px] text-slate-500">Schedule to be confirmed</p>
                                    </div>
                                </div>
                                <div v-else class="mt-7 border-t border-slate-100 pt-4"><p class="text-[8px] font-bold uppercase tracking-[0.16em] text-slate-400">Package details</p><p class="mt-2 text-[10px] leading-5 text-slate-500">Your organized itinerary and package details will appear here.</p></div>
                                <div v-if="packageData?.inclusions.length" class="mt-5 border-t border-slate-100 pt-4"><p class="text-[8px] font-bold uppercase tracking-[0.16em] text-slate-400">Included</p><ul class="mt-2 space-y-1"><li v-for="(item, index) in packageData.inclusions" :key="index" class="text-[9px] text-slate-600">• {{ item }}</li></ul></div>
                                <div class="mt-8 flex items-center justify-between border-t border-slate-100 pt-4"><span class="text-[8px] font-semibold uppercase tracking-[0.13em] text-slate-400">Travel with Atlas</span><span class="text-[8px] text-slate-400">Review draft</span></div>
                            </div>
                        </article>
                        <p class="mx-auto mt-3 max-w-[440px] text-center text-[11px] text-slate-500">This is a live layout preview. PDF styling and export will be designed in a later step.</p>
                    </div>
                </section>
            </div>
        </div>
    </AtlasLayout>
</template>
