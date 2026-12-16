import { progress, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { workspacePath } from '@/lib/workspaceRoute';

// Opening another page of the workspace answers at once: the sidebar lights the page you asked
// for, and a skeleton stands in until it arrives, in place of the thin progress bar. Pages kept
// from a hover (prefetch) arrive before the delay and never show the skeleton. Once it shows it
// stays long enough to read as loading, then fades off the page under it.
//
// Moving inside one page (a machine's tabs, one settings page to the next) keeps the progress
// bar: the frame around the content stays, so a whole-page skeleton would hide what isn't changing.
const DELAY_MS = 120;
const SHOWN_AT_LEAST_MS = 360;
const BAR_BACK_AFTER_MS = 1000;

export type PageShape = 'list' | 'detail';

const loading = ref(false);
const shape = ref<PageShape>('list');
/** The path being opened, from the click until the page is there. */
const pendingPath = ref<string | null>(null);
let timer: number | undefined;
let shownAt = 0;
let barHidden = false;
let barTimer: number | undefined;

/** The path's parts inside the workspace: [] for Home, ['machines', '12'] for a machine. */
function parts(pathname: string): string[] {
    const base = workspacePath('/').replace(/\/$/, '');
    const inside =
        base && pathname.startsWith(base)
            ? pathname.slice(base.length)
            : pathname;

    return inside.split('/').filter(Boolean);
}

/** Two addresses on the same page: tabs of one machine or service, or two settings pages. */
function samePage(from: string[], to: string[]): boolean {
    if (from[0] === 'settings' && to[0] === 'settings') return true;

    return from.length >= 2 && from[0] === to[0] && from[1] === to[1];
}

function stop(): void {
    window.clearTimeout(timer);
    pendingPath.value = null;
    // The bar takes a moment to fade off once the visit ends. Showing it again straight away
    // would flash its last sliver under the skeleton, so wait until it has gone.
    window.clearTimeout(barTimer);
    barTimer = window.setTimeout(() => {
        if (!barHidden) return;
        barHidden = false;
        progress.reveal();
    }, BAR_BACK_AFTER_MS);
    if (!loading.value) return;

    const left = SHOWN_AT_LEAST_MS - (Date.now() - shownAt);
    timer = window.setTimeout(() => (loading.value = false), Math.max(0, left));
}

export function usePageLoading() {
    return { loading, shape, pendingPath };
}

if (typeof window !== 'undefined') {
    router.on('start', (event) => {
        const visit = event.detail.visit;
        if (visit.method !== 'get' || visit.prefetch || visit.async) return;
        if (visit.only.length || visit.except.length) return;
        if (visit.url.origin !== window.location.origin) return;
        if (visit.url.pathname === window.location.pathname) return;

        const to = parts(visit.url.pathname);
        if (samePage(parts(window.location.pathname), to)) return;

        pendingPath.value = visit.url.pathname;
        window.clearTimeout(barTimer);
        if (!barHidden) {
            barHidden = true;
            progress.hide();
        }
        window.clearTimeout(timer);
        if (loading.value) return;
        shape.value = to.length <= 1 ? 'list' : 'detail';
        timer = window.setTimeout(() => {
            shownAt = Date.now();
            loading.value = true;
        }, DELAY_MS);
    });
    router.on('finish', stop);
}
