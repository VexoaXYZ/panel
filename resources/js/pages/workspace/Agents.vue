<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue';
import AgentComposer from '@/components/agents/AgentComposer.vue';
import AgentStatus from '@/components/agents/AgentStatus.vue';
import { ago, taskPhrase, taskStatus } from '@/components/agents/agentTasks';
import DashButton from '@/components/dash/DashButton.vue';
import DashHeader from '@/components/dash/DashHeader.vue';
import DashTray from '@/components/dash/DashTray.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import type { FilledIconName } from '@/components/icons/filledIcons';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import AiProviders from '@/components/workspace/settings/AiProviders.vue';
import type { AiProvider } from '@/components/workspace/settings/AiProviders.vue';
import { docsUrl } from '@/lib/docs';
import { onWorkspace } from '@/lib/workspaceRoute';
import agentsRoutes from '@/routes/workspace/agents';
import machinesRoutes from '@/routes/workspace/machines';
import settingsRoutes from '@/routes/workspace/settings';
import type { Box } from '@/components/agents/AgentComposer.vue';
import type {
    Hosting,
    StartContext,
    TaskRow,
} from '@/components/agents/agentTasks';
import PlanLock from '@/components/workspace/PlanLock.vue';
import type { Workspace, WorkspaceAccess } from '@/types';

const props = defineProps<{
    workspace: Workspace;
    tasks: TaskRow[];
    boxes: Box[];
    planAllows: boolean;
    twoFactor: boolean;
    context: StartContext | null;
    hosting?: Hosting | null;
}>();

const page = usePage<{
    workspaceAccess: WorkspaceAccess | null;
    docsUrl: string;
    aiKeys?: {
        providers: AiProvider[];
        agentUses: string;
        canManage: boolean;
    };
}>();
const docsBase = computed(() => page.props.docsUrl);
const keysOpen = ref(false);
const canManage = computed(
    () =>
        page.props.workspaceAccess?.permissions.includes('manage-machines') ??
        false,
);

const composer = useTemplateRef<InstanceType<typeof AgentComposer>>('composer');

// Ways in for a first task; each fills the prompt to finish in your words.
const starters = [
    { label: trans('Fix a bug'), prompt: trans('Fix this bug: ') },
    {
        label: trans('Add tests'),
        prompt: trans('Add tests for '),
    },
    {
        label: trans('Find security problems'),
        prompt: trans(
            'Review this repository for security problems. Change nothing. List the most important first, each with the file and line and why it matters.',
        ),
    },
    {
        label: trans('Update dependencies'),
        prompt: trans(
            'Update dependencies with patch and minor releases only, fix anything that breaks, and keep the change small.',
        ),
    },
    {
        label: trans('Explain the code'),
        prompt: trans('Explain how this works, and change nothing: '),
    },
];

const working = computed(
    () => props.tasks.filter((t) => t.status === 'running').length,
);

const queued = computed(
    () => props.tasks.filter((t) => t.status === 'queued').length,
);
const toReview = computed(
    () => props.tasks.filter((t) => t.status === 'review').length,
);
const finished = computed(
    () =>
        props.tasks.filter((t) => ['merged', 'done'].includes(t.status)).length,
);
const failed = computed(
    () => props.tasks.filter((t) => t.status === 'failed').length,
);

const standing = computed(() => {
    if (!props.tasks.length) return trans('No tasks yet. Start one below.');
    if (toReview.value)
        return toReview.value === 1
            ? trans('1 task has a pull request to review.')
            : trans(':count tasks have pull requests to review.', {
                  count: String(toReview.value),
              });
    if (working.value)
        return working.value === 1
            ? trans('1 task is being worked on.')
            : trans(':count tasks are being worked on.', {
                  count: String(working.value),
              });

    return trans('Nothing is running right now.');
});

const figures = computed<
    {
        key: string;
        icon: FilledIconName;
        label: string;
        value: number;
        foot: string;
        dot: string | null;
    }[]
>(() => [
    {
        key: 'working',
        icon: 'activity-fill',
        label: trans('Working'),
        value: working.value,
        foot: queued.value
            ? trans(':count waiting for room', { count: String(queued.value) })
            : trans('None waiting'),
        dot: working.value ? 'bg-status-live' : null,
    },
    {
        key: 'review',
        icon: 'branch-fill',
        label: trans('To review'),
        value: toReview.value,
        foot: trans('Pull requests open'),
        dot: toReview.value ? 'bg-status-pending' : null,
    },
    {
        key: 'finished',
        icon: 'list-checks',
        label: trans('Finished'),
        value: finished.value,
        foot: trans('Merged or done'),
        dot: null,
    },
    {
        key: 'failed',
        icon: 'info-fill',
        label: trans('Failed'),
        value: failed.value,
        foot: failed.value ? trans('Open one to see why') : trans('None'),
        dot: failed.value ? 'bg-status-down' : null,
    },
]);

