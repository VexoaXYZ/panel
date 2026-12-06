<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { ChevronRight, KeyRound } from '@lucide/vue';

defineProps<{
    workspace: string;
    connections: { name: string; url: string }[];
}>();

defineOptions({
    layout: {
        title: '',
    },
});
</script>

<template>
    <Head :title="$t('Sign in with SSO')" />

    <div class="flex flex-col gap-5">
        <div class="flex flex-col gap-1.5 text-center">
            <h2 class="text-[15px]/5 font-medium text-(--ds-text)">
                {{ $t('Sign in to :workspace', { workspace }) }}
            </h2>
            <p class="text-[13px]/5 text-(--ds-text-muted)">
                {{ $t('Pick the account your company gave you.') }}
            </p>
        </div>

        <div class="ds-tile ds-tile-rows flex flex-col">
            <a
                v-for="connection in connections"
                :key="connection.url"
                :href="connection.url"
                class="ds-tile-row flex items-center gap-3 px-4 py-3 text-[13.5px]/5 text-(--ds-text) hover:bg-(--ds-hover)"
            >
                <KeyRound
                    class="size-4 shrink-0 text-(--ds-text-muted)"
                    :stroke-width="1.75"
                />
                <span class="grow">{{ connection.name }}</span>
                <ChevronRight
                    class="size-3.5 text-(--ds-text-faint)"
                    :stroke-width="1.75"
                />
            </a>
        </div>
    </div>
</template>
