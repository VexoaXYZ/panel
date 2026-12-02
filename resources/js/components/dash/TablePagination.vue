<script setup lang="ts">
import { Check, ChevronLeft, ChevronRight } from '@lucide/vue';
import { computed } from 'vue';
import ToolbarButton from '@/components/dash/ToolbarButton.vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { PAGE_SIZES } from '@/composables/usePagination';

const { total, pages } = defineProps<{ total: number; pages: number }>();
const page = defineModel<number>('page', { required: true });
const pageSize = defineModel<number>('pageSize', { required: true });

const from = computed(() =>
    total === 0 ? 0 : (page.value - 1) * pageSize.value + 1,
);
const to = computed(() => Math.min(total, page.value * pageSize.value));
const step =
    'flex size-8 cursor-pointer items-center justify-center rounded-[8px] border-[0.5px] border-edge-control bg-surface-control text-fg-secondary transition-colors duration-150 hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring) disabled:cursor-default disabled:opacity-40 disabled:hover:text-fg-secondary';
</script>

<template>
    <nav
        v-if="total > PAGE_SIZES[0]!"
        class="flex flex-wrap items-center gap-x-4 gap-y-2 border-t-[0.5px] border-edge px-5 py-3 font-ui text-[13px]/5 tracking-[-0.01em]"
        :aria-label="$t('Pages')"
    >
        <DropdownMenu>
            <DropdownMenuTrigger as-child>
                <ToolbarButton menu>
                    <span class="text-fg-muted">{{ $t('Show') }}</span>
                    <span class="tabular-nums">{{ pageSize }}</span>
                </ToolbarButton>
            </DropdownMenuTrigger>
            <DropdownMenuContent
                class="ds-modal min-w-36 font-ui"
                align="start"
            >
                <DropdownMenuLabel
                    class="text-[11.5px]/4 font-medium text-fg-muted"
                >
                    {{ $t('Rows on a page') }}
                </DropdownMenuLabel>
                <DropdownMenuItem
                    v-for="size in PAGE_SIZES"
                    :key="size"
                    class="tabular-nums"
                    @select="pageSize = size"
                >
                    {{ size }}
                    <Check v-if="size === pageSize" class="ml-auto size-3.5" />
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>

        <span class="text-fg-tertiary tabular-nums" aria-live="polite">{{
            $t(':from to :to of :total', {
                from: String(from),
                to: String(to),
                total: String(total),
            })
        }}</span>

        <div class="ml-auto flex items-center gap-2">
            <span class="text-fg-muted tabular-nums max-sm:hidden">{{
                $t('Page :page of :pages', {
                    page: String(page),
                    pages: String(pages),
                })
            }}</span>
            <button
                type="button"
                :class="step"
                :disabled="page <= 1"
                :aria-label="$t('Previous page')"
                @click="page -= 1"
            >
                <ChevronLeft class="size-4" :stroke-width="2" />
            </button>
            <button
                type="button"
                :class="step"
                :disabled="page >= pages"
                :aria-label="$t('Next page')"
                @click="page += 1"
            >
                <ChevronRight class="size-4" :stroke-width="2" />
            </button>
        </div>
    </nav>
</template>
