<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import AssistantDrawer from '../Components/Assistant/AssistantDrawer.vue';
import BrandLogo from '../Components/BrandLogo.vue';
import CustomerFeatureTabs from '../Components/Finance/CustomerFeatureTabs.vue';
import SupplierFeatureTabs from '../Components/Finance/SupplierFeatureTabs.vue';
import type { SharedPageProps } from '../types';

const props = defineProps<{ fullScreen?: boolean }>();
const page = usePage<SharedPageProps>();
const company = computed(() => page.props.atlas.company);
const companyLogoFailed = ref(false);
const profilePhotoFailed = ref(false);
watch(() => page.props.atlas.branding?.logoUrl, () => { companyLogoFailed.value = false; });
watch(() => page.props.auth.user?.photoUrl, () => { profilePhotoFailed.value = false; });
const attendanceClock = computed(() => page.props.attendanceWidget);
const attendanceClockForm = useForm({ mode: 'WORK' });
const attendanceClockError = ref('');
const attendanceClockPanelOpen = ref(false);
const clockNow = ref(Date.now());
let attendanceClockTimer: number | null = null;
const attendanceElapsed = computed(() => {
    const startedAt = attendanceClock.value?.clockIn ? Date.parse(attendanceClock.value.clockIn) : NaN;
    if (!Number.isFinite(startedAt)) return '00:00:00';
    const totalSeconds = Math.max(0, Math.floor((clockNow.value - startedAt) / 1000));
    const hours = Math.floor(totalSeconds / 3600).toString().padStart(2, '0');
    const minutes = Math.floor((totalSeconds % 3600) / 60).toString().padStart(2, '0');
    const seconds = (totalSeconds % 60).toString().padStart(2, '0');
    return `${hours}:${minutes}:${seconds}`;
});
function toggleAttendanceClock() {
    attendanceClockError.value = '';
    attendanceClockForm.clearErrors();
    attendanceClockPanelOpen.value = !attendanceClockPanelOpen.value;
}
function submitAttendanceClock() {
    attendanceClockError.value = '';
    const clockingOut = Boolean(attendanceClock.value?.clockIn);
    attendanceClockForm.transform((data) => ({
        ...data,
        breakMinutes: 0,
    })).post(clockingOut ? '/hr/attendance/clock-out' : '/hr/attendance/clock-in', {
        preserveScroll: true,
        onSuccess: () => {
            attendanceClockError.value = '';
            attendanceClockPanelOpen.value = false;
        },
        onError: (errors) => {
            attendanceClockError.value = Object.values(errors).flat().join(' ');
        },
    });
}
const currentPath = computed(() => page.url.split('?')[0]);
const searchText = ref('');
const searchOpen = ref(false);
const searchInput = ref<HTMLInputElement | null>(null);
const mainNavigation = ref<HTMLElement | null>(null);
let navigationSaveFrame: number | null = null;
const inactivityTimeoutMs = Math.max(0, page.props.atlas.inactivityTimeoutMinutes ?? 10) * 60 * 1000;
const activityStorageKey = `atlas.last-activity.${page.props.auth.user?.id ?? 'guest'}`;
let inactivityTimer: number | null = null;
let lastActivityAt = Date.now();
let inactivityLogoutStarted = false;
const quickLinks = [
    { label: 'Enquiries', href: '/modules/travel/enquiries' }, { label: 'Packages', href: '/modules/travel/packages' },
    { label: 'Departures', href: '/modules/travel/departures' }, { label: 'Bookings', href: '/modules/travel/bookings' },
    { label: 'Passengers', href: '/travel/passengers' }, { label: 'Receipt', href: '/travel/payments' },
    { label: 'Supplier matching', href: '/modules/travel/departures' }, { label: 'Reminders', href: '/travel/reminders' },
    { label: 'Commissions', href: '/travel/commissions' }, { label: 'WhatsApp', href: '/travel/whatsapp' },
    { label: 'Employees', href: '/modules/hr/employees' }, { label: 'Leave', href: '/modules/hr/leave' },
    { label: 'Claims', href: '/modules/hr/claims' }, { label: 'Attendance', href: '/modules/hr/attendance' },
    { label: 'Payroll', href: '/hr/payroll' }, { label: 'Invoices', href: '/modules/finance/invoices' },
];
const matchingLinks = computed(() => searchText.value.trim() ? quickLinks.filter((link) => link.label.toLowerCase().includes(searchText.value.trim().toLowerCase())).slice(0, 6) : []);
function handleSearchShortcut(event: KeyboardEvent) {
    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
        event.preventDefault();
        searchOpen.value = true;
        nextTick(() => searchInput.value?.focus());
    }
}
function scheduleInactivityLogout(activityAt = lastActivityAt) {
    if (inactivityTimeoutMs === 0) return;
    if (inactivityTimer !== null) {
        window.clearTimeout(inactivityTimer);
    }

    lastActivityAt = activityAt;
    const remainingMs = Math.max(0, inactivityTimeoutMs - (Date.now() - activityAt));
    inactivityTimer = window.setTimeout(() => {
        if (!page.props.auth.user || inactivityLogoutStarted) {
            return;
        }

        try {
            const sharedActivityAt = Number(localStorage.getItem(activityStorageKey));
            if (Number.isFinite(sharedActivityAt) && sharedActivityAt > lastActivityAt) {
                scheduleInactivityLogout(sharedActivityAt);
                return;
            }
        } catch {
            // The server-side session timeout still applies if browser storage is unavailable.
        }

        if (Date.now() - lastActivityAt >= inactivityTimeoutMs) {
            inactivityLogoutStarted = true;
            router.post('/logout', {}, { replace: true });
            return;
        }

        scheduleInactivityLogout(lastActivityAt);
    }, remainingMs);
}
function recordUserActivity() {
    if (!page.props.auth.user) {
        return;
    }

    const activityAt = Date.now();
    lastActivityAt = activityAt;
    inactivityLogoutStarted = false;
    try {
        localStorage.setItem(activityStorageKey, String(activityAt));
    } catch {
        // Keep the current tab's inactivity timer working without cross-tab storage.
    }
    scheduleInactivityLogout(activityAt);
}
function handleCrossTabActivity(event: StorageEvent) {
    if (event.key !== activityStorageKey || !event.newValue) {
        return;
    }

    const activityAt = Number(event.newValue);
    if (Number.isFinite(activityAt)) {
        scheduleInactivityLogout(activityAt);
    }
}
function handlePointerActivity() {
    if (Date.now() - lastActivityAt >= 10_000) {
        recordUserActivity();
    }
}
function moduleForPath(path: string): string | null {
    if (path.startsWith('/users/')) return 'users';
    if (path.startsWith('/travel/') || path.startsWith('/quote/')) return 'travel';
    if (path.startsWith('/modules/')) return path.split('/')[2] ?? null;
    if (path.startsWith('/marketing/')) return 'marketing';
    if (path.startsWith('/finance/')) return 'finance';
    if (path.startsWith('/hr/')) return 'hr';
    if (path.startsWith('/settings/') || path.startsWith('/company/')) return 'settings';
    return null;
}
const openModule = ref<string | null>(moduleForPath(currentPath.value));
const navigationStorageKey = computed(() => `atlas.sidebar.${page.props.auth.user?.id ?? 'user'}.${company.value?.id ?? 'company'}`);

