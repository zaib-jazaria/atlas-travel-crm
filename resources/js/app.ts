import { createApp, h, type DefineComponent } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import '../css/app.css';
import TravelModalLayout from './Layouts/TravelModalLayout';

const pages = import.meta.glob<{ default: DefineComponent }>('./Pages/**/*.vue');

createInertiaApp({
    resolve: async (name) => {
        const loadPage = pages[`./Pages/${name}.vue`];

        if (!loadPage) {
            throw new Error(`Inertia page "${name}" was not found.`);
        }

        const component = (await loadPage()).default;
        component.layout = TravelModalLayout;

        return component;
    },
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) })
            .use(plugin)
            .mount(el);
    },
    progress: { color: '#1769ff' },
});
