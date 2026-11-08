<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';
import { confirmAction } from '../../confirmAction';

type Conversation = {
    id: string;
    customerPhone: string;
    customerName: string | null;
    status: string;
    assignedToUserId: string | null;
    enquiryId: string | null;
    lastInboundAt: string | null;
    lastOutboundAt: string | null;
    firstStaffResponseAt: string | null;
    optedOutAt: string | null;
    displayPhoneNumber: string;
    targetPackageName: string | null;
    assignedStaffName: string | null;
    senderLineActive?: boolean;
};
type Message = { id: string; senderType: string; body: string; status: string; createdAt: string };
type Quote = { id: string; reference: string; total: number };

const props = defineProps<{
    conversations: Conversation[];
    selected: Conversation | null;
    messages: Message[];
    team: { id: string; name: string }[];
    quotes: Quote[];
    canManage: boolean;
    configured: boolean;
}>();

const form = useForm({ body: '' });
const assignee = ref(props.selected?.assignedToUserId ?? '');
const search = ref('');
const activeFilter = ref<'ALL' | 'OPEN' | 'UNASSIGNED' | 'CLOSED'>('ALL');
const filteredConversations = computed(() => {
    const query = search.value.trim().toLocaleLowerCase();

    return props.conversations.filter((conversation) => {
        const matchesFilter = activeFilter.value === 'ALL'
            || (activeFilter.value === 'UNASSIGNED' && !conversation.assignedToUserId)
            || conversation.status === activeFilter.value;
        const searchableText = [conversation.customerName, conversation.customerPhone, conversation.targetPackageName, conversation.assignedStaffName]
            .filter(Boolean)
            .join(' ')
            .toLocaleLowerCase();

        return matchesFilter && (!query || searchableText.includes(query));
    });
});

watch(() => props.selected?.id, () => {
    assignee.value = props.selected?.assignedToUserId ?? '';
});

let poll: ReturnType<typeof setInterval> | null = null;
onMounted(() => {
    poll = setInterval(() => router.reload({ only: ['conversations', 'selected', 'messages'], preserveState: true }), 15000);
});
onUnmounted(() => {
    if (poll) {
        clearInterval(poll);
    }
});

function send(): void {
    if (props.selected) {
        form.post(`/travel/whatsapp/${props.selected.id}/messages`, { onSuccess: () => form.reset() });
    }
}

async function setStatus(status: 'OPEN' | 'CLOSED'): Promise<void> {
    if (props.selected && await confirmAction(`${status === 'OPEN' ? 'Reopen' : 'Close'} this conversation?`)) {
        router.post(`/travel/whatsapp/${props.selected.id}/status`, { status });
    }
}

function assign(): void {
    if (props.selected && assignee.value) {
        router.post(`/travel/whatsapp/${props.selected.id}/assign`, { assignedToUserId: assignee.value });
    }
}

async function sendQuote(bookingId: string): Promise<void> {
    if (props.selected && await confirmAction('Send this quotation link to the customer on WhatsApp?')) {
        router.post(`/travel/whatsapp/${props.selected.id}/quote`, { bookingId });
    }
}

function time(value: string | null): string {
    return value ? new Date(value).toLocaleString('en-MY') : '—';
}

function initials(conversation: Conversation): string {
    const name = conversation.customerName?.trim();
    return name ? name.split(/\s+/).slice(0, 2).map((part) => part[0]).join('').toUpperCase() : 'WA';
}
</script>

