<script setup lang="ts">
import { useMediaQuery } from '@vueuse/core';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { fieldErrors, sendJson } from '@/components/apps/appTypes';
import DashButton from '@/components/dash/DashButton.vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import DashTray from '@/components/dash/DashTray.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import type { DashStatus } from '@/components/dash/StatusBadge.vue';
import SettingsRow from '@/components/machines/settings/SettingsRow.vue';
import { describe, errorMessage } from '@/lib/errors';
import { timeAgo } from '@/lib/timeAgo';
import { toast } from '@/lib/toast';
import { onWorkspace } from '@/lib/workspaceRoute';
import appsRoutes from '@/routes/workspace/apps';

type Mode = 'off' | 'manual' | 'auto';

type ScalingEvent = {
    id: number;
    action: 'up' | 'down' | 'manual' | 'hold' | 'refused';
    from: number;
    to: number;
    reason: string;
    cpu: number | null;
    repeats: number;
    jobId: string | null;
    jobState: string | null;
    jobError: string | null;
    by: string | null;
    at: string | null;
    lastAt: string | null;
};

type Scaling = {
    setting: {
        mode: Mode;
        replicas: number;
        min: number;
        max: number;
        cpuTarget: number;
        nodes: number[];
    };
    running: number;
    seen: number;
    unavailable: string | null;
    pending: { id: string; replicas: number | null; state: string } | null;
    fits: number | null;
    perCopyMb: number;
    cpu: number | null;
    max: number;
    events: ScalingEvent[];
    here: number;
    changing: boolean;
    // Sent only once copies can run on other machines.
    inProject?: boolean;
    nodes?: {
        id: number;
        name: string;
        usable: boolean;
        reason: string | null;
        copies: number;
        state: string | null;
        error: string | null;
    }[];
};

const props = defineProps<{
    service: string;
    workspaceSlug: string;
    machineId: number;
    machineName: string;
    canManage: boolean;
    online: boolean;
}>();

const emit = defineEmits<{ log: [jobId: string, title: string] }>();

const narrow = useMediaQuery('(max-width: 639px)');

const args = computed(() => ({
    workspace: props.workspaceSlug,
    machine: props.machineId,
    service: props.service,
}));

// Declared before the watches that read them.
const state = ref<Scaling | null>(null);
const loadError = ref<string | null>(null);
const mode = ref<Mode>('off');
const replicas = ref(2);
const min = ref(1);
const max = ref(4);
const cpuTarget = ref(70);
const nodes = ref<number[]>([]);
const saving = ref(false);
const errors = ref<Record<string, string>>({});
let timer: ReturnType<typeof setTimeout> | undefined;
// Gone once the tab closes, so nothing schedules another load.
let active = true;
// Counts saves, so a load that started before one is thrown away.
let saves = 0;

function fill(next: Scaling): void {
    state.value = next;
    mode.value = next.setting.mode;
    replicas.value =
        next.setting.mode === 'manual'
            ? next.setting.replicas
            : Math.max(2, next.running);
    min.value = next.setting.min;
    max.value = next.setting.max;
    cpuTarget.value = next.setting.cpuTarget;
    nodes.value = [...next.setting.nodes];
}

async function load(refill = false): Promise<void> {
    const savesBefore = saves;
    try {
        const answer = await sendJson(
            onWorkspace(appsRoutes.scaling.show(args.value)).url,
            'GET',
        );
        if (!answer.ok) {
            loadError.value = describe(answer.status, answer.body);

            return;
        }
        if (saves !== savesBefore || !active) return;
        loadError.value = null;
        const next = answer.body as unknown as Scaling;
        // A form nobody has touched follows what's saved.
        if (refill || !state.value || !dirty.value) fill(next);
        else state.value = next;
    } catch (cause) {
        loadError.value = errorMessage(cause);
    } finally {
        schedule();
    }
}

// Every few seconds while a change is being made, every half minute
// otherwise, for the autoscaler's decisions.
function schedule(): void {
    clearTimeout(timer);
    if (!active) return;
    timer = setTimeout(() => load(), state.value?.pending ? 3000 : 30000);
}

onMounted(() => load(true));
onBeforeUnmount(() => {
    active = false;
    clearTimeout(timer);
});
watch(args, () => load(true));

const modes = computed(() => [
    { value: 'off' as Mode, label: trans('Off') },
    { value: 'manual' as Mode, label: trans('By hand') },
    { value: 'auto' as Mode, label: trans('Automatic') },
]);

const sameNodes = (a: number[], b: number[]) =>
    a.length === b.length &&
    [...a].sort().every((id, i) => id === [...b].sort()[i]);

