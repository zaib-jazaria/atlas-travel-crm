<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue';

const props = withDefaults(defineProps<{ title: string; busy?: boolean; compact?: boolean }>(), { busy: false, compact: false });
const emit = defineEmits<{ close: [] }>();
const dialog = ref<HTMLDialogElement | null>(null);
let previousOverflow = '';

function close(): void {
    if (!props.busy) {
        emit('close');
    }
}

onMounted(() => {
    previousOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    dialog.value?.showModal();
});

onBeforeUnmount(() => {
    dialog.value?.close();
    document.body.style.overflow = previousOverflow;
});
</script>

<template>
    <Teleport to="body">
        <dialog ref="dialog" :aria-label="title" class="m-auto max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] overflow-hidden rounded-2xl border-0 bg-white p-0 text-slate-900 shadow-2xl backdrop:bg-slate-950/50 backdrop:backdrop-blur-sm" :class="compact ? 'max-w-md' : 'max-w-5xl'" @cancel.prevent="close">
            <div class="flex max-h-[calc(100dvh-2rem)] flex-col">
                <header class="flex shrink-0 items-center justify-between gap-4 border-b border-slate-200 px-5 py-4">
                    <h2 class="text-lg font-semibold">{{ title }}</h2>
                    <button type="button" :disabled="busy" aria-label="Close form" title="Close form" class="grid size-11 shrink-0 cursor-pointer place-items-center rounded-xl bg-slate-100 text-slate-700 transition hover:bg-slate-200 hover:text-slate-950 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-atlas-500 disabled:cursor-default disabled:opacity-40" @click="close"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" class="size-6"><path d="m6 6 12 12M18 6 6 18" /></svg></button>
                </header>
                <div class="min-h-0 overflow-y-auto overscroll-contain p-5 sm:p-6"><slot /></div>
            </div>
        </dialog>
    </Teleport>
</template>