<template>
    <AtlasLayout>
        <div class="mx-auto max-w-7xl">
            <div class="mb-5 flex flex-wrap items-end justify-between gap-3">
                <div>
                    <Link href="/modules/travel" class="text-sm font-medium text-atlas-600 hover:underline">← Travel</Link>
                    <h1 class="mt-2 text-3xl font-semibold text-slate-950">WhatsApp inbox</h1>
                    <p class="mt-1 text-sm text-slate-600">Read and reply to customer conversations inside MyAtlas.</p>
                </div>
                <div class="flex items-center gap-3">
                    <Link v-if="canManage" href="/travel/whatsapp-analytics" class="text-sm font-semibold text-atlas-700 hover:underline">Inbox analytics</Link>
                    <span v-if="configured" class="inline-flex items-center gap-2 rounded-full bg-emerald-50 px-3 py-1.5 text-xs font-semibold text-emerald-800"><span class="size-2 rounded-full bg-emerald-500"></span>Business connection ready</span>
                    <span v-else class="rounded-full bg-amber-50 px-3 py-1.5 text-xs font-semibold text-amber-800">Business connection needs setup</span>
                </div>
            </div>

            <section class="grid min-h-[min(72vh,52rem)] overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm lg:grid-cols-[21rem_minmax(0,1fr)]">
                <aside class="flex min-h-[28rem] flex-col border-b border-slate-200 bg-white lg:border-b-0 lg:border-r">
                    <div class="border-b border-slate-100 p-4">
                        <div class="flex items-center justify-between gap-3">
                            <div>
                                <h2 class="font-semibold text-slate-900">Conversations</h2>
                                <p class="mt-0.5 text-xs text-slate-500">{{ conversations.length }} recent chats</p>
                            </div>
                            <span class="rounded-full bg-atlas-50 px-2.5 py-1 text-xs font-semibold text-atlas-700">Live inbox</span>
                        </div>
                        <label class="mt-4 flex items-center gap-2 rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 focus-within:border-atlas-400 focus-within:bg-white">
                            <svg aria-hidden="true" viewBox="0 0 20 20" fill="none" class="size-4 shrink-0 text-slate-400"><circle cx="8.7" cy="8.7" r="5.7" stroke="currentColor" stroke-width="1.5"/><path d="m13 13 4 4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
                            <input v-model="search" type="search" placeholder="Search conversations" class="min-w-0 flex-1 border-0 bg-transparent p-0 text-sm text-slate-800 outline-none placeholder:text-slate-400 focus:ring-0">
                        </label>
                        <button v-if="search" type="button" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="search = ''">Clear</button>
                        <div class="mt-3 flex gap-1 overflow-x-auto pb-1">
                            <button v-for="filter in [{ id: 'ALL', label: 'All' }, { id: 'OPEN', label: 'Open' }, { id: 'UNASSIGNED', label: 'Unassigned' }, { id: 'CLOSED', label: 'Closed' }]" :key="filter.id" type="button" :class="activeFilter === filter.id ? 'bg-atlas-600 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'" class="shrink-0 rounded-full px-3 py-1.5 text-xs font-semibold transition" @click="activeFilter = filter.id as 'ALL' | 'OPEN' | 'UNASSIGNED' | 'CLOSED'">{{ filter.label }}</button>
                        </div>
                    </div>

                    <nav class="min-h-0 flex-1 overflow-y-auto" aria-label="WhatsApp conversations">
                        <Link v-for="row in filteredConversations" :key="row.id" :href="`/travel/whatsapp/${row.id}`" :aria-current="selected?.id === row.id ? 'page' : undefined" :class="selected?.id === row.id ? 'border-l-4 border-l-atlas-600 bg-atlas-50' : 'border-l-4 border-l-transparent hover:bg-slate-50'" class="flex gap-3 border-b border-slate-100 px-4 py-3.5 transition">
                            <span class="flex size-11 shrink-0 items-center justify-center rounded-full bg-atlas-100 text-sm font-semibold text-atlas-800">{{ initials(row) }}</span>
                            <span class="min-w-0 flex-1">
                                <span class="flex items-center justify-between gap-2">
                                    <strong class="truncate text-sm font-semibold text-slate-900">{{ row.customerName || `+${row.customerPhone}` }}</strong>
                                    <span class="shrink-0 text-[11px] text-slate-500">{{ time(row.lastInboundAt || row.lastOutboundAt) }}</span>
                                </span>
                                <span class="mt-1 block truncate text-xs text-slate-500">{{ row.targetPackageName || 'General enquiry' }} · {{ row.displayPhoneNumber }}</span>
                                <span class="mt-2 flex items-center justify-between gap-2">
                                    <span class="truncate text-xs text-slate-500">{{ row.assignedStaffName || 'Unassigned' }}</span>
                                    <span :class="row.status === 'OPEN' ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'" class="rounded-full px-2 py-0.5 text-[10px] font-semibold">{{ row.status === 'OPEN' ? 'Open' : 'Closed' }}</span>
                                </span>
                            </span>
                        </Link>
                        <p v-if="!filteredConversations.length" class="px-5 py-10 text-center text-sm text-slate-500">{{ conversations.length ? 'No conversations match these filters.' : 'No inbound conversations yet.' }}</p>
                    </nav>
                    <p class="border-t border-slate-100 px-4 py-2.5 text-[11px] text-slate-500">Updates automatically every 15 seconds</p>
                </aside>

                <section v-if="selected" class="flex min-h-[32rem] min-w-0 flex-col bg-slate-50/70">
                    <header class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 bg-white px-5 py-3.5">
                        <div class="flex min-w-0 items-center gap-3">
                            <span class="flex size-11 shrink-0 items-center justify-center rounded-full bg-atlas-100 text-sm font-semibold text-atlas-800">{{ initials(selected) }}</span>
                            <div class="min-w-0">
                                <h2 class="truncate font-semibold text-slate-900">{{ selected.customerName || `+${selected.customerPhone}` }}</h2>
                                <p class="truncate text-xs text-slate-500">+{{ selected.customerPhone }} · {{ selected.displayPhoneNumber }}{{ selected.optedOutAt ? ' · Opted out' : '' }}</p>
                            </div>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <Link v-if="selected.enquiryId" :href="`/travel/enquiries/${selected.enquiryId}/edit`" class="rounded-lg border border-slate-300 px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Enquiry</Link>
                            <Link v-if="selected.enquiryId" :href="`/travel/bookings/create?enquiryId=${selected.enquiryId}`" class="rounded-lg bg-atlas-600 px-3 py-2 text-xs font-semibold text-white hover:bg-atlas-700">Create quote</Link>
                            <button type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50" @click="setStatus(selected.status === 'OPEN' ? 'CLOSED' : 'OPEN')">{{ selected.status === 'OPEN' ? 'Close chat' : 'Reopen chat' }}</button>
                        </div>
                    </header>

                    <div v-if="canManage" class="flex flex-wrap items-center gap-2 border-b border-slate-200 bg-white px-5 py-2.5 text-sm">
                        <label for="wa-assignee" class="text-xs font-medium text-slate-600">Assigned to</label>
                        <select id="wa-assignee" v-model="assignee" class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs text-slate-800 focus:border-atlas-500 focus:outline-none focus:ring-2 focus:ring-atlas-100"><option value="">Unassigned</option><option v-for="member in team" :key="member.id" :value="member.id">{{ member.name }}</option></select>
                        <button type="button" class="text-xs font-semibold text-atlas-700 hover:underline" @click="assign">Save assignment</button>
                    </div>

                    <div v-if="quotes.length" class="flex flex-wrap items-center gap-2 border-b border-slate-200 bg-white px-5 py-2.5 text-xs">
                        <span class="font-semibold text-slate-600">Quotes</span>
                        <button v-for="quote in quotes" :key="quote.id" type="button" :disabled="!configured || !selected.senderLineActive || selected.status !== 'OPEN' || !!selected.optedOutAt" class="rounded-lg border border-atlas-200 px-3 py-1.5 font-semibold text-atlas-700 hover:bg-atlas-50 disabled:cursor-not-allowed disabled:opacity-50" @click="sendQuote(quote.id)">Send {{ quote.reference }} · RM {{ Number(quote.total).toFixed(2) }}</button>
                    </div>

                    <div class="flex flex-1 flex-col gap-3 overflow-y-auto px-4 py-5 sm:px-6">
                        <div v-for="message in messages" :key="message.id" :class="message.senderType === 'CUSTOMER' ? 'mr-auto rounded-bl-md border-slate-200 bg-white' : 'ml-auto rounded-br-md border-atlas-100 bg-atlas-50'" class="max-w-[min(85%,42rem)] rounded-2xl border px-4 py-3 shadow-sm">
                            <p class="whitespace-pre-wrap break-words text-sm leading-6 text-slate-800">{{ message.body }}</p>
                            <p class="mt-2 text-right text-[10px] text-slate-500">{{ time(message.createdAt) }} · {{ message.status }}</p>
                        </div>
                        <div v-if="!messages.length" class="m-auto max-w-sm rounded-2xl border border-dashed border-slate-300 bg-white/80 p-6 text-center">
                            <span class="mx-auto flex size-11 items-center justify-center rounded-full bg-atlas-50 text-atlas-700">
                                <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" class="size-5"><path d="M20.5 11.5a8 8 0 0 1-8 8 8.8 8.8 0 0 1-3.4-.7L4 20l1.2-4.2a8 8 0 1 1 15.3-4.3Z" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/><path d="M9 9.5c.6 2 2 3.4 4.2 4.2" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
                            </span>
                            <p class="mt-3 text-sm font-semibold text-slate-800">Conversation started</p>
                            <p class="mt-1 text-xs leading-5 text-slate-500">Customer and staff messages will appear here as the conversation updates.</p>
                        </div>
                    </div>

                    <form class="border-t border-slate-200 bg-white p-4 sm:px-5" @submit.prevent="send">
                        <div class="rounded-2xl border border-slate-300 bg-white p-2 focus-within:border-atlas-400 focus-within:ring-2 focus-within:ring-atlas-100">
                            <textarea v-model="form.body" maxlength="4000" rows="2" :disabled="!configured || !selected.senderLineActive || selected.status !== 'OPEN' || !!selected.optedOutAt" placeholder="Write a message…" class="block w-full resize-y border-0 bg-transparent px-2 py-1.5 text-sm leading-6 text-slate-800 outline-none placeholder:text-slate-400 focus:ring-0 disabled:cursor-not-allowed disabled:bg-slate-50"></textarea>
                            <div class="flex flex-wrap items-center justify-between gap-2 px-2 pb-1">
                                <p class="text-xs text-slate-500">Replies are available within 24 hours of the customer’s last message.</p>
                                <button type="submit" :disabled="form.processing || !configured || !selected.senderLineActive || !form.body.trim() || selected.status !== 'OPEN' || !!selected.optedOutAt" class="inline-flex items-center gap-2 rounded-lg bg-atlas-600 px-4 py-2 text-xs font-semibold text-white transition hover:bg-atlas-700 disabled:cursor-not-allowed disabled:opacity-50">{{ form.processing ? 'Sending…' : 'Send message' }}<svg aria-hidden="true" viewBox="0 0 20 20" fill="none" class="size-4"><path d="m3 10 14-7-5 14-2.5-5.5L3 10Z" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/><path d="M9.5 11.5 17 3" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg></button>
                            </div>
                        </div>
                        <p v-if="form.errors.body" class="mt-2 text-xs text-rose-600">{{ form.errors.body }}</p>
                        <p v-if="selected.status !== 'OPEN'" class="mt-2 text-xs text-amber-700">This conversation is closed. Reopen it to continue.</p>
                        <p v-else-if="!selected.senderLineActive" class="mt-2 text-xs text-amber-700">This sender line was removed from MyAtlas. This conversation is kept as history and cannot receive new replies.</p>
                        <p v-else-if="selected.optedOutAt" class="mt-2 text-xs text-amber-700">This customer opted out. Messaging is disabled.</p>
                    </form>
                </section>

                <section v-else class="hidden items-center justify-center bg-slate-50/70 p-8 text-center lg:flex">
                    <div class="max-w-sm">
                        <span class="mx-auto flex size-14 items-center justify-center rounded-2xl bg-atlas-50 text-atlas-700">
                            <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" class="size-7"><path d="M20.5 11.5a8 8 0 0 1-8 8 8.8 8.8 0 0 1-3.4-.7L4 20l1.2-4.2a8 8 0 1 1 15.3-4.3Z" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/><path d="M9 9.5c.6 2 2 3.4 4.2 4.2" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
                        </span>
                        <h2 class="mt-4 text-lg font-semibold text-slate-900">Your WhatsApp workspace</h2>
                        <p class="mt-1 text-sm leading-6 text-slate-500">Select a conversation to view messages and reply without leaving MyAtlas.</p>
                    </div>
                </section>
            </section>
        </div>
    </AtlasLayout>
</template>
