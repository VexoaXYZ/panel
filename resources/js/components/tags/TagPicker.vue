<script setup lang="ts">
import { Check, Plus, Search } from '@lucide/vue';
import {
    PopoverContent,
    PopoverPortal,
    PopoverRoot,
    PopoverTrigger,
} from 'reka-ui';
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue';
import TagChip from '@/components/tags/TagChip.vue';
import { sameTag, scopeOf, withTag } from '@/components/tags/tags';
import type { Tag } from '@/components/tags/tags';

/**
 * Picks tags by name. Known tags come first; typing a name that isn't a tag
 * yet offers to make it (the server makes it on save). A scoped tag
 * ("team:infra") takes the place of the one in the same scope.
 */
const props = withDefaults(
    defineProps<{
        tags: Tag[];
        disabled?: boolean;
        allowCreate?: boolean;
        addLabel?: string;
        id?: string;
    }>(),
    { disabled: false, allowCreate: true, addLabel: undefined, id: undefined },
);

const names = defineModel<string[]>({ required: true });

const open = ref(false);
const search = ref('');
const input = useTemplateRef<HTMLInputElement>('input');

watch(open, async (isOpen) => {
    if (!isOpen) return;
    search.value = '';
    await nextTick();
    input.value?.focus();
});

function known(name: string): Tag | undefined {
    return props.tags.find((tag) => sameTag(tag.name, name));
}

const chosen = computed(() =>
    names.value.map((name) => ({
        name: known(name)?.name ?? name,
        color: known(name)?.color ?? 'gray',
    })),
);

const options = computed(() => {
    const query = search.value.trim().toLowerCase();

    return props.tags
        .filter((tag) => !query || tag.name.toLowerCase().includes(query))
        .slice(0, 80);
});

const typed = computed(() => {
    const value = search.value.trim().replace(/\s+/g, ' ');
    if (!props.allowCreate || !value || value.length > 100 || /,/.test(value))
        return null;

    return props.tags.some((tag) => sameTag(tag.name, value)) ||
        names.value.some((name) => sameTag(name, value))
        ? null
        : value;
});

function isChosen(name: string): boolean {
    return names.value.some((other) => sameTag(other, name));
}

function toggle(name: string): void {
    names.value = isChosen(name)
        ? names.value.filter((other) => !sameTag(other, name))
        : withTag(names.value, name);
    search.value = '';
    input.value?.focus();
}

function remove(name: string): void {
    names.value = names.value.filter((other) => !sameTag(other, name));
}

// Enter picks a tag that matches before it makes a new one, so "team:inf"
// doesn't turn into a near copy of team:infra. "Make" is still a click away.
function enter(): void {
    const match = options.value.find((tag) => !isChosen(tag.name));
    if (match && search.value.trim()) toggle(match.name);
    else if (typed.value) toggle(typed.value);
}

const row =
    'flex h-8 w-full cursor-pointer items-center gap-2 rounded-[7px] px-2 text-left text-[13px]/4 transition-colors hover:bg-(--ds-hover) focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring)';
</script>

<template>
    <div class="flex min-w-0 flex-wrap items-center gap-1.5">
        <TagChip
            v-for="tag in chosen"
            :key="tag.name"
            :name="tag.name"
            :color="tag.color"
            :removable="!disabled"
            @remove="remove(tag.name)"
        />
        <PopoverRoot v-if="!disabled" v-model:open="open">
            <PopoverTrigger as-child>
                <button
                    :id="id"
                    type="button"
                    class="flex h-[22px] cursor-pointer items-center gap-1 rounded-[6px] border border-dashed border-(--ds-border-strong) px-2 text-[12px]/4 text-(--ds-text-muted) transition-colors hover:border-(--ds-border-hover) hover:text-(--ds-text) focus-visible:outline-2 focus-visible:outline-(--ds-ring) data-[state=open]:border-(--ds-border-hover)"
                >
                    <Plus class="size-3" :stroke-width="2" />
                    {{ addLabel ?? $t('Add tag') }}
                </button>
            </PopoverTrigger>
            <PopoverPortal>
                <PopoverContent
                    align="start"
                    :side-offset="6"
                    :collision-padding="12"
                    class="workspace-panel ds-modal z-50 flex max-h-[min(22rem,var(--reka-popover-content-available-height))] w-[min(17rem,calc(100vw-1.5rem))] flex-col overflow-hidden font-ui text-(--ds-text) data-[state=open]:animate-in data-[state=open]:fade-in-0 data-[state=open]:zoom-in-95"
                >
                    <label
                        class="m-2 flex h-8 shrink-0 items-center gap-2 rounded-[8px] border border-(--ds-border-strong) bg-(--ds-field) px-2.5"
                    >
                        <Search
                            class="size-3.5 shrink-0 text-(--ds-text-muted)"
                            :stroke-width="1.6"
                        />
                        <span class="sr-only">{{ $t('Tag') }}</span>
                        <input
                            ref="input"
                            v-model="search"
                            maxlength="100"
                            class="min-w-0 grow bg-transparent text-[13px]/4 outline-none placeholder:text-(--ds-text-faint)"
                            :placeholder="
                                allowCreate
                                    ? $t('Find or make a tag')
                                    : $t('Find a tag')
                            "
                            spellcheck="false"
                            autocomplete="off"
                            @keydown.enter.prevent="enter"
                        />
                    </label>
                    <div
                        class="min-h-0 flex-1 overflow-y-auto border-t border-(--ds-divider) p-1.5"
                    >
                        <button
                            v-for="tag in options"
                            :key="tag.id"
                            type="button"
                            role="menuitemcheckbox"
                            :aria-checked="isChosen(tag.name)"
                            :class="row"
                            @click="toggle(tag.name)"
                        >
                            <TagChip
                                :name="tag.name"
                                :color="tag.color"
                                size="sm"
                            />
                            <Check
                                v-if="isChosen(tag.name)"
                                class="ml-auto size-3.5 shrink-0"
                            />
                        </button>
                        <button
                            v-if="typed"
                            type="button"
                            :class="row"
                            @click="toggle(typed)"
                        >
                            <Plus
                                class="size-3.5 shrink-0 text-(--ds-text-muted)"
                                :stroke-width="2"
                            />
                            <span class="truncate">{{
                                $t('Make “:name”', { name: typed })
                            }}</span>
                            <span
                                v-if="scopeOf(typed)"
                                class="ml-auto shrink-0 text-[11.5px] text-(--ds-text-faint)"
                                >{{
                                    $t('one :scope tag', {
                                        scope: scopeOf(typed) ?? '',
                                    })
                                }}</span
                            >
                        </button>
                        <p
                            v-if="!options.length && !typed"
                            class="px-2 py-3 text-[12.5px]/5 text-(--ds-text-muted)"
                        >
                            {{
                                allowCreate
                                    ? $t(
                                          'No tags yet. Type a name to make one.',
                                      )
                                    : $t('No tags match.')
                            }}
                        </p>
                    </div>
                </PopoverContent>
            </PopoverPortal>
        </PopoverRoot>
    </div>
</template>