// What still needs someone first, then the newest.
const order = ['review', 'running', 'queued', 'failed'];
const rows = computed(() =>
    [...props.tasks].sort((a, b) => {
        const rank = (s: string) =>
            order.includes(s) ? order.indexOf(s) : order.length;

        return (
            rank(a.status) - rank(b.status) ||
            (b.updatedAt ?? '').localeCompare(a.updatedAt ?? '')
        );
    }),
);

// The composer stays shut until these are in place. Say which one, with the way to do it:
// a greyed-out box with nothing to press reads as broken.
const blocker = computed<{
    text: string;
    action: string;
    href: string;
} | null>(() => {
    if (!canManage.value || (!props.planAllows && !props.hosting)) return null;
    if (!props.twoFactor)
        return {
            text: trans(
                'Agents can change your code and servers, so starting one needs two-factor sign-in on your account.',
            ),
            action: trans('Turn on two-factor'),
            href: onWorkspace(settingsRoutes.security(props.workspace.slug))
                .url,
        };
    if (!props.boxes.length && !props.hosting)
        return {
            text: trans(
                'Agents run on your own machines. Connect one, then set it up for agents here.',
            ),
            action: trans('Connect a machine'),
            href: onWorkspace(machinesRoutes.index(props.workspace.slug)).url,
        };

    return null;
});

function taskHref(id: number): string {
    return onWorkspace(
        agentsRoutes.show({ workspace: props.workspace.slug, task: id }),
    ).url;
}

const busy = computed(
    () => working.value > 0 || props.tasks.some((t) => t.status === 'queued'),
);

let poll: ReturnType<typeof setInterval> | undefined;
onMounted(() => {
    poll = setInterval(() => {
        if (busy.value && document.visibilityState === 'visible') {
            router.reload({ only: ['tasks'] });
        }
    }, 3000);
});
onBeforeUnmount(() => clearInterval(poll));
</script>