const dirty = computed(() => {
    const s = state.value?.setting;
    if (!s) return false;
    if (mode.value !== s.mode) return true;
    if (
        mode.value !== 'off' &&
        state.value?.nodes &&
        !sameNodes(nodes.value, s.nodes)
    )
        return true;
    if (mode.value === 'manual') return replicas.value !== s.replicas;
    if (mode.value === 'auto')
        return (
            min.value !== s.min ||
            max.value !== s.max ||
            cpuTarget.value !== s.cpuTarget
        );

    return false;
});

const blocked = computed(
    () => !!state.value?.unavailable && mode.value !== 'off',
);

async function save(): Promise<void> {
    if (!state.value || saving.value) return;
    saving.value = true;
    errors.value = {};
    try {
        const body: Record<string, unknown> = { mode: mode.value };
        if (mode.value !== 'off' && state.value?.nodes)
            body.nodes = nodes.value;
        if (mode.value === 'manual') body.replicas = replicas.value;
        if (mode.value === 'auto') {
            body.min = min.value;
            body.max = max.value;
            body.cpu_target = cpuTarget.value;
        }
        const answer = await sendJson(
            onWorkspace(appsRoutes.scaling.update(args.value)).url,
            'PUT',
            body,
        );
        if (answer.ok) {
            saves++;
            loadError.value = null;
            fill(answer.body as unknown as Scaling);
            toast.success(
                answer.body.jobId
                    ? trans('Changing how many copies :app runs.', {
                          app: props.service,
                      })
                    : trans('Saved.'),
            );
            schedule();

            return;
        }
        if (answer.status === 422) {
            errors.value = fieldErrors(answer.body);

            return;
        }
        toast.error(describe(answer.status, answer.body));
    } catch (cause) {
        toast.error(errorMessage(cause));
    } finally {
        saving.value = false;
    }
}

function copies(n: number): string {
    return n === 1
        ? trans('1 copy')
        : trans(':count copies', { count: String(n) });
}

const summary = computed(() => {
    const s = state.value;
    if (!s) return null;
    const elsewhere = (s.nodes ?? []).filter((n) => n.copies > 0);
    // Whole sentences, so each language can order its words.
    const where = (count: number, machine: string): string =>
        count === 1
            ? trans('1 copy runs on :machine.', { machine })
            : trans(':count copies run on :machine.', {
                  count: String(count),
                  machine,
              });
    const parts = elsewhere.length
        ? [
              trans(':app runs as :copies on :count machines.', {
                  app: props.service,
                  copies: copies(s.running),
                  count: String(elsewhere.length + 1),
              }),
              where(s.here, props.machineName),
              ...elsewhere.map((n) => where(n.copies, n.name)),
          ]
        : [
              trans(':app runs as :copies on :machine.', {
                  app: props.service,
                  copies: copies(s.running),
                  machine: props.machineName,
              }),
          ];
    if (s.cpu !== null)
        parts.push(
            trans('Each uses :cpu% of its CPU.', { cpu: String(s.cpu) }),
        );
    if (s.fits !== null)
        parts.push(
            s.fits === 0
                ? trans('There’s no memory for another copy.')
                : trans('Memory for :count more, at about :mb MB each.', {
                      count: String(s.fits),
                      mb: String(s.perCopyMb),
                  }),
        );

    return parts.join(' ');
});

function eventStatus(event: ScalingEvent): {
    status: DashStatus;
    label: string;
} {
    if (event.jobState === 'queued' || event.jobState === 'running')
        return { status: 'deploying', label: trans('Changing') };
    if (event.jobState && event.jobState !== 'succeeded')
        return { status: 'down', label: trans('Failed') };
    switch (event.action) {
        case 'up':
            return { status: 'live', label: trans('Scaled up') };
        case 'down':
            return { status: 'live', label: trans('Scaled down') };
        case 'manual':
            return { status: 'live', label: trans('Changed') };
        case 'refused':
            return { status: 'down', label: trans('Can’t scale') };
        default:
            return { status: 'pending', label: trans('Held steady') };
    }
}
</script>