function saveNavigationState() {
    const navigation = mainNavigation.value;
    if (!navigation) return;

    try {
        sessionStorage.setItem(navigationStorageKey.value, JSON.stringify({
            scrollTop: navigation.scrollTop,
            scrollLeft: navigation.scrollLeft,
        }));
    } catch {
        // Keep navigation working when browser storage is unavailable.
    }
}

function scheduleNavigationStateSave() {
    if (navigationSaveFrame !== null) return;
    navigationSaveFrame = window.requestAnimationFrame(() => {
        navigationSaveFrame = null;
        saveNavigationState();
    });
}

function restoreNavigationState() {
    try {
        const saved = sessionStorage.getItem(navigationStorageKey.value);
        if (!saved) return;

        const state = JSON.parse(saved) as { scrollTop?: number; scrollLeft?: number };

        nextTick(() => {
            const navigation = mainNavigation.value;
            if (!navigation) return;
            if (typeof state.scrollTop === 'number') navigation.scrollTop = state.scrollTop;
            if (typeof state.scrollLeft === 'number') navigation.scrollLeft = state.scrollLeft;
        });
    } catch {
        // Ignore invalid or unavailable session data.
    }
}

onMounted(() => {
    window.addEventListener('keydown', handleSearchShortcut);
    attendanceClockTimer = window.setInterval(() => { clockNow.value = Date.now(); }, 1000);
    restoreNavigationState();
    if (page.props.auth.user && inactivityTimeoutMs > 0) {
        window.addEventListener('pointerdown', recordUserActivity, { passive: true });
        window.addEventListener('pointermove', handlePointerActivity, { passive: true });
        window.addEventListener('keydown', recordUserActivity, { passive: true });
        window.addEventListener('touchstart', recordUserActivity, { passive: true });
        window.addEventListener('click', recordUserActivity, { passive: true });
        window.addEventListener('scroll', recordUserActivity, { passive: true });
        window.addEventListener('input', recordUserActivity, { passive: true });
        window.addEventListener('storage', handleCrossTabActivity);
        recordUserActivity();
    }
});
onBeforeUnmount(() => {
    if (attendanceClockTimer !== null) window.clearInterval(attendanceClockTimer);
    if (navigationSaveFrame !== null) window.cancelAnimationFrame(navigationSaveFrame);
    if (inactivityTimer !== null) window.clearTimeout(inactivityTimer);
    saveNavigationState();
    window.removeEventListener('keydown', handleSearchShortcut);
    window.removeEventListener('pointerdown', recordUserActivity);
    window.removeEventListener('pointermove', handlePointerActivity);
    window.removeEventListener('keydown', recordUserActivity);
    window.removeEventListener('touchstart', recordUserActivity);
    window.removeEventListener('click', recordUserActivity);
    window.removeEventListener('scroll', recordUserActivity);
    window.removeEventListener('input', recordUserActivity);
    window.removeEventListener('storage', handleCrossTabActivity);
});
watch(currentPath, (path) => {
    openModule.value = moduleForPath(path);
});
const modules = [
    { key: 'travel', name: 'Travel', items: [['enquiries', 'Enquiries'], ['bookings', 'Bookings'], ['payments', 'Receipt'], ['passengers', 'Passengers'], ['tour-load', 'Tour Load'], ['commissions', 'Commissions'], ['reminders', 'Reminders'], ['packages', 'Packages'], ['departures', 'Departures'], ['whatsapp', 'WhatsApp']] },
    { key: 'marketing', name: 'Atlas Marketing', items: [] },
    { key: 'hr', name: 'HR', items: [['employees', 'Employees'], ['leave', 'Leave'], ['claims', 'Claims'], ['attendance', 'Attendance'], ['payroll', 'Payroll']] },
    { key: 'finance', name: 'Finance', items: [['customers', 'Customers'], ['suppliers', 'Suppliers'], ['refunds', 'Refunds'], ['debit-notes', 'Debit Notes'], ['banks', 'Bank'], ['myinvois', 'MyInvois'], ['journals', 'Journal'], ['finance-settings', 'Finance Settings'], ['reports', 'Financial reports'], ['inventory', 'Inventory']] },
    { key: 'users', name: 'Users', items: [['users', 'Users'], ['roles', 'Roles'], ['permissions', 'Permissions']] },
    { key: 'settings', name: 'Settings', items: [['company', 'Company profile'], ['whatsapp-business', 'WhatsApp Business API'], ['branches', 'Branches'] /* Account & users is managed under Users. */] },
];
const hrSettingsGroups = [
    { key: 'leave', label: 'Leave Settings', icon: 'calendar', tabs: [['general', 'General'], ['policies', 'Leave Policies'], ['approval', 'Leave Approval']] },
    { key: 'payroll', label: 'Payroll Settings', icon: 'payroll', tabs: [['general', 'General'], ['statutory', 'Statutory details'], ['epf', 'EPF Settings'], ['overtime', 'Overtime Settings'], ['payslip', 'Payslip Settings'], ['import', 'Batch Import']] },
    { key: 'claims', label: 'Claims Settings', icon: 'claims', tabs: [['general', 'General'], ['fields', 'Custom Fields'], ['approval', 'Approval Workflows']] },
    { key: 'attendance', label: 'Attendance Settings', icon: 'clock', tabs: [['general', 'General'], ['rules', 'Clock-in Rules']] },
    { key: 'forms', label: 'Forms', icon: 'document', tabs: [['forms', 'Forms']] },
];
const visibleModules = computed(() => modules.filter((item) => {
    const role = page.props.atlas.role;
    if (item.key === 'users') return !!page.props.atlas.canManageUsers;
    const permissions = page.props.atlas.permissions;
    if (permissions) return permissions.some(permission => permission.startsWith(`${item.key}.`));
    if (item.key === 'finance') return ['OWNER', 'ADMIN', 'ACCOUNTANT'].includes(role ?? '');
    if (item.key === 'settings') return ['OWNER', 'ADMIN', 'ACCOUNTANT'].includes(role ?? '');
    return true;
}));