<template>
    <Head :title="$t('Agents')" />

    <DashHeader :crumbs="[{ label: $t('Agents') }]">
        <template #actions>
            <DashButton
                icon="docs-fill"
                :label="$t('What agents can do')"
                :href="docsUrl(docsBase, '/guides/agents')"
                external
                class="max-sm:hidden!"
            />
            <DashButton
                v-if="page.props.aiKeys"
                icon="key-fill"
                :label="$t('AI keys')"
                aria-haspopup="dialog"
                @click="keysOpen = true"
            />
        </template>
    </DashHeader>

    <div class="@container flex min-w-0 flex-col gap-6 px-4 pt-7 pb-8 sm:px-8">
        <div class="flex min-w-0 flex-col gap-1">
            <h1
                class="truncate text-[20px]/7 font-medium tracking-[-0.015em] text-fg-primary"
            >
                {{ $t('Agents') }}
            </h1>
            <p class="text-[13px]/5 tracking-[-0.005em] text-fg-tertiary">
                {{ standing }}
            </p>
        </div>

        <div class="flex min-w-0 flex-col gap-3">
            <DashTray icon="sparkle-fill" :title="$t('Overview')">
                <template #meta>{{ busy ? $t('live') : null }}</template>
                <dl class="grid grid-cols-2 @3xl:grid-cols-4">
                    <div
                        v-for="figure in figures"
                        :key="figure.key"
                        class="flex min-w-0 flex-col border-[#e3e3e3] px-4 py-3.5 @max-3xl:odd:border-r-[0.5px] @3xl:not-last:border-r-[0.5px] dark:border-[#2a2a2a] @max-3xl:[&:nth-child(-n+2)]:border-b-[0.5px]"
                    >
                        <dt
                            class="flex min-w-0 items-center gap-[7px] text-[13px]/5 tracking-[-0.005em] text-fg-secondary"
                        >
                            <FilledIcon
                                :name="figure.icon"
                                :size="14"
                                class="text-fg-muted"
                            />
                            <span class="truncate">{{ figure.label }}</span>
                        </dt>
                        <dd
                            class="mt-2 text-[24px]/8 tracking-[-0.02em] text-fg-primary tabular-nums"
                        >
                            {{ figure.value }}
                        </dd>
                        <dd
                            class="mt-[22px] flex min-w-0 items-center gap-[7px] text-[12px]/4 tracking-[-0.005em] text-fg-muted"
                        >
                            <span
                                v-if="figure.dot"
                                class="size-1.5 shrink-0 rounded-full"
                                :class="figure.dot"
                                aria-hidden="true"
                            />
                            <span class="truncate">{{ figure.foot }}</span>
                        </dd>
                    </div>
                </dl>
            </DashTray>

            <DashTray
                icon="plus-fill"
                :title="$t('New task')"
                panel-class="overflow-visible! p-3 sm:p-4"
            >
                <template #meta>{{
                    hosting
                        ? $t(
                              'Claude Code, Codex or OpenCode, on your machines or ours. Each agent hands back a pull request.',
                          )
                        : $t(
                              'Claude Code, Codex or OpenCode on your own machines. Each agent hands back a pull request.',
                          )
                }}</template>
                <div
                    v-if="blocker"
                    class="mb-3 flex flex-wrap items-center gap-x-4 gap-y-2 rounded-[10px] border-[0.5px] border-edge-control bg-surface-control px-3.5 py-2.5"
                    role="status"
                >
                    <FilledIcon
                        name="lock-fill"
                        :size="14"
                        class="shrink-0 text-status-pending"
                    />
                    <p
                        class="min-w-0 flex-1 basis-64 text-[13px]/5 tracking-[-0.005em] text-fg-secondary"
                    >
                        {{ blocker.text }}
                    </p>
                    <DashButton
                        variant="primary"
                        :label="blocker.action"
                        :href="blocker.href"
                    />
                </div>
                <PlanLock
                    :locked="!planAllows && !hosting"
                    feature="Agents"
                    plan="pro"
                    :description="
                        $t(
                            'Run coding agents on the machines you already pay for, side by side, with a pull request at the end.',
                        )
                    "
                >
                    <AgentComposer
                        ref="composer"
                        class="w-full"
                        :boxes="boxes"
                        :two-factor="twoFactor"
                        :plan-allows="planAllows"
                        :can-manage="canManage"
                        :context="context"
                        :hosting="hosting"
                    />
                </PlanLock>
                <div
                    v-if="!context && canManage"
                    class="mt-3 flex flex-wrap gap-2"
                >
                    <button
                        v-for="s in starters"
                        :key="s.label"
                        type="button"
                        class="flex h-7 cursor-pointer items-center rounded-[7px] border-[0.5px] border-edge-control bg-surface-control px-2.5 text-[12px]/4 font-medium tracking-[-0.005em] text-fg-secondary transition-colors duration-150 hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)"
                        @click="composer?.suggest(s.prompt)"
                    >
                        {{ s.label }}
                    </button>
                </div>
            </DashTray>

            <DashTray icon="history" :title="$t('Tasks')">
                <template #meta>{{
                    tasks.length ? String(tasks.length) : null
                }}</template>
                <ul v-if="rows.length" class="flex flex-col">
                    <li
                        v-for="task in rows"
                        :key="task.id"
                        class="border-edge-row not-last:border-b-[0.5px]"
                    >
                        <Link
                            :href="taskHref(task.id)"
                            prefetch
                            class="flex min-h-[52px] min-w-0 items-center gap-4 px-4 py-2.5 transition-colors hover:bg-surface-hover focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring)"
                        >
                            <span class="flex min-w-0 flex-1 flex-col">
                                <span
                                    class="truncate text-[13px]/5 font-medium tracking-[-0.01em] text-fg-primary"
                                    >{{ task.title }}</span
                                >
                                <span
                                    class="truncate text-[12px]/4 tracking-[-0.005em] text-fg-muted"
                                    >{{
                                        [
                                            task.repo,
                                            task.agentName,
                                            task.machine.name,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')
                                    }}</span
                                >
                            </span>
                            <AgentStatus
                                class="shrink-0 text-[12px]/4 text-fg-secondary"
                                :label="taskPhrase(task)"
                                :tone="taskStatus(task.status).tone"
                                :busy="task.status === 'running'"
                            />
                            <span
                                class="w-[72px] shrink-0 text-right text-[12px]/4 whitespace-nowrap text-fg-muted tabular-nums max-sm:hidden"
                                >{{ ago(task.updatedAt) }}</span
                            >
                            <FilledIcon
                                name="chevron-right"
                                class="shrink-0 text-fg-muted"
                            />
                        </Link>
                    </li>
                </ul>
                <p
                    v-else
                    class="px-4 py-10 text-center text-[13px]/5 text-fg-muted"
                >
                    {{ $t('Your tasks show here.') }}
                </p>
            </DashTray>
        </div>
    </div>

    <Dialog v-model:open="keysOpen">
        <DialogContent
            class="workspace-panel ds-modal gap-0 p-0 font-ui text-(--ds-text) sm:max-w-xl"
        >
            <div class="flex flex-col gap-1 px-5 pt-5 pb-4">
                <DialogTitle class="text-base/6 font-semibold">{{
                    $t('AI keys')
                }}</DialogTitle>
                <DialogDescription
                    class="text-[13px]/5 text-pretty text-(--ds-text-muted)"
                >
                    {{
                        $t(
                            'Agents use your own Anthropic or OpenAI key, so model usage is billed to you, not marked up. Keys are stored encrypted and only handed to the runs that need them.',
                        )
                    }}
                </DialogDescription>
            </div>
            <div class="max-h-[70vh] overflow-y-auto px-5 pb-5">
                <AiProviders
                    v-if="page.props.aiKeys"
                    v-bind="page.props.aiKeys"
                />
            </div>
        </DialogContent>
    </Dialog>
</template>
