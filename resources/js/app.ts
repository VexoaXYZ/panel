import '@/lib/polyfills';
import { installI18n } from '@/lib/i18n';
import { installFieldErrors } from '@/lib/fieldErrors';
import { createInertiaApp, router } from '@inertiajs/vue3';
import { identify, initAnalytics } from '@/lib/analytics';
import { defineAsyncComponent } from 'vue';
import type { Component } from 'vue';
import { initializeTheme } from '@/composables/useAppearance';
import ViewingAsFrame from '@/layouts/ViewingAsFrame.vue';
import WorkspaceLayout from '@/layouts/WorkspaceLayout.vue';

const AccountLayout = defineAsyncComponent(
    () => import('@/layouts/AccountLayout.vue'),
);
const AdminLayout = defineAsyncComponent(
    () => import('@/layouts/AdminLayout.vue'),
);
const AppLayout = defineAsyncComponent(() => import('@/layouts/AppLayout.vue'));
const AuthLayout = defineAsyncComponent(
    () => import('@/layouts/AuthLayout.vue'),
);
const SettingsLayout = defineAsyncComponent(
    () => import('@/layouts/settings/Layout.vue'),
);
const WorkspaceSettingsLayout = defineAsyncComponent(
    () => import('@/layouts/workspace/WorkspaceSettingsLayout.vue'),
);
import { initializeCelebrate } from '@/lib/celebrate';
import { errorMessage, isNetworkError } from '@/lib/errors';
import { initErrorTracking } from '@/lib/errorTracking';
import { initializeFlashToast } from '@/lib/flashToast';
import { resolvePanelPage } from '@/lib/pages';
import { toast } from '@/lib/toast';
import { initializeWorkspaceTheme } from '@/lib/workspaceTheme';

const appName = import.meta.env.VITE_APP_NAME || 'ServerOS';

function isSettingsItem(name: string, props: Record<string, unknown>): boolean {
    const extensions = props.extensions as
        | { settings?: { component: string }[] }
        | null
        | undefined;

    return (extensions?.settings ?? []).some((item) => item.component === name);
}

function pickLayout(
    name: string,
    props: Record<string, unknown>,
): Component | Component[] | null {
    switch (true) {
        case name.startsWith('errors/'):
        case name.startsWith('status/'):
        case name.startsWith('themes/'):
        case name.startsWith('survey/'):
        case name.startsWith('welcome/'):
        case name.startsWith('install/'):
            return null;
        case name.startsWith('admin/'):
            return AdminLayout;
        case name.startsWith('auth/'):
            return AuthLayout;
        case name.startsWith('settings/'):
            return [AppLayout, SettingsLayout];
        case name.startsWith('workspace/settings/'):
        case name.startsWith('workspace/') && isSettingsItem(name, props):
            return [WorkspaceLayout, WorkspaceSettingsLayout];
        case name.startsWith('workspace/'):
            return WorkspaceLayout;
        case name.startsWith('workspaces/'):
            return AccountLayout;
        default:
            return AppLayout;
    }
}

void createInertiaApp({
    resolve: resolvePanelPage,
    title: (title, page) =>
        !title
            ? appName
            : page?.props.pageTitle && page.component === 'status/Show'
              ? title
              : `${title} - ${appName}`,
    layout: (name, page) => {
        const layout = pickLayout(name, page?.props ?? {});

        return layout === null
            ? null
            : [ViewingAsFrame, ...(Array.isArray(layout) ? layout : [layout])];
    },
    withApp: (app, { page }) => {
        initializeWorkspaceTheme(page.props);
        installI18n(
            app,
            typeof page.props.locale === 'string' ? page.props.locale : 'en',
        );
        installFieldErrors();
        initErrorTracking(app);
        app.directive('focus', {
            mounted: (el: HTMLElement, shouldFocus) => {
                if (shouldFocus.value !== false) {
                    el.focus();
                }
            },
        });
    },
    progress: {
        color: '#4B5563',
    },
});

requestAnimationFrame(() => document.getElementById('page-outline')?.remove());

initializeTheme();

initializeFlashToast();

initializeCelebrate();

router.on('networkError', (event) => {
    if (isNetworkError(event.detail.error))
        toast.error(errorMessage(event.detail.error), { id: 'network' });
});

initAnalytics('panel');
router.on('navigate', (event) => {
    const user = (
        event.detail.page.props.auth as { user?: { id?: number } } | undefined
    )?.user;
    if (user?.id) identify(user.id);
});
