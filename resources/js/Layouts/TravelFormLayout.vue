<script setup lang="ts">
import { computed, inject, onBeforeUnmount } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import TravelFormDialog from '../Components/Travel/TravelFormDialog.vue';
import { formPageFor } from '../formPages';

withDefaults(defineProps<{ busy?: boolean }>(), { busy: false });

const page = usePage();
const close = inject<() => void>('closeTravelForm', () => router.get('/modules/travel'));
const title = computed(() => formPageFor(page.component, page.props, page.url)?.title ?? 'Edit details');
let submitting = false;
const removeStartListener = router.on('start', (event) => {
    submitting = event.detail.visit.method !== 'get';
});
const removeSuccessListener = router.on('success', (event) => {
    if (submitting && formPageFor(event.detail.page.component, event.detail.page.props, event.detail.page.url) && !Object.keys(event.detail.page.props.errors ?? {}).length) {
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
    <slot v-if="page.component === 'Travel/BookingForm'" />
    <TravelFormDialog v-else :title="title" :busy="busy" @close="close"><slot /></TravelFormDialog>
</template>
