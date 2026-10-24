<script setup lang="ts">
import FormPopup from '../../Components/FormPopup.vue';
import { useForm } from '@inertiajs/vue3';
import AtlasLayout from '../../Layouts/AtlasLayout.vue';

const props = defineProps<{ configs: Array<{ environment: 'SANDBOX' | 'PRODUCTION'; clientId: string; taxpayerTin: string; taxpayerBrn: string | null; taxpayerName: string; active: boolean; updatedAt: string }> }>();
const envs = ['SANDBOX', 'PRODUCTION'] as const;
const forms = Object.fromEntries(envs.map((environment) => {
    const current = props.configs.find((config) => config.environment === environment);
    return [environment, useForm({ environment, clientId: current?.clientId ?? '', clientSecret: '', taxpayerTin: current?.taxpayerTin ?? '', taxpayerBrn: current?.taxpayerBrn ?? '', taxpayerName: current?.taxpayerName ?? '', active: current?.active ?? true })];
})) as Record<(typeof envs)[number], ReturnType<typeof useForm>>;
</script>

<template>
    <AtlasLayout>
        <div class="mx-auto max-w-5xl">
            <p class="text-sm font-medium text-atlas-600">Finance · Compliance</p>
            <h1 class="mt-1 text-3xl font-semibold text-slate-950">MyInvois setup</h1>
            <p class="mt-2 max-w-3xl text-sm text-slate-600">Configure separate HASiL credentials for Sandbox and Production. Client secrets are encrypted when saved and never sent back to this page.</p>
            <div class="mt-5 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">Atlas submits UBL 2.1 JSON using document version 1.0, which HASiL currently permits without signature validation. Version 1.1 requires an approved Malaysian digital certificate and XAdES signing; Atlas will not send unsigned v1.1 documents.</div>
            <div class="mt-6 grid gap-5 lg:grid-cols-2">
                <section v-for="environment in envs" :key="environment" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                    <h2 class="text-lg font-semibold">{{ environment === 'SANDBOX' ? 'Sandbox' : 'Production' }}</h2>
                    <p class="mt-1 text-sm text-slate-500">{{ configs.find((item) => item.environment === environment)?.active ? 'Configured and active' : 'Not configured' }}</p>
                    <FormPopup title="Edit MyInvois credentials" :busy="forms[environment].processing"><form class="mt-4 space-y-3" @submit.prevent="forms[environment].post('/finance/myinvois/settings')">
                        <input v-model="forms[environment].environment" type="hidden">
                        <label class="block text-sm font-medium">Client ID<input v-model="forms[environment].clientId" required maxlength="255" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                        <label class="block text-sm font-medium">Client secret<input v-model="forms[environment].clientSecret" type="password" autocomplete="new-password" :required="!configs.some((item) => item.environment === environment)" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2" :placeholder="configs.some((item) => item.environment === environment) ? 'Leave blank to retain saved secret' : 'Enter environment client secret'"></label>
                        <label class="block text-sm font-medium">Taxpayer TIN<input v-model="forms[environment].taxpayerTin" required maxlength="30" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                        <label class="block text-sm font-medium">Business registration number<input v-model="forms[environment].taxpayerBrn" maxlength="30" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                        <label class="block text-sm font-medium">Registered taxpayer name<input v-model="forms[environment].taxpayerName" required maxlength="300" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2"></label>
                        <label class="flex items-center gap-2 text-sm"><input v-model="forms[environment].active" type="checkbox" class="rounded border-slate-300 text-atlas-600 focus:ring-atlas-500">Active for submissions</label>
                        <p v-for="(error, key) in forms[environment].errors" :key="key" class="text-sm text-rose-700">{{ error }}</p>
                        <button :disabled="forms[environment].processing" class="rounded-lg bg-atlas-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-700">Save {{ environment.toLowerCase() }} setup</button>
                    </form></FormPopup>
                </section>
            </div>
            <p class="mt-5 text-sm text-slate-500">Production submissions require your own registered ERP client credentials and correct taxpayer authorization. The API response and later status are stored against the invoice.</p>
        </div>
    </AtlasLayout>
</template>
