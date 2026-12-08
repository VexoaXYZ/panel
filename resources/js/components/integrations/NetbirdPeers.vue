<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import DashTray from '@/components/dash/DashTray.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import type { NetbirdAccount } from '@/components/integrations/netbird';
import { timeAgo } from '@/lib/timeAgo';
import { workspacePath } from '@/lib/workspaceRoute';

const { account } = defineProps<{
    account: NetbirdAccount | undefined;
}>();

type Filter = 'all' | 'machines' | 'other';

const filter = ref<Filter>('all');
const peers = computed(() => account?.peers ?? []);
const linked = computed(() => peers.value.filter((peer) => peer.machine));
const shown = computed(() =>
    filter.value === 'machines'
        ? linked.value
        : filter.value === 'other'
          ? peers.value.filter((peer) => !peer.machine)
          : peers.value,
);
const pills = computed(() => [
    { value: 'all' as const, label: trans('All'), count: peers.value.length },
    {
        value: 'machines' as const,
        label: trans('Machines'),
        count: linked.value.length,
    },
    {
        value: 'other' as const,
        label: trans('Not in ServerOS'),
        count: peers.value.length - linked.value.length,
    },
]);
const meta = computed(() =>
    peers.value.length === 1
        ? trans('1 peer')
        : trans(':count peers', { count: String(peers.value.length) }),
);
</script>

<template>
    <DashTray
        icon="globe-fill"
        :title="$t('Peers')"
        :meta="meta"
        panel-class="py-0.5"
    >
        <template #actions>
            <FilterPills
                v-if="account && peers.length"
                v-model="filter"
                :options="pills"
                :label="$t('Show')"
                class="max-sm:hidden"
            />
        </template>

        <div
            v-if="account === undefined"
            class="flex flex-col"
            role="status"
            :aria-label="$t('Loading peers')"
        >
            <div
                v-for="n in 3"
                :key="n"
                class="flex items-center gap-3 border-t-[0.5px] border-edge-tray-panel px-3.5 py-3 first:border-t-0"
            >
                <span
                    class="h-3 w-28 animate-pulse rounded bg-surface-badge motion-reduce:animate-none"
                />
                <span
                    class="h-3 w-44 animate-pulse rounded bg-surface-badge motion-reduce:animate-none"
                />
            </div>
        </div>
        <template v-else>
            <p
                v-if="account.error"
                class="border-b-[0.5px] border-edge-tray-panel px-3.5 py-2.5 text-[12.5px]/[18px] text-status-down"
                role="alert"
            >
                {{ account.error }}
                {{ $t('This is the list from the last time it worked.') }}
            </p>
            <DashTable
                v-if="shown.length"
                class="border-t-[0.5px] border-edge-tray-panel first:border-t-0"
            >
                <template #head>
                    <DashTh icon="globe-fill" fill first>{{
                        $t('Peer')
                    }}</DashTh>
                    <DashTh
                        icon="code-fill"
                        :width="150"
                        class="max-md:hidden"
                        >{{ $t('Address') }}</DashTh
                    >
                    <DashTh
                        icon="machines-fill"
                        :width="170"
                        class="border-r-0!"
                        >{{ $t('Machine') }}</DashTh
                    >
                </template>
                <DashTr v-for="peer in shown" :key="peer.id">
                    <DashTd first :height="52">
                        <span class="flex min-w-0 items-center gap-2">
                            <span
                                class="size-1.5 shrink-0 rounded-full"
                                :class="
                                    peer.online
                                        ? 'bg-status-live'
                                        : 'bg-status-stopped'
                                "
                                :title="
                                    peer.online
                                        ? $t('Connected')
                                        : $t('Not connected')
                                "
                            />
                            <span class="sr-only">{{
                                peer.online
                                    ? $t('Connected')
                                    : $t('Not connected')
                            }}</span>
                            <span class="flex min-w-0 flex-col">
                                <span
                                    class="truncate text-[13px]/5 font-medium tracking-[-0.01em] text-fg-primary"
                                    >{{ peer.hostname || peer.name }}</span
                                >
                                <span
                                    class="truncate text-[12px]/4 text-fg-muted"
                                    >{{
                                        [
                                            peer.name,
                                            peer.os,
                                            peer.online
                                                ? null
                                                : peer.lastSeen
                                                  ? $t('seen :when', {
                                                        when: timeAgo(
                                                            peer.lastSeen,
                                                        ),
                                                    })
                                                  : null,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')
                                    }}</span
                                >
                                <span
                                    class="font-ui-mono text-[11.5px]/4 text-fg-tertiary md:hidden"
                                    >{{ peer.address ?? '–' }}</span
                                >
                            </span>
                        </span>
                    </DashTd>
                    <DashTd class="max-md:hidden">
                        <span
                            class="truncate font-ui-mono text-[11.5px]/4 text-fg-tertiary"
                            >{{ peer.address ?? '–' }}</span
                        >
                    </DashTd>
                    <DashTd class="border-r-0!">
                        <span class="flex w-full justify-end">
                            <Link
                                v-if="peer.machine"
                                :href="workspacePath(peer.machine.href)"
                                class="flex max-w-full items-center gap-1.5 rounded-[6px] px-1.5 py-0.5 text-[13px]/5 text-fg-secondary hover:bg-surface-hover hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                                :title="
                                    $t('This is :machine', {
                                        machine: peer.machine.name,
                                    })
                                "
                            >
                                <FilledIcon
                                    name="machines-fill"
                                    :size="14"
                                    class="text-fg-muted"
                                />
                                <span class="truncate">{{
                                    peer.machine.name
                                }}</span>
                                <FilledIcon
                                    name="chevron-right"
                                    :size="13"
                                    class="text-fg-muted"
                                />
                            </Link>
                            <span v-else class="text-[12px]/4 text-fg-muted">{{
                                $t('Not in ServerOS')
                            }}</span>
                        </span>
                    </DashTd>
                </DashTr>
            </DashTable>
            <p v-else class="px-3.5 py-3 text-[13px]/5 text-fg-muted">
                {{
                    peers.length
                        ? $t('Nothing here with this filter.')
                        : $t('No peers on this account yet.')
                }}
            </p>
        </template>
    </DashTray>
</template>
