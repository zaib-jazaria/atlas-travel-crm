<script setup lang="ts">
import { usePermissionCheck } from '../../permissionCheck';

const hasPermission = usePermissionCheck();
import ActionIcon from '../ActionIcon.vue';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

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
    task?: { status: string; workflow?: string | null; next_step?: string | null; pause_reason?: string | null; completed_at?: string | null } | null;
    attachments?: Array<{ id: string; original_name: string; mime_type: string }>;
};
type Conversation = { id: string; title?: string | null; status: string };
type Usage = { budget_myr: number; company_used_myr: number; company_remaining_myr: number; user_used_myr: number; month_label: string };
type PayrollOptions = { periods: Array<{ id: string; year: number; month: number }>; employees: Array<{ id: string; fullName: string; employeeNo: string }> };
const payrollFields = ['grossWages', 'epfEmployee', 'epfEmployer', 'socsoEmployee', 'socsoEmployer', 'eisEmployee', 'eisEmployer', 'pcb', 'cp38', 'skbbkEmployee'] as const;
const payrollLabels: Record<string, string> = { grossWages: 'Gross wages', epfEmployee: 'EPF employee', epfEmployer: 'EPF employer', socsoEmployee: 'SOCSO employee', socsoEmployer: 'SOCSO employer', eisEmployee: 'EIS employee', eisEmployer: 'EIS employer', pcb: 'PCB', cp38: 'CP38', skbbkEmployee: 'SKBBK employee' };
type ClaimOptions = { employees: Array<{ id: string; fullName: string; employeeNo: string }>; categories: string[]; receipt_required: boolean; mileage_enabled: boolean; mileage_category: string | null; mileage_rate: number | null; custom_fields: Array<{ name: string; type: string; required?: boolean }> };
type LeaveOptions = { employees: Array<{ id: string; fullName: string; employeeNo: string }>; policies: string[]; reason_required: boolean };

const props = defineProps<{ enabled: boolean; workspaceMode?: boolean; showTrigger?: boolean; workspaceTitle?: string; workspaceSubtitle?: string }>();
const open = ref(Boolean(props.workspaceMode));
const loading = ref(false);
const sending = ref(false);
const errorMessage = ref('');
const conversations = ref<Conversation[]>([]);
const creatingConversation = ref(false);
const chatsOpen = ref(false);
const deletingConversationId = ref<string | null>(null);
const usagePercent = computed(() => usage.value && usage.value.budget_myr > 0 ? Math.min(100, Math.round(usage.value.company_used_myr / usage.value.budget_myr * 100)) : 0);
const usageOffset = computed(() => 100.53 * (1 - usagePercent.value / 100));
const usageColor = computed(() => usagePercent.value >= 90 ? '#e11d48' : usagePercent.value >= 70 ? '#d97706' : '#0f8b8d');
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
const claimOptions = ref<ClaimOptions | null>(null);
const payrollOptions = ref<PayrollOptions | null>(null);
const claimReceiptFile = ref<File | null>(null);
const savingEdits = ref(false);
const leaveOptions = ref<LeaveOptions | null>(null);
const loadingLeaveOptions = ref(false);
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
    try {
        if (!conversationId.value) {
            await loadConversations();
            if (props.workspaceMode) await newConversation();
            else if (conversations.value.length > 0) await selectConversation(conversations.value[0].id);
            else await newConversation();
        } else await selectConversation(conversationId.value);
        await nextTick(() => messageList.value?.scrollTo({ top: messageList.value.scrollHeight }));
        await nextTick(() => closeButton.value?.focus());
    } catch (error) {
        errorMessage.value = (error as Error).message;
    }
}

async function newConversation(): Promise<void> {
    if (creatingConversation.value || (conversationId.value && messages.value.length === 0)) return;

    chatsOpen.value = false;
    errorMessage.value = '';
    creatingConversation.value = true;
    try {
        const result = await request<{ conversation: Conversation }>('/assistant/conversations', { method: 'POST', body: '{}' });
        conversationId.value = result.conversation.id;
        messages.value = [];
        conversations.value = [result.conversation, ...conversations.value];
    } catch (error) {
        errorMessage.value = (error as Error).message;
    } finally {
        creatingConversation.value = false;
    }
}

