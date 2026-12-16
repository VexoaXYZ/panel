<script setup lang="ts">
import type { PageShape } from '@/composables/usePageLoading';

// The outline of the page on its way: a list (tabs, toolbar, table) or one thing's own page
// (its name, tabs, then cards beside a rail).
const { shape = 'list' } = defineProps<{ shape?: PageShape }>();

const widths = [38, 52, 44, 60, 41, 48, 56, 36, 50, 45, 58, 40];
</script>

<template>
    <div
        class="flex flex-col bg-surface-main"
        role="status"
        aria-busy="true"
        :aria-label="$t('Loading')"
    >
        <template v-if="shape === 'detail'">
            <div class="flex h-[60px] shrink-0 items-center gap-3 px-5">
                <span class="shimmer h-6 w-44 rounded-[6px]" />
                <span class="shimmer h-5 w-14 rounded-[6px]" />
                <span
                    class="shimmer ml-auto h-6 w-24 rounded-full max-sm:hidden"
                />
            </div>
            <div
                class="flex h-[44px] shrink-0 items-center gap-5 border-b-[0.5px] border-edge-tabs px-5"
            >
                <span
                    v-for="tab in 5"
                    :key="tab"
                    class="shimmer h-4 w-20 rounded-[5px]"
                />
            </div>
            <div class="flex min-h-0 flex-1 gap-5 p-5">
                <div class="flex min-w-0 flex-1 flex-col gap-3">
                    <div
                        v-for="(height, card) in [128, 172, 148, 220]"
                        :key="card"
                        class="flex shrink-0 flex-col gap-4 rounded-[14px] border-[0.5px] border-edge p-5"
                        :style="{ height: `${height}px` }"
                    >
                        <span class="shimmer h-4 w-28 rounded-[5px]" />
                        <span class="shimmer h-3.5 w-3/5 rounded-[4px]" />
                        <span class="shimmer h-3.5 w-2/5 rounded-[4px]" />
                    </div>
                </div>
                <div
                    class="flex w-[236px] shrink-0 flex-col gap-4 max-xl:hidden"
                >
                    <span class="shimmer h-4 w-20 rounded-[5px]" />
                    <span
                        v-for="line in 7"
                        :key="line"
                        class="shimmer h-3.5 rounded-[4px]"
                        :style="{
                            width: `${[78, 60, 70, 52, 82, 64, 48][line - 1]}%`,
                        }"
                    />
                </div>
            </div>
        </template>
        <template v-else>
            <div
                class="flex h-[44px] shrink-0 items-center gap-5 border-b-[0.5px] border-edge-tabs px-5"
            >
                <span class="shimmer h-4 w-28 rounded-[5px]" />
                <span class="shimmer h-4 w-24 rounded-[5px]" />
                <span class="shimmer h-4 w-20 rounded-[5px] max-sm:hidden" />
            </div>
            <div class="flex h-[56px] shrink-0 items-center gap-2 px-5">
                <span class="shimmer h-8 w-56 rounded-[8px]" />
                <span class="shimmer h-8 w-20 rounded-[8px] max-sm:hidden" />
                <span class="shimmer h-8 w-20 rounded-[8px] max-sm:hidden" />
                <span
                    class="shimmer ml-auto h-3.5 w-28 rounded-[4px] max-md:hidden"
                />
            </div>
            <div
                class="flex h-[41px] shrink-0 items-center gap-10 border-y-[0.5px] border-edge px-5"
            >
                <span class="shimmer h-3 w-20 rounded-[4px]" />
                <span class="shimmer h-3 w-24 rounded-[4px] max-sm:hidden" />
                <span class="shimmer h-3 w-16 rounded-[4px] max-md:hidden" />
                <span class="shimmer h-3 w-20 rounded-[4px] max-lg:hidden" />
            </div>
            <div
                v-for="(width, row) in widths"
                :key="row"
                class="flex h-[52px] shrink-0 items-center gap-3 border-b-[0.5px] border-edge-row px-5"
            >
                <span class="shimmer size-4 shrink-0 rounded-[5px]" />
                <span
                    class="shimmer h-3.5 rounded-[4px]"
                    :style="{ width: `${width * 0.4}%` }"
                />
                <span
                    class="shimmer ml-[6%] h-3.5 w-[12%] rounded-[4px] max-sm:hidden"
                />
                <span
                    class="shimmer ml-[4%] h-3.5 w-[10%] rounded-[4px] max-md:hidden"
                />
                <span class="shimmer ml-auto h-3.5 w-16 rounded-[4px]" />
            </div>
        </template>
    </div>
</template>