function visibleItems(moduleKey: string, items: string[][]): string[][] {
    const role = page.props.atlas.role;
    const permissions = page.props.atlas.permissions;
    if (permissions) {
        if (moduleKey === 'settings') {
            return items.filter(([key]) => key === 'whatsapp-business'
                ? ['OWNER', 'ADMIN'].includes(role ?? '')
                : permissions.includes(`${moduleKey}.${key}.view`) || permissions.includes(`${moduleKey}.${key}.manage`));
        }
        if (moduleKey === 'finance') {
            const customerFinancePermissions = ['customers', 'invoices', 'receipts', 'adjustments', 'recurring', 'orders'];
            const hasCustomerFinanceAccess = customerFinancePermissions.some((resource) => permissions.includes(`finance.${resource}.view`) || permissions.includes(`finance.${resource}.manage`));
            const supplierFinancePermissions = ['suppliers', 'supplier-bills', 'supplier-payments', 'orders'];
            const hasSupplierFinanceAccess = supplierFinancePermissions.some((resource) => permissions.includes(`finance.${resource}.view`) || permissions.includes(`finance.${resource}.manage`));

            return items.filter(([key]) => {
                if (key === 'customers') return hasCustomerFinanceAccess;
                if (key === 'suppliers') return hasSupplierFinanceAccess;
                if (key === 'debit-notes' || key === 'refunds') return ['OWNER', 'ADMIN', 'ACCOUNTANT'].includes(role ?? '');
                return permissions.includes(`${moduleKey}.${key}.view`) || permissions.includes(`${moduleKey}.${key}.manage`);
            });
        }

        return items.filter(([key]) => permissions.includes(`${moduleKey}.${key}.view`) || permissions.includes(`${moduleKey}.${key}.manage`));
    }
    if (moduleKey === 'hr' && !['OWNER', 'ADMIN', 'ACCOUNTANT'].includes(role ?? '')) return items.filter(([key]) => ['leave', 'claims', 'attendance'].includes(key));
    if (moduleKey === 'travel' && role === 'VIEWER') return items.filter(([key]) => key !== 'passengers');
    if (moduleKey === 'settings' && role === 'ACCOUNTANT') return items.filter(([key]) => key === 'company');
    return items;
}

