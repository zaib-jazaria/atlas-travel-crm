import { defineComponent, h, provide, type VNode } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import AtlasLayout from './AtlasLayout.vue';
import { formPageFor } from '../formPages';

export default defineComponent({
    setup(_, { slots }) {
        const page = usePage();
        let background: VNode | null = null;
        let backgroundUrl = '';

        provide('closeTravelForm', () => {
            router.get(backgroundUrl || formPageFor(page.component, page.props, page.url)?.returnHref || '/dashboard', {}, { preserveScroll: true });
        });

        return () => {
            const child = slots.default?.()[0];
            if (!formPageFor(page.component, page.props, page.url)) {
                background = child ?? null;
                backgroundUrl = page.url;
                return h('div', [h('div', [child])]);
            }

            return h('div', [
                h('div', { inert: true, 'aria-hidden': 'true' }, [background ?? h(AtlasLayout)]),
                child,
            ]);
        };
    },
});