async function selectConversation(id: string): Promise<void> {
    chatsOpen.value = false;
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

function completedLeaveOutcome(proposal: Proposal): string | null {
    if (!['leave.decide.v1', 'claim.decide.v1', 'claim.apply.v1', 'payroll.period.open.v1', 'payroll.line.save.v1'].includes(proposal.action_name) || proposal.status !== 'SUCCEEDED') return null;
    if (proposal.action_name === 'payroll.period.open.v1') return 'Payroll period opened';
    if (proposal.action_name === 'payroll.line.save.v1') return 'Payroll figures saved';
    if (proposal.action_name === 'claim.apply.v1') return 'Claim submitted';
    const subject = proposal.action_name.startsWith('claim.') ? 'Claim' : 'Leave';
    const executionMessage = messages.value.find((message) => message.metadata?.proposal_id === proposal.id && message.metadata?.result);
    const result = executionMessage?.metadata?.result as Record<string, unknown> | undefined;
    if (result?.status === 'APPROVED') return `${subject} approved`;
    if (result?.status === 'REJECTED') return `${subject} rejected`;
    if (result?.status === 'PENDING') return 'Approval recorded. Awaiting the next approver.';
    return `${subject} action completed`;
}

function supersededLeavePreview(message: Message): boolean {
    return Boolean(message.proposal && completedLeaveOutcome(message.proposal) && !message.metadata?.result
        && messages.value.some((entry) => entry.metadata?.proposal_id === message.proposal?.id && entry.metadata?.result));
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

function readableMessage(content: string, role: Message['role']): string {
    if (role !== 'assistant') return content;

    return content
        .replace(/\*\*(.*?)\*\*/gs, '$1')
        .replace(/^\s*[-*]\s+/gm, '• ')
        .replace(/`([^`]+)`/g, '$1');
}

function withoutLeaveRequestIds(value: unknown): unknown {
    if (Array.isArray(value)) return value.map(withoutLeaveRequestIds);
    if (!value || typeof value !== 'object') return value;
    return Object.fromEntries(Object.entries(value as Record<string, unknown>)
        .filter(([key]) => !['id', 'requestid', 'leaveid', 'leaverequestid', 'requestuuid', 'leaverequestuuid', 'claimid', 'claimrequestid'].includes(key.toLowerCase().replace(/[^a-z0-9]/g, '')))
        .map(([key, entry]) => [key, withoutLeaveRequestIds(entry)]));
}

function candidateText(proposal: Proposal, candidate: Record<string, unknown>): string {
    if (proposal.action_name === 'payroll.line.save.v1') return `${String(candidate.employeeName ?? '')} · ${String(candidate.employeeNo ?? '')}`;
    if (['travel.enquiry.save.v1', 'travel.traveller.save.v1'].includes(proposal.action_name)) {
        const details = [candidate.email, candidate.phone].filter((value) => typeof value === 'string' && value.trim()).join(' · ');
        return `${String(candidate.name ?? 'Existing record')} · ${String(candidate.recordType ?? 'record')}${details ? ` · ${details}` : ''}`;
    }
    return pretty(['leave.decide.v1', 'claim.decide.v1'].includes(proposal.action_name) ? withoutLeaveRequestIds(candidate) : candidate);
}

function visibleSideEffects(proposal: Proposal): string[] {
    return (proposal.side_effects ?? []).filter((effect) => effect.trim() !== 'Record a review trail entry and advance or complete the configured approval workflow.');
}

function dataSections(metadata: Record<string, unknown> | null | undefined): Array<{ key: string; title: string; rows: Array<Record<string, unknown>>; value: unknown }> {
    const data = metadata?.data;
    if (!data || typeof data !== 'object' || Array.isArray(data)) return [];
    const actionName = String(metadata?.action_name ?? '');

    const entries = Object.entries(data as Record<string, unknown>).flatMap(([key, value]) => {
        const isActionEnvelope = /_v\d+$/.test(key) && value !== null && typeof value === 'object' && !Array.isArray(value);
        if (!isActionEnvelope) return [[key, value] as [string, unknown]];

        return Object.entries(value as Record<string, unknown>);
    });

    return entries.map(([key, value]) => {
        let rows = Array.isArray(value)
            ? value.map((item) => item !== null && typeof item === 'object' && !Array.isArray(item) ? item as Record<string, unknown> : { value: item })
            : [];
        const title = actionName === 'payment.outstanding.v1' && key === 'payments'
            ? 'Outstanding invoices'
            : humanize(key);

        const report = metadata?.report as Record<string, unknown> | undefined;
        const leaveListing = key === 'claims' || report?.contains_claim_requests === true || actionName === 'leave.pending.v1' || key === 'leave_requests' || key === 'leave'
            || report?.contains_leave_requests === true
            || rows.some((row) => Object.keys(row).some((column) => ['leavetype', 'leaverequestid', 'leaveid'].includes(column.toLowerCase().replace(/[^a-z0-9]/g, ''))));
        if (leaveListing) rows = withoutLeaveRequestIds(rows) as Array<Record<string, unknown>>;
        return { key, title, rows, value: leaveListing ? withoutLeaveRequestIds(value) : value };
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
    const preferred = ['reference', 'number', 'customer', 'invoice', 'name', 'packageName', 'departureDate', 'date', 'currency', 'balance', 'total', 'dueDate', 'status'];
    const keys = [...new Set(rows.flatMap((row) => Object.keys(row)))].filter((key) =>
        !['id', 'accountBookId'].includes(key) && !/(?:Id|Uuid)$/i.test(key));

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

async function startEditing(proposal: Proposal): Promise<void> {
    editedArguments.value = JSON.parse(JSON.stringify(proposal.arguments)) as Record<string, unknown>;
    editingProposal.value = proposal.id;
    leaveOptions.value = null;
    claimOptions.value = null;
    payrollOptions.value = null;
    claimReceiptFile.value = null;
    loadingLeaveOptions.value = false;
    if (proposal.action_name === 'leave.apply.v1') {
        for (const key of ['employeeId', 'employeeName', 'leaveType', 'startDate', 'endDate', 'reason']) {
            editedArguments.value[key] ??= '';
        }
        loadingLeaveOptions.value = true;
        try {
            const options = await request<LeaveOptions>(`/assistant/proposals/${proposal.id}/leave-options?conversation_id=${encodeURIComponent(conversationId.value ?? '')}`);
            if (editingProposal.value === proposal.id) {
                leaveOptions.value = options;
                if (!editedArguments.value.employeeId) {
                    editedArguments.value.employeeId = options.employees.find((employee) => employee.fullName === editedArguments.value.employeeName)?.id ?? '';
                }
            }
        } catch (error) {
            errorMessage.value = (error as Error).message;
        } finally {
            if (editingProposal.value === proposal.id) loadingLeaveOptions.value = false;
        }
    }
    if (proposal.action_name === 'claim.apply.v1') {
        for (const key of ['employeeId', 'employeeName', 'claimDate', 'category', 'description', 'amount', 'receiptRef']) editedArguments.value[key] ??= '';
        editedArguments.value.customValues ??= {};
        loadingLeaveOptions.value = true;
        try {
            const options = await request<ClaimOptions>(`/assistant/proposals/${proposal.id}/claim-options?conversation_id=${encodeURIComponent(conversationId.value ?? '')}`);
            if (editingProposal.value === proposal.id) {
                claimOptions.value = options;
                if (!editedArguments.value.employeeId) editedArguments.value.employeeId = options.employees.find((employee) => employee.fullName === editedArguments.value.employeeName)?.id ?? '';
            }
        } catch (error) {
            errorMessage.value = (error as Error).message;
        } finally {
            if (editingProposal.value === proposal.id) loadingLeaveOptions.value = false;
        }
    }
    if (proposal.action_name === 'payroll.period.open.v1') {
        editedArguments.value.year ??= '';
        editedArguments.value.month ??= '';
    }
    if (proposal.action_name === 'payroll.line.save.v1') {
        for (const key of ['runId', 'employeeId', 'employeeName', ...payrollFields]) editedArguments.value[key] ??= '';
        loadingLeaveOptions.value = true;
        try {
            const options = await request<PayrollOptions>(`/assistant/proposals/${proposal.id}/payroll-options?conversation_id=${encodeURIComponent(conversationId.value ?? '')}`);
            if (editingProposal.value === proposal.id) {
                payrollOptions.value = options;
                if (!editedArguments.value.employeeId) editedArguments.value.employeeId = options.employees.find((employee) => employee.fullName === editedArguments.value.employeeName)?.id ?? '';
                if (!editedArguments.value.runId) editedArguments.value.runId = options.periods.find((period) => period.year === editedArguments.value.year && period.month === editedArguments.value.month)?.id ?? '';
            }
        } catch (error) {
            errorMessage.value = (error as Error).message;
        } finally {
            if (editingProposal.value === proposal.id) loadingLeaveOptions.value = false;
        }
    }
    if (proposal.action_name === 'claim.decide.v1') {
        for (const field of proposal.missing_fields ?? []) {
            if (['requestId', 'employeeName', 'claimDate', 'category', 'decision', 'reason'].includes(field)) editedArguments.value[field] ??= '';
        }
    }
    if (['package.create.v1', 'package.update.v1'].includes(proposal.action_name)) {
        for (const field of proposal.missing_fields ?? []) {
            if (['code', 'name', 'destination', 'region', 'durationDays', 'durationNights', 'listPrice', 'promoPrice', 'defaultMinPax', 'defaultMaxPax', 'commissionType', 'commissionValue', 'commissionUnit'].includes(field)) {
                editedArguments.value[field] ??= '';
            }
        }
    }
    if (proposal.action_name === 'package.itinerary.save.v1') {
        for (const field of proposal.missing_fields ?? []) {
            if (['packageName', 'itineraryTitle', 'itineraryDescription', 'meals'].includes(field)) editedArguments.value[field] ??= '';
        }
    }
    if (proposal.action_name === 'travel.enquiry.save.v1') {
        for (const field of proposal.missing_fields ?? []) {
            if (['customerName', 'customerEmail', 'customerPhone', 'source', 'requestedDestination', 'requestedTravelDate', 'travelers', 'notes', 'followUpDate', 'assignedToName'].includes(field)) editedArguments.value[field] ??= '';
            if (field === 'confirmDuplicate') editedArguments.value.confirmDuplicate ??= false;
        }
    }
    if (proposal.action_name === 'travel.traveller.save.v1') {
        for (const field of proposal.missing_fields ?? []) {
            if (['travelerName', 'customerEmail', 'customerPhone', 'notes'].includes(field)) editedArguments.value[field] ??= '';
            if (field === 'confirmDuplicate') editedArguments.value.confirmDuplicate ??= false;
        }
    }
    if (editingProposal.value !== proposal.id) return;
    if (proposal.action_name.startsWith('leave.')) {
        for (const field of proposal.missing_fields ?? []) {
            const key = field === 'leave request' ? 'requestId' : field;
            if (['employeeName', 'leaveType', 'startDate', 'endDate', 'reason', 'requestId'].includes(key) && !(key in editedArguments.value)) {
                editedArguments.value[key] = '';
            }
        }
    }
}

function selectLeaveEmployee(event: Event): void {
    const id = (event.target as HTMLSelectElement).value;
    editedArguments.value.employeeId = id;
    editedArguments.value.employeeName = (payrollOptions.value ?? claimOptions.value ?? leaveOptions.value)?.employees.find((employee) => employee.id === id)?.fullName ?? '';
}

function selectPayrollPeriod(event: Event): void {
    const id = (event.target as HTMLSelectElement).value;
    const period = payrollOptions.value?.periods.find((item) => item.id === id);
    editedArguments.value.runId = id;
    editedArguments.value.year = period?.year ?? '';
    editedArguments.value.month = period?.month ?? '';
}

function setEditedArgument(key: string, event: Event): void {
    const input = event.target as HTMLInputElement | HTMLTextAreaElement;
    const current = editedArguments.value[key];
    if (input instanceof HTMLInputElement && input.type === 'checkbox') {
        editedArguments.value[key] = input.checked;
    } else if (typeof current === 'object') {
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
    if (savingEdits.value) return;
    savingEdits.value = true;
    try {
        if (proposal.action_name === 'claim.apply.v1' && claimReceiptFile.value) {
            const form = new FormData();
            form.append('conversation_id', conversationId.value ?? '');
            form.append('file', claimReceiptFile.value);
            const uploaded = await request<{ attachment: { id: string } }>(`/assistant/proposals/${proposal.id}/attachments`, { method: 'POST', body: form });
            editedArguments.value.attachmentId = uploaded.attachment.id;
            claimReceiptFile.value = null;
        }
        const result = await request<{ proposal: Proposal }>(`/assistant/proposals/${proposal.id}`, {
            method: 'PUT', body: JSON.stringify({ revision: proposal.revision, content_hash: proposal.content_hash, conversation_id: conversationId.value, arguments: editedArguments.value }),
        });
        replaceProposal(result.proposal);
        editingProposal.value = null;
    } catch (error) {
        errorMessage.value = (error as Error).message;
    } finally {
        savingEdits.value = false;
    }
}

function replaceProposal(updated: Proposal): void {
    messages.value = messages.value.map((message) => message.proposal?.id === updated.id ? { ...message, proposal: updated } : message);
}

async function selectCandidate(proposal: Proposal, candidate: Record<string, unknown>): Promise<void> {
    const argumentsCopy = { ...proposal.arguments };
    if (proposal.action_name === 'travel.enquiry.save.v1' && typeof candidate.recordId === 'string') {
        if (candidate.recordType === 'enquiry') {
            argumentsCopy.enquiryId = candidate.recordId;
            delete argumentsCopy.confirmDuplicate;
        } else {
            argumentsCopy.customerName = String(candidate.name ?? argumentsCopy.customerName ?? '');
            argumentsCopy.customerEmail = String(candidate.email ?? argumentsCopy.customerEmail ?? '');
            argumentsCopy.customerPhone = String(candidate.phone ?? argumentsCopy.customerPhone ?? '');
            argumentsCopy.confirmDuplicate = true;
        }
    } else if (proposal.action_name === 'travel.traveller.save.v1' && typeof candidate.recordId === 'string') {
        if (candidate.recordType === 'traveller') {
            argumentsCopy.travellerId = candidate.recordId;
            delete argumentsCopy.confirmDuplicate;
        } else {
            argumentsCopy.travelerName = String(candidate.name ?? argumentsCopy.travelerName ?? '');
            argumentsCopy.customerEmail = String(candidate.email ?? argumentsCopy.customerEmail ?? '');
            argumentsCopy.customerPhone = String(candidate.phone ?? argumentsCopy.customerPhone ?? '');
            argumentsCopy.confirmDuplicate = true;
        }
    }
    for (const key of ['employeeId', 'package', 'customer', 'reference', 'requestId', 'employeeName', 'leaveType', 'startDate']) {
        if (typeof candidate[key] === 'string') {
            const targetKey = key === 'package' ? 'packageName' : key === 'customer' ? 'customerName' : key;
            argumentsCopy[targetKey] = candidate[key];
            break;
        }
    }
    try {
        const result = await request<{ proposal: Proposal }>(`/assistant/proposals/${proposal.id}`, {
            method: 'PUT', body: JSON.stringify({ revision: proposal.revision, content_hash: proposal.content_hash, conversation_id: conversationId.value, arguments: argumentsCopy }),
        });
        replaceProposal(result.proposal);
    } catch (error) {
        errorMessage.value = (error as Error).message;
    }
}

async function decide(proposal: Proposal, decision: 'approve' | 'reject'): Promise<void> {
    try {
        const result = await request<{ status: string }>(`/assistant/proposals/${proposal.id}/${decision}`, {
            method: 'POST', body: JSON.stringify({ revision: proposal.revision, content_hash: proposal.content_hash, conversation_id: conversationId.value }),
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
        if (chatsOpen.value) {
            chatsOpen.value = false;
            return;
        }
        if (!props.workspaceMode) open.value = false;
        return;
    }
    if (event.key === 'Tab' && !props.workspaceMode) {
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
    window.removeEventListener('atlas-assistant-prompt', handleAssistantPrompt);
    window.removeEventListener('keydown', handleKeydown);
    if (pollTimer.value !== null) window.clearInterval(pollTimer.value);
});

async function handleAssistantPrompt(event: Event): Promise<void> {
    const prompt = (event as CustomEvent<string>).detail;
    if (typeof prompt !== 'string' || !prompt.trim()) return;
    if (!open.value) await openDrawer();
    draft.value = prompt.trim();
    await sendMessage();
}

async function deleteConversation(item: Conversation): Promise<void> {
    if (deletingConversationId.value) return;
    const title = item.title?.trim() || 'New chat';
    if (!window.confirm(`Delete “${title}” and its messages? This cannot be undone.`)) return;

    deletingConversationId.value = item.id;
    errorMessage.value = '';
    try {
        await request(`/assistant/conversations/${item.id}`, { method: 'DELETE' });
        conversations.value = conversations.value.filter((conversation) => conversation.id !== item.id);
        chatsOpen.value = false;
        if (conversationId.value === item.id) {
            conversationId.value = '';
            messages.value = [];
            if (conversations.value.length > 0) await selectConversation(conversations.value[0].id);
            else await newConversation();
        }
        await loadConversations();
    } catch (error) {
        errorMessage.value = (error as Error).message;
    } finally {
        deletingConversationId.value = null;
    }
}

onMounted(() => {
    window.addEventListener('atlas-assistant-prompt', handleAssistantPrompt);
    if (props.workspaceMode) {
        window.addEventListener('keydown', handleKeydown);
        void openDrawer();
    }
});
</script>
<template>
    <button v-if="!props.workspaceMode && props.showTrigger !== false" ref="triggerButton" type="button" class="fixed bottom-5 right-5 z-40 inline-flex items-center gap-2 rounded-full bg-atlas-700 px-4 py-3 text-sm font-semibold text-white shadow-lg transition hover:bg-atlas-800 focus:outline-none focus:ring-2 focus:ring-atlas-500 focus:ring-offset-2" aria-label="Open myAtlas Assistant" @click="openDrawer">
        <span aria-hidden="true">✦</span><span>myAtlas Assistant</span>
    </button>
    <Teleport to="body" :disabled="props.workspaceMode">
        <Transition name="assistant-panel">
            <div v-if="open" class="flex justify-end" :class="props.workspaceMode ? 'h-full min-h-0 w-full bg-white text-slate-900' : 'fixed inset-0 z-50 bg-slate-950/30'" @click.self="!props.workspaceMode && (open = false)">
                <section class="flex w-full flex-col bg-white" :class="props.workspaceMode ? 'relative h-full min-h-0' : 'h-full max-w-xl shadow-2xl'" role="dialog" :aria-modal="!props.workspaceMode" :aria-labelledby="props.workspaceMode ? undefined : 'assistant-title'" :aria-label="props.workspaceMode ? 'MyAtlas chat' : undefined" @click="chatsOpen = false">
                    <div v-if="props.workspaceMode" class="absolute right-8 top-4 z-20 grid size-12 place-items-center rounded-full bg-white" :aria-label="`Usage limit: ${usagePercent}% used`" :title="`Usage limit: ${usagePercent}% used · ${money(usage?.company_used_myr ?? 0)} of ${money(usage?.budget_myr ?? 0)}`" role="img">
                        <svg viewBox="0 0 40 40" class="size-12 -rotate-90" aria-hidden="true"><circle cx="20" cy="20" r="16" fill="none" stroke="#e2e8f0" stroke-width="3.5"/><circle cx="20" cy="20" r="16" fill="none" :stroke="usageColor" stroke-width="3.5" stroke-linecap="round" stroke-dasharray="100.53" :stroke-dashoffset="usageOffset"/></svg>
                        <span class="absolute text-[11px] font-semibold text-slate-700">{{ usagePercent }}%</span>
                    </div>
                    <header class="mx-auto flex w-full max-w-[1200px] flex-wrap items-center justify-between gap-5 px-5 py-5 sm:px-8 sm:py-6" :class="props.workspaceMode ? 'pr-16 sm:pr-20' : 'border-b border-slate-200 px-5 py-4 sm:px-7'">
                        <div v-if="!props.workspaceMode">
                            <h1 id="assistant-title" class="text-lg font-semibold tracking-tight text-slate-900 sm:text-xl">{{ props.workspaceTitle || 'myAtlas Assistant' }}</h1>
                            <p class="mt-1 text-xs leading-5 text-slate-500">{{ props.workspaceSubtitle || 'Ask about bookings, payments or leave. Changes wait for your review.' }}</p>
                        </div>
                        <div class="ml-auto flex items-center gap-2" :class="props.workspaceMode ? 'self-start' : ''">
                            <label v-if="props.workspaceMode" for="assistant-chats" class="text-sm font-medium text-slate-700">Chats</label>
                            <div class="relative" @click.stop>
                                <button id="assistant-chats" type="button" aria-label="Chats" :aria-expanded="chatsOpen" aria-haspopup="menu" class="flex max-w-52 items-center gap-2 rounded-lg border px-3 py-2 text-sm" :class="props.workspaceMode ? 'border-slate-200 bg-white text-slate-700' : 'border-slate-200 text-slate-700'" @click="chatsOpen = !chatsOpen">
                                    <span class="truncate">{{ conversations.find((item) => item.id === conversationId)?.title || 'Chats' }}</span>
                                    <svg class="size-4 shrink-0 text-slate-400" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.22 7.22a.75.75 0 0 1 1.06 0L10 10.94l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 8.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd"/></svg>
                                </button>
                                <div v-if="chatsOpen" class="absolute right-0 top-full z-30 mt-2 max-h-80 w-80 max-w-[calc(100vw-2rem)] overflow-y-auto rounded-xl border border-slate-200 bg-white p-1.5 shadow-xl" aria-label="Chat history">
                                    <p class="px-3 py-2 text-xs font-semibold uppercase tracking-wide text-slate-400">Chats · latest first</p>
                                    <p v-if="conversations.length === 0" class="px-3 py-4 text-sm text-slate-500">No saved chats yet.</p>
                                    <div v-for="item in conversations" :key="item.id" class="flex items-center gap-1 rounded-lg" :class="item.id === conversationId ? 'bg-atlas-50' : 'hover:bg-slate-50'">
                                        <button type="button" class="min-w-0 flex-1 px-3 py-2.5 text-left text-sm text-slate-700 focus:outline-none focus:ring-2 focus:ring-inset focus:ring-atlas-500" @click="selectConversation(item.id)">
                                            <span class="block truncate">{{ item.title || 'New chat' }}</span>
                                            <span v-if="item.id === conversationId" class="mt-0.5 block text-xs text-atlas-700">Current chat</span>
                                        </button>
                                        <button type="button" class="mr-1 grid size-9 shrink-0 place-items-center rounded-lg text-slate-400 transition hover:bg-rose-50 hover:text-rose-600 focus:outline-none focus:ring-2 focus:ring-rose-400 disabled:cursor-wait disabled:opacity-40" :disabled="deletingConversationId === item.id || (item.id === conversationId && busy)" :aria-label="`Delete ${item.title || 'New chat'}`" :title="item.id === conversationId && busy ? 'Wait for the reply before deleting this chat' : 'Delete chat'" @click="deleteConversation(item)">
                                            <svg class="size-[18px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2m3 0-.9 14H5.9L5 6m4 4v6m6-6v6"/></svg>
                                        </button>
                                    </div>
                                </div>
                            </div>
                            <button type="button" class="rounded-lg border px-3 py-2 text-sm" :class="messages.length === 0 || creatingConversation ? 'cursor-not-allowed border-slate-200 bg-slate-50 text-slate-400' : 'border-slate-200 text-slate-700 hover:bg-slate-50'" :disabled="messages.length === 0 || creatingConversation" :title="messages.length === 0 ? 'Send a message before starting another chat' : 'Start a new chat'" @click="newConversation">New chat</button>
                            <button v-if="!props.workspaceMode" ref="closeButton" type="button" class="grid size-9 place-items-center rounded-lg text-slate-500 hover:bg-slate-100 focus:outline-none focus:ring-2 focus:ring-atlas-500" aria-label="Close assistant" @click="open = false">×</button>
                        </div>
                    </header>
                    <div v-if="!enabled" class="border-b border-amber-200 bg-amber-50 px-5 py-3 text-sm text-amber-900">Assistant unavailable. An administrator must configure the provider, key and company usage budget.</div>
                    <div ref="messageList" class="min-h-0 flex-1 space-y-4 overflow-y-auto px-4 py-5 sm:px-7" :class="props.workspaceMode ? 'bg-white' : 'bg-slate-50/70'" aria-live="polite">
                        <div v-if="props.workspaceMode && messages.length === 0" class="mx-auto flex min-h-full w-full max-w-[850px] flex-col items-center justify-center px-2 pb-24 text-center">
                            <h1 class="font-serif text-3xl font-medium tracking-tight text-slate-900 sm:text-4xl">👋 {{ props.workspaceTitle || 'Hi, how can I help?' }}</h1>
                            <p class="mt-2 font-serif text-2xl text-slate-700 sm:text-3xl">{{ props.workspaceSubtitle || 'How can I help you today?' }}</p>
                        </div>
                        <article v-for="message in messages" v-show="!supersededLeavePreview(message)" :key="message.id" class="mx-auto w-full max-w-[850px] space-y-3" :class="message.role === 'user' ? 'ml-8' : 'mr-4'">
                            <div class="rounded-2xl px-4 py-3 text-sm leading-6" :class="message.role === 'user' ? 'bg-atlas-700 text-white' : 'border border-slate-200 bg-white text-slate-800'">
                                <p class="whitespace-pre-wrap">{{ readableMessage(message.proposal ? completedLeaveOutcome(message.proposal) ?? message.content : message.content, message.role) }}</p>
                                <p v-if="message.task?.next_step && ['NEEDS_INPUT', 'AWAITING_APPROVAL', 'PARTIALLY_COMPLETED'].includes(message.task.status)" class="mt-2 rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-600">Next step: {{ message.task.next_step }}</p>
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
                            <section v-if="message.proposal && !completedLeaveOutcome(message.proposal)" class="rounded-2xl border border-atlas-200 bg-white p-4 shadow-sm" :aria-label="proposalTitle(message.proposal)">
                                <div class="flex items-start justify-between gap-3">
                                    <div><h3 class="font-semibold text-slate-900">{{ proposalTitle(message.proposal) }}</h3><p v-if="!['leave', 'claim', 'payroll'].includes(message.proposal.action_name.split('.')[0])" class="mt-1 text-xs text-slate-500">{{ message.proposal.status.replaceAll('_', ' ') }} · revision {{ message.proposal.revision }}</p></div>
                                    <span class="rounded-full bg-amber-50 px-2.5 py-1 text-[11px] font-medium text-amber-800">{{ message.proposal.action_name.startsWith('payment') || message.proposal.action_name.startsWith('payroll') ? 'Finance review' : ['leave', 'claim'].includes(message.proposal.action_name.split('.')[0]) ? 'HR review' : 'Review required' }}</span>
                                </div>
                                <p class="mt-3 text-sm text-slate-700">{{ pretty(message.proposal.preview.summary) }}</p>
                                <dl class="mt-3 grid grid-cols-2 gap-x-4 gap-y-2 border-t border-slate-100 pt-3 text-xs">
                                    <template v-for="(value, key) in message.proposal.preview" :key="key">
                                        <template v-if="!['title', 'summary', 'side_effects', 'warnings', 'candidate_selections'].includes(String(key)) && !(message.proposal.action_name.startsWith('leave.') && key === 'remaining_entitlement') && !(message.proposal.action_name === 'leave.decide.v1' && key === 'request_id')">
                                            <dt class="capitalize text-slate-500">{{ String(key).replaceAll('_', ' ') }}</dt><dd class="break-words font-medium text-slate-800">{{ pretty(value) }}</dd>
                                        </template>
                                    </template>
                                </dl>
                                <div v-if="Array.isArray(message.proposal.preview.candidate_selections) && message.proposal.preview.candidate_selections.length" class="mt-3 rounded-lg bg-slate-50 p-3 text-xs"><p class="mb-2 font-semibold">{{ ['travel.enquiry.save.v1', 'travel.traveller.save.v1'].includes(message.proposal.action_name) ? 'Possible existing records · select one to reuse its details' : 'Choose a match' }}</p><div class="space-y-1"><button v-for="(candidate, index) in (message.proposal.preview.candidate_selections as Record<string, unknown>[])" :key="index" type="button" class="block w-full rounded-md border border-slate-200 bg-white px-3 py-2 text-left text-slate-700 hover:border-atlas-500 focus:outline-none focus:ring-2 focus:ring-atlas-500" @click="selectCandidate(message.proposal!, candidate)">{{ candidateText(message.proposal!, candidate) }}</button></div></div>
                                <ul v-if="message.proposal.warnings?.length" class="mt-3 list-disc space-y-1 pl-5 text-xs text-amber-800"><li v-for="warning in message.proposal.warnings" :key="warning">{{ warning }}</li></ul>
                                <ul v-if="visibleSideEffects(message.proposal).length" class="mt-3 rounded-lg bg-slate-50 p-3 text-xs text-slate-600"><li v-for="effect in visibleSideEffects(message.proposal)" :key="effect">• {{ effect }}</li></ul>
                                <p v-if="message.proposal.missing_fields?.length" class="mt-3 text-xs font-medium text-rose-700">Needed: {{ message.proposal.missing_fields.join(', ') }}</p>
                                <div v-if="editingProposal === message.proposal.id" class="mt-4 space-y-2 rounded-xl bg-slate-50 p-3">
                                    <div v-if="message.proposal.action_name === 'leave.apply.v1'" class="grid gap-3 sm:grid-cols-2">
                                        <p v-if="loadingLeaveOptions" class="text-xs text-slate-500 sm:col-span-2">Loading leave options…</p>
                                        <label class="block text-xs font-medium text-slate-600">Employee *
                                            <select :value="String(editedArguments.employeeId ?? '')" :disabled="loadingLeaveOptions" required class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm" @change="selectLeaveEmployee">
                                                <option value="">Select an employee</option>
                                                <option v-for="employee in leaveOptions?.employees ?? []" :key="employee.id" :value="employee.id">{{ employee.fullName }} · {{ employee.employeeNo }}</option>
                                            </select>
                                        </label>
                                        <label class="block text-xs font-medium text-slate-600">Leave type *
                                            <select v-model="editedArguments.leaveType" :disabled="loadingLeaveOptions" required class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                                                <option value="">Select a leave type</option>
                                                <option v-for="policy in leaveOptions?.policies ?? []" :key="policy" :value="policy">{{ policy }}</option>
                                            </select>
                                        </label>
                                        <label class="block text-xs font-medium text-slate-600">Start date *<input v-model="editedArguments.startDate" type="date" required class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></label>
                                        <label class="block text-xs font-medium text-slate-600">End date *<input v-model="editedArguments.endDate" type="date" required class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></label>
                                        <label class="block text-xs font-medium text-slate-600 sm:col-span-2">Reason {{ leaveOptions?.reason_required ? '*' : '(optional)' }}
                                            <textarea v-model="editedArguments.reason" rows="3" maxlength="5000" :required="leaveOptions?.reason_required" placeholder="Add a reason, if needed" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" />
                                        </label>
                                    </div>
                                    <div v-else-if="message.proposal.action_name === 'claim.apply.v1'" class="grid max-h-[55vh] gap-3 overflow-y-auto sm:grid-cols-2">
                                        <p v-if="loadingLeaveOptions" class="text-xs text-slate-500 sm:col-span-2">Loading claim options…</p>
                                        <label class="block text-xs font-medium text-slate-600">Employee *
                                            <select :value="String(editedArguments.employeeId ?? '')" :disabled="loadingLeaveOptions" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm" @change="selectLeaveEmployee"><option value="">Select an employee</option><option v-for="employee in claimOptions?.employees ?? []" :key="employee.id" :value="employee.id">{{ employee.fullName }} · {{ employee.employeeNo }}</option></select>
                                        </label>
                                        <label class="block text-xs font-medium text-slate-600">Claim date *<input v-model="editedArguments.claimDate" type="date" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"></label>
                                        <label class="block text-xs font-medium text-slate-600">Category *<select v-if="claimOptions?.categories.length" v-model="editedArguments.category" :disabled="loadingLeaveOptions" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"><option value="">Select a category</option><option v-for="category in claimOptions?.categories ?? []" :key="category" :value="category">{{ category }}</option></select><input v-else v-model="editedArguments.category" maxlength="100" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"></label>
                                        <label v-if="claimOptions?.mileage_enabled && editedArguments.category === claimOptions.mileage_category" class="block text-xs font-medium text-slate-600">Distance (km) *<input v-model="editedArguments.distanceKm" type="number" min="0.01" step="0.01" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"><span class="mt-1 block text-xs">Amount is calculated at RM {{ claimOptions.mileage_rate }} per km.</span></label>
                                        <label v-else class="block text-xs font-medium text-slate-600">Amount (RM) *<input v-model="editedArguments.amount" type="number" min="0.01" step="0.01" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"></label>
                                        <label class="block text-xs font-medium text-slate-600 sm:col-span-2">Description *<textarea v-model="editedArguments.description" rows="3" maxlength="5000" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm" /></label>
                                        <label class="block text-xs font-medium text-slate-600">Receipt reference (optional)<input v-model="editedArguments.receiptRef" maxlength="120" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"></label>
                                        <label v-for="field in claimOptions?.custom_fields ?? []" :key="field.name" class="block text-xs font-medium text-slate-600">{{ field.name }} {{ field.required ? '*' : '(optional)' }}<input :value="(editedArguments.customValues as Record<string, string>)[field.name] ?? ''" @input="(editedArguments.customValues as Record<string, string>)[field.name] = ($event.target as HTMLInputElement).value" :type="field.type === 'number' ? 'number' : field.type === 'date' ? 'date' : 'text'" maxlength="1000" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"></label>
                                        <label class="block text-xs font-medium text-slate-600 sm:col-span-2">Receipt {{ claimOptions?.receipt_required ? '*' : '(optional)' }}<input type="file" accept=".pdf,.png,.jpg,.jpeg" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm" @change="claimReceiptFile = ($event.target as HTMLInputElement).files?.[0] ?? null"><span class="mt-1 block text-xs">PDF, PNG or JPG · up to 3 MB. {{ editedArguments.attachmentId ? 'A receipt is attached.' : '' }}</span></label>
                                    </div>
                                    <div v-else-if="message.proposal.action_name === 'payroll.period.open.v1'" class="grid gap-3 sm:grid-cols-2">
                                        <label class="block text-xs font-medium text-slate-600">Year *<input v-model.number="editedArguments.year" type="number" min="2000" max="2100" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"></label>
                                        <label class="block text-xs font-medium text-slate-600">Month *<select v-model.number="editedArguments.month" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"><option value="">Select a month</option><option v-for="month in 12" :key="month" :value="month">{{ new Date(2000, month - 1, 1).toLocaleString('en', { month: 'long' }) }}</option></select></label>
                                    </div>
                                    <div v-else-if="message.proposal.action_name === 'payroll.line.save.v1'" class="grid max-h-[55vh] gap-3 overflow-y-auto sm:grid-cols-2">
                                        <p v-if="loadingLeaveOptions" class="text-xs text-slate-500 sm:col-span-2">Loading payroll options…</p>
                                        <label class="block text-xs font-medium text-slate-600 sm:col-span-2">Payroll period *<select :value="String(editedArguments.runId ?? '')" :disabled="loadingLeaveOptions" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm" @change="selectPayrollPeriod"><option value="">Select a draft period</option><option v-for="period in payrollOptions?.periods ?? []" :key="period.id" :value="period.id">{{ period.year }}-{{ String(period.month).padStart(2, '0') }}</option></select></label>
                                        <label class="block text-xs font-medium text-slate-600 sm:col-span-2">Employee *<select :value="String(editedArguments.employeeId ?? '')" :disabled="loadingLeaveOptions" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm" @change="selectLeaveEmployee"><option value="">Select an employee</option><option v-for="employee in payrollOptions?.employees ?? []" :key="employee.id" :value="employee.id">{{ employee.fullName }} · {{ employee.employeeNo }}</option></select></label>
                                        <label v-for="field in payrollFields" :key="field" class="block text-xs font-medium text-slate-600">{{ payrollLabels[field] }} (RM) *<input v-model="editedArguments[field]" type="number" min="0" step="0.01" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"></label>
                                        <p class="text-xs text-slate-500 sm:col-span-2">Enter reviewed amounts for every field. Atlas will check deductions against gross wages.</p>
                                    </div>
                                    <template v-else><label v-for="(value, key) in editedArguments" :key="key" class="block text-xs font-medium capitalize text-slate-600" v-show="key !== 'packageId'">
                                        {{ String(key).replaceAll('_', ' ') }}
                                        <select v-if="key === 'commissionType'" :value="String(value ?? '')" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm" @change="setEditedArgument(String(key), $event)"><option value="">Select commission type</option><option value="PERCENT">Percentage</option><option value="FIXED">Fixed amount</option></select>
                                        <select v-else-if="key === 'commissionUnit'" :value="String(value ?? '')" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm" @change="setEditedArgument(String(key), $event)"><option value="">Select commission applies to</option><option value="PER_TRAVELER">Per traveler</option><option value="PER_BOOKING">Per booking</option></select>
                                        <select v-else-if="key === 'status'" :value="String(value ?? 'NEW')" class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm" @change="setEditedArgument(String(key), $event)"><option value="NEW">New</option><option value="CONTACTED">Contacted</option><option value="QUOTED">Quoted</option><option value="WON">Won</option><option value="LOST">Lost</option></select>
                                        <div v-else-if="key === 'confirmDuplicate'" class="mt-1 flex items-center gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900"><input type="checkbox" :checked="Boolean(value)" @change="setEditedArgument(String(key), $event)"><span>I confirmed this is a separate record</span></div>
                                        <input v-else-if="key === 'followUpDate' || key === 'requestedTravelDate'" :value="String(value ?? '')" type="date" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" @input="setEditedArgument(String(key), $event)">
                                        <textarea v-if="typeof value === 'object'" :value="editValue(value)" rows="3" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 font-mono text-xs" @input="setEditedArgument(String(key), $event)" />
                                        <textarea v-else-if="key === 'itineraryDescription' || key === 'notes'" :value="String(value ?? '')" rows="4" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" @input="setEditedArgument(String(key), $event)" />
                                        <input v-else-if="!['commissionType', 'commissionUnit', 'status', 'confirmDuplicate', 'followUpDate', 'requestedTravelDate'].includes(String(key))" :value="String(value ?? '')" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" :type="typeof value === 'number' || ['durationDays', 'durationNights', 'dayNumber', 'travelers', 'listPrice', 'promoPrice', 'defaultMinPax', 'defaultMaxPax', 'commissionValue'].includes(String(key)) ? 'number' : 'text'" :step="['listPrice', 'promoPrice', 'commissionValue'].includes(String(key)) ? '0.01' : undefined" @input="setEditedArgument(String(key), $event)">
                                    </label></template>
                                    <div class="flex justify-end gap-2"><button type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-xs" @click="editingProposal = null">Cancel</button><button type="button" :disabled="loadingLeaveOptions || savingEdits" class="rounded-lg bg-atlas-700 px-3 py-2 text-xs font-semibold text-white disabled:opacity-50" @click="saveEdits(message.proposal)">Save</button></div>
                                </div>
                                <div v-if="['READY_FOR_REVIEW', 'NEEDS_INPUT'].includes(message.proposal.status)" class="mt-4 flex flex-wrap justify-end gap-2 border-t border-slate-100 pt-3">
                                    <button type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-xs text-slate-700 hover:bg-slate-50" @click="startEditing(message.proposal)">Edit</button>
                                    <button v-if="hasPermission('assistant.proposals.reject')" type="button" class="rounded-lg border border-rose-200 px-3 py-2 text-xs text-rose-700 hover:bg-rose-50" @click="decide(message.proposal, 'reject')">Cancel</button>
                                    <button v-if="hasPermission('assistant.proposals.approve')" type="button" class="rounded-lg bg-atlas-700 px-3 py-2 text-xs font-semibold text-white hover:bg-atlas-800 disabled:cursor-not-allowed disabled:opacity-50" :disabled="message.proposal.status !== 'READY_FOR_REVIEW' || editingProposal === message.proposal.id || savingEdits" @click="decide(message.proposal, 'approve')">Approve</button>
                                </div>
                            </section>
                        </article>
                        <p v-if="loading" class="text-center text-xs text-slate-500">Loading conversation…</p>
                    </div>
                    <p v-if="errorMessage" role="alert" class="border-t border-rose-200 bg-rose-50 px-4 py-2 text-xs text-rose-800 sm:px-5">{{ errorMessage }}</p>
                    <form class="w-full border-t border-slate-200 bg-white px-4 py-4 sm:px-7" :class="props.workspaceMode && messages.length === 0 ? 'absolute left-1/2 top-[calc(50%+5rem)] z-10 -translate-x-1/2 border-t-0 bg-transparent' : ''" @submit.prevent="sendMessage">
                        <div class="mx-auto max-w-[850px]">
                        <div v-if="selectedFile" class="mb-2 flex items-center justify-between rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-700"><span class="truncate">{{ selectedFile.name }}</span><button type="button" aria-label="Remove attachment" title="Remove attachment" class="rounded p-1 text-rose-600 hover:bg-rose-50" @click="selectedFile = null"><svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" class="size-4"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h12M8 6V4h4v2m-7 0 .6 10h6.8L13 6m-4 3v4m2-4v4"/></svg></button></div>
                        <label for="assistant-message" class="sr-only">Message myAtlas Assistant</label>
                        <div class="flex items-end gap-2 rounded-[24px] border border-slate-300 bg-slate-50 p-3 focus-within:border-atlas-500 focus-within:ring-2 focus-within:ring-atlas-100">
                            <textarea id="assistant-message" v-model="draft" rows="2" :disabled="!enabled || busy" placeholder="Message myAtlas…" class="max-h-36 min-h-14 flex-1 resize-none border-0 bg-transparent px-2 py-2 text-base leading-6 text-slate-900 placeholder:text-slate-400 focus:outline-none focus:ring-0 disabled:bg-transparent" @keydown.enter.exact.prevent="sendMessage" />
                            <button type="submit" class="mb-1 grid size-9 shrink-0 place-items-center rounded-xl bg-atlas-700 text-lg font-semibold text-white hover:bg-atlas-800 focus:outline-none focus:ring-2 focus:ring-atlas-500 focus:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50" :aria-label="sending ? 'Sending message' : 'Send message'" :disabled="!enabled || !draft.trim() || busy">{{ sending ? '…' : '↑' }}</button>
                        </div>
                        <div class="mt-2 flex flex-wrap items-center justify-between gap-3">
                            <div class="flex items-center gap-2 text-xs text-slate-500"><input ref="fileInput" type="file" accept=".pdf,.png,.jpg,.jpeg,application/pdf,image/png,image/jpeg" class="sr-only" @change="chooseFile"><button type="button" class="rounded-lg border border-slate-200 px-3 py-2 hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-atlas-500" aria-label="Attach payment proof, leave document or claim receipt" @click="fileInput?.click()">Attach file</button><span>PDF, PNG or JPG · up to 8 MB</span></div>
                            <span class="text-sm text-slate-500">Enter to send · Shift+Enter for a new line</span>
                        </div>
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
