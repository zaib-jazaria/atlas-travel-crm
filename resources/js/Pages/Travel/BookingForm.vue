<script setup lang="ts">
import { displayDayMonthYear, submitDayMonthYear } from '../../dateFormat';
import { PHONE_COUNTRIES, splitInternationalPhone } from '../../phoneCountries';
import { computed, inject, ref, watch } from 'vue';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/TravelFormLayout.vue';

type Extra = { type: 'TIPPING' | 'VISA' | 'CUSTOMS'; details: string; name: string; quantity: number; unitPrice: number; perTraveler: boolean };
type PassengerCountField = 'adults' | 'childrenWithBed' | 'childrenWithoutBed' | 'infants' | 'single';
type PassengerPriceField = 'adultUnitPrice' | 'childWithBedUnitPrice' | 'childWithoutBedUnitPrice' | 'infantUnitPrice' | 'singleUnitPrice';
type PassengerRow = { label: string; count: PassengerCountField; price: PassengerPriceField };
type Package = { id: string; code: string; name: string; destination: string; region: string | null; durationDays: number; durationNights: number; listPrice: number | string; childWithBedListPrice?: number | string | null; childWithoutBedListPrice?: number | string | null; infantListPrice?: number | string | null; singleListPrice?: number | string | null; promoPrice: number | string | null; defaultMinPax: number | null; specialRequirements: string | null };
type Departure = { id: string; packageId: string; departureDate: string; maximumPax: number | null };

const props = defineProps<{
    canRetryInvoice: boolean;
    initialEnquiryId: string | null;
    initialPackageSearch: string;
    booking: { createdBy: string | null; created_at: string | null; id: string; reference: string; packageId: string; departureId: string | null; requestedDepartureDate: string | null; enquiryId: string | null; travelers: number; adults?: number | null; children?: number | null; childrenWithBed?: number | null; childrenWithoutBed?: number | null; infants?: number | null; single?: number | null; adultUnitPrice?: number | string | null; childWithBedUnitPrice?: number | string | null; childWithoutBedUnitPrice?: number | string | null; infantUnitPrice?: number | string | null; singleUnitPrice?: number | string | null; listUnitPrice: number | string; discountPerTraveler: number | string; extraItems: Extra[]; status: string; financeInvoiceId: string | null; financeInvoiceNumber: string | null; financeSyncError: string | null } | null;
    customer: { name: string; email: string | null; phone: string | null } | null;
    packages: Package[];
    departures: Departure[];
    enquiries: { id: string; reference: string; customerName: string }[];
}>();

const page = usePage();
const closeTravelForm = inject<() => void>('closeTravelForm');
const generatedQuoteUrl = ref('');
const quoteUrl = computed(() => generatedQuoteUrl.value || (page.props.flash as { quoteUrl?: string } | undefined)?.quoteUrl || '');
const generatingQuoteLink = ref(false);
const steps = ['Customer', 'Departure', 'Passengers & pricing', 'Review'];
const activeStep = ref(0);
const packageSearch = ref(props.initialPackageSearch);
const customDepartureDateInput = ref<HTMLInputElement | null>(null);
const confirmationDialog = ref<HTMLDialogElement | null>(null);
const confirmationForm = useForm({});
const isReadOnly = computed(() => Boolean(props.booking && props.booking.status !== 'QUOTED'));
const malaysiaPhoneCountry = PHONE_COUNTRIES.find((country) => country.iso2 === 'MY')!;
const initialPhone = splitInternationalPhone(props.customer?.phone ?? null);
const selectedPhoneCountryIso2 = ref(initialPhone.countryIso2);
const phoneNationalNumber = ref(initialPhone.nationalNumber);
const selectedPhoneCountry = computed(() => PHONE_COUNTRIES.find((country) => country.iso2 === selectedPhoneCountryIso2.value) ?? malaysiaPhoneCountry);
const form = useForm({
    customerName: props.customer?.name ?? '',
    customerEmail: props.customer?.email ?? '',
    customerPhone: `${selectedPhoneCountry.value.callingCode}${initialPhone.nationalNumber}`,
    packageId: props.booking?.packageId ?? '',
    departureId: props.booking?.departureId ?? '',
    departureDate: props.booking?.requestedDepartureDate?.slice(0, 10) ?? '',
    enquiryId: props.booking?.enquiryId ?? props.initialEnquiryId ?? '',
    adults: props.booking?.adults ?? props.booking?.travelers ?? 1,
    childrenWithBed: props.booking?.childrenWithBed ?? props.booking?.children ?? 0,
    childrenWithoutBed: props.booking?.childrenWithoutBed ?? 0,
    infants: props.booking?.infants ?? 0,
    single: props.booking?.single ?? 0,
    adultUnitPrice: props.booking?.adultUnitPrice == null ? null as number | null : Number(props.booking.adultUnitPrice),
    childWithBedUnitPrice: props.booking?.childWithBedUnitPrice == null ? null as number | null : Number(props.booking.childWithBedUnitPrice),
    childWithoutBedUnitPrice: props.booking?.childWithoutBedUnitPrice == null ? null as number | null : Number(props.booking.childWithoutBedUnitPrice),
    infantUnitPrice: props.booking?.infantUnitPrice == null ? null as number | null : Number(props.booking.infantUnitPrice),
    singleUnitPrice: props.booking?.singleUnitPrice == null ? null as number | null : Number(props.booking.singleUnitPrice),
    extraItems: (props.booking?.extraItems ?? []).map((item) => {
        const legacyName = item.name?.toLowerCase() ?? '';
        const type = item.type ?? (legacyName.includes('visa') ? 'VISA' : legacyName.includes('tip') ? 'TIPPING' : 'CUSTOMS');

        return { ...item, type, details: item.details ?? (type === 'CUSTOMS' ? item.name ?? '' : '') };
    }) as Extra[],
});

watch([selectedPhoneCountryIso2, phoneNationalNumber], () => {
    const nationalDigits = phoneNationalNumber.value.replace(/\D/g, '');
    const normalizedNationalNumber = selectedPhoneCountryIso2.value === 'MY' ? nationalDigits.replace(/^0/, '') : nationalDigits;

    form.customerPhone = `${selectedPhoneCountry.value.callingCode}${normalizedNationalNumber}`;
    form.clearErrors('customerPhone');
});

