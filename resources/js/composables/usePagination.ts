import { computed, ref, watch } from 'vue';
import type { Ref, WatchSource } from 'vue';

export const PAGE_SIZES = [25, 50, 100, 250];

function storedSize(key: string): number {
    try {
        const size = Number(window.localStorage.getItem(`page-size:${key}`));

        return PAGE_SIZES.includes(size) ? size : 50;
    } catch {
        return 50;
    }
}

/**
 * Pages over a list the page already has: the rows to show now, and where they sit in the whole.
 * The page size is remembered per list (`key`) on this browser. A change to any of `resetOn`
 * (search, filters, sort) goes back to the first page.
 */
export function usePagination<T>(
    items: Ref<T[]>,
    key: string,
    resetOn: WatchSource[] = [],
) {
    const page = ref(1);
    const pageSize = ref(storedSize(key));
    const total = computed(() => items.value.length);
    const pages = computed(() =>
        Math.max(1, Math.ceil(total.value / pageSize.value)),
    );
    const paged = computed(() =>
        items.value.slice(
            (page.value - 1) * pageSize.value,
            page.value * pageSize.value,
        ),
    );

    watch(pageSize, (size) => {
        page.value = 1;
        try {
            window.localStorage.setItem(`page-size:${key}`, String(size));
        } catch {
            // Private windows can refuse storage; the size still holds for this visit.
        }
    });
    watch(resetOn, () => (page.value = 1), { deep: true });
    // A list that shrinks (a refresh, a removal) can leave the page past its end.
    watch(pages, (count) => {
        if (page.value > count) page.value = count;
    });

    return { page, pageSize, pages, paged, total };
}
