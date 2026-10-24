<script setup lang="ts">
defineProps<{ name: string }>();

const paths: Record<string, string> = {
    view: 'M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Zm10-3a3 3 0 1 0 0 6 3 3 0 0 0 0-6Z',
    edit: 'm15 5 4 4M4 20l4-1L21 6a2.12 2.12 0 0 0-3-3L5 16l-1 4Z',
    open: 'M14 3h7v7m0-7L10 14M10 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-5',
    approve: 'm5 12 4 4L19 6',
    reject: 'm6 6 12 12M18 6 6 18',
    delete: 'M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7m4-7v7',
    download: 'M12 3v12m-5-5 5 5 5-5M4 16v5h16v-5',
    document: 'M14 2H5v20h14V7l-5-5Zm0 0v5h5M8 12h8m-8 4h8',
    people: 'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2m8-10a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm12 10v-2a4 4 0 0 0-3-3.87M16 3a4 4 0 0 1 0 8',
    payment: 'M2 5h20v14H2V5Zm0 5h20M6 15h3',
    archive: 'M3 3h18v5H3V3Zm2 5v13h14V8m-10 4h6',
    save: 'M19 21H5a2 2 0 0 1-2-2V3h15l3 3v13a2 2 0 0 1-2 2ZM7 3v6h10V3M7 21v-8h10v8',
    activity: 'M3 12h4l3-8 4 16 3-8h4',
    pause: 'M7 4h3v16H7V4Zm7 0h3v16h-3V4Z',
    resume: 'm7 4 14 8-14 8V4Z',
    refresh: 'M20 7V3l-4 4h4ZM4 17v4l4-4H4Zm0-7a8 8 0 0 1 14-5m2 9a8 8 0 0 1-14 5',
    return: 'm8 4-5 5 5 5M3 9h11a6 6 0 0 1 0 12h-3',
    rooms: 'M3 18V6m0 8h18v7M3 18h18M7 10h3v4H7v-4Zm6 4V8h5a3 3 0 0 1 3 3v3',
    send: 'm22 2-7 20-4-9-9-4L22 2ZM11 13 22 2',
    stock: 'm12 3 9 5v10l-9 5-9-5V8l9-5Zm-9 5 9 5 9-5M12 13v10M7 5l9 5',
};
</script>

<template>
    <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" class="size-4 shrink-0">
        <path :d="paths[name] ?? paths.document" />
    </svg>
</template>
