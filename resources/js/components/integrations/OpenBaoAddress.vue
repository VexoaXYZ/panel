<script setup lang="ts">
import { useForm, usePage } from '@inertiajs/vue3';
import DashButton from '@/components/dash/DashButton.vue';
import { onWorkspace } from '@/lib/workspaceRoute';
import openBaoAddressRoutes from '@/routes/workspace/integrations/openbao-address';
import type { Workspace } from '@/types';

// Moves an account saved at an http address to https in place, keeping its allowed paths.
const { integrationId } = defineProps<{ integrationId: number }>();
const page = usePage<{ workspace: Workspace }>();
const form = useForm({ url: '', secret: '' });

function save(): void {
    const route = openBaoAddressRoutes.update({
        workspace: page.props.workspace.slug,
        integration: integrationId,
    });
    form.put(onWorkspace(route).url, {
        preserveScroll: true,
        onFinish: () => form.reset('secret'),
    });
}

const field =
    'min-w-0 flex-1 rounded-[7px] border-[0.5px] border-edge-field bg-surface-field px-2.5 py-1 text-[13px]/5 text-fg-primary shadow-field outline-none placeholder:text-fg-faint focus:border-[rgba(51,97,255,0.7)]';
</script>

<template>
    <form class="mt-1.5 flex flex-col gap-1.5" @submit.prevent="save">
        <div class="flex flex-wrap gap-1.5">
            <input
                v-model="form.url"
                spellcheck="false"
                :aria-label="$t('OpenBao address')"
                placeholder="https://bao.example.com:8200"
                :class="field"
            />
            <input
                v-model="form.secret"
                type="password"
                autocomplete="off"
                :aria-label="$t('AppRole secret ID or token')"
                :placeholder="$t('Paste the secret ID or token')"
                :class="field"
            />
            <DashButton
                type="submit"
                size="sm"
                :label="$t('Check and save')"
                :loading="form.processing"
            />
        </div>
        <span
            v-if="form.errors.url || form.errors.secret"
            class="text-[12px]/4 text-status-down"
            role="alert"
            >{{ form.errors.url ?? form.errors.secret }}</span
        >
    </form>
</template>
