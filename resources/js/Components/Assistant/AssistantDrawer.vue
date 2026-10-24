<script setup lang="ts">
import ActionIcon from '../ActionIcon.vue';
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';

type Proposal = {
    id: string;
    action_name: string;
    status: string;
    revision: number;
    content_hash: string;
    arguments: Record<string, unknown>;
    preview: Record<string, unknown>;
    missing_fields: string[];
    warnings: string[];
    side_effects: string[];
    expires_at: string;
};
type Message = {
    id: string;
    role: 'user' | 'assistant';
    content: string;
    status: string;
    metadata?: Record<string, unknown> | null;
    proposal?: Proposal | null;
    attachments?: Array<{ id: string; original_name: string; mime_type: string }>;
};
type Conversation = { id: string; title?: string | null; status: string };
type Usage = { budget_myr: number; company_used_myr: number; company_remaining_myr: number; user_used_myr: number; month_label: string };

const props = defineProps<{ enabled: boolean }>();
const open = ref(false);
const loading = ref(false);
const sending = ref(false);
const errorMessage = ref('');
const conversations = ref<Conversation[]>([]);
const usage = ref<Usage | null>(null);
const conversationId = ref('');
const messages = ref<Message[]>([]);
const draft = ref('');
const selectedFile = ref<File | null>(null);
const fileInput = ref<HTMLInputElement | null>(null);
const messageList = ref<HTMLElement | null>(null);
const pollTimer = ref<number | null>(null);
const editingProposal = ref<string | null>(null);
const editedArguments = ref<Record<string, unknown>>({});
const triggerButton = ref<HTMLButtonElement | null>(null);
const closeButton = ref<HTMLButtonElement | null>(null);
const whatsappMarkedSent = ref<string[]>([]);
const dismissedFollowUps = ref<string[]>([]);
const busy = computed(() => sending.value || messages.value.some((message) => ['QUEUED', 'PROCESSING'].includes(message.status)));

function csrfToken(): string {
    const entry = document.cookie.split('; ').find((part) => part.startsWith('XSRF-TOKEN='));
    return entry ? decodeURIComponent(entry.split('=').slice(1).join('=')) : '';
}

async function request<T>(url: string, options: RequestInit = {}): Promise<T> {
    const headers = new Headers(options.headers);
    headers.set('Accept', 'application/json');
    headers.set('X-Requested-With', 'XMLHttpRequest');
    headers.set('X-XSRF-TOKEN', csrfToken());
    if (options.body && !(options.body instanceof FormData)) headers.set('Content-Type', 'application/json');
    const response = await fetch(url, { ...options, headers, credentials: 'same-origin' });
    const body = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(body.message ?? 'The request could not be completed.');
    return body as T;
}

async function loadConversations(): Promise<void> {
    const result = await request<{ conversations: Conversation[]; usage: Usage }>('/assistant/conversations');
    conversations.value = result.conversations;
    usage.value = result.usage;
}

function money(amount: number): string {
    return new Intl.NumberFormat('en-MY', { style: 'currency', currency: 'MYR' }).format(amount);
}

async function openDrawer(): Promise<void> {
    open.value = true;
    errorMessage.value = '';
    if (!conversationId.value) {
        await loadConversations();
        if (conversations.value.length > 0) await selectConversation(conversations.value[0].id);
        else await newConversation();
    } else await selectConversation(conversationId.value);
    await nextTick(() => messageList.value?.scrollTo({ top: messageList.value.scrollHeight }));
    await nextTick(() => closeButton.value?.focus());
}

async function newConversation(): Promise<void> {
    errorMessage.value = '';
    try {
        const result = await request<{ conversation: Conversation }>('/assistant/conversations', { method: 'POST', body: '{}' });
        conversationId.value = result.conversation.id;
        messages.value = [];
        conversations.value = [result.conversation, ...conversations.value];
    } catch (error) {
        errorMessage.value = (error as Error).message;
    }
}