const customDepartureDisplay = computed({
    get: () => displayDayMonthYear(form.departureDate),
    set: (value: string) => { form.departureDate = submitDayMonthYear(value); },
});

const selectedPackage = computed(() => props.packages.find((item) => item.id === form.packageId));
const filteredPackages = computed(() => {
    const search = packageSearch.value.trim().toLowerCase();
    return props.packages.filter((item) => `${item.code} ${item.name} ${item.destination} ${item.region ?? ''}`.toLowerCase().includes(search));
});
const today = new Date();
const todayIso = `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`;
const availableDepartures = computed(() => props.departures.filter((item) => item.packageId === form.packageId && (item.departureDate.slice(0, 10) >= todayIso || item.id === form.departureId)));
const selectedDeparture = computed(() => availableDepartures.value.find((item) => item.id === form.departureId));
function upcomingDeparturesFor(packageId: string): Departure[] {
    return props.departures.filter((item) => item.packageId === packageId && item.departureDate.slice(0, 10) >= todayIso);
}
function formatDepartureDate(value: string): string {
    return displayDayMonthYear(value);
}
const packageDepartureSummary = (packageId: string): string => {
    const departures = upcomingDeparturesFor(packageId);
    if (!departures.length) return 'Flexible date · no departure scheduled';
    const next = departures[0];
    return `${departures.length} upcoming ${departures.length === 1 ? 'departure' : 'departures'} · next ${formatDepartureDate(next.departureDate)}`;
};
const departureDateOptions = computed(() => availableDepartures.value.map((departure) => ({
    ...departure,
    label: `${formatDepartureDate(departure.departureDate)} · ${departure.maximumPax ?? 'Open'} seats`,
})));
const passengerRows: PassengerRow[] = [
    { label: 'Adult', count: 'adults', price: 'adultUnitPrice' },
    { label: 'Child with bed', count: 'childrenWithBed', price: 'childWithBedUnitPrice' },
    { label: 'Child without bed', count: 'childrenWithoutBed', price: 'childWithoutBedUnitPrice' },
    { label: 'Infant', count: 'infants', price: 'infantUnitPrice' },
    { label: 'Single', count: 'single', price: 'singleUnitPrice' },
];
const adultUnitPrice = computed(() => Number(form.adultUnitPrice ?? selectedPackage.value?.promoPrice ?? selectedPackage.value?.listPrice ?? 0));
const passengerTotal = computed(() => passengerRows.reduce((sum, row) => sum + Number(form[row.count] || 0) * passengerPrice(row), 0));
const totalTravelers = computed(() => passengerRows.reduce((sum, row) => sum + Number(form[row.count] || 0), 0));
const extrasTotal = computed(() => form.extraItems.reduce((sum, item) => sum + extraAmount(item), 0));
const estimatedTotal = computed(() => passengerTotal.value + extrasTotal.value);
const formatMoney = (amount: number | string) => `RM ${Number(amount || 0).toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

function passengerPrice(row: PassengerRow): number {
    if (row.price === 'adultUnitPrice') {
        return adultUnitPrice.value;
    }

    return form[row.price] == null ? passengerListPrice(row) : Number(form[row.price] || 0);
}

function passengerListPrice(row: PassengerRow): number {
    const packagePrice = selectedPackage.value;
    if (!packagePrice) {
        return 0;
    }

    const listPriceField = {
        adults: 'listPrice',
        childrenWithBed: 'childWithBedListPrice',
        childrenWithoutBed: 'childWithoutBedListPrice',
        infants: 'infantListPrice',
        single: 'singleListPrice',
    } as const;
    const value = packagePrice[listPriceField[row.count]];

    return Number(value ?? packagePrice.listPrice);
}

function passengerAmount(row: PassengerRow): number {
    return Number(form[row.count] || 0) * passengerPrice(row);
}

function extraLabel(item: Extra): string {
    return item.type === 'CUSTOMS' ? `Customs${item.details ? `: ${item.details}` : ''}` : item.type === 'VISA' ? 'Visa' : 'Tipping';
}

function extraAmount(item: Extra): number {
    return Number(item.quantity || 0) * Number(item.unitPrice || 0) * (item.perTraveler ? totalTravelers.value : 1);
}

function openCustomDepartureCalendar(): void {
    const input = customDepartureDateInput.value as (HTMLInputElement & { showPicker?: () => void }) | null;
    if (!input || input.disabled) return;

    if (typeof input.showPicker === 'function') {
        try {
            input.showPicker();
            return;
        } catch {
        }
    }

    input.focus();
    input.click();
}

watch(() => form.packageId, (value, previous) => {
    if (!props.booking || value !== props.booking.packageId) {
        form.departureId = '';
        form.departureDate = '';
        form.adultUnitPrice = null;
        form.childWithBedUnitPrice = null;
        form.childWithoutBedUnitPrice = null;
        form.infantUnitPrice = null;
        form.singleUnitPrice = null;
    }
    if (value !== previous) {
        form.clearErrors('packageId', 'departureId', 'departureDate', 'adultUnitPrice');
    }
});
watch(() => form.departureId, (value) => {
    if (value) {
        form.departureDate = '';
    }
});
watch(() => form.departureDate, (value) => {
    if (value) {
        form.departureId = '';
    }
});

function validateStep(): boolean {
    form.clearErrors();

    if (activeStep.value === 0) {
        if (form.customerName.trim().length < 2) {
            form.setError('customerName', 'Enter the lead traveller’s name.');
            return false;
        }
        if (!props.booking && form.customerPhone.replace(/\D/g, '').length < 10) {
            form.setError('customerPhone', 'Enter the customer’s phone number.');
            return false;
        }
        const emailInput = document.querySelector<HTMLInputElement>('#customer-email');
        if (form.customerEmail && emailInput && !emailInput.validity.valid) {
            form.setError('customerEmail', 'Enter a valid email address.');
            return false;
        }
    }

    if (activeStep.value === 1 && !form.packageId) {
        form.setError('packageId', 'Choose a travel package to continue.');
        return false;
    }

    if (activeStep.value === 2) {
        if (passengerRows.some((row) => !Number.isInteger(Number(form[row.count])) || Number(form[row.count]) < 0)
            || totalTravelers.value < 1 || totalTravelers.value > 50) {
            form.setError('adults', 'Enter at least one traveller and no more than 50 travellers in total.');
            return false;
        }
        for (const row of passengerRows) {
            const price = passengerPrice(row);
            if (!Number.isFinite(price) || price < 0 || price > passengerListPrice(row)) {
                form.setError(row.price, row.count === 'single' ? 'Enter a valid passenger price.' : 'The passenger price cannot exceed the package list price.');
                return false;
            }
        }
        const invalidExtra = form.extraItems.find((item) => !item.type || (item.type === 'CUSTOMS' && !item.details.trim()) || Number(item.quantity) <= 0 || Number(item.unitPrice) < 0);
        if (invalidExtra) {
            form.setError('extraItems', 'Choose an extra, enter Customs details when selected, and provide a positive quantity and valid price.');
            return false;
        }
    }

    return true;
}

function generateQuoteLink(): void {
    if (!props.booking || generatingQuoteLink.value) return;
    generatingQuoteLink.value = true;
    router.post(`/travel/bookings/${props.booking.id}/quote-link`, {}, {
        preserveScroll: true,
        onSuccess: (response) => {
            generatedQuoteUrl.value = (response.props.flash as { quoteUrl?: string } | undefined)?.quoteUrl ?? '';
        },
        onFinish: () => { generatingQuoteLink.value = false; },
    });
}

function continueStep(): void {
    if (isReadOnly.value) {
        return;
    }
    if (validateStep() && activeStep.value < steps.length - 1) {
        activeStep.value += 1;
    }
}

function previousStep(): void {
    form.clearErrors();
    if (activeStep.value > 0) {
        activeStep.value -= 1;
    }
}

function goToStep(index: number): void {
    if (index < activeStep.value && !isReadOnly.value) {
        form.clearErrors();
        activeStep.value = index;
    }
}

function save(): void {
    if (isReadOnly.value) {
        return;
    }

    const onError = (errors: Record<string, string>) => {
        const fields = Object.keys(errors);
        if (fields.some((field) => ['customerName', 'customerEmail', 'customerPhone', 'enquiryId'].includes(field))) {
            activeStep.value = 0;
        } else if (fields.some((field) => ['packageId', 'departureId', 'departureDate'].includes(field))) {
            activeStep.value = 1;
        } else if (fields.some((field) => ['travelers', 'adults', 'children', 'childrenWithBed', 'childrenWithoutBed', 'infants', 'single', 'adultUnitPrice', 'childWithBedUnitPrice', 'childWithoutBedUnitPrice', 'infantUnitPrice', 'singleUnitPrice', 'sellUnitPrice', 'extraItems'].includes(field) || field.startsWith('extraItems.'))) {
            activeStep.value = 2;
        }
    };

    if (props.booking) {
        form.put(`/travel/bookings/${props.booking.id}`, { onError });
    } else {
        form.post('/travel/bookings', { onError });
    }
}

function closeWizard(): void {
    if (form.processing || confirmationForm.processing) {
        return;
    }
    if (closeTravelForm) {
        closeTravelForm();
        return;
    }
    router.visit('/modules/travel/bookings');
}

function remove(): void {
    if (props.booking && window.confirm('Remove this draft quotation?')) {
        router.delete(`/travel/bookings/${props.booking.id}`);
    }
}

function confirmBooking(): void {
    if (props.booking?.status === 'QUOTED' && !confirmationForm.processing) {
        confirmationForm.clearErrors();
        confirmationDialog.value?.showModal();
    }
}

function submitConfirmation(): void {
    if (props.booking?.status !== 'QUOTED' || confirmationForm.processing) return;

    confirmationForm.post(`/travel/bookings/${props.booking.id}/confirm`, {
        onSuccess: () => confirmationDialog.value?.close(),
    });
}
</script>

<template>
    <AtlasLayout>
        <dl v-if="booking" class="mb-5 grid gap-4 rounded-xl border border-slate-200 bg-white p-4 text-sm sm:grid-cols-2">
            <div><dt class="font-medium text-slate-500">Created by</dt><dd class="mt-1 text-slate-900">{{ booking.createdBy || '—' }}</dd></div>
            <div><dt class="font-medium text-slate-500">Created at</dt><dd class="mt-1 text-slate-900">{{ displayDayMonthYear(booking.created_at) || '—' }}</dd></div>
        </dl>
        <div class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-slate-950/45 p-0 backdrop-blur-[3px] sm:p-5">
            <section class="relative flex min-h-dvh w-full max-w-[860px] flex-col overflow-hidden bg-white shadow-2xl shadow-slate-950/20 sm:min-h-0 sm:max-h-[calc(100dvh-2.5rem)] sm:rounded-2xl" role="dialog" aria-modal="true" aria-labelledby="journey-title" aria-describedby="journey-description">
                <header class="flex shrink-0 items-start justify-between gap-4 px-5 pb-4 pt-5 sm:px-7 sm:pt-5">
                    <div>
                        <h1 id="journey-title" class="text-lg font-semibold tracking-tight text-slate-900 sm:text-xl">{{ booking ? `Update quotation ${booking.reference}` : 'Create a new journey' }}</h1>
                        <p id="journey-description" class="mt-1 text-sm leading-5 text-slate-500">Prepare a connected package quote, then convert it to a booking when the customer confirms.</p>
                    </div>
                    <button type="button" aria-label="Close booking creation" class="grid size-11 shrink-0 cursor-pointer place-items-center rounded-xl bg-slate-100 text-slate-700 transition hover:bg-slate-200 hover:text-slate-950 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 disabled:cursor-default disabled:opacity-40" @click="closeWizard"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" class="size-6"><path d="m6 6 12 12M18 6 6 18" /></svg></button>
                </header>

                <nav class="shrink-0 border-y border-slate-100 px-5 py-3 sm:px-7" aria-label="Booking creation steps">
                    <ol class="grid grid-cols-4 gap-2">
                        <li v-for="(step, index) in steps" :key="step">
                            <button type="button" :aria-current="activeStep === index ? 'step' : undefined" :disabled="index >= activeStep || isReadOnly" class="flex w-full items-center gap-2 text-left disabled:cursor-default" @click="goToStep(index)">
                                <span :class="activeStep === index ? 'bg-atlas-600 text-white' : index < activeStep ? 'bg-atlas-50 text-atlas-700' : 'bg-slate-100 text-slate-500'" class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs font-semibold">{{ index + 1 }}</span>
                                <span :class="activeStep === index ? 'font-medium text-atlas-700' : 'text-slate-500'" class="hidden text-xs sm:inline sm:text-sm">{{ step }}</span>
                            </button>
                        </li>
                    </ol>
                </nav>

                <form class="flex min-h-0 flex-1 flex-col" @submit.prevent="activeStep < steps.length - 1 ? continueStep() : save()">
                    <div class="min-h-0 flex-1 overflow-y-auto px-5 py-5 sm:px-7 sm:py-6">
                        <div v-if="isReadOnly" class="mb-5 rounded-xl border border-atlas-100 bg-atlas-50 px-4 py-3 text-sm text-atlas-800">
                            <p class="font-semibold">This booking is {{ booking?.status.toLowerCase() }} and can no longer be edited here.</p>
                            <p v-if="booking?.financeInvoiceNumber" class="mt-1">Finance invoice {{ booking.financeInvoiceNumber }}</p>
                            <p v-if="booking?.financeSyncError" class="mt-1 text-red-700">{{ booking.financeSyncError }}</p>
                            <div v-if="booking?.financeInvoiceId" class="mt-3 flex flex-wrap gap-4">
                                <Link :href="`/travel/invoices/${booking.financeInvoiceId}`" class="font-semibold underline">View invoice {{ booking.financeInvoiceNumber }}</Link>
                                <a :href="`/travel/invoices/${booking.financeInvoiceId}/pdf`" class="font-semibold underline">Download PDF</a>
                            </div>
                        </div>

                        <section v-if="activeStep === 0" aria-labelledby="step-customer-title">
                            <h2 id="step-customer-title" class="text-xl font-semibold text-slate-900">Who is travelling?</h2>
                            <p class="mt-1 text-sm text-slate-500">Add the lead customer. You can prepare the quotation before assigning individual passengers.</p>

                            <div class="mt-5 grid gap-x-4 gap-y-4 sm:grid-cols-2">
                                <label for="customer-name" class="text-xs font-medium text-slate-600">Lead traveller name <span class="text-rose-600">*</span>
                                    <input id="customer-name" v-model="form.customerName" required minlength="2" maxlength="160" autocomplete="name" placeholder="Full name" :disabled="isReadOnly" class="mt-1.5 h-11 w-full rounded-lg border border-slate-300 bg-white px-3 text-sm text-slate-900 outline-none transition placeholder:text-slate-400 focus:border-atlas-500 focus:ring-2 focus:ring-atlas-100 disabled:bg-slate-50">
                                </label>
                                <label for="customer-phone" class="text-xs font-medium text-slate-600">WhatsApp / phone <span v-if="!booking" class="text-rose-600">*</span>
                                    <span class="mt-1.5 grid grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)] gap-2">
                                        <select v-model="selectedPhoneCountryIso2" aria-label="Country calling code" autocomplete="tel-country-code" :disabled="isReadOnly" class="h-11 min-w-0 rounded-lg border border-slate-300 bg-white px-2 text-sm text-slate-900 outline-none transition focus:border-atlas-500 focus:ring-2 focus:ring-atlas-100 disabled:bg-slate-50">
                                            <option v-for="country in PHONE_COUNTRIES" :key="country.iso2" :value="country.iso2">{{ country.name }} ({{ country.callingCode }})</option>
                                        </select>
                                        <input id="customer-phone" v-model="phoneNationalNumber" type="tel" maxlength="32" autocomplete="tel-national" placeholder="Phone number" :required="!booking" :disabled="isReadOnly" :aria-invalid="Boolean(form.errors.customerPhone)" class="h-11 min-w-0 rounded-lg border border-slate-300 bg-white px-3 text-sm text-slate-900 outline-none transition placeholder:text-slate-400 focus:border-atlas-500 focus:ring-2 focus:ring-atlas-100 disabled:bg-slate-50">
                                    </span>
                                    <span v-if="form.errors.customerPhone" class="mt-1 block text-[11px] font-normal text-rose-600">{{ form.errors.customerPhone }}</span>
                                    <span v-else class="mt-1 block text-[11px] font-normal text-slate-400">{{ booking ? 'Optional' : `Required · ${selectedPhoneCountry.callingCode} added automatically` }}</span>
                                </label>
                                <label for="customer-email" class="text-xs font-medium text-slate-600">Email address
                                    <input id="customer-email" v-model="form.customerEmail" type="email" maxlength="255" autocomplete="email" placeholder="traveler@example.com" :disabled="isReadOnly" class="mt-1.5 h-11 w-full rounded-lg border border-slate-300 bg-white px-3 text-sm text-slate-900 outline-none transition placeholder:text-slate-400 focus:border-atlas-500 focus:ring-2 focus:ring-atlas-100 disabled:bg-slate-50">
                                    <span class="mt-1 block text-[11px] font-normal text-slate-400">Optional</span>
                                </label>
                            </div>
                        </section>

                        <section v-else-if="activeStep === 1" aria-labelledby="step-departure-title">
                            <h2 id="step-departure-title" class="text-xl font-semibold text-slate-900">Choose their next destination</h2>
                            <p class="mt-1 text-sm text-slate-500">Select a package. Departure dates are optional while the customer is still deciding.</p>

                            <label for="package-search" class="sr-only">Search packages</label>
                            <input id="package-search" v-model="packageSearch" type="search" placeholder="Search packages or destinations" :disabled="isReadOnly" class="mt-4 h-10 w-full max-w-sm rounded-lg border border-slate-300 bg-white px-3 text-sm outline-none transition placeholder:text-slate-400 focus:border-atlas-500 focus:ring-2 focus:ring-atlas-100 disabled:bg-slate-50"><button v-if="packageSearch" type="button" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="packageSearch = ''">Clear</button>
                            <div class="mt-3 grid max-h-[min(42vh,360px)] min-h-[180px] gap-2 overflow-y-auto pr-1 sm:grid-cols-2">
                                <button v-for="item in filteredPackages" :key="item.id" type="button" :aria-pressed="form.packageId === item.id" :disabled="isReadOnly" :class="form.packageId === item.id ? 'border-atlas-500 bg-atlas-50 ring-1 ring-atlas-500' : 'border-slate-200 bg-white hover:border-atlas-300 hover:bg-slate-50'" class="flex min-h-[78px] items-center justify-between gap-3 rounded-xl border px-3.5 py-3 text-left transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-300 disabled:cursor-default" @click="form.packageId = item.id">
                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate text-sm font-semibold text-slate-900">{{ item.name }}</span>
                                        <span class="mt-1 block truncate text-xs text-slate-500">{{ item.destination }}<span v-if="item.region"> · {{ item.region }}</span> · {{ item.durationDays }}D{{ item.durationNights }}N</span>
                                        <span class="mt-1 block truncate text-[11px] text-slate-400">{{ item.code }} · {{ packageDepartureSummary(item.id) }}</span>
                                    </span>
                                    <span class="shrink-0 text-right"><span class="block whitespace-nowrap text-sm font-semibold text-atlas-800">{{ formatMoney(item.promoPrice ?? item.listPrice) }}</span><span class="block text-[10px] text-slate-500">per traveller</span></span>
                                </button>
                                <p v-if="!filteredPackages.length" class="py-5 text-sm text-slate-500 sm:col-span-2">No packages match that search.</p>
                            </div>
                        </section>

                        <section v-else-if="activeStep === 2" aria-labelledby="step-pricing-title">
                            <h2 id="step-pricing-title" class="text-xl font-semibold text-slate-900">Passengers & pricing</h2>
                            <p class="mt-1 text-sm text-slate-500">Set the passenger count and quotation amount. Add any travel-related items your customer needs.</p>

                            <div class="mt-5 overflow-hidden rounded-xl border border-slate-200">
                                <div class="grid grid-cols-[minmax(0,1.5fr)_minmax(90px,.7fr)_minmax(130px,1fr)_minmax(110px,.9fr)] gap-3 bg-slate-50 px-3 py-2.5 text-[11px] font-semibold uppercase tracking-wide text-slate-500 sm:px-4">
                                    <span>Passenger type</span><span>No pax</span><span>Price (MYR)</span><span class="text-right">Amount</span>
                                </div>
                                <div v-for="row in passengerRows" :key="row.count" class="grid grid-cols-[minmax(0,1.5fr)_minmax(90px,.7fr)_minmax(130px,1fr)_minmax(110px,.9fr)] items-center gap-3 border-t border-slate-100 px-3 py-2.5 sm:px-4">
                                    <label :for="`pax-${row.count}`" class="text-xs font-medium text-slate-700">{{ row.label }}</label>
                                    <input :id="`pax-${row.count}`" v-model.number="form[row.count]" type="number" min="0" max="50" :disabled="isReadOnly" class="h-9 w-full rounded-lg border border-slate-300 px-2.5 text-sm outline-none focus:border-atlas-500 focus:ring-2 focus:ring-atlas-100 disabled:bg-slate-50">
                                    <div>
                                        <input :id="`price-${row.price}`" v-model.number="form[row.price]" type="number" min="0" :max="passengerListPrice(row)" step="0.01" :placeholder="String(row.count === 'adults' ? (selectedPackage?.promoPrice ?? selectedPackage?.listPrice ?? '') : passengerListPrice(row))" :disabled="isReadOnly" :aria-label="`${row.label} price in MYR`" class="h-9 w-full rounded-lg border border-slate-300 px-2.5 text-sm outline-none focus:border-atlas-500 focus:ring-2 focus:ring-atlas-100 disabled:bg-slate-50">
                                        <span class="mt-1 block text-[10px] leading-3 text-slate-400">Package list: {{ formatMoney(passengerListPrice(row)) }}</span>
                                    </div>
                                    <span class="text-right text-xs font-medium text-slate-700">{{ formatMoney(passengerAmount(row)) }}</span>
                                </div>
                                <div class="flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 bg-white px-3 py-2.5 text-xs text-slate-600 sm:px-4">
                                    <span>Total passengers <strong class="text-slate-800">{{ totalTravelers }}</strong></span>
                                    <span>Passenger total <strong class="text-slate-800">{{ formatMoney(passengerTotal) }}</strong></span>
                                </div>
                            </div>

                            <div class="mt-6 border-t border-slate-100 pt-4">
                                <div class="flex items-center justify-between gap-3"><div><h3 class="text-sm font-semibold text-slate-800">Travel extras</h3><p class="mt-0.5 text-xs text-slate-500">Add tipping, visa or customs charges to this quotation.</p></div><button type="button" :disabled="isReadOnly || form.extraItems.length >= 30" class="shrink-0 rounded-lg border border-atlas-200 px-3 py-2 text-xs font-semibold text-atlas-700 transition hover:bg-atlas-50 disabled:opacity-50" @click="form.extraItems.push({ type: 'TIPPING', details: '', name: 'Tipping', quantity: 1, unitPrice: 0, perTraveler: false })">+ Add item</button></div>
                                <div v-for="(item, index) in form.extraItems" :key="index" class="mt-3 grid gap-2 rounded-xl border border-slate-200 p-3 sm:grid-cols-[minmax(0,1.3fr)_minmax(0,1.2fr)_minmax(78px,.65fr)_minmax(100px,.8fr)_minmax(100px,.8fr)_auto]">
                                    <label :for="`extra-type-${index}`" class="text-[11px] font-medium text-slate-500">Extra item<select :id="`extra-type-${index}`" v-model="item.type" :disabled="isReadOnly" class="mt-1 h-9 w-full rounded-md border border-slate-300 bg-white px-2 text-sm outline-none focus:border-atlas-500 focus:ring-2 focus:ring-atlas-100 disabled:bg-slate-50"><option value="TIPPING">Tipping</option><option value="VISA">Visa</option><option value="CUSTOMS">Customs</option></select></label>
                                    <label v-if="item.type === 'CUSTOMS'" :for="`extra-details-${index}`" class="text-[11px] font-medium text-slate-500">Customs details<input :id="`extra-details-${index}`" v-model="item.details" :disabled="isReadOnly" placeholder="Describe the customs item" maxlength="120" class="mt-1 h-9 w-full rounded-md border border-slate-300 px-2 text-sm outline-none focus:border-atlas-500 focus:ring-2 focus:ring-atlas-100 disabled:bg-slate-50"></label>
                                    <div v-else aria-hidden="true" class="hidden sm:block"></div>
                                    <label class="text-[11px] font-medium text-slate-500">Quantity<input v-model.number="item.quantity" :disabled="isReadOnly" type="number" step="0.01" min="0.01" class="mt-1 h-9 w-full rounded-md border border-slate-300 px-2 text-sm outline-none focus:border-atlas-500 focus:ring-2 focus:ring-atlas-100 disabled:bg-slate-50"></label>
                                    <label class="text-[11px] font-medium text-slate-500">Unit price<input v-model.number="item.unitPrice" :disabled="isReadOnly" type="number" step="0.01" min="0" class="mt-1 h-9 w-full rounded-md border border-slate-300 px-2 text-sm outline-none focus:border-atlas-500 focus:ring-2 focus:ring-atlas-100 disabled:bg-slate-50"></label>
                                    <div class="text-[11px] font-medium text-slate-500">Amount<span class="mt-1 flex h-9 items-center rounded-md bg-slate-50 px-2 text-sm font-semibold text-slate-800">{{ formatMoney(extraAmount(item)) }}</span></div>
                                    <button v-if="!isReadOnly" type="button" :aria-label="`Remove ${extraLabel(item)}`" class="self-end rounded-md px-2 py-2 text-xs font-medium text-rose-700 hover:bg-rose-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rose-300" @click="form.extraItems.splice(index, 1)"><svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" class="size-4"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h12M8 6V4h4v2m-7 0 .6 10h6.8L13 6m-4 3v4m2-4v4"/></svg></button>
                                    <label :for="`extra-per-traveler-${index}`" class="inline-flex min-h-10 w-full cursor-pointer items-center gap-2 rounded-lg px-2 text-xs text-slate-600 transition hover:bg-atlas-50 focus-within:ring-2 focus-within:ring-atlas-200 sm:col-span-6">
                                        <input :id="`extra-per-traveler-${index}`" v-model="item.perTraveler" type="checkbox" :disabled="isReadOnly" class="size-4 shrink-0 rounded border-slate-300 accent-atlas-600 disabled:opacity-60">
                                        <span class="min-w-0 break-words">{{ extraLabel(item) }} applies to each passenger</span>
                                    </label>
                                </div>
                                <p v-if="!form.extraItems.length" class="mt-3 rounded-lg bg-slate-50 px-3 py-3 text-xs text-slate-500">No additional items added.</p>
                            </div>

                            <div class="mt-5 flex items-center justify-between rounded-xl bg-atlas-50 px-4 py-3"><span class="text-sm font-medium text-slate-700">Estimated quote total</span><strong class="text-lg font-semibold text-atlas-800">{{ formatMoney(estimatedTotal) }}</strong></div>
                        </section>

                        <section v-else aria-labelledby="step-review-title">
                            <h2 id="step-review-title" class="text-xl font-semibold text-slate-900">Review quotation</h2>
                            <p class="mt-1 text-sm text-slate-500">Check the details before saving. Saving a quotation does not create a Finance invoice.</p>

                            <div class="mt-5 grid overflow-hidden rounded-xl border border-atlas-100 bg-white sm:grid-cols-2">
                                <section class="border-b border-atlas-100 p-4 sm:border-r" aria-labelledby="review-customer-title">
                                    <div class="flex items-center justify-between gap-3">
                                        <h3 id="review-customer-title" class="text-[10px] font-semibold uppercase tracking-[0.12em] text-atlas-700">Lead customer</h3>
                                        <button v-if="!isReadOnly" type="button" class="text-xs font-semibold text-atlas-700 hover:underline" @click="goToStep(0)">Edit</button>
                                    </div>
                                    <p class="mt-1.5 text-sm font-semibold text-slate-900">{{ form.customerName }}</p>
                                    <p class="mt-1 text-xs text-slate-500">{{ form.customerEmail || 'No email' }} · {{ form.customerPhone || 'No phone' }}</p>
                                </section>

                                <section class="border-b border-atlas-100 p-4" aria-labelledby="review-package-title">
                                    <div class="flex items-center justify-between gap-3">
                                        <h3 id="review-package-title" class="text-[10px] font-semibold uppercase tracking-[0.12em] text-atlas-700">Package & departure</h3>
                                        <button v-if="!isReadOnly" type="button" class="text-xs font-semibold text-atlas-700 hover:underline" @click="goToStep(1)">Edit</button>
                                    </div>
                                    <p class="mt-1.5 text-sm font-semibold text-slate-900">{{ selectedPackage?.name || 'No package selected' }}</p>
                                    <p class="mt-1 text-xs text-slate-500">{{ selectedPackage?.destination }}<span v-if="selectedPackage?.region"> · {{ selectedPackage.region }}</span><span> · {{ selectedDeparture ? formatDepartureDate(selectedDeparture.departureDate) : form.departureDate ? formatDepartureDate(form.departureDate) : 'Date to be confirmed' }}</span></p>
                                </section>

                                <section class="border-b border-atlas-100 p-4 sm:border-b-0 sm:border-r" aria-labelledby="review-travelers-title">
                                    <div class="flex items-center justify-between gap-3">
                                        <h3 id="review-travelers-title" class="text-[10px] font-semibold uppercase tracking-[0.12em] text-atlas-700">Travellers</h3>
                                        <button v-if="!isReadOnly" type="button" class="text-xs font-semibold text-atlas-700 hover:underline" @click="goToStep(2)">Edit</button>
                                    </div>
                                    <p class="mt-1.5 text-sm font-semibold text-slate-900">{{ totalTravelers }} total passengers</p>
                                    <ul class="mt-2 space-y-1 text-xs text-slate-500">
                                        <li v-for="row in passengerRows.filter((item) => Number(form[item.count]) > 0)" :key="row.count">{{ row.label }} · {{ form[row.count] }} × {{ formatMoney(passengerPrice(row)) }} = {{ formatMoney(passengerAmount(row)) }}</li>
                                    </ul>
                                    <ul v-if="form.extraItems.length" class="mt-2 space-y-1 text-xs text-slate-500">
                                        <li v-for="(item, index) in form.extraItems" :key="index">{{ extraLabel(item) }} · {{ item.quantity }} × {{ formatMoney(item.unitPrice) }}<span v-if="item.perTraveler"> per traveller</span></li>
                                    </ul>
                                </section>

                                <section class="bg-atlas-50 p-4" aria-labelledby="review-total-title">
                                    <h3 id="review-total-title" class="text-[10px] font-semibold uppercase tracking-[0.12em] text-atlas-700">Quote total</h3>
                                    <p class="mt-1.5 text-xl font-bold text-atlas-800">{{ formatMoney(estimatedTotal) }}</p>
                                    <p class="mt-1 text-xs text-slate-600">Invoice created when the quotation is confirmed as a booking.</p>
                                </section>
                            </div>

                            <aside class="mt-3 rounded-lg border border-amber-200 bg-amber-50/80 px-4 py-3" aria-labelledby="package-terms-title">
                                <h3 id="package-terms-title" class="text-xs font-semibold text-amber-900">Package terms to reconfirm</h3>
                                <p class="mt-1.5 whitespace-pre-line text-[11px] leading-4 text-amber-900/75">{{ selectedPackage?.specialRequirements || 'Confirm the departure date, availability, flights, hotels, package price, payment terms and passenger minimum with the supplier before offering this trip.' }}</p>
                                <p v-if="selectedPackage?.defaultMinPax" class="mt-1.5 text-[11px] font-medium text-amber-900">Configured package minimum: {{ selectedPackage.defaultMinPax }} travellers.</p>
                            </aside>

                            <div v-if="booking?.status === 'QUOTED'" class="mt-4 rounded-xl border border-atlas-100 bg-atlas-50 p-4">
                                <h3 class="text-sm font-semibold text-slate-800">Customer quote acceptance</h3>
                                <p class="mt-1 text-xs leading-5 text-slate-600">Generate a seven-day acceptance link to this quotation snapshot. Saving changes supersedes earlier links.</p>
                                <button type="button" :disabled="generatingQuoteLink" class="mt-3 rounded-lg bg-atlas-600 px-3 py-2 text-xs font-semibold text-white hover:bg-atlas-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-300 disabled:cursor-wait disabled:opacity-60" @click="generateQuoteLink">{{ generatingQuoteLink ? 'Generating link…' : 'Generate new link' }}</button>
                                <a v-if="quoteUrl" :href="quoteUrl" target="_blank" rel="noopener noreferrer" class="mt-3 block break-all text-xs font-medium text-atlas-700 underline">{{ quoteUrl }}</a>
                            </div>
                            <div v-if="booking?.status === 'CONFIRMED'" class="mt-4 rounded-xl border border-slate-200 p-4"><p class="text-sm font-semibold text-slate-800">{{ booking.financeInvoiceNumber ? `Finance invoice ${booking.financeInvoiceNumber}` : 'Finance invoice pending' }}</p><p v-if="booking.financeSyncError" class="mt-1 text-xs text-rose-700">{{ booking.financeSyncError }}</p><button v-if="canRetryInvoice && !booking.financeInvoiceId" type="button" class="mt-2 text-xs font-semibold text-atlas-700 hover:underline" @click="router.post(`/travel/bookings/${booking.id}/retry-invoice`)">Retry invoice sync</button><Link :href="`/travel/bookings/${booking.id}/passengers`" class="mt-3 inline-flex text-xs font-semibold text-atlas-700 hover:underline">Manage passengers and rooming →</Link></div>
                        </section>

                        <div v-if="Object.keys(form.errors).length" class="mt-4 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700" role="alert"><p v-for="(message, field) in form.errors" :key="field">{{ message }}</p></div>
                    </div>

                    <section v-if="activeStep === 1" aria-labelledby="departure-date-label" class="shrink-0 border-t border-slate-100 bg-slate-50/70 px-5 py-3 sm:px-7">
                        <div class="grid gap-3 sm:grid-cols-[minmax(150px,1fr)_minmax(220px,1.2fr)_minmax(200px,1fr)] sm:items-center">
                            <div>
                                <h3 id="departure-date-label" class="text-sm font-semibold text-slate-800">Departure date</h3>
                                <p class="mt-0.5 text-[11px] leading-4 text-slate-500">Choose a scheduled date, set a custom date, or leave it undecided.</p>
                            </div>
                            <label for="scheduled-departure" class="sr-only">Choose a scheduled departure</label>
                            <select id="scheduled-departure" v-model="form.departureId" :disabled="isReadOnly || !selectedPackage || !departureDateOptions.length || !!form.departureDate" class="h-10 w-full rounded-lg border border-slate-300 bg-white px-3 text-sm text-slate-700 outline-none transition focus:border-atlas-500 focus:ring-2 focus:ring-atlas-100 disabled:bg-slate-100 disabled:text-slate-400">
                                <option value="">{{ selectedPackage ? (departureDateOptions.length ? 'Choose a scheduled departure' : 'No scheduled departure') : 'Select a package first' }}</option>
                                <option v-for="departure in departureDateOptions" :key="departure.id" :value="departure.id">{{ departure.label }}</option>
                            </select>
                            <div class="flex h-10 items-center gap-2 rounded-lg border border-slate-300 bg-white px-3 text-sm text-slate-600 transition focus-within:border-atlas-500 focus-within:ring-2 focus-within:ring-atlas-100" :class="!selectedPackage || isReadOnly ? 'bg-slate-100 text-slate-400' : ''">
                                <label for="custom-departure-date" class="sr-only">Custom departure date</label>
                                <input id="custom-departure-date" v-model="customDepartureDisplay" type="text" inputmode="numeric" placeholder="DD/MM/YYYY" maxlength="10" :disabled="isReadOnly || !selectedPackage || !!form.departureId" class="min-w-0 flex-1 bg-transparent text-sm text-slate-700 outline-none disabled:text-slate-400">
                                <input aria-label="Choose custom departure date" tabindex="-1" ref="customDepartureDateInput" v-model="form.departureDate" type="date" :min="todayIso" :disabled="isReadOnly || !selectedPackage || !!form.departureId" class="sr-only">
                                <button type="button" aria-label="Open custom departure date calendar" :disabled="isReadOnly || !selectedPackage || !!form.departureId" class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-md text-atlas-700 transition hover:bg-atlas-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-300 disabled:cursor-not-allowed disabled:text-slate-400" @click="openCustomDepartureCalendar">
                                    <svg aria-hidden="true" viewBox="0 0 20 20" fill="none" class="h-4 w-4" xmlns="http://www.w3.org/2000/svg"><rect x="2.75" y="4.25" width="14.5" height="13" rx="2" stroke="currentColor" stroke-width="1.5"/><path d="M6.25 2.75v3M13.75 2.75v3M3 8h14" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><path d="M6.5 11h.01M10 11h.01M13.5 11h.01M6.5 14h.01M10 14h.01" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                                </button>
                            </div>
                        </div>
                        <button v-if="!isReadOnly && (form.departureId || form.departureDate)" type="button" class="mt-2 text-xs font-semibold text-atlas-700 hover:underline" @click="form.departureId = ''; form.departureDate = ''">Clear date selection</button>
                    </section>

                    <footer class="flex shrink-0 items-center justify-between gap-3 border-t border-slate-100 bg-white px-5 py-4 sm:px-7">
                        <div class="flex items-center gap-3">
                            <button v-if="activeStep === 0" type="button" class="rounded-lg border border-slate-300 px-4 py-2.5 text-sm font-medium text-slate-700 transition hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-300" @click="closeWizard">Cancel</button>
                            <button v-else type="button" class="rounded-lg border border-slate-300 px-4 py-2.5 text-sm font-medium text-slate-700 transition hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-300" @click="previousStep">Back</button>
                            <span class="hidden text-xs text-slate-400 sm:inline">Step {{ activeStep + 1 }} of {{ steps.length }}</span>
                        </div>
                        <div class="flex flex-wrap items-center justify-end gap-3">
                            <button v-if="booking?.status === 'QUOTED' && activeStep === steps.length - 1" type="button" class="hidden text-xs font-medium text-rose-700 hover:underline sm:inline" @click="remove" aria-label="Delete draft" title="Delete draft"><svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" class="size-4"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h12M8 6V4h4v2m-7 0 .6 10h6.8L13 6m-4 3v4m2-4v4"/></svg></button>
                            <button v-if="activeStep < steps.length - 1" type="button" :disabled="isReadOnly" class="inline-flex items-center gap-2 rounded-lg bg-atlas-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-atlas-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-300 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50" @click="continueStep">Continue <span aria-hidden="true">→</span></button>
                            <button v-else-if="!isReadOnly" type="submit" :disabled="form.processing || !form.packageId" class="inline-flex items-center gap-2 rounded-lg bg-atlas-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-atlas-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-300 focus-visible:ring-offset-2 disabled:cursor-wait disabled:opacity-50">{{ form.processing ? 'Saving…' : booking ? 'Save changes' : 'Save quotation' }}</button>
                            <button v-else type="button" class="rounded-lg bg-atlas-600 px-4 py-2.5 text-sm font-semibold text-white" @click="closeWizard">Done</button>
                        <button v-if="booking?.status === 'QUOTED' && activeStep === steps.length - 1" type="button" :disabled="form.processing || confirmationForm.processing" class="inline-flex items-center justify-center gap-2 rounded-xl bg-emerald-600 px-4 py-3 text-sm font-semibold text-white shadow-md shadow-emerald-600/20 transition hover:bg-emerald-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-400 focus-visible:ring-offset-2 disabled:opacity-50 sm:px-5" @click="confirmBooking">
                            <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="size-5 shrink-0"><path stroke-linecap="round" stroke-linejoin="round" d="m5 12 4 4L19 6"/></svg>
                            <span>Confirm and issue invoice</span>
                        </button>
                        </div>
                    </footer>
                </form>
            </section>
        </div>
        <dialog ref="confirmationDialog" aria-labelledby="confirm-booking-title" aria-describedby="confirm-booking-description" class="m-auto w-[calc(100%-2rem)] max-w-md rounded-2xl border-0 bg-white p-0 text-slate-900 shadow-2xl backdrop:bg-slate-950/55 backdrop:backdrop-blur-sm" @cancel="confirmationForm.processing && $event.preventDefault()">
            <div class="p-6 sm:p-7">
                <div class="mb-5 flex size-12 items-center justify-center rounded-2xl bg-emerald-50 text-emerald-600">
                    <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="size-6"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4M9 3h6l1 2h3v16H5V5h3l1-2Z"/></svg>
                </div>
                <h2 id="confirm-booking-title" class="text-xl font-semibold tracking-tight">Confirm this booking?</h2>
                <p id="confirm-booking-description" class="mt-2 text-sm leading-6 text-slate-600">This will confirm the saved quotation and issue its Finance invoice. The quotation will no longer be editable.</p>
                <div class="mt-5 rounded-xl border border-slate-200 bg-slate-50 p-4">
                    <p class="text-xs font-medium uppercase tracking-wide text-slate-500">Quotation</p>
                    <p class="mt-1 font-semibold">{{ booking?.reference }}</p>
                    <p class="mt-1 text-sm text-slate-600">{{ customer?.name }}</p>
                </div>
                <p v-if="form.isDirty" class="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">You have unsaved changes. Cancel and save them first if you want them included in this booking.</p>
                <div v-if="Object.keys(confirmationForm.errors).length" role="alert" class="mt-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700"><p v-for="(message, field) in confirmationForm.errors" :key="field">{{ message }}</p></div>
                <div class="mt-6 flex flex-wrap justify-end gap-3">
                    <button type="button" autofocus :disabled="confirmationForm.processing" class="rounded-xl border border-slate-300 px-4 py-3 text-sm font-semibold text-slate-700 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-300 disabled:opacity-50" @click="confirmationDialog?.close()">Cancel</button>
                    <button type="button" :disabled="confirmationForm.processing" class="rounded-xl bg-emerald-600 px-5 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-emerald-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-400 focus-visible:ring-offset-2 disabled:cursor-wait disabled:opacity-50" @click="submitConfirmation">{{ confirmationForm.processing ? 'Confirming…' : 'Confirm and issue invoice' }}</button>
                </div>
            </div>
        </dialog>
    </AtlasLayout>
</template>

<style scoped>
.hide-native-calendar-icon::-webkit-calendar-picker-indicator {
    display: none;
}
</style>
