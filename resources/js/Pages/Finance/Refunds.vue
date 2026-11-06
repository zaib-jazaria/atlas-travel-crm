<script setup lang="ts">
import { usePermissionCheck } from '../../permissionCheck';

const hasPermission = usePermissionCheck();
import { ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import ActionIcon from '../../Components/ActionIcon.vue';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';
import { displayDayMonthYear } from '../../dateFormat';

type Refund = {
    id: string; amount: string; currency: string; status: string; reason: string | null;
    rejectionReason: string | null; createdAt: string; decidedAt: string | null;
    bookingReference: string; invoiceId: string; invoiceNumber: string;
    customerName: string; creditNoteNumber: string | null;
};
defineProps<{ refunds: { data: Refund[]; total: number; prev_page_url: string | null; next_page_url: string | null } }>();
const selected = ref<Refund | null>(null);
const action = ref<'approve' | 'reject'>('approve');
const rejectionReason = ref('');
const busy = ref(false);
const error = ref('');
const money = (amount: string, currency: string): string => `${currency} ${Number(amount).toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

function openAction(refund: Refund, nextAction: 'approve' | 'reject'): void {
    selected.value = refund;
    action.value = nextAction;
    rejectionReason.value = '';
    error.value = '';
}

function submitAction(): void {
    if (!selected.value || busy.value) return;
    busy.value = true;
    router.post(`/finance/refunds/${selected.value.id}/${action.value}`, action.value === 'reject' ? { rejectionReason: rejectionReason.value } : {}, {
        preserveScroll: true,
        onSuccess: () => { selected.value = null; },
        onError: (errors) => { error.value = errors.refund || errors.rejectionReason || 'Unable to process this refund.'; },
        onFinish: () => { busy.value = false; },
    });
}
</script>

<template>
    <Head title="Refunds" />
    <AtlasLayout>
        <main class="w-full space-y-5">
            <header>
                <h1 class="text-3xl font-semibold text-slate-950">Refunds</h1>
                <p class="mt-1 text-sm text-slate-600">Review booking refund requests. Approval issues a linked customer credit note; cash refunds are processed separately.</p>
            </header>
            <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <div class="overflow-x-auto">
                    <table class="min-w-full text-left text-sm">
                        <thead class="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-600">
                            <tr><th class="px-5 py-3">Requested</th><th class="px-5 py-3">Customer</th><th class="px-5 py-3">Booking</th><th class="px-5 py-3">Invoice</th><th class="px-5 py-3">Amount</th><th class="px-5 py-3">Reason</th><th class="px-5 py-3">Status</th><th class="px-5 py-3">Credit note</th><th class="px-5 py-3">Action</th></tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <tr v-for="refund in refunds.data" :key="refund.id" class="hover:bg-slate-50">
                                <td class="whitespace-nowrap px-5 py-4">{{ displayDayMonthYear(refund.createdAt) }}</td>
                                <td class="px-5 py-4">{{ refund.customerName }}</td>
                                <td class="px-5 py-4 font-medium">{{ refund.bookingReference }}</td>
                                <td class="px-5 py-4"><Link :href="`/finance/invoices/${refund.invoiceId}`" class="font-medium text-atlas-700 hover:underline">{{ refund.invoiceNumber }}</Link></td>
                                <td class="whitespace-nowrap px-5 py-4 font-semibold">{{ money(refund.amount, refund.currency) }}</td>
                                <td class="max-w-xs px-5 py-4" :title="refund.reason || ''">{{ refund.reason || '—' }}</td>
                                <td class="px-5 py-4"><span :class="refund.status === 'PENDING' ? 'bg-amber-50 text-amber-800' : refund.status === 'APPROVED' ? 'bg-emerald-50 text-emerald-800' : 'bg-rose-50 text-rose-800'" class="rounded-full px-2.5 py-1 text-xs font-semibold">{{ refund.status }}</span><div v-if="refund.rejectionReason" class="mt-1 text-xs text-slate-500">{{ refund.rejectionReason }}</div></td>
                                <td class="px-5 py-4"><Link v-if="refund.creditNoteNumber" href="/finance/adjustments?type=credit" class="font-medium text-atlas-700 hover:underline">{{ refund.creditNoteNumber }}</Link><span v-else>—</span></td>
                                <td class="whitespace-nowrap px-5 py-4"><div v-if="refund.status === 'PENDING'" class="flex gap-1"><button v-if="hasPermission('finance.refunds.approve')" type="button" class="inline-flex size-8 cursor-pointer items-center justify-center rounded-lg text-emerald-700 transition hover:bg-emerald-50 hover:text-emerald-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500 focus-visible:ring-offset-2" aria-label="Approve refund" title="Approve refund" @click="openAction(refund, 'approve')"><ActionIcon name="approve" /></button><button v-if="hasPermission('finance.refunds.reject')" type="button" class="inline-flex size-8 cursor-pointer items-center justify-center rounded-lg text-rose-700 transition hover:bg-rose-50 hover:text-rose-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rose-500 focus-visible:ring-offset-2" aria-label="Reject refund" title="Reject refund" @click="openAction(refund, 'reject')"><ActionIcon name="reject" /></button></div><span v-else>—</span></td>
                            </tr>
                            <tr v-if="!refunds.data.length"><td colspan="9" class="px-5 py-12 text-center text-slate-500">No refund requests yet.</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="flex justify-between border-t border-slate-200 px-5 py-4 text-sm"><Link v-if="refunds.prev_page_url" :href="refunds.prev_page_url" class="font-medium text-atlas-600">← Previous</Link><span v-else /><Link v-if="refunds.next_page_url" :href="refunds.next_page_url" class="font-medium text-atlas-600">Next →</Link></div>
            </section>
            <div v-if="selected" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4" @click.self="selected = null">
                <section role="dialog" aria-modal="true" :aria-label="`${action} refund`" class="w-full max-w-md rounded-2xl bg-white p-6 shadow-xl">
                    <h2 class="text-xl font-semibold text-slate-950">{{ action === 'approve' ? 'Approve refund' : 'Reject refund' }}</h2>
                    <p class="mt-3 text-sm text-slate-600">{{ money(selected.amount, selected.currency) }} for {{ selected.customerName }} · {{ selected.bookingReference }}</p>
                    <p v-if="action === 'approve'" class="mt-2 text-sm text-slate-600">Approval issues a customer credit note. It does not send cash to the customer.</p>
                    <label v-if="action === 'reject'" class="mt-5 block text-sm font-medium text-slate-700">Reason (optional)<textarea v-model="rejectionReason" rows="3" maxlength="2000" class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2" /></label>
                    <p v-if="error" class="mt-3 text-sm text-rose-700">{{ error }}</p>
                    <div class="mt-6 flex justify-end gap-3"><button type="button" :disabled="busy" class="cursor-pointer rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold" @click="selected = null">Cancel</button><button type="button" :disabled="busy" :class="action === 'approve' ? 'bg-emerald-600 hover:bg-emerald-700' : 'bg-rose-600 hover:bg-rose-700'" class="cursor-pointer rounded-lg px-4 py-2 text-sm font-semibold text-white disabled:opacity-50" @click="submitAction">{{ busy ? 'Saving…' : action === 'approve' ? 'Approve' : 'Reject' }}</button></div>
                </section>
            </div>
        </main>
    </AtlasLayout>
</template>
