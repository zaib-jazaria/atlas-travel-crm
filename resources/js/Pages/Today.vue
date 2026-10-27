<script setup lang="ts">
import { computed } from 'vue';
import { Head, usePage } from '@inertiajs/vue3';
import AssistantDrawer from '../Components/Assistant/AssistantDrawer.vue';
import AtlasLayout from '../Layouts/AtlasLayout.vue';
import type { SharedPageProps } from '../types';

const props = defineProps<{ today: { assistantEnabled: boolean } }>();
const page = usePage<SharedPageProps>();
const firstName = computed(() => page.props.auth.user?.name?.trim().split(/\s+/)[0] || 'there');
const timeOfDay = computed(() => {
    const hour = new Date().getHours();
    if (hour >= 5 && hour < 12) return 'morning';
    if (hour >= 12 && hour < 17) return 'afternoon';
    return 'evening';
});
</script>

<template>
    <Head title="Today" />
    <AtlasLayout :full-screen="true">
        <div class="flex min-h-0 w-full flex-1 flex-col" aria-label="MyAtlas Today assistant">
            <AssistantDrawer
                :enabled="props.today.assistantEnabled"
                :workspace-mode="true"
                :workspace-title="`Hi ${firstName}, Good ${timeOfDay}.`"
                workspace-subtitle="How can I help you today?"
            />
        </div>
    </AtlasLayout>
</template>
