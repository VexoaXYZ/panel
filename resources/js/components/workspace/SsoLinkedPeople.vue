<script setup lang="ts">
import { workspacePath } from '@/lib/workspaceRoute';
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { timeAgo } from '@/lib/timeAgo';
import AppButton from '@/components/workspace/AppButton.vue';
import type { SsoConnection, SsoIdentity } from './sso';

defineProps<{ connection: SsoConnection }>();

function unlink(identity: SsoIdentity): void {
    if (
        !window.confirm(
            trans(
                'Unlink :name? Their next SSO sign-in links their account again, by email. They stay in the workspace.',
                { name: identity.name },
            ),
        )
    )
        return;
    router.delete(workspacePath(`/settings/sso/identities/${identity.id}`), {
        preserveScroll: true,
    });
}
</script>

<template>
    <div class="flex flex-col gap-2">
        <span class="text-[12.5px]/4 text-(--ds-text-muted)">
            {{
                connection.members === 1
                    ? $t('1 person linked')
                    : $t(':count people linked', {
                          count: String(connection.members),
                      })
            }}
        </span>
        <ul
            v-if="connection.identities.length"
            class="flex max-h-56 flex-col divide-y divide-(--ds-divider) overflow-y-auto rounded-lg border border-(--ds-border)"
        >
            <li
                v-for="identity in connection.identities"
                :key="identity.id"
                class="flex items-center gap-3 px-3.5 py-2"
            >
                <div class="flex min-w-0 grow flex-col">
                    <span class="truncate text-[13px]/5">{{
                        identity.name
                    }}</span>
                    <span
                        class="truncate font-ui-mono text-[11.5px]/4 text-(--ds-text-faint)"
                        >{{ identity.email }} ·
                        {{ timeAgo(identity.lastLoginAt) }}</span
                    >
                </div>
                <AppButton
                    v-if="identity.canUnlink"
                    size="xs"
                    variant="quiet"
                    @click="unlink(identity)"
                >
                    {{ $t('Unlink') }}
                </AppButton>
            </li>
        </ul>
    </div>
</template>
