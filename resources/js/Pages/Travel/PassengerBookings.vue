<script setup lang="ts">
import ActionIcon from '../../Components/ActionIcon.vue';
import { Link } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';

interface Booking {
    id: string;
    reference: string;
    travelers: number;
    customerName: string;
    packageName: string;
    destination: string | null;
    departureDate: string | null;
    passengerCount: number;
}

defineProps<{
    bookings: { data: Booking[]; total: number; prev_page_url: string | null; next_page_url: string | null };
}>();

function displayDate(value: string | null): string {
    if (!value) return 'Date to be confirmed';

    return new Date(`${value.slice(0, 10)}T00:00:00`).toLocaleDateString('en-MY', {
        day: 'numeric', month: 'short', year: 'numeric',
    });
}
</script>

<template>
    <AtlasLayout>
        <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
            <header class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-4">
                <div>
                    <h1 class="text-lg font-semibold text-slate-900">Passengers</h1>
                    <p class="mt-1 text-sm text-slate-500">Manage passenger details and room assignments for confirmed bookings.</p>
                </div>
                <span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-medium text-slate-600">{{ bookings.total.toLocaleString() }} confirmed bookings</span>
            </header>

            <div class="overflow-x-auto">
                <table class="w-full min-w-[850px] text-left text-sm">
                    <thead class="border-b border-slate-200 bg-slate-50/80 text-[10px] font-semibold uppercase tracking-wide text-slate-500">
                        <tr>
                            <th class="px-5 py-3">Booking</th>
                            <th class="px-4 py-3">Customer</th>
                            <th class="px-4 py-3">Package / departure</th>
                            <th class="px-4 py-3">Passenger records</th>
                            <th class="px-5 py-3">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr v-for="booking in bookings.data" :key="booking.id" class="hover:bg-slate-50/60">
                            <td class="px-5 py-3 font-medium text-slate-800">{{ booking.reference }}</td>
                            <td class="px-4 py-3 text-slate-700">{{ booking.customerName }}</td>
                            <td class="px-4 py-3"><span class="block font-medium text-slate-700">{{ booking.packageName }}</span><span class="mt-1 block text-xs text-slate-500">{{ booking.destination || '—' }} · {{ displayDate(booking.departureDate) }}</span></td>
                            <td class="px-4 py-3"><span class="font-medium text-slate-700">{{ booking.passengerCount }} / {{ booking.travelers }}</span><span class="mt-1 block text-xs text-slate-500">passenger details recorded</span></td>
                            <td class="px-5 py-3"><Link :href="`/travel/bookings/${booking.id}/passengers`" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Manage passengers" title="Manage passengers"><ActionIcon name="people" /></Link></td>
                        </tr>
                        <tr v-if="bookings.data.length === 0"><td colspan="5" class="px-5 py-14 text-center text-sm text-slate-500">No confirmed bookings are ready for passenger management.</td></tr>
                    </tbody>
                </table>
            </div>

            <footer class="flex items-center justify-between border-t border-slate-200 px-5 py-3 text-sm">
                <Link v-if="bookings.prev_page_url" :href="bookings.prev_page_url" class="font-medium text-atlas-700 hover:underline">← Previous</Link><span v-else class="text-slate-300">← Previous</span>
                <span class="text-xs text-slate-500">Showing {{ bookings.data.length }} of {{ bookings.total.toLocaleString() }}</span>
                <Link v-if="bookings.next_page_url" :href="bookings.next_page_url" class="font-medium text-atlas-700 hover:underline">Next →</Link><span v-else class="text-slate-300">Next →</span>
            </footer>
        </section>
    </AtlasLayout>
</template>
