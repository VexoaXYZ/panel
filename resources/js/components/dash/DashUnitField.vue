<script setup lang="ts">
import { computed, useAttrs, useId } from 'vue';

defineOptions({ inheritAttrs: false });

/**
 * A short number with its unit attached: "300 | seconds". The input is
 * sized to its value (in `ch`, so digits line up) instead of stretching, so
 * the unit always sits next to the number. Class, style and title go on the
 * field (a title still shows while the input is disabled); every other
 * attribute (id, type, min, max, inputmode, disabled, aria-label) goes on
 * the input.
 */
const [model, modifiers] = defineModel<string | number | null | undefined>({
    set(value) {
        if (!modifiers.number || typeof value !== 'string') return value;
        const parsed = Number.parseFloat(value);

        return Number.isNaN(parsed) ? value : parsed;
    },
});

const {
    unit,
    digits = 4,
    inputClass,
} = defineProps<{
    unit: string;
    /** Room for at least this many characters before the field grows. */
    digits?: number;
    inputClass?: string;
}>();

const attrs = useAttrs();
const unitId = useId();

const inputAttrs = computed(() => {
    const { class: _class, style: _style, title: _title, ...rest } = attrs;

    return rest;
});

const width = computed(() => {
    const length = String(model.value ?? '').length;

    return `calc(${Math.min(Math.max(length, digits), 12)}ch + 2px)`;
});
</script>

<template>
    <div
        class="dash-field w-fit max-w-full gap-0 overflow-hidden pr-0"
        :class="attrs.class"
        :style="attrs.style as string | undefined"
        :title="attrs.title as string | undefined"
    >
        <input
            v-bind="inputAttrs"
            v-model="model"
            class="flex-none! tabular-nums"
            :class="inputClass"
            :style="{ width }"
            :aria-describedby="unitId"
        />
        <span
            :id="unitId"
            class="ml-2.5 flex shrink-0 items-center self-stretch border-l-[0.5px] border-edge-field bg-surface-field-readonly px-2.5 text-[12px] text-fg-muted select-none"
            >{{ unit }}</span
        >
    </div>
</template>