async function selectConversation(id: string): Promise<void> {
    loading.value = true;
    errorMessage.value = '';
    try {
        const result = await request<{ conversation: Conversation; messages: Message[] }>(`/assistant/conversations/${id}`);
        conversationId.value = result.conversation.id;
        messages.value = result.messages;
        schedulePolling();
    } catch (error) {
        errorMessage.value = (error as Error).message;
    } finally {
        loading.value = false;
        await nextTick(() => messageList.value?.scrollTo({ top: messageList.value.scrollHeight }));
    }
}

function chooseFile(event: Event): void {
    const file = (event.target as HTMLInputElement).files?.[0] ?? null;
    if (file && file.size > 8 * 1024 * 1024) {
        errorMessage.value = 'Attachments must be 8 MB or smaller.';
        selectedFile.value = null;
        return;
    }
    selectedFile.value = file;
    errorMessage.value = '';
}

async function sendMessage(): Promise<void> {
    if (!draft.value.trim() || !conversationId.value || sending.value || !props.enabled) return;
    sending.value = true;
    errorMessage.value = '';
    try {
        const created = await request<{ message_id: string }>(`/assistant/conversations/${conversationId.value}/messages`, {
            method: 'POST', body: JSON.stringify({ content: draft.value.trim() }),
        });
        if (selectedFile.value) {
            const form = new FormData();
            form.append('file', selectedFile.value);
            await request(`/assistant/messages/${created.message_id}/attachments`, { method: 'POST', body: form });
        }
        await request(`/assistant/messages/${created.message_id}/process`, { method: 'POST', body: '{}' });
        draft.value = '';
        selectedFile.value = null;
        if (fileInput.value) fileInput.value.value = '';
        await refreshConversation();
        schedulePolling();
    } catch (error) {
        errorMessage.value = (error as Error).message;
    } finally {
        sending.value = false;
    }
}

async function refreshConversation(): Promise<void> {
    if (!conversationId.value) return;
    const result = await request<{ messages: Message[] }>(`/assistant/conversations/${conversationId.value}`);
    messages.value = result.messages;
    await nextTick(() => messageList.value?.scrollTo({ top: messageList.value.scrollHeight, behavior: 'smooth' }));
}

function schedulePolling(): void {
    if (pollTimer.value !== null) window.clearInterval(pollTimer.value);
    pollTimer.value = window.setInterval(async () => {
        if (!open.value || !conversationId.value) return;
        try {
            const result = await request<{ pending: boolean }>(`/assistant/conversations/${conversationId.value}/status`);
            if (!result.pending) {
                await refreshConversation();
                await loadConversations();
                if (pollTimer.value !== null) window.clearInterval(pollTimer.value);
                pollTimer.value = null;
            }
        } catch (error) {
            errorMessage.value = (error as Error).message;
            if (pollTimer.value !== null) window.clearInterval(pollTimer.value);
            pollTimer.value = null;
        }
    }, 1600);
}

function proposalTitle(proposal: Proposal): string {
    return String(proposal.preview.title ?? 'Review proposed change');
}

function pretty(value: unknown): string {
    if (value === null || value === undefined || value === '') return '—';
    if (Array.isArray(value)) {
        if (value.length === 0) return 'None';

        return value.map((item, index) => {
            if (item && typeof item === 'object' && !Array.isArray(item)) {
                const details = Object.entries(item as Record<string, unknown>).map(([key, entry]) => `${humanize(key)}: ${pretty(entry)}`).join(' · ');
                return `${index + 1}. ${details}`;
            }

            return String(item);
        }).join('\n');
    }
    if (typeof value === 'object') {
        return Object.entries(value as Record<string, unknown>).map(([key, entry]) => `${humanize(key)}: ${pretty(entry)}`).join('\n');
    }

    return String(value);
}

function editValue(value: unknown): string {
    return value && typeof value === 'object' ? JSON.stringify(value, null, 2) : String(value ?? '');
}

function humanize(value: string): string {
    return value.replaceAll('_', ' ').replace(/([a-z])([A-Z])/g, '$1 $2').replace(/\b\w/g, (letter) => letter.toUpperCase());
}