<template>
    <DashTray icon="layers-fill" :title="$t('Copies')">
        <div class="flex flex-col px-[18px] pt-1 pb-1">
            <p
                v-if="summary"
                class="border-b-[0.5px] border-edge-tabs pt-1 pb-2.5 text-[12.5px]/[18px] text-fg-secondary"
            >
                {{ summary }}
            </p>
            <p
                v-if="loadError"
                class="py-3 text-[12.5px]/[18px] text-status-down"
            >
                {{ loadError }}
            </p>
            <template v-else-if="state">
                <SettingsRow
                    :label="$t('Scaling')"
                    :hint="
                        mode === 'off'
                            ? $t('One copy of the app runs, as usual.')
                            : mode === 'manual'
                              ? $t(
                                    'Runs as many copies as you set. The proxy shares requests between them.',
                                )
                              : $t(
                                    'Adds copies when CPU is high and takes them away, one at a time, when it’s been low for ten minutes.',
                                )
                    "
                    :error="errors.scaling"
                    :stack="narrow"
                >
                    <FilterPills
                        v-model="mode"
                        :options="modes"
                        :label="$t('Scaling')"
                        :inert="saving || !canManage || undefined"
                        :class="{ 'opacity-60': saving || !canManage }"
                    />
                </SettingsRow>

                <p
                    v-if="blocked"
                    class="border-b-[0.5px] border-edge-tabs py-2.5 text-[12.5px]/[18px] text-fg-secondary"
                >
                    {{ state.unavailable }}
                </p>

                <SettingsRow
                    v-if="mode === 'manual'"
                    :label="$t('Copies')"
                    :hint="
                        $t('Between 1 and :max.', { max: String(state.max) })
                    "
                    label-for="app-scaling-replicas"
                    :error="errors.replicas"
                    :stack="narrow"
                >
                    <div class="dash-field w-[96px]">
                        <input
                            id="app-scaling-replicas"
                            v-model.number="replicas"
                            type="number"
                            min="1"
                            :max="state.max"
                            class="font-ui-mono text-[12.5px]"
                            :disabled="!canManage || saving || blocked"
                        />
                    </div>
                </SettingsRow>

                <SettingsRow
                    v-if="mode !== 'off' && state.nodes"
                    :label="$t('Other machines')"
                    :hint="
                        !state.inProject
                            ? $t(
                                  'Copies on other machines share a project’s private network. Add the app to a project to use them.',
                              )
                            : state.nodes.length
                              ? $t(
                                    'Copies can also run on these machines of its project, which :machine’s proxy reaches over the private network. Its own machine keeps the domain.',
                                    { machine: machineName },
                                )
                              : $t(
                                    'The project has no other machine whose private network is up.',
                                )
                    "
                    :error="errors.nodes"
                    :stack="true"
                >
                    <div
                        v-if="state.nodes.length"
                        class="flex flex-col gap-1.5"
                    >
                        <p class="text-[12px]/[17px] text-fg-muted">
                            {{
                                $t(
                                    'Copies don’t share files saved on their machine or sessions kept in memory. Keep uploads in object storage and sessions in a database or Redis.',
                                )
                            }}
                        </p>
                        <label
                            v-for="node in state.nodes"
                            :key="node.id"
                            class="flex items-center gap-2 text-[12.5px]/[18px] text-fg-primary"
                        >
                            <input
                                v-model="nodes"
                                type="checkbox"
                                :value="node.id"
                                :disabled="
                                    !canManage ||
                                    saving ||
                                    blocked ||
                                    (!node.usable && !nodes.includes(node.id))
                                "
                            />
                            <span>{{ node.name }}</span>
                            <span class="text-fg-muted">{{
                                node.copies
                                    ? copies(node.copies)
                                    : (node.reason ?? '')
                            }}</span>
                            <span
                                v-if="node.state && node.state !== 'serving'"
                                class="text-fg-muted"
                                :class="{
                                    'text-status-down': [
                                        'failed',
                                        'lost',
                                    ].includes(node.state),
                                }"
                                :title="node.error ?? undefined"
                                >{{
                                    ['failed', 'lost'].includes(node.state)
                                        ? $t('not serving')
                                        : $t('changing')
                                }}</span
                            >
                        </label>
                    </div>
                </SettingsRow>

                <template v-if="mode === 'auto'">
                    <SettingsRow
                        :label="$t('Fewest and most copies')"
                        :hint="$t('It never goes outside these.')"
                        :error="errors.min ?? errors.max"
                        :stack="narrow"
                    >
                        <div class="flex items-center gap-2">
                            <div class="dash-field w-[72px]">
                                <input
                                    v-model.number="min"
                                    type="number"
                                    min="1"
                                    :max="state.max"
                                    :aria-label="$t('Fewest copies')"
                                    class="font-ui-mono text-[12.5px]"
                                    :disabled="!canManage || saving || blocked"
                                />
                            </div>
                            <span class="text-[12.5px] text-fg-muted">{{
                                $t('to')
                            }}</span>
                            <div class="dash-field w-[72px]">
                                <input
                                    v-model.number="max"
                                    type="number"
                                    min="1"
                                    :max="state.max"
                                    :aria-label="$t('Most copies')"
                                    class="font-ui-mono text-[12.5px]"
                                    :disabled="!canManage || saving || blocked"
                                />
                            </div>
                        </div>
                    </SettingsRow>
                    <SettingsRow
                        :label="$t('CPU to aim for')"
                        :hint="
                            $t(
                                'Each copy’s share of the CPU it may use: its limit, or one CPU without one.',
                            )
                        "
                        label-for="app-scaling-target"
                        :error="errors.cpu_target"
                        :stack="narrow"
                    >
                        <div class="flex items-center gap-2">
                            <div class="dash-field w-[72px]">
                                <input
                                    id="app-scaling-target"
                                    v-model.number="cpuTarget"
                                    type="number"
                                    min="20"
                                    max="95"
                                    class="font-ui-mono text-[12.5px]"
                                    :disabled="!canManage || saving || blocked"
                                />
                            </div>
                            <span class="text-[12.5px] text-fg-muted">%</span>
                        </div>
                    </SettingsRow>
                </template>

                <div
                    v-if="canManage"
                    class="flex items-center justify-end gap-2 py-2.5"
                >
                    <span
                        v-if="state.pending"
                        class="mr-auto text-[12.5px]/[18px] text-fg-secondary"
                        >{{
                            $t('Changing to :copies…', {
                                copies: copies(
                                    state.pending.replicas ?? state.running,
                                ),
                            })
                        }}</span
                    >
                    <DashButton
                        size="sm"
                        variant="primary"
                        :label="$t('Save')"
                        :loading="saving"
                        :disabled="!dirty || blocked || !online"
                        @click="save"
                    />
                </div>
            </template>
            <p v-else class="py-3 text-[12.5px]/[18px] text-fg-muted">
                {{ $t('Loading…') }}
            </p>
        </div>
    </DashTray>

    <DashTray v-if="state" icon="history" :title="$t('Scaling log')">
        <p
            v-if="!state.events.length"
            class="px-[18px] pt-1 pb-3 text-[12.5px]/[18px] text-fg-muted"
        >
            {{
                $t(
                    'Every change to the app’s copies, and each time auto-scaling held steady, shows here with why.',
                )
            }}
        </p>
        <DashTable v-else class="border-t-[0.5px] border-edge-row">
            <template #head>
                <DashTh icon="activity-fill" :width="150" first>{{
                    $t('Decision')
                }}</DashTh>
                <DashTh icon="layers-fill" :width="110">{{
                    $t('Copies')
                }}</DashTh>
                <DashTh icon="info-fill" fill>{{ $t('Why') }}</DashTh>
                <DashTh icon="history" :width="150" class="border-r-0!">{{
                    $t('When')
                }}</DashTh>
            </template>
            <DashTr v-for="event in state.events" :key="event.id">
                <DashTd first :height="52">
                    <button
                        v-if="event.jobId"
                        type="button"
                        class="flex cursor-pointer items-center rounded-md focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                        :title="$t('Open its log')"
                        @click="
                            emit(
                                'log',
                                event.jobId,
                                $t('Scaling :app', { app: service }),
                            )
                        "
                    >
                        <StatusBadge v-bind="eventStatus(event)" />
                    </button>
                    <StatusBadge v-else v-bind="eventStatus(event)" />
                </DashTd>
                <DashTd :height="52">
                    <span class="font-ui-mono text-[12px]/4 text-fg-primary">{{
                        event.from === event.to
                            ? event.to
                            : `${event.from} → ${event.to}`
                    }}</span>
                </DashTd>
                <DashTd :height="52">
                    <span class="flex min-w-0 flex-col py-1.5">
                        <span class="text-[12.5px]/[18px] text-fg-primary">{{
                            event.reason
                        }}</span>
                        <span
                            v-if="event.jobError"
                            class="text-[12px]/4 text-status-down"
                            >{{ event.jobError }}</span
                        >
                        <span
                            v-else-if="event.by"
                            class="text-[12px]/4 text-fg-muted"
                            >{{ $t('By :name', { name: event.by }) }}</span
                        >
                    </span>
                </DashTd>
                <DashTd :height="52">
                    <span class="flex flex-col">
                        <span class="text-[12px]/4 text-fg-secondary">{{
                            event.at ? timeAgo(event.at) : ''
                        }}</span>
                        <span
                            v-if="event.repeats > 1 && event.lastAt"
                            class="text-[12px]/4 text-fg-muted"
                            >{{
                                $t(':count times, last :when', {
                                    count: String(event.repeats),
                                    when: timeAgo(event.lastAt),
                                })
                            }}</span
                        >
                    </span>
                </DashTd>
            </DashTr>
        </DashTable>
    </DashTray>
</template>
