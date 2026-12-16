<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import type { AgentRun, Run, UndoOption } from '@/components/workflows/kinds';
import { toast } from '@/lib/toast';
import { workspacePath } from '@/lib/workspaceRoute';

const props = defineProps<{
    run: Run & { agent: AgentRun };
    workflowId: number;
    canManage: boolean;
    twoFactor: boolean;
}>();

const declining = ref(false);
const why = ref('');
const busy = ref(false);

const kindLabel: Record<AgentRun['kind'], string> = {
    mcp: trans('MCP client'),
    api: trans('API key'),
    assistant: trans('Ask AI'),
    fixes: trans('Fixes agent'),
    task: trans('Coding agent'),
};

const approval = computed(() => props.run.agent.approval);
const pending = computed(
    () => props.run.state === 'approval' && approval.value?.state === 'pending',
);

const expires = computed(() => {
    const at = props.run.agent.expiresAt;
    if (!at) return null;

    return new Date(at).toLocaleString(undefined, {
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
});

const decided = computed(() => {
    const a = approval.value;
    if (!a || a.state === 'pending') return null;
    if (a.state === 'approved')
        return trans('Approved by :name', { name: a.by ?? '' });
    if (a.state === 'expired')
        return trans('Nobody approved it in time, so it didn’t run.');

    return a.why
        ? trans('Declined by :name: :why', { name: a.by ?? '', why: a.why })
        : trans('Declined by :name', { name: a.by ?? '' });
});

const confirming = ref<string | null>(null);

function undoKey(option: UndoOption): string {
    return `${option.node}:${option.kind}`;
}

function undoLabel(option: UndoOption): string {
    switch (option.kind) {
        case 'start':
            return trans('Start it again');
        case 'stop':
            return trans('Stop it again');
        case 'restore':
            return trans('Restore the snapshot');
        default:
            return trans('Go back to :commit', { commit: option.commit ?? '' });
    }
}

function undo(option: UndoOption): void {
    if (option.kind === 'restore' && confirming.value !== undoKey(option)) {
        confirming.value = undoKey(option);

        return;
    }
    busy.value = true;
    router.post(
        workspacePath(
            `/workflows/${props.workflowId}/runs/${props.run.id}/undo/${option.node}`,
        ),
        { kind: option.kind, confirm: option.kind === 'restore' },
        {
            preserveScroll: true,
            onError: (errors) =>
                toast.error(
                    Object.values(errors)[0] ?? trans('Couldn’t undo it.'),
                ),
            onFinish: () => {
                busy.value = false;
                confirming.value = null;
            },
        },
    );
}

function post(action: 'approve' | 'decline'): void {
    busy.value = true;
    router.post(
        workspacePath(
            `/workflows/${props.workflowId}/runs/${props.run.id}/${action}`,
        ),
        action === 'decline' ? { why: why.value.trim() || null } : {},
        {
            preserveScroll: true,
            onSuccess: () => {
                declining.value = false;
                toast.success(
                    action === 'approve'
                        ? trans('Approved. It’s running now.')
                        : trans('Declined. Nothing ran.'),
                );
            },
            onError: (errors) =>
                toast.error(
                    Object.values(errors)[0] ?? trans('Couldn’t do that.'),
                ),
            onFinish: () => (busy.value = false),
        },
    );
}
</script>

<template>
    <section
        class="flex flex-col gap-2.5 text-[13px]/5"
        :aria-label="$t('Agent run')"
    >
        <div class="flex flex-col gap-0.5">
            <span class="font-medium text-fg-primary">{{
                pending
                    ? $t(':agent asked to run this', { agent: run.agent.name })
                    : $t('Started by :agent', { agent: run.agent.name })
            }}</span>
            <span class="text-[12px]/4 text-fg-tertiary">{{
                kindLabel[run.agent.kind] ?? run.agent.kind
            }}</span>
        </div>
        <p
            v-if="run.agent.reason"
            class="rounded-[8px] bg-surface-tile px-2.5 py-2 text-fg-secondary"
        >
            “{{ run.agent.reason }}”
        </p>

        <template v-if="pending">
            <div class="flex flex-col gap-1">
                <span class="text-[12px]/4 text-fg-tertiary">{{
                    $t('It will run these steps:')
                }}</span>
                <ol class="flex flex-col gap-0.5">
                    <li
                        v-for="(step, i) in run.agent.steps"
                        :key="step.id"
                        class="flex items-baseline gap-2"
                    >
                        <span class="text-[12px]/4 text-fg-faint tabular-nums"
                            >{{ i + 1 }}.</span
                        >
                        <span class="text-fg-primary">{{
                            $t(step.title)
                        }}</span>
                        <span
                            v-if="step.destructive"
                            class="text-[12px]/4 text-status-pending"
                            >{{ $t('stops or replaces things') }}</span
                        >
                    </li>
                </ol>
            </div>
            <span v-if="expires" class="text-[12px]/4 text-fg-faint">{{
                $t('Waits until :when, then expires.', { when: expires })
            }}</span>
            <template v-if="canManage">
                <div v-if="declining" class="flex flex-col gap-2">
                    <label class="dash-field">
                        <span class="sr-only">{{ $t('Why (optional)') }}</span>
                        <input
                            v-model="why"
                            maxlength="500"
                            :placeholder="$t('Why (optional)')"
                            class="h-full w-full bg-transparent px-2.5 text-[13px]/5 text-fg-primary outline-none"
                        />
                    </label>
                    <div class="flex gap-2">
                        <DashButton
                            size="sm"
                            :label="$t('Back')"
                            @click="declining = false"
                        />
                        <DashButton
                            size="sm"
                            variant="danger"
                            :loading="busy"
                            :label="$t('Decline')"
                            @click="post('decline')"
                        />
                    </div>
                </div>
                <div v-else class="flex flex-wrap gap-2">
                    <DashButton
                        size="sm"
                        variant="primary"
                        :loading="busy"
                        :disabled="!twoFactor"
                        :label="$t('Approve and run')"
                        @click="post('approve')"
                    />
                    <DashButton
                        size="sm"
                        :label="$t('Decline')"
                        @click="declining = true"
                    />
                </div>
                <span
                    v-if="!twoFactor"
                    class="text-[12px]/4 text-fg-tertiary"
                    >{{
                        $t(
                            'Turn on two-factor authentication to approve an agent’s run.',
                        )
                    }}</span
                >
            </template>
        </template>
        <span v-else-if="decided" class="text-[12px]/4 text-fg-tertiary">{{
            decided
        }}</span>

        <div
            v-if="canManage && run.undo?.length"
            class="flex flex-col gap-1.5 border-t-[0.5px] border-edge pt-2.5"
        >
            <span class="text-[12px]/4 text-fg-tertiary">{{
                $t('Undo what it did')
            }}</span>
            <div
                v-for="option in run.undo"
                :key="undoKey(option)"
                class="flex flex-col gap-1.5"
            >
                <div class="flex items-center gap-2">
                    <span class="min-w-0 flex-1 truncate text-fg-secondary">{{
                        $t(option.title)
                    }}</span>
                    <DashButton
                        size="sm"
                        :variant="
                            confirming === undoKey(option)
                                ? 'danger'
                                : 'secondary'
                        "
                        :disabled="busy || !twoFactor"
                        :label="
                            confirming === undoKey(option)
                                ? $t('Restore')
                                : undoLabel(option)
                        "
                        @click="undo(option)"
                    />
                </div>
                <span
                    v-if="confirming === undoKey(option)"
                    class="text-[12px]/4 text-status-pending"
                    >{{
                        $t(
                            'This puts back the data as it was just before this step. Anything written since is lost.',
                        )
                    }}</span
                >
            </div>
            <span v-if="!twoFactor" class="text-[12px]/4 text-fg-tertiary">{{
                $t(
                    'Turn on two-factor authentication to undo an agent’s steps.',
                )
            }}</span>
        </div>
    </section>
</template>