function dataSections(metadata: Record<string, unknown> | null | undefined): Array<{ key: string; title: string; rows: Array<Record<string, unknown>>; value: unknown }> {
    const data = metadata?.data;
    if (!data || typeof data !== 'object' || Array.isArray(data)) return [];
    const actionName = String(metadata?.action_name ?? '');

    return Object.entries(data as Record<string, unknown>).map(([key, value]) => {
        const rows = Array.isArray(value)
            ? value.map((item) => item !== null && typeof item === 'object' && !Array.isArray(item) ? item as Record<string, unknown> : { value: item })
            : [];
        const title = actionName === 'payment.outstanding.v1' && key === 'payments'
            ? 'Outstanding invoices'
            : humanize(key);

        return { key, title, rows, value };
    });
}

function quoteWhatsAppResult(message: Message): Record<string, unknown> | null {
    if (message.metadata?.action_name !== 'booking.share_quote_whatsapp.v1') return null;
    const result = message.metadata.result;
    return result && typeof result === 'object' && !Array.isArray(result) ? result as Record<string, unknown> : null;
}

function followUpChoices(message: Message): Array<{ label: string; prompt?: string; url?: string }> {
    const choices = message.metadata?.follow_up;
    if (!Array.isArray(choices)) return [];
    return choices.filter((choice): choice is { label: string; prompt?: string; url?: string } =>
        !!choice && typeof choice === 'object' && !Array.isArray(choice) && typeof (choice as Record<string, unknown>).label === 'string')
        .map((choice) => ({
            label: String(choice.label),
            ...(typeof choice.prompt === 'string' ? { prompt: choice.prompt } : {}),
            ...(typeof choice.url === 'string' ? { url: choice.url } : {}),
        }));
}

function chooseFollowUp(message: Message, choice: { prompt?: string }): void {
    if (choice.prompt) {
        draft.value = choice.prompt;
        void sendMessage();
        return;
    }
    dismissedFollowUps.value = [...new Set([...dismissedFollowUps.value, message.id])];
}

async function markQuoteWhatsAppSent(message: Message): Promise<void> {
    const result = quoteWhatsAppResult(message);
    if (!result || typeof result.booking_id !== 'string' || typeof result.quote_token !== 'string') return;
    try {
        await request(`/travel/bookings/${result.booking_id}/quote-link/mark-sent`, {
            method: 'POST', body: JSON.stringify({ quoteToken: result.quote_token }),
        });
        whatsappMarkedSent.value = [...new Set([...whatsappMarkedSent.value, message.id])];
    } catch (error) {
        errorMessage.value = (error as Error).message;
    }
}

function dataColumns(rows: Array<Record<string, unknown>>): string[] {
    if (rows.length === 0) return [];
    const preferred = ['reference', 'customer', 'invoice', 'currency', 'balance', 'dueDate'];
    const keys = [...new Set(rows.flatMap((row) => Object.keys(row)))];

    return [...preferred.filter((key) => keys.includes(key)), ...keys.filter((key) => !preferred.includes(key))];
}

function dataColumnLabel(key: string, actionName = ''): string {
    if (key === 'open' || key === 'url') return 'Open';
    if (actionName === 'payment.outstanding.v1') {
        return ({ reference: 'Booking', customer: 'Customer', invoice: 'Invoice', currency: 'Currency', balance: 'Amount due', dueDate: 'Due date' } as Record<string, string>)[key] ?? humanize(key);
    }

    return humanize(key);
}

function dataCell(value: unknown, key: string, row: Record<string, unknown>, actionName = ''): string {
    if (value === null || value === undefined || value === '') return '—';
    if (actionName === 'payment.outstanding.v1' && key === 'balance') {
        const amount = Number(value);
        const currency = typeof row.currency === 'string' ? row.currency : 'MYR';
        return Number.isFinite(amount)
            ? new Intl.NumberFormat('en-MY', { style: 'currency', currency }).format(amount)
            : String(value);
    }
    if (typeof value === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(value)) {
        const date = new Date(`${value}T00:00:00`);
        if (!Number.isNaN(date.getTime())) return new Intl.DateTimeFormat('en-MY', { day: '2-digit', month: 'short', year: 'numeric' }).format(date);
    }
    if (typeof value === 'object') return Array.isArray(value) ? value.join(', ') : '—';

    return String(value);
}

