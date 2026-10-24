<script setup lang="ts">
import { onBeforeUnmount, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import TravelFormDialog from './Travel/TravelFormDialog.vue';

const props = withDefaults(defineProps<{ title: string; busy?: boolean; initiallyOpen?: boolean }>(), { busy: false, initiallyOpen: false });
const emit = defineEmits<{ close: [] }>();
const open = ref(props.initiallyOpen);
let submitting = false;

function close(): void {
    open.value = false;
    emit('close');
}

const removeStartListener = router.on('start', (event) => {
    submitting = open.value && event.detail.visit.method !== 'get';
});
const removeSuccessListener = router.on('success', (event) => {
    if (submitting && !Object.keys(event.detail.page.props.errors ?? {}).length) {
        submitting = false;
        close();
    }
});
onBeforeUnmount(() => {
    removeStartListener();
    removeSuccessListener();
});
</script>

<template>
    <button v-if="!initiallyOpen" type="button" class="my-3 cursor-pointer rounded-xl bg-atlas-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-atlas-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 focus-visible:ring-offset-2" @click="open = true">{{ title }}</button>
    <TravelFormDialog v-if="open" :title="title" :busy="busy" @close="close"><slot /></TravelFormDialog>
</template>