function moduleHref(moduleKey: string, key: string): string {
    if (moduleKey === 'users') return `/users/${key}`;
    if (moduleKey === 'finance' && key === 'customers') {
        const permissions = page.props.atlas.permissions;
        if (!permissions?.length || permissions.includes('finance.customers.view') || permissions.includes('finance.customers.manage')) return '/finance/parties/customers';
        if (permissions.includes('finance.invoices.view') || permissions.includes('finance.invoices.manage')) return '/modules/finance/invoices';
        if (permissions.includes('finance.receipts.view') || permissions.includes('finance.receipts.manage')) return '/modules/finance/receipts';
        if (permissions.includes('finance.adjustments.view') || permissions.includes('finance.adjustments.manage')) return '/finance/adjustments';
        if (permissions.includes('finance.orders.view') || permissions.includes('finance.orders.manage')) return '/finance/orders';
        return '/finance/recurring-invoices';
    }
    if (moduleKey === 'finance' && key === 'suppliers') {
        const permissions = page.props.atlas.permissions;
        if (!permissions?.length || permissions.includes('finance.suppliers.view') || permissions.includes('finance.suppliers.manage')) return '/finance/parties/suppliers';
        if (permissions.includes('finance.supplier-bills.view') || permissions.includes('finance.supplier-bills.manage')) return '/modules/finance/supplier-bills';
        if (permissions.includes('finance.supplier-payments.view') || permissions.includes('finance.supplier-payments.manage')) return '/modules/finance/supplier-payments';
        return '/finance/orders?kind=purchases';
    }
    if (moduleKey === 'hr' && key === 'payroll') return '/hr/payroll';
    if (moduleKey === 'settings' && key === 'company') return '/settings/company-profile';
    if (moduleKey === 'settings' && key === 'whatsapp-business') return '/settings/whatsapp-business';
    const travelPaths: Record<string, string> = {
        payments: '/travel/payments', passengers: '/travel/passengers', reminders: '/travel/reminders', commissions: '/travel/commissions', whatsapp: '/travel/whatsapp',
        'tour-load': '/travel/tour-load', itinerary: '/modules/travel/packages', trips: '/modules/travel/bookings',
        'supplier-matching': '/modules/travel/departures',
    };
    if (moduleKey === 'travel' && travelPaths[key]) return travelPaths[key];
    if (moduleKey === 'finance' && key === 'myinvois') return '/finance/myinvois';
    if (moduleKey === 'finance' && key === 'banks') return '/finance/banks';
    if (moduleKey === 'finance' && key === 'debit-notes') return '/finance/debit-notes';
    if (moduleKey === 'finance' && key === 'refunds') return '/finance/refunds';
    if (moduleKey === 'finance' && ['customers', 'suppliers'].includes(key)) return `/finance/parties/${key}`;
    const financePaths: Record<string, string> = { journals: '/finance/journals', 'finance-settings': '/finance/settings', reports: '/finance/reports', inventory: '/finance/inventory', orders: '/finance/orders', adjustments: '/finance/adjustments', recurring: '/finance/recurring-invoices' };
    if (moduleKey === 'finance' && financePaths[key]) return financePaths[key];
    return `/modules/${moduleKey}/${key}`;
}

function isModuleItemActive(moduleKey: string, key: string): boolean {
    const href = moduleHref(moduleKey, key);
    const adjustmentType = new URLSearchParams(page.url.split('?')[1] ?? '').get('type');
    if (moduleKey === 'finance' && key === 'banks') return isBankSectionActive();
    if (moduleKey === 'finance' && key === 'customers') {
        return [
            '/modules/finance/customers', '/modules/finance/invoices', '/modules/finance/receipts',
            '/finance/parties/customers', '/finance/invoices/', '/finance/receipts/',
            '/finance/payments/create/customer', '/finance/payments/customer/', '/finance/recurring-invoices', '/finance/orders', '/finance/delivery-orders',
        ].some((path) => currentPath.value === path || currentPath.value.startsWith(path.endsWith('/') ? path : `${path}/`))
            || (currentPath.value === '/finance/adjustments' && adjustmentType !== 'debit')
            || (currentPath.value === '/finance/reports' && new URLSearchParams(page.url.split('?')[1] ?? '').get('scope') === 'customers');
    }
    if (moduleKey === 'finance' && key === 'suppliers') {
        return [
            '/modules/finance/suppliers', '/modules/finance/supplier-bills', '/modules/finance/supplier-payments',
            '/finance/parties/suppliers', '/finance/supplier-bills/', '/finance/supplier-payments/',
            '/finance/payments/create/supplier', '/finance/payments/supplier/',
        ].some((path) => currentPath.value === path || currentPath.value.startsWith(path.endsWith('/') ? path : `${path}/`))
            || (currentPath.value === '/finance/adjustments' && adjustmentType === 'debit')
            || (currentPath.value === '/finance/orders' && new URLSearchParams(page.url.split('?')[1] ?? '').get('kind') === 'purchases')
            || (currentPath.value === '/finance/reports' && new URLSearchParams(page.url.split('?')[1] ?? '').get('scope') === 'suppliers');
    }

    if (moduleKey === 'users') return currentPath.value === href || currentPath.value.startsWith(`${href}/`);
    if (moduleKey === 'travel') {
        if (key === 'packages') {
            return currentPath.value === href || currentPath.value === '/travel/packages/create'
                || /^\/travel\/packages\/[^/]+\/edit$/.test(currentPath.value);
        }
        if (key === 'itinerary') return /^\/travel\/packages\/[^/]+\/details$/.test(currentPath.value);
        if (key === 'bookings') {
            return currentPath.value === href || currentPath.value === '/travel/bookings/create'
                || /^\/travel\/bookings\/[^/]+\/edit$/.test(currentPath.value);
        }
        if (key === 'trips') return currentPath.value.startsWith('/travel/trips');
        if (key === 'passengers') return currentPath.value === href || /^\/travel\/bookings\/[^/]+\/passengers(?:\/|$)/.test(currentPath.value);
    }
    if (currentPath.value === href) return true;
    if (moduleKey === 'finance' && key === 'finance-settings') return currentPath.value.startsWith('/finance/settings') || currentPath.value.startsWith('/finance/opening-balances');
    if (moduleKey === 'finance' && href.startsWith('/finance/')) return currentPath.value === href || currentPath.value.startsWith(`${href}/`);
    return (key === 'payroll' && currentPath.value.startsWith('/hr/payroll'))
        || (key === 'company' && currentPath.value.startsWith('/settings/company-profile'))
        || (key === 'whatsapp-business' && currentPath.value.startsWith('/settings/whatsapp-business'))
        || (key === 'myinvois' && currentPath.value.startsWith('/finance/myinvois'));
}