function safeInternalUrl(value: unknown): string | null {
    if (typeof value !== 'string' || value.includes('\\')) return null;
    try {
        const url = new URL(value, window.location.origin);
        return url.origin === window.location.origin ? `${url.pathname}${url.search}${url.hash}` : null;
    } catch {
        return null;
    }
}

function startEditing(proposal: Proposal): void {
    editingProposal.value = proposal.id;
    editedArguments.value = structuredClone(proposal.arguments);
}

function setEditedArgument(key: string, event: Event): void {
    const input = event.target as HTMLInputElement | HTMLTextAreaElement;
    const current = editedArguments.value[key];
    if (typeof current === 'object') {
        try {
            editedArguments.value[key] = JSON.parse(input.value);
        } catch {
            editedArguments.value[key] = input.value;
        }
    } else if (typeof current === 'number') {
        editedArguments.value[key] = input.value === '' ? '' : Number(input.value);
    } else {
        editedArguments.value[key] = input.value;
    }
}

async function saveEdits(proposal: Proposal): Promise<void> {
    try {
        const result = await request<{ proposal: Proposal }>(`/assistant/proposals/${proposal.id}`, {
            method: 'PUT', body: JSON.stringify({ revision: proposal.revision, content_hash: proposal.content_hash, arguments: editedArguments.value }),
        });
        replaceProposal(result.proposal);
        editingProposal.value = null;
    } catch (error) {
        errorMessage.value = (error as Error).message;
    }
}

function replaceProposal(updated: Proposal): void {
    messages.value = messages.value.map((message) => message.proposal?.id === updated.id ? { ...message, proposal: updated } : message);
}

async function selectCandidate(proposal: Proposal, candidate: Record<string, unknown>): Promise<void> {
    const argumentsCopy = { ...proposal.arguments };
    for (const key of ['package', 'customer', 'reference', 'requestId', 'employeeName', 'leaveType', 'startDate']) {
        if (typeof candidate[key] === 'string') {
            const targetKey = key === 'package' ? 'packageName' : key === 'customer' ? 'customerName' : key;
            argumentsCopy[targetKey] = candidate[key];
            break;
        }
    }
    try {
        const result = await request<{ proposal: Proposal }>(`/assistant/proposals/${proposal.id}`, {
            method: 'PUT', body: JSON.stringify({ revision: proposal.revision, content_hash: proposal.content_hash, arguments: argumentsCopy }),
        });
        replaceProposal(result.proposal);
    } catch (error) {
        errorMessage.value = (error as Error).message;
    }
}

async function decide(proposal: Proposal, decision: 'approve' | 'reject'): Promise<void> {
    try {
        const result = await request<{ status: string }>(`/assistant/proposals/${proposal.id}/${decision}`, {
            method: 'POST', body: JSON.stringify({ revision: proposal.revision, content_hash: proposal.content_hash }),
        });
        replaceProposal({ ...proposal, status: result.status });
        schedulePolling();
        window.setTimeout(() => void refreshConversation(), 500);
    } catch (error) {
        errorMessage.value = (error as Error).message;
    }
}

function handleKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape') {
        open.value = false;
        return;
    }
    if (event.key === 'Tab') {
        const section = document.querySelector<HTMLElement>('[role="dialog"]');
        if (!section) return;
        const focusable = [...section.querySelectorAll<HTMLElement>('button:not(:disabled), input:not(:disabled), select:not(:disabled), textarea:not(:disabled), [tabindex]:not([tabindex="-1"])')];
        if (focusable.length === 0) return;
        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    }
}
watch(open, (isOpen) => {
    if (isOpen) window.addEventListener('keydown', handleKeydown);
    else {
        window.removeEventListener('keydown', handleKeydown);
        if (pollTimer.value !== null) window.clearInterval(pollTimer.value);
        pollTimer.value = null;
        triggerButton.value?.focus();
    }
});
onBeforeUnmount(() => {
    window.removeEventListener('keydown', handleKeydown);
    if (pollTimer.value !== null) window.clearInterval(pollTimer.value);
});
</script>

