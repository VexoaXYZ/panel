<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import type { DeployRow } from '@/components/apps/appTypes';
import { rowStatus, triggerLabel } from '@/components/apps/appTypes';
import DashTray from '@/components/dash/DashTray.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import { timeAgo } from '@/lib/timeAgo';
import { workspacePath } from '@/lib/workspaceRoute';

export type HomeDeploy = Pick<
    DeployRow,
    'id' | 'kind' | 'state' | 'trigger' | 'by' | 'createdAt'
> & {
    name: string;
    machine: string;
    href: string;
};

defineProps<{ deploys: HomeDeploy[] }>();
</script>

<template>
    <DashTray icon="history" :title="$t('Recent deploys')">
        <ol v-if="deploys.length" class="divide-y divide-edge">
            <li v-for="deploy in deploys" :key="deploy.id">
                <Link
                    :href="workspacePath(deploy.href)"
                    class="flex items-center gap-3 px-4 py-3 text-[13px]/5 hover:bg-surface-hover"
                >
                    <div class="min-w-0 grow">
                        <div class="truncate font-medium">
                            {{ deploy.name }}
                        </div>
                        <div class="truncate text-fg-muted">
                            {{ deploy.machine }} ·
                            {{ triggerLabel(deploy.trigger) }}
                            <template v-if="deploy.by">
                                · {{ deploy.by }}</template
                            >
                        </div>
                    </div>
                    <div
                        class="flex shrink-0 flex-col items-end gap-1 @xl:flex-row @xl:items-center @xl:gap-4"
                    >
                        <StatusBadge v-bind="rowStatus(deploy)" />
                        <span
                            class="text-[12px] text-fg-muted @xl:w-28 @xl:text-right"
                        >
                            {{ timeAgo(deploy.createdAt) }}
                        </span>
                    </div>
                </Link>
            </li>
        </ol>
        <p v-else class="px-4 py-10 text-center text-[13px]/5 text-fg-muted">
            {{ $t('No deploys yet.') }}
        </p>
    </DashTray>
</template>
