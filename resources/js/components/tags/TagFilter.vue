<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { Check } from '@lucide/vue';
import { computed } from 'vue';
import ToolbarButton from '@/components/dash/ToolbarButton.vue';
import TagChip from '@/components/tags/TagChip.vue';
import type { Tag, TagMatch } from '@/components/tags/tags';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';

/** A toolbar button that filters a list by tags: any of them, or all. */
const props = defineProps<{
    tags: Tag[];
    counts?: Record<number, number>;
}>();

const picked = defineModel<number[]>({ required: true });
const match = defineModel<TagMatch>('match', { required: true });

const label = computed(() => {
    const names = props.tags
        .filter((tag) => picked.value.includes(tag.id))
        .map((tag) => tag.name);
    if (names.length === 0) return trans('Tags');
    if (names.length === 1) return names[0];

    return match.value === 'all'
        ? trans('All of :count tags', { count: String(names.length) })
        : trans('Any of :count tags', { count: String(names.length) });
});

function toggle(id: number): void {
    picked.value = picked.value.includes(id)
        ? picked.value.filter((other) => other !== id)
        : [...picked.value, id];
}
</script>

<template>
    <DropdownMenu>
        <DropdownMenuTrigger as-child>
            <ToolbarButton
                icon="tag-fill"
                :label="label"
                :active="picked.length > 0"
            />
        </DropdownMenuTrigger>
        <DropdownMenuContent
            class="ds-modal max-h-[60svh] min-w-52 overflow-y-auto font-ui"
            align="start"
        >
            <div
                v-if="picked.length > 1"
                role="radiogroup"
                :aria-label="$t('Match')"
                class="m-1 flex gap-0.5 rounded-[7px] bg-(--ds-subtle) p-0.5"
            >
                <button
                    v-for="option in [
                        { value: 'any' as const, label: $t('Any of them') },
                        { value: 'all' as const, label: $t('All of them') },
                    ]"
                    :key="option.value"
                    type="button"
                    role="radio"
                    :aria-checked="match === option.value"
                    class="h-6 grow cursor-pointer rounded-[5px] px-2 text-[12px]/4 font-medium transition-colors focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                    :class="
                        match === option.value
                            ? 'bg-(--ds-panel) text-(--ds-text) shadow-sm'
                            : 'text-(--ds-text-muted) hover:text-(--ds-text)'
                    "
                    @click="match = option.value"
                >
                    {{ option.label }}
                </button>
            </div>
            <DropdownMenuLabel
                v-else
                class="text-[11.5px]/4 font-medium text-fg-muted"
            >
                {{ $t('Tags') }}
            </DropdownMenuLabel>
            <DropdownMenuItem
                v-for="tag in tags"
                :key="tag.id"
                role="menuitemcheckbox"
                :aria-checked="picked.includes(tag.id)"
                @select.prevent="toggle(tag.id)"
            >
                <TagChip :name="tag.name" :color="tag.color" size="sm" />
                <span
                    v-if="counts && counts[tag.id] !== undefined"
                    class="text-[11.5px] text-fg-faint tabular-nums"
                    >{{ counts[tag.id] }}</span
                >
                <Check
                    v-if="picked.includes(tag.id)"
                    class="ml-auto size-3.5"
                />
            </DropdownMenuItem>
            <p
                v-if="!tags.length"
                class="px-2 py-2 text-[12.5px]/5 text-fg-muted"
            >
                {{ $t('No tags yet.') }}
            </p>
            <template v-if="picked.length">
                <DropdownMenuSeparator />
                <DropdownMenuItem @select="picked = []">
                    {{ $t('Clear tags') }}
                </DropdownMenuItem>
            </template>
        </DropdownMenuContent>
    </DropdownMenu>
</template>
