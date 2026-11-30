<script setup lang="ts">
import { X } from '@lucide/vue';
import { tagColorVar } from '@/components/tags/tags';

const {
    name,
    color = 'gray',
    removable = false,
    size = 'md',
} = defineProps<{
    name: string;
    color?: string;
    removable?: boolean;
    size?: 'sm' | 'md';
}>();

defineEmits<{ remove: [] }>();
</script>

<template>
    <span
        class="inline-flex max-w-48 shrink-0 items-center gap-1 rounded-[6px] border border-[color-mix(in_srgb,var(--tint)_22%,transparent)] bg-[color-mix(in_srgb,var(--tint)_11%,transparent)] font-medium tracking-[-0.005em] whitespace-nowrap text-(--tint)"
        :class="
            size === 'sm'
                ? 'h-[18px] px-1.5 text-[11px]/4'
                : 'h-[22px] px-2 text-[12px]/4'
        "
        :style="{ '--tint': tagColorVar(color) }"
        :title="name"
    >
        <span
            class="size-1.5 shrink-0 rounded-full bg-(--tint)"
            aria-hidden="true"
        />
        <span class="truncate">{{ name }}</span>
        <button
            v-if="removable"
            type="button"
            class="-mr-1 flex size-4 cursor-pointer items-center justify-center rounded-[4px] opacity-70 hover:bg-[color-mix(in_srgb,var(--tint)_18%,transparent)] hover:opacity-100 focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
            :aria-label="$t('Remove :name', { name })"
            @click.stop="$emit('remove')"
        >
            <X class="size-3" :stroke-width="2" />
        </button>
    </span>
</template>
