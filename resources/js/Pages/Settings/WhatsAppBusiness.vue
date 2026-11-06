<script setup lang="ts">
import { Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';
import { confirmAction } from '../../confirmAction';

type PhoneNumber = {
    id: string;
    displayPhoneNumber: string;
    verifiedName: string;
    qualityRating: string;
    status: string;
    codeVerificationStatus: string;
    isAdded: boolean;
    isRemoved: boolean;
};

type ApprovedTemplate = { name: string; language: string; category: string };
const integrationTabs = [{ key: 'whatsapp-api', label: 'WhatsApp API', href: '/settings/whatsapp-business' }] as const;

const props = defineProps<{
    integration: null | {
        businessAccountId: string;
        graphVersion: string;
        connected: boolean;
        verifiedAt: string | null;
        hasAccessToken: boolean;
        phoneNumbers: PhoneNumber[];
    };
    webhook: { callbackUrl: string; configured: boolean };
    defaultGraphVersion: string;
    senderLines: { id: string; phoneNumberId: string; displayPhoneNumber: string; isActive: boolean }[];
    testMessages: {
        id: string;
        phoneNumberId: string;
        recipientPhone: string;
        templateName: string;
        templateLanguage: string;
        providerMessageId: string | null;
        status: string;
        providerErrorCode: string | null;
        providerError: string | null;
        createdAt: string;
    }[];
}>();

const connectForm = useForm({
    businessAccountId: props.integration?.businessAccountId ?? '',
    accessToken: '',
    graphVersion: props.integration?.graphVersion ?? props.defaultGraphVersion,
});

const testForm = useForm({
    phoneNumberId: props.integration?.phoneNumbers?.[0]?.id ?? '',
    recipientPhone: '',
    templateName: '',
    templateLanguage: 'en_US',
});

const approvedTemplates = ref<ApprovedTemplate[]>([]);
const templatesLoading = ref(false);
const templatesError = ref('');
const selectedTemplateKey = ref('');
const webhookHasPublicUrl = computed(() => {
    try {
        const url = new URL(props.webhook.callbackUrl);
        return url.protocol === 'https:' && !['localhost', '127.0.0.1', '[::1]', '::1'].includes(url.hostname);
    } catch {
        return false;
    }
});
const webhookCanTrackDelivery = computed(() => props.webhook.configured && webhookHasPublicUrl.value);
const senderLineByPhoneId = computed(() => new Map(props.senderLines.map((line) => [line.phoneNumberId, line])));
const showRemovedPhoneNumbers = ref(false);
const activePhoneNumbers = computed(() => props.integration?.phoneNumbers.filter((phone) => !phone.isRemoved) ?? []);
const removedPhoneNumbers = computed(() => props.integration?.phoneNumbers.filter((phone) => phone.isRemoved) ?? []);

const lineForm = useForm({ phoneNumberId: '', assignedStaffId: '', targetPackageName: '' });

function connect(): void {
    connectForm.post('/settings/whatsapp-business/connect', {
        preserveScroll: true,
        onSuccess: () => { connectForm.reset('accessToken'); },
    });
}

function sendTestMessage(): void {
    testForm.post('/settings/whatsapp-business/test-message', { preserveScroll: true });
}

async function loadApprovedTemplates(): Promise<void> {
    templatesLoading.value = true;
    templatesError.value = '';

    try {
        const response = await fetch('/settings/whatsapp-business/templates', {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });
        const result = await response.json() as { templates?: ApprovedTemplate[]; message?: string };

        if (!response.ok) throw new Error(result.message || 'Meta could not load approved templates.');

        approvedTemplates.value = result.templates ?? [];
        if (!approvedTemplates.value.length) templatesError.value = 'Meta did not return any approved templates for this WhatsApp Business Account.';
    } catch (error) {
        templatesError.value = error instanceof Error ? error.message : 'Could not load templates from Meta.';
    } finally {
        templatesLoading.value = false;
    }
}

function applySelectedTemplate(): void {
    const template = approvedTemplates.value.find((item) => `${item.name}::${item.language}` === selectedTemplateKey.value);
    if (!template) return;
    testForm.templateName = template.name;
    testForm.templateLanguage = template.language;
}

function refreshTestStatuses(): void {
    router.reload({ only: ['testMessages'], preserveScroll: true });
}

function testStatusLabel(status: string): string {
    return ({
        ACCEPTED: webhookCanTrackDelivery.value ? 'Accepted by Meta · awaiting delivery status' : 'Accepted by Meta · delivery status unavailable',
        QUEUED: 'Queued by Meta',
        SENT: 'Sent by WhatsApp',
        DELIVERED: 'Delivered to WhatsApp',
        READ: 'Read',
        FAILED: 'Failed to deliver',
    } as Record<string, string>)[status] ?? status.replaceAll('_', ' ').toLowerCase();
}

function addSenderLine(phone: PhoneNumber): void {
    lineForm.phoneNumberId = phone.id;
    lineForm.post('/settings/whatsapp-business/sender-lines', { preserveScroll: true });
}

async function removeSenderLine(phone: PhoneNumber): Promise<void> {
    const senderLine = senderLineByPhoneId.value.get(phone.id);
    if (!senderLine || !await confirmAction(`Remove ${phone.displayPhoneNumber} from MyAtlas? New messages will no longer route through this line. Existing conversations will be kept.`)) {
        return;
    }

    router.delete(`/settings/whatsapp-business/sender-lines/${senderLine.id}`, { preserveScroll: true });
}
</script>

<template>
    <AtlasLayout>
        <main class="w-full space-y-5 text-slate-900">
            <header>
                <p class="text-sm font-medium text-atlas-700">Settings</p>
                <h1 class="mt-1 text-3xl font-semibold tracking-tight text-slate-950">Integration</h1>
                <p class="mt-2 max-w-3xl text-sm leading-6 text-slate-600">Manage connected services used by MyAtlas.</p>
            </header>

            <nav class="flex gap-1 overflow-x-auto border-b border-slate-200" aria-label="Integration settings">
                <Link v-for="tab in integrationTabs" :key="tab.key" :href="tab.href" aria-current="page" class="shrink-0 border-b-2 border-atlas-500 px-4 py-3 text-sm font-semibold text-atlas-700">{{ tab.label }}</Link>
            </nav>

            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h2 class="text-lg font-semibold">Business account connection</h2>
                        <p class="mt-1 text-sm text-slate-600">Use a Meta system-user access token with WhatsApp Business Management and Messaging permissions.</p>
                    </div>
                    <span class="rounded-full px-3 py-1 text-xs font-semibold" :class="integration?.connected ? 'bg-emerald-50 text-emerald-800' : 'bg-slate-100 text-slate-600'">
                        {{ integration?.connected ? 'Connected' : 'Not connected' }}
                    </span>
                </div>

                <form class="mt-5 space-y-4" @submit.prevent="connect">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <label class="text-sm font-medium text-slate-700">WhatsApp Business Account ID *
                            <input v-model="connectForm.businessAccountId" required inputmode="numeric" pattern="[0-9]{5,30}" autocomplete="off" class="mt-1 block w-full rounded-xl border border-slate-300 px-3 py-2.5 focus:border-atlas-500 focus:outline-none focus:ring-2 focus:ring-atlas-100">
                        </label>
                        <label class="text-sm font-medium text-slate-700">Graph API version *
                            <input v-model="connectForm.graphVersion" required pattern="v[0-9]+\.[0-9]+" placeholder="v22.0" class="mt-1 block w-full rounded-xl border border-slate-300 px-3 py-2.5 focus:border-atlas-500 focus:outline-none focus:ring-2 focus:ring-atlas-100">
                        </label>
                    </div>
                    <label class="block text-sm font-medium text-slate-700">Permanent access token {{ integration?.hasAccessToken ? '(leave blank to keep the saved token)' : '*' }}
                        <input v-model="connectForm.accessToken" type="password" :required="!integration?.hasAccessToken" minlength="20" maxlength="10000" autocomplete="new-password" spellcheck="false" class="mt-1 block w-full rounded-xl border border-slate-300 px-3 py-2.5 focus:border-atlas-500 focus:outline-none focus:ring-2 focus:ring-atlas-100">
                        <span class="mt-1 block text-xs font-normal text-slate-500">Saved tokens are encrypted in the company database and are never displayed again.</span>
                    </label>
                    <p v-if="connectForm.errors.connection || connectForm.errors.businessAccountId || connectForm.errors.accessToken || connectForm.errors.graphVersion" role="alert" class="rounded-xl bg-rose-50 p-3 text-sm text-rose-800">
                        {{ connectForm.errors.connection || connectForm.errors.businessAccountId || connectForm.errors.accessToken || connectForm.errors.graphVersion }}
                    </p>
                    <button type="submit" :disabled="connectForm.processing" class="rounded-xl bg-atlas-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-atlas-700 disabled:opacity-50">
                        {{ connectForm.processing ? 'Verifying with Meta…' : 'Save and verify connection' }}
                    </button>
                    <p v-if="integration?.verifiedAt" class="text-xs text-slate-500">Last verified {{ new Date(integration.verifiedAt).toLocaleString() }}</p>
                </form>
            </section>

            <section v-if="integration?.connected" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
                <div>
                    <h2 class="text-lg font-semibold">Phone numbers in your Meta account</h2>
                    <p class="mt-1 text-sm text-slate-600">Add a number to MyAtlas routing to receive inbound chats. You can assign staff and package routing from WhatsApp sender lines.</p>
                </div>
                <div v-if="removedPhoneNumbers.length" class="mt-4 flex justify-end">
                    <button type="button" class="text-sm font-semibold text-atlas-700 hover:underline" @click="showRemovedPhoneNumbers = !showRemovedPhoneNumbers">
                        {{ showRemovedPhoneNumbers ? 'Hide removed numbers' : `Show removed numbers (${removedPhoneNumbers.length})` }}
                    </button>
                </div>
                <div v-if="activePhoneNumbers.length" class="mt-4 divide-y divide-slate-100 rounded-xl border border-slate-200">
                    <div v-for="phone in activePhoneNumbers" :key="phone.id" class="flex flex-wrap items-center justify-between gap-3 p-4">
                        <div class="min-w-0">
                            <p class="font-semibold text-slate-900">{{ phone.displayPhoneNumber || 'WhatsApp number' }} <span v-if="phone.verifiedName" class="font-normal text-slate-500">· {{ phone.verifiedName }}</span></p>
                            <p class="mt-1 text-xs text-slate-500">Phone number ID {{ phone.id }}<span v-if="phone.qualityRating"> · Quality {{ phone.qualityRating }}</span><span v-if="phone.status"> · Connection {{ phone.status.replaceAll('_', ' ').toLowerCase() }}</span><span v-if="phone.codeVerificationStatus && phone.status.toUpperCase() !== 'CONNECTED'"> · Phone-code verification {{ phone.codeVerificationStatus.replaceAll('_', ' ').toLowerCase() }}</span></p>
                        </div>
                        <button v-if="!phone.isAdded" type="button" :disabled="lineForm.processing" class="rounded-lg border border-atlas-200 px-3 py-2 text-sm font-semibold text-atlas-700 hover:bg-atlas-50 disabled:opacity-50" @click="addSenderLine(phone)">Add to MyAtlas</button>
                        <div v-else class="flex items-center gap-3"><span class="rounded-full bg-emerald-50 px-3 py-1 text-xs font-medium text-emerald-800">Added to MyAtlas</span><button type="button" class="rounded-lg border border-rose-200 px-3 py-2 text-sm font-semibold text-rose-700 hover:bg-rose-50" @click="removeSenderLine(phone)">Remove</button></div>
                    </div>
                </div>
                <p v-else-if="integration.phoneNumbers.length" class="mt-4 rounded-xl bg-slate-50 p-4 text-sm text-slate-600">All phone numbers returned by Meta have been removed from MyAtlas. Use “Show removed numbers” if you want to restore one.</p>
                <p v-else class="mt-4 rounded-xl bg-amber-50 p-4 text-sm text-amber-900">Meta verified this business account but did not return any phone numbers. Check that a WhatsApp phone number is registered to the account.</p>
                <div v-if="showRemovedPhoneNumbers && removedPhoneNumbers.length" class="mt-3 divide-y divide-slate-100 rounded-xl border border-slate-200 bg-slate-50">
                    <div v-for="phone in removedPhoneNumbers" :key="phone.id" class="flex flex-wrap items-center justify-between gap-3 p-4">
                        <div class="min-w-0">
                            <p class="font-semibold text-slate-700">{{ phone.displayPhoneNumber || 'WhatsApp number' }} <span v-if="phone.verifiedName" class="font-normal text-slate-500">· {{ phone.verifiedName }}</span></p>
                            <p class="mt-1 text-xs text-slate-500">Removed from MyAtlas routing · Phone number ID {{ phone.id }}</p>
                        </div>
                        <button type="button" :disabled="lineForm.processing" class="rounded-lg border border-atlas-200 px-3 py-2 text-sm font-semibold text-atlas-700 hover:bg-white disabled:opacity-50" @click="addSenderLine(phone)">Restore to MyAtlas</button>
                    </div>
                </div>
                <p v-if="lineForm.errors.phoneNumberId || lineForm.errors.assignedStaffId" role="alert" class="mt-3 rounded-xl bg-rose-50 p-3 text-sm text-rose-800">{{ lineForm.errors.phoneNumberId || lineForm.errors.assignedStaffId }}</p>
                <Link href="/modules/settings/whatsapp" class="mt-4 inline-flex text-sm font-semibold text-atlas-700 hover:underline">Manage sender line assignments</Link>
            </section>

            <section v-if="integration?.connected && integration.phoneNumbers.length" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
                <h2 class="text-lg font-semibold">Send a test message</h2>
                <p class="mt-1 max-w-3xl text-sm leading-6 text-slate-600">This sends a real WhatsApp message to the number you enter. For a business sender, enter a template approved for this WhatsApp Business Account and its exact language code. Meta’s <code class="rounded bg-slate-100 px-1">hello_world</code> sample works only with Meta public test numbers.</p>
                <form class="mt-5 grid gap-4 sm:grid-cols-2" @submit.prevent="sendTestMessage">
                    <div class="sm:col-span-2">
                        <button type="button" :disabled="templatesLoading" class="rounded-lg border border-atlas-200 px-3 py-2 text-sm font-semibold text-atlas-700 hover:bg-atlas-50 disabled:opacity-50" @click="loadApprovedTemplates">
                            {{ templatesLoading ? 'Loading templates…' : 'Load approved templates from Meta' }}
                        </button>
                        <p v-if="approvedTemplates.length" class="mt-2 text-xs text-slate-500">Choose a template to fill its exact Meta language code.</p>
                        <p v-if="templatesError" role="alert" class="mt-2 rounded-xl bg-amber-50 p-3 text-sm text-amber-900">{{ templatesError }}</p>
                        <label v-if="approvedTemplates.length" class="mt-3 block text-sm font-medium text-slate-700">Available approved template
                            <select v-model="selectedTemplateKey" class="mt-1 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5" @change="applySelectedTemplate">
                                <option value="">Select a template and language</option>
                                <option v-for="template in approvedTemplates" :key="`${template.name}::${template.language}`" :value="`${template.name}::${template.language}`">{{ template.name }} · {{ template.language }}{{ template.category ? ` · ${template.category}` : '' }}</option>
                            </select>
                        </label>
                    </div>
                    <label class="text-sm font-medium text-slate-700">Send from *
                        <select v-model="testForm.phoneNumberId" required class="mt-1 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5">
                            <option v-for="phone in integration.phoneNumbers" :key="phone.id" :value="phone.id">{{ phone.displayPhoneNumber }} · {{ phone.id }}</option>
                        </select>
                    </label>
                    <label class="text-sm font-medium text-slate-700">Recipient number *
                        <input v-model="testForm.recipientPhone" required inputmode="tel" pattern="\+?[1-9][0-9]{7,14}" placeholder="+60123456789" class="mt-1 block w-full rounded-xl border border-slate-300 px-3 py-2.5">
                    </label>
                    <label class="text-sm font-medium text-slate-700">Approved template name *
                        <input v-model="testForm.templateName" required pattern="[a-z0-9_]{2,512}" placeholder="e.g. booking_confirmation" class="mt-1 block w-full rounded-xl border border-slate-300 px-3 py-2.5">
                        <span class="mt-1 block text-xs font-normal text-slate-500">You can enter these manually, or load the approved template above to use Meta’s exact language code.</span>
                    </label>
                    <label class="text-sm font-medium text-slate-700">Template language code *
                        <input v-model="testForm.templateLanguage" required pattern="[a-z]{2,3}(_[A-Z]{2,4})?" placeholder="en or en_US" class="mt-1 block w-full rounded-xl border border-slate-300 px-3 py-2.5">
                    </label>
                    <div class="sm:col-span-2">
                        <p v-if="testForm.errors.testMessage || testForm.errors.connection || testForm.errors.phoneNumberId || testForm.errors.recipientPhone || testForm.errors.templateName || testForm.errors.templateLanguage" role="alert" class="mb-3 rounded-xl bg-rose-50 p-3 text-sm text-rose-800">
                            {{ testForm.errors.testMessage || testForm.errors.connection || testForm.errors.phoneNumberId || testForm.errors.recipientPhone || testForm.errors.templateName || testForm.errors.templateLanguage }}
                        </p>
                        <button type="submit" :disabled="testForm.processing" class="rounded-xl bg-atlas-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-atlas-700 disabled:opacity-50">
                            {{ testForm.processing ? 'Sending test…' : 'Send test message' }}
                        </button>
                    </div>
                </form>
                <div v-if="testMessages.length" class="mt-6 border-t border-slate-200 pt-5">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h3 class="font-semibold text-slate-900">Recent test message status</h3>
                            <p class="mt-1 text-xs text-slate-500">Delivery updates arrive through Meta’s configured WhatsApp webhook.</p>
                        </div>
                        <button type="button" class="rounded-lg border border-slate-200 px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50" @click="refreshTestStatuses">Refresh status</button>
                    </div>
                    <p v-if="!webhookCanTrackDelivery" role="status" class="mt-3 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                        MyAtlas cannot receive delivery updates yet. The callback needs a public HTTPS address, a Meta app secret and a webhook verification token. Subscribe the Meta app to the <code>messages</code> field for this WhatsApp Business Account. Meta accepting a test message does not confirm delivery.
                    </p>
                    <div class="mt-3 divide-y divide-slate-100 rounded-xl border border-slate-200">
                        <div v-for="attempt in testMessages" :key="attempt.id" class="flex flex-wrap items-start justify-between gap-3 p-3 text-sm">
                            <div class="min-w-0">
                                <p class="font-medium text-slate-900">{{ attempt.templateName }} · {{ attempt.templateLanguage }} → +{{ attempt.recipientPhone }}</p>
                                <p class="mt-1 break-all text-xs text-slate-500">{{ attempt.providerMessageId || 'No Meta message ID' }} · {{ new Date(attempt.createdAt).toLocaleString() }}</p>
                                <p v-if="attempt.providerError" class="mt-2 text-xs text-rose-700">{{ attempt.providerErrorCode ? `Meta ${attempt.providerErrorCode}: ` : '' }}{{ attempt.providerError }}</p>
                            </div>
                            <span class="rounded-full px-3 py-1 text-xs font-semibold" :class="attempt.status === 'DELIVERED' || attempt.status === 'READ' ? 'bg-emerald-50 text-emerald-800' : attempt.status === 'FAILED' ? 'bg-rose-50 text-rose-800' : 'bg-amber-50 text-amber-900'">{{ testStatusLabel(attempt.status) }}</span>
                        </div>
                    </div>
                </div>
            </section>

            <section class="rounded-2xl border border-slate-200 bg-slate-50 p-5 sm:p-6">
                <h2 class="font-semibold text-slate-900">Meta webhook setup</h2>
                <p class="mt-1 text-sm text-slate-600">Use this callback URL in your Meta app’s WhatsApp webhook configuration. The app secret and verify token are managed by the MyAtlas administrator because Meta webhooks are configured at the app level.</p>
                <div class="mt-3 flex flex-wrap items-center gap-3">
                    <code class="break-all rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm">{{ webhook.callbackUrl }}</code>
                    <span class="rounded-full px-3 py-1 text-xs font-semibold" :class="webhook.configured ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-900'">
                        {{ webhook.configured ? 'Platform webhook configured' : 'Platform webhook setup required' }}
                    </span>
                </div>
                <p class="mt-2 text-xs text-slate-500">Subscribe to the <code>messages</code> webhook field and ensure your Meta app is subscribed to this WhatsApp Business Account.</p>
            </section>
        </main>
    </AtlasLayout>
</template>