function openModuleOverview(key: string) {
    openModule.value = openModule.value === key ? null : key;
    nextTick(saveNavigationState);

    if (openModule.value === null) {
        return;
    }

    const permissions = page.props.atlas.permissions;
    if (key !== 'users' && permissions && !permissions.includes(`${key}.view`) && !permissions.includes(`${key}.manage`)) {
        return;
    }

    const href = key === 'users' ? '/users/users' : `/modules/${key}`;
    if (currentPath.value !== href) {
        router.get(href);
    }
}

function hrSettingsHref(section: string): string {
    if (section === 'forms') return '/hr/settings/forms/forms';
    return `/hr/settings/${section}/${hrSettingsGroups.find((group) => group.key === section)?.tabs[0]?.[0] ?? 'general'}`;
}

function isBankSectionActive(): boolean {
    return ['/finance/cash-payments', '/finance/cash-receipts', '/finance/transfers', '/finance/bank-reconciliation', '/finance/banks']
        .some((path) => currentPath.value === path || currentPath.value.startsWith(`${path}/`));
}

function switchCompany(event: Event) {
    const companyId = (event.target as HTMLSelectElement).value;
    router.post('/company/switch', { company_id: companyId });
}
</script>

<template>
    <div class="min-h-screen lg:flex">
        <aside class="flex w-full flex-col bg-white px-3 py-5 text-slate-900 lg:fixed lg:inset-y-0 lg:w-[230px]">
            <Link href="/today" class="mb-7 flex flex-col items-center gap-0 px-2" aria-label="MyAtlas home">
                <BrandLogo class="w-[172px]" />
                <span class="flex items-center gap-1 text-[11px] font-medium text-slate-600"><span class="text-[#008d96]" aria-hidden="true">///</span>Powered by Jazaria AI</span>
            </Link>

            <div class="mb-4 flex min-h-[108px] items-center gap-2.5 rounded-lg border border-slate-200 bg-slate-50 p-2">
                <img v-if="page.props.atlas.branding?.logoUrl && !companyLogoFailed" :src="page.props.atlas.branding.logoUrl" :alt="`${company?.name ?? 'Company'} logo`" class="size-20 shrink-0 rounded-lg bg-white object-contain" @error="companyLogoFailed = true">
                <span v-else class="grid size-20 shrink-0 place-items-center rounded-lg bg-atlas-600 text-lg font-bold text-slate-900">{{ company?.name?.slice(0, 1) }}</span>
                <span class="min-w-0"><span class="block text-[11px] font-semibold uppercase leading-tight text-slate-900">{{ company?.name }}</span></span>
            </div>

            <label v-if="page.props.atlas.companies.length > 1" class="mb-4 px-2 text-[10px] font-medium uppercase tracking-wider text-slate-500">
                Switch company
                <select class="mt-1.5 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs normal-case tracking-normal text-slate-900" :value="company?.id" @change="switchCompany">
                    <option v-for="item in page.props.atlas.companies" :key="item.id" :value="item.id">{{ item.name }}</option>
                </select>
            </label>

            <p class="mb-2 px-3 text-[11px] font-semibold uppercase tracking-[0.16em] text-slate-500">Workspaces</p>
            <Link v-if="!page.props.atlas.permissions || page.props.atlas.permissions.includes('use-assistant')" href="/today" prefetch="hover" cache-for="30s" class="mb-2 flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium transition" :class="currentPath === '/today' ? 'bg-atlas-500/15 text-atlas-700' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900'" aria-label="Open MyAtlas Today chat">
                <span class="grid size-6 place-items-center" aria-hidden="true">☀</span><span>MyAtlas Today</span>
            </Link>
            <nav ref="mainNavigation" class="flex gap-1 overflow-x-auto lg:max-h-[calc(100vh-13rem)] lg:flex-col lg:overflow-y-auto" aria-label="Main navigation" @scroll.passive="scheduleNavigationStateSave">
                <div v-for="item in visibleModules" :key="item.key" class="shrink-0">
                    <Link v-if="item.key === 'marketing'" href="/modules/marketing" prefetch="hover" cache-for="30s" class="flex w-full items-center gap-3 rounded-xl px-3 py-3 text-left text-sm font-medium transition" :class="currentPath.startsWith('/modules/marketing') ? 'bg-atlas-500/15 text-atlas-700' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900'">
                        <span class="grid size-6 place-items-center text-base" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" class="size-[18px]"><path d="m3 11 18-5v12L3 13v-2Z"/><path d="M11.6 15.4 13 21l-4-1-1.2-5.8M21 10a4 4 0 0 1 0 4"/></svg>
                        </span>
                        <span>Atlas Marketing</span>
                    </Link>
                    <button v-else type="button" :aria-expanded="openModule === item.key" :aria-controls="`atlas-nav-${item.key}`" class="flex w-full cursor-pointer items-center gap-3 rounded-xl px-3 py-3 text-left text-sm font-medium transition" :class="openModule === item.key ? 'bg-atlas-500/15 text-atlas-700' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900'" @click="openModuleOverview(item.key)">
                        <span class="grid size-6 place-items-center text-base" aria-hidden="true">
                            <svg v-if="item.key === 'travel'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" class="size-[18px]" aria-hidden="true"><path d="m17.8 19.2-1.8-8.2 3.5-3.5a2.12 2.12 0 0 0-3-3L13 8l-8.2-1.8a.5.5 0 0 0-.5.8l3.5 3.5-3.1 3.1-2.2-.4a.5.5 0 0 0-.5.8l2 2 2 2a.5.5 0 0 0 .8-.5l-.4-2.2 3.1-3.1 3.5 3.5a.5.5 0 0 0 .8-.5Z"/></svg>
                            <svg v-else-if="item.key === 'hr' || item.key === 'users'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" class="size-[18px]" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2m8-10a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm12 10v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                            <svg v-else-if="item.key === 'finance'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" class="size-[18px]" aria-hidden="true"><path d="M3 10h18M4 10V20M8 10V20M12 10V20M16 10V20M20 10V20M2 20h20M12 3 2 8h20L12 3Z"/></svg>
                            <svg v-else viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" class="size-[18px]" aria-hidden="true"><path d="M10 2h4l.5 2.3a8 8 0 0 1 1.8 1l2.1-.8 2 3.5-1.7 1.5a8 8 0 0 1 0 2l1.7 1.5-2 3.5-2.1-.8a8 8 0 0 1-1.8 1L14 22h-4l-.5-2.3a8 8 0 0 1-1.8-1l-2.1.8-2-3.5 1.7-1.5a8 8 0 0 1 0-2L3.6 9l2-3.5 2.1.8a8 8 0 0 1 1.8-1L10 2Z"/><circle cx="12" cy="11" r="3"/></svg>
                        </span><span class="flex-1">{{ item.name }}</span><span aria-hidden="true">{{ openModule === item.key ? '⌃' : '⌄' }}</span>
                    </button>
                    <Transition name="nav-dropdown">
                    <div v-if="openModule === item.key && item.key !== 'marketing'" :id="`atlas-nav-${item.key}`" class="ml-5 border-l border-slate-200 pl-3">
                        <Link v-for="[key, label] in visibleItems(item.key, item.items)" :key="key" :href="moduleHref(item.key, key)" prefetch="hover" cache-for="30s" class="block rounded-lg px-3 py-2 text-sm" :class="isModuleItemActive(item.key, key) ? 'bg-atlas-500/15 text-atlas-700' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900'">
                            <span class="flex items-center gap-2.5">
                                <svg v-if="item.key === 'users' && key === 'users'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" class="size-4 shrink-0" aria-hidden="true"><circle cx="9" cy="7" r="3"/><path d="M3 21v-2a6 6 0 0 1 12 0v2m2-17a3 3 0 0 1 0 6m4 11v-2a6 6 0 0 0-4-5.65"/></svg>
                                <svg v-else-if="item.key === 'users' && key === 'roles'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" class="size-4 shrink-0" aria-hidden="true"><path d="m12 3 8 4v5c0 5-8 9-8 9s-8-4-8-9V7l8-4Z"/><circle cx="12" cy="10" r="2"/><path d="M8.5 16a3.5 3.5 0 0 1 7 0"/></svg>
                                <svg v-else-if="item.key === 'users' && key === 'permissions'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" class="size-4 shrink-0" aria-hidden="true"><circle cx="8" cy="9" r="5"/><path d="m11.5 12.5 8 8H22v-3l-2-2h-2v-2h-2l-1-1"/><circle cx="7" cy="8" r=".5" fill="currentColor"/></svg>
                                <svg v-else-if="item.key === 'hr' && key === 'employees'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" class="size-4" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2m8-10a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm12 10v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                                <svg v-else-if="item.key === 'hr' && key === 'leave'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" class="size-4" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path stroke-linecap="round" d="M16 3v4M8 3v4M3 10h18"/></svg>
                                <svg v-else-if="item.key === 'hr' && key === 'claims'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" class="size-4" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M8 3h8l4 4v14H4V3h4Zm4 6v5m0 3h.01"/></svg>
                                <svg v-else-if="item.key === 'hr' && key === 'attendance'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" class="size-4" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path stroke-linecap="round" d="M12 7v5l3 2"/></svg>
                                <svg v-else-if="item.key === 'hr' && key === 'payroll'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" class="size-4" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path stroke-linecap="round" d="M3 10h18m-13 5h4"/></svg>
                                <span>{{ label }}</span>
                            </span>
                        </Link>
                        <template v-if="item.key === 'hr' && ['OWNER', 'ADMIN', 'ACCOUNTANT'].includes(page.props.atlas.role ?? '') && (!page.props.atlas.permissions || page.props.atlas.permissions.includes('hr.settings.view') || page.props.atlas.permissions.includes('hr.settings.manage'))">
                            <p class="px-3 pb-1 pt-4 text-[10px] font-semibold uppercase tracking-[0.18em] text-atlas-700">HR Settings</p>
                            <div v-for="group in hrSettingsGroups" :key="group.key" class="mb-1">
                                <Link :href="hrSettingsHref(group.key)" prefetch="hover" cache-for="30s" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-left text-sm font-medium transition" :class="currentPath.startsWith(`/hr/settings/${group.key}/`) ? 'bg-atlas-500/15 text-atlas-700' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900'">
                                    <span class="grid w-4 place-items-center text-atlas-700" aria-hidden="true">
                                        <svg v-if="group.icon === 'calendar'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" class="size-4"><rect x="3" y="5" width="18" height="16" rx="2"/><path stroke-linecap="round" d="M16 3v4M8 3v4M3 10h18"/></svg>
                                        <svg v-else-if="group.icon === 'payroll'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" class="size-4"><rect x="3" y="5" width="18" height="14" rx="2"/><path stroke-linecap="round" d="M3 10h18m-13 5h4"/></svg>
                                        <svg v-else-if="group.icon === 'claims'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" class="size-4"><path stroke-linecap="round" stroke-linejoin="round" d="M8 3h8l4 4v14H4V3h4Zm4 6v5m0 3h.01"/></svg>
                                        <svg v-else viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" class="size-4"><circle cx="12" cy="12" r="9"/><path stroke-linecap="round" d="M12 7v5l3 2"/></svg>
                                    </span><span class="flex-1">{{ group.label }}</span>
                                </Link>
                            </div>
                        </template>
                    </div>
                    </Transition>
                </div>
            </nav>

            <div class="mt-5 flex items-center justify-between border-t border-slate-200 pt-4 lg:mt-auto">
                <div class="flex min-w-0 items-center gap-3">
                    <img v-if="page.props.auth.user?.photoUrl && !profilePhotoFailed" :src="page.props.auth.user.photoUrl" alt="" class="size-9 rounded-full object-cover" @error="profilePhotoFailed = true">
                    <span v-else class="grid size-9 place-items-center rounded-full bg-slate-100 text-sm font-semibold">{{ page.props.auth.user?.name?.slice(0, 1) }}</span>
                    <span class="min-w-0">
                        <span class="block truncate text-sm font-medium">{{ page.props.auth.user?.name }}</span>
                        <span class="block truncate text-xs text-slate-500">{{ page.props.atlas.roleLabel ?? page.props.atlas.role }}</span>
                    </span>
                </div>
                <Link href="/logout" method="post" as="button" class="rounded-lg px-2 py-2 text-xs text-slate-500 hover:bg-slate-100 hover:text-slate-900">Sign out</Link>
            </div>
        </aside>

        <main class="min-w-0 flex-1 lg:ml-[230px]" :class="props.fullScreen ? 'flex h-dvh flex-col overflow-hidden' : ''">
            <div class="sticky top-0 z-20 flex h-[62px] shrink-0 items-center justify-between border-b border-slate-200 bg-white px-4 sm:px-7">
                <div class="flex items-center gap-2 text-xs"><Link href="/dashboard" class="text-slate-500 hover:text-atlas-700" aria-label="MyAtlas dashboard"><BrandLogo class="w-[58px]" /></Link><span class="text-slate-300">›</span><span class="font-medium text-slate-800">{{ currentPath === '/dashboard' ? 'Overview' : currentPath.split('/').filter(Boolean).at(-1)?.replaceAll('-', ' ') }}</span></div>
                <div class="flex items-center gap-3">
                    <div v-if="page.props.auth.user" class="flex shrink-0 items-center gap-2">
                        <template v-if="attendanceClock?.employeeName">
                            <div class="relative flex items-center gap-2">
                                <span v-if="attendanceClock.clockIn" class="rounded-lg bg-emerald-50 px-2.5 py-2 font-mono text-xs font-semibold tabular-nums text-emerald-800" :aria-label="`Time since clock in: ${attendanceElapsed}`" :title="`Clocked in at ${new Date(attendanceClock.clockIn).toLocaleString('en-MY', { timeZone: 'Asia/Kuala_Lumpur' })}`">{{ attendanceElapsed }}</span>
                                <button type="button" :aria-expanded="attendanceClockPanelOpen" :disabled="attendanceClockForm.processing" class="rounded-lg px-3.5 py-2 text-xs font-semibold text-white shadow-sm transition disabled:opacity-60" :class="attendanceClock.clockIn ? 'bg-rose-600 hover:bg-rose-700' : 'bg-atlas-600 hover:bg-atlas-700'" @click="toggleAttendanceClock">{{ attendanceClock.clockIn ? 'Clock out' : 'Clock in' }}</button>
                                <form v-if="attendanceClockPanelOpen" class="absolute right-0 top-11 z-40 w-80 space-y-3 rounded-xl border border-slate-200 bg-white p-4 text-left shadow-xl" @submit.prevent="submitAttendanceClock">
                                    <template v-if="!attendanceClock.clockIn">
                                        <p class="text-sm font-semibold text-slate-900">Start Your Day</p>
                                    </template>
                                    <p v-if="attendanceClockError" role="alert" class="text-xs text-rose-700">{{ attendanceClockError }}</p>
                                    <p v-else-if="Object.keys(attendanceClockForm.errors).length" role="alert" class="text-xs text-rose-700">{{ Object.values(attendanceClockForm.errors).flat().join(' ') }}</p>
                                    <div class="flex justify-end gap-2"><button type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-xs font-medium text-slate-700" @click="attendanceClockPanelOpen = false">Cancel</button><button :disabled="attendanceClockForm.processing" class="rounded-lg px-3 py-2 text-xs font-semibold text-white disabled:opacity-50" :class="attendanceClock.clockIn ? 'bg-rose-600 hover:bg-rose-700' : 'bg-atlas-600 hover:bg-atlas-700'">{{ attendanceClockForm.processing ? 'Saving…' : attendanceClock.clockIn ? 'Clock out now' : 'Clock in now' }}</button></div>
                                </form>
                            </div>
                        </template>
                        <Link v-else-if="attendanceClock?.canManageEmployees" href="/modules/hr/employees" class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-900 hover:bg-amber-100" title="Link your employee record to your MyAtlas login">Set up clock</Link>
                        <span v-else-if="attendanceClock" class="hidden text-xs text-slate-500 xl:inline" title="Ask your HR administrator to link your employee record">Clock not linked</span>
                    </div>
                    <div class="relative hidden w-56 md:block lg:w-72">
                        <input ref="searchInput" v-model="searchText" type="search" placeholder="Search this view…" aria-label="Search this application" class="h-9 w-full rounded-lg border border-slate-200 bg-slate-50 pl-9 pr-12 text-xs text-slate-700 placeholder:text-slate-400 focus:border-atlas-500 focus:bg-white focus:outline-none focus:ring-2 focus:ring-atlas-100" @focus="searchOpen = true" @keydown.esc="searchOpen = false">
                        <span class="pointer-events-none absolute left-3 top-2.5 text-slate-400" aria-hidden="true">⌕</span><kbd class="absolute right-2 top-2 rounded border border-slate-200 bg-white px-1.5 py-0.5 text-[10px] text-slate-400">⌘ K</kbd>
                        <div v-if="searchOpen && matchingLinks.length" class="absolute right-0 top-11 z-30 w-full overflow-hidden rounded-lg border border-slate-200 bg-white py-1 shadow-xl">
                            <Link v-for="link in matchingLinks" :key="link.label" :href="link.href" prefetch="hover" cache-for="30s" class="block px-3 py-2 text-xs capitalize text-slate-700 hover:bg-atlas-50 hover:text-atlas-700" @click="searchText = ''; searchOpen = false">{{ link.label }}</Link>
                        </div>
                    </div>
                    <button type="button" aria-label="Refresh this view" title="Refresh this view" class="grid size-9 place-items-center rounded-lg text-slate-500 hover:bg-slate-100 hover:text-atlas-700" @click="router.reload()">⟳</button>
                </div>
            </div>
            <div v-if="attendanceClockError" role="alert" class="border-b border-rose-200 bg-rose-50 px-5 py-2 text-xs text-rose-800 sm:px-7">{{ attendanceClockError }} <Link href="/modules/hr/attendance" class="ml-1 font-semibold underline">Open Attendance</Link></div>
            <div v-if="page.props.flash.success" class="mb-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                {{ page.props.flash.success }}
            </div>
            <div :class="props.fullScreen ? 'flex min-h-0 flex-1 flex-col overflow-hidden' : 'p-5 sm:p-7 xl:px-10 xl:py-8'"><template v-if="!props.fullScreen"><CustomerFeatureTabs /><SupplierFeatureTabs /></template><slot /></div>
        </main>
        <AssistantDrawer v-if="currentPath !== '/today'" :enabled="page.props.atlas.assistantEnabled" :show-trigger="false" />
    </div>
</template>

<style scoped>
.nav-dropdown-enter-active,
.nav-dropdown-leave-active {
    overflow: hidden;
    transition: opacity 160ms ease, transform 160ms ease;
    transform-origin: top;
}

.nav-dropdown-enter-from,
.nav-dropdown-leave-to {
    opacity: 0;
    transform: translateY(-5px);
}

@media (prefers-reduced-motion: reduce) {
    .nav-dropdown-enter-active,
    .nav-dropdown-leave-active {
        transition: none;
    }
}
</style>