<template>
    <button ref="triggerButton" type="button" class="fixed bottom-5 right-5 z-40 inline-flex items-center gap-2 rounded-full bg-atlas-700 px-4 py-3 text-sm font-semibold text-white shadow-lg transition hover:bg-atlas-800 focus:outline-none focus:ring-2 focus:ring-atlas-500 focus:ring-offset-2" aria-label="Open Atlas Assistant" @click="openDrawer">
        <span aria-hidden="true">✦</span><span>Atlas Assistant</span>
    </button>
    <Teleport to="body">
        <Transition name="assistant-panel">
            <div v-if="open" class="fixed inset-0 z-50 flex justify-end bg-slate-950/30" @click.self="open = false">
                <section class="flex h-full w-full max-w-xl flex-col bg-white shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="assistant-title">
                    <header class="flex items-start justify-between border-b border-slate-200 px-5 py-4">
                        <div>
                            <h2 id="assistant-title" class="text-lg font-semibold text-slate-900">Atlas Assistant</h2>
                            <p class="mt-1 text-xs text-slate-500">Ask about any MyAtlas module. Changes wait for your review.</p>
                            <p v-if="usage" class="mt-1 text-xs text-slate-500">Shared company budget · {{ usage.month_label }}: {{ money(usage.company_used_myr) }} of {{ money(usage.budget_myr) }} used ({{ money(usage.company_remaining_myr) }} left) · You: {{ money(usage.user_used_myr) }}</p>
                        </div>
                        <div class="flex items-center gap-2">
                            <select v-model="conversationId" aria-label="Select conversation" class="max-w-36 rounded-lg border border-slate-200 px-2 py-2 text-xs" @change="selectConversation(conversationId)">
                                <option v-for="item in conversations" :key="item.id" :value="item.id">{{ item.title || 'Conversation' }}</option>
                            </select>
                            <button type="button" class="rounded-lg border border-slate-200 px-2.5 py-2 text-xs text-slate-700 hover:bg-slate-50" @click="newConversation">New</button>
                            <button ref="closeButton" type="button" class="grid size-9 place-items-center rounded-lg text-slate-500 hover:bg-slate-100 focus:outline-none focus:ring-2 focus:ring-atlas-500" aria-label="Close assistant" @click="open = false">×</button>
                        </div>
                    </header>
                    <div v-if="!enabled" class="border-b border-amber-200 bg-amber-50 px-5 py-3 text-sm text-amber-900">Assistant unavailable. An administrator must configure the provider, key and company usage budget.</div>
                    <div ref="messageList" class="min-h-0 flex-1 space-y-4 overflow-y-auto bg-slate-50 px-4 py-5 sm:px-5" aria-live="polite">
                        <p v-if="messages.length === 0" class="rounded-xl border border-dashed border-slate-300 bg-white p-4 text-sm text-slate-600">Ask about MyAtlas Travel, Finance, Bank, HR, Atlas Marketing, Users or Settings. For example: “Show leave requests waiting for me” or “Find booking AT-2026-1234”. You can write in English or Bahasa Malaysia.</p>
                        <article v-for="message in messages" :key="message.id" class="space-y-3" :class="message.role === 'user' ? 'ml-8' : 'mr-4'">
                            <div class="rounded-2xl px-4 py-3 text-sm leading-6" :class="message.role === 'user' ? 'bg-atlas-700 text-white' : 'border border-slate-200 bg-white text-slate-800'">
                                <p class="whitespace-pre-wrap">{{ message.content }}</p>
                                <p v-if="['QUEUED', 'PROCESSING'].includes(message.status)" class="mt-2 text-xs opacity-70">Working…</p>
                                <div v-if="dataSections(message.metadata).length" class="mt-3 space-y-3">
                                    <section v-for="section in dataSections(message.metadata)" :key="section.key" class="overflow-hidden rounded-xl border border-slate-200 bg-white text-xs text-slate-700">
                                        <h3 class="border-b border-slate-200 bg-slate-50 px-3 py-2 font-semibold text-slate-800">{{ section.title }} <span v-if="section.rows.length" class="font-normal text-slate-500">· {{ section.rows.length }}</span></h3>
                                        <div v-if="section.rows.length" class="max-h-64 overflow-auto">
                                            <table class="w-full min-w-[520px] border-collapse text-left">
                                                <thead class="sticky top-0 bg-white text-[11px] uppercase tracking-wide text-slate-500"><tr><th v-for="column in dataColumns(section.rows)" :key="column" class="border-b border-slate-200 px-3 py-2 font-medium">{{ dataColumnLabel(column, String(message.metadata?.action_name ?? '')) }}</th></tr></thead>
                                                <tbody><tr v-for="(row, index) in section.rows" :key="index" class="odd:bg-white even:bg-slate-50"><td v-for="column in dataColumns(section.rows)" :key="column" class="border-b border-slate-100 px-3 py-2 align-top" :class="column === 'balance' ? 'whitespace-nowrap font-medium text-slate-900' : ''"><a v-if="['open', 'url'].includes(column) && safeInternalUrl(row[column])" :href="safeInternalUrl(row[column])!" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg align-middle transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-40 text-slate-600 hover:bg-atlas-50 hover:text-atlas-700" aria-label="Open" title="Open"><ActionIcon name="open" /></a><span v-else>{{ dataCell(row[column], column, row, String(message.metadata?.action_name ?? '')) }}</span></td></tr></tbody>
                                            </table>
                                        </div>
                                        <p v-else-if="Array.isArray(section.value) && section.value.length === 0" class="px-3 py-3 text-slate-500">No matching records found.</p>
                                        <dl v-else-if="section.value && typeof section.value === 'object' && !Array.isArray(section.value)" class="grid grid-cols-2 gap-x-4 gap-y-2 p-3"><template v-for="(value, key) in (section.value as Record<string, unknown>)" :key="key"><dt class="text-slate-500">{{ humanize(String(key)) }}</dt><dd class="break-words font-medium text-slate-800">{{ pretty(value) }}</dd></template></dl>
                                        <p v-else class="px-3 py-3">{{ pretty(section.value) }}</p>
                                    </section>
                                </div>
                            </div>
                            <section v-if="quoteWhatsAppResult(message)" class="rounded-2xl border border-emerald-200 bg-white p-4 shadow-sm">
                                <p class="text-sm font-semibold text-slate-900">Quotation ready to share</p>
                                <p class="mt-1 text-xs text-slate-600">Booking {{ quoteWhatsAppResult(message)?.booking_reference }} · Link expires in 7 days. Open WhatsApp and press Send to deliver it.</p>
                                <a v-if="typeof quoteWhatsAppResult(message)?.whatsapp_url === 'string'" :href="String(quoteWhatsAppResult(message)?.whatsapp_url)" target="_blank" rel="noopener noreferrer" class="mt-3 inline-flex rounded-lg bg-emerald-700 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-800">Open WhatsApp</a>
                                <a v-if="typeof quoteWhatsAppResult(message)?.quote_url === 'string'" :href="String(quoteWhatsAppResult(message)?.quote_url)" target="_blank" rel="noopener noreferrer" class="ml-2 mt-3 inline-flex rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">Preview customer quote</a>
                                <button v-if="!whatsappMarkedSent.includes(message.id)" type="button" class="ml-2 mt-3 rounded-lg border border-emerald-300 px-4 py-2 text-sm font-semibold text-emerald-800 hover:bg-emerald-50" @click="markQuoteWhatsAppSent(message)">I sent it in WhatsApp</button>
                                <span v-else class="ml-2 text-sm font-medium text-emerald-800">Marked as sent</span>
                            </section>
                            <section v-if="message.role === 'assistant' && followUpChoices(message).length && !dismissedFollowUps.includes(message.id)" class="rounded-xl border border-slate-200 bg-white px-3 py-3">
                                <p class="mb-2 text-xs font-medium text-slate-600">Choose a next step</p>
                                <div class="flex flex-wrap gap-2">
                                    <template v-for="(choice, index) in followUpChoices(message)" :key="`${message.id}-${index}`">
                                        <a v-if="choice.url && safeInternalUrl(choice.url)" :href="safeInternalUrl(choice.url)!" class="rounded-lg border border-slate-300 px-3 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50">{{ choice.label }}</a>
                                        <button v-else type="button" class="rounded-lg border border-atlas-200 px-3 py-2 text-xs font-medium text-atlas-800 hover:bg-atlas-50 disabled:opacity-50" :disabled="busy" @click="chooseFollowUp(message, choice)">{{ choice.label }}</button>
                                    </template>
                                </div>
                            </section>
                            <div v-if="message.attachments?.length" class="text-xs text-slate-500">Attached: {{ message.attachments.map((item) => item.original_name).join(', ') }}</div>
                            <section v-if="message.proposal" class="rounded-2xl border border-atlas-200 bg-white p-4 shadow-sm" :aria-label="proposalTitle(message.proposal)">
                                <div class="flex items-start justify-between gap-3">
                                    <div><h3 class="font-semibold text-slate-900">{{ proposalTitle(message.proposal) }}</h3><p class="mt-1 text-xs text-slate-500">{{ message.proposal.status.replaceAll('_', ' ') }} · revision {{ message.proposal.revision }}</p></div>
                                    <span class="rounded-full bg-amber-50 px-2.5 py-1 text-[11px] font-medium text-amber-800">{{ message.proposal.action_name.startsWith('payment') ? 'Finance review' : message.proposal.action_name.startsWith('leave') ? 'HR review' : 'Review required' }}</span>
                                </div>
                                <p class="mt-3 text-sm text-slate-700">{{ pretty(message.proposal.preview.summary) }}</p>
                                <dl class="mt-3 grid grid-cols-2 gap-x-4 gap-y-2 border-t border-slate-100 pt-3 text-xs">
                                    <template v-for="(value, key) in message.proposal.preview" :key="key">
                                        <template v-if="!['title', 'summary', 'side_effects', 'warnings', 'candidate_selections'].includes(String(key))">
                                            <dt class="capitalize text-slate-500">{{ String(key).replaceAll('_', ' ') }}</dt><dd class="break-words font-medium text-slate-800">{{ pretty(value) }}</dd>
                                        </template>
                                    </template>
                                </dl>
                                <div v-if="Array.isArray(message.proposal.preview.candidate_selections) && message.proposal.preview.candidate_selections.length" class="mt-3 rounded-lg bg-slate-50 p-3 text-xs"><p class="mb-2 font-semibold">Choose a match</p><div class="space-y-1"><button v-for="(candidate, index) in (message.proposal.preview.candidate_selections as Record<string, unknown>[])" :key="index" type="button" class="block w-full rounded-md border border-slate-200 bg-white px-3 py-2 text-left text-slate-700 hover:border-atlas-500 focus:outline-none focus:ring-2 focus:ring-atlas-500" @click="selectCandidate(message.proposal!, candidate)">{{ pretty(candidate) }}</button></div></div>
                                <ul v-if="message.proposal.warnings?.length" class="mt-3 list-disc space-y-1 pl-5 text-xs text-amber-800"><li v-for="warning in message.proposal.warnings" :key="warning">{{ warning }}</li></ul>
                                <ul v-if="message.proposal.side_effects?.length" class="mt-3 rounded-lg bg-slate-50 p-3 text-xs text-slate-600"><li v-for="effect in message.proposal.side_effects" :key="effect">• {{ effect }}</li></ul>
                                <p v-if="message.proposal.missing_fields?.length" class="mt-3 text-xs font-medium text-rose-700">Needed: {{ message.proposal.missing_fields.join(', ') }}</p>
                                <div v-if="editingProposal === message.proposal.id" class="mt-4 space-y-2 rounded-xl bg-slate-50 p-3">
                                    <label v-for="(value, key) in editedArguments" :key="key" class="block text-xs font-medium capitalize text-slate-600">
                                        {{ String(key).replaceAll('_', ' ') }}
                                        <textarea v-if="typeof value === 'object'" :value="editValue(value)" rows="3" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 font-mono text-xs" @input="setEditedArgument(String(key), $event)" />
                                        <input v-else :value="String(value ?? '')" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" :type="typeof value === 'number' ? 'number' : 'text'" @input="setEditedArgument(String(key), $event)">
                                    </label>
                                    <div class="flex justify-end gap-2"><button type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-xs" @click="editingProposal = null">Cancel</button><button type="button" class="rounded-lg bg-atlas-700 px-3 py-2 text-xs font-semibold text-white" @click="saveEdits(message.proposal)">Update proposal</button></div>
                                </div>
                                <div v-if="['READY_FOR_REVIEW', 'NEEDS_INPUT'].includes(message.proposal.status)" class="mt-4 flex flex-wrap justify-end gap-2 border-t border-slate-100 pt-3">
                                    <button type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-xs text-slate-700 hover:bg-slate-50" @click="startEditing(message.proposal)">Edit details</button>
                                    <button type="button" class="rounded-lg border border-rose-200 px-3 py-2 text-xs text-rose-700 hover:bg-rose-50" @click="decide(message.proposal, 'reject')">Reject</button>
                                    <button type="button" class="rounded-lg bg-atlas-700 px-3 py-2 text-xs font-semibold text-white hover:bg-atlas-800 disabled:cursor-not-allowed disabled:opacity-50" :disabled="message.proposal.status !== 'READY_FOR_REVIEW'" @click="decide(message.proposal, 'approve')">Approve exact proposal</button>
                                </div>
                            </section>
                        </article>
                        <p v-if="loading" class="text-center text-xs text-slate-500">Loading conversation…</p>
                    </div>
                    <p v-if="errorMessage" role="alert" class="border-t border-rose-200 bg-rose-50 px-4 py-2 text-xs text-rose-800 sm:px-5">{{ errorMessage }}</p>
                    <form class="border-t border-slate-200 bg-white p-4 sm:p-5" @submit.prevent="sendMessage">
                        <div v-if="selectedFile" class="mb-2 flex items-center justify-between rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-700"><span class="truncate">{{ selectedFile.name }}</span><button type="button" aria-label="Remove attachment" title="Remove attachment" class="rounded p-1 text-rose-600 hover:bg-rose-50" @click="selectedFile = null"><svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" class="size-4"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h12M8 6V4h4v2m-7 0 .6 10h6.8L13 6m-4 3v4m2-4v4"/></svg></button></div>
                        <label for="assistant-message" class="sr-only">Message Atlas Assistant</label>
                        <textarea id="assistant-message" v-model="draft" rows="3" :disabled="!enabled || busy" placeholder="Ask in English or Bahasa Malaysia…" class="w-full resize-y rounded-xl border border-slate-300 px-3 py-3 text-sm text-slate-900 placeholder:text-slate-400 focus:border-atlas-500 focus:outline-none focus:ring-2 focus:ring-atlas-100 disabled:bg-slate-100" @keydown.ctrl.enter.prevent="sendMessage" @keydown.meta.enter.prevent="sendMessage" />
                        <div class="mt-2 flex items-center justify-between gap-3">
                            <div class="flex items-center gap-2 text-xs text-slate-500"><input ref="fileInput" type="file" accept=".pdf,.png,.jpg,.jpeg,application/pdf,image/png,image/jpeg" class="sr-only" @change="chooseFile"><button type="button" class="rounded-lg border border-slate-200 px-3 py-2 hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-atlas-500" aria-label="Attach payment proof or leave document" @click="fileInput?.click()">Attach file</button><span>PDF, PNG or JPG · up to 8 MB</span></div>
                            <button type="submit" class="rounded-lg bg-atlas-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-800 focus:outline-none focus:ring-2 focus:ring-atlas-500 focus:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50" :disabled="!enabled || !draft.trim() || busy">{{ sending ? 'Sending…' : 'Send' }}</button>
                        </div>
                    </form>
                </section>
            </div>
        </Transition>
    </Teleport>
</template>

<style scoped>
.assistant-panel-enter-active,
.assistant-panel-leave-active { transition: opacity 160ms ease; }
.assistant-panel-enter-active section,
.assistant-panel-leave-active section { transition: transform 180ms ease; }
.assistant-panel-enter-from,
.assistant-panel-leave-to { opacity: 0; }
.assistant-panel-enter-from section,
.assistant-panel-leave-to section { transform: translateX(24px); }
@media (prefers-reduced-motion: reduce) {
    .assistant-panel-enter-active,
    .assistant-panel-leave-active,
    .assistant-panel-enter-active section,
    .assistant-panel-leave-active section { transition: none; }
}
</style>
