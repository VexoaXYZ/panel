<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { Head, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashHeader from '@/components/dash/DashHeader.vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import SearchWell from '@/components/dash/SearchWell.vue';
import DokployReadAgainDialog from '@/components/imports/DokployReadAgainDialog.vue';
import type {
    ImportData,
    ImportMove,
    ImportNote,
    ImportPreview,
    ImportRow,
    ImportSummary,
} from '@/components/imports/types';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import SelectMenu from '@/components/ui/select/SelectMenu.vue';
import { toast } from '@/lib/toast';
import { onWorkspace } from '@/lib/workspaceRoute';
import importRoutes from '@/routes/workspace/imports';
import projectRoutes from '@/routes/workspace/projects';
import type { Workspace } from '@/types';

const props = defineProps<{
    workspace: Workspace;
    summary: ImportSummary;
    preview: ImportPreview | null;
    moves?: Record<string, ImportMove>;
    // Whether Switch domains is on here: off, there's no button to start one, but Switch back stays.
    switches?: boolean;
    switchable?: number;
    // Moved apps that stay on Dokploy when the domains switch (and why), or whose domains are on ServerOS.
    routes?: Record<string, { held: string | null; live: boolean }>;
    handable?: number;
    handoffProblems?: string[];
    handoffWarnings?: string[];
    handoffMinutes?: number;
    // Whether Hand over ports is turned on for this panel.
    handoffEnabled?: boolean;
    // What a poll asks for again while something runs.
    polled?: string[];
    machines: { id: number; name: string }[];
    // Copy data is switched on here.
    canCopyData?: boolean;
}>();

const projectsUrl = computed(
    () => onWorkspace(projectRoutes.index(props.workspace.slug)).url,
);
const retryUrl = computed(
    () =>
        onWorkspace(
            projectRoutes.index(props.workspace.slug, {
                query: {
                    import: 'dokploy',
                    ...(props.summary.machine
                        ? { machine: props.summary.machine }
                        : {}),
                },
            }),
        ).url,
);
const importArgs = computed(() => ({
    workspace: props.workspace.slug,
    import: props.summary.id,
}));

const moves = computed(() => props.moves ?? {});
const SWITCHING = [
    'preparing',
    'adopting',
    'checking',
    'switching',
    'settling',
    'reverting',
];
// A switch stuck partway (its job ended without word) can be switched back or started again.
const switchStuck = computed(() => !!props.summary.switch?.stale);
// Switched back, with apps still on Dokploy's network: Switch back again takes them off.
const switchJoined = computed(() => !!props.summary.switch?.joined);
// Switched back, with apps leaving Dokploy's network now: one that fails shows, with Switch back, once it's over.
const switchLeaving = computed(() => !!props.summary.switch?.leaving);
const switching = computed(
    () =>
        SWITCHING.includes(props.summary.switch?.state ?? '') &&
        !switchStuck.value,
);
const HANDING = ['checking', 'freeing', 'routing', 'verifying', 'restoring'];
// A handoff stuck partway can be handed back or started again.
const handoffStuck = computed(() => !!props.summary.handoff?.stale);
const handingOff = computed(
    () =>
        HANDING.includes(props.summary.handoff?.state ?? '') &&
        !handoffStuck.value,
);
// Before Traefik was touched: Hand back only stops the check.
const cancelsCheck = computed(
    () =>
        props.summary.handoff?.state === 'checking' &&
        !props.summary.handoff?.at,
);
// ServerOS's proxy has the ports (or may, after a hand back that didn't finish).
const handedOver = computed(
    () =>
        props.summary.handoff?.state === 'handed' ||
        !!props.summary.handoff?.at,
);
// Handed back, with apps it didn't put back as they were: Hand back again puts them back.
const handoffRejoin = computed(() => !!props.summary.handoff?.rejoin);
const handoffEnabled = computed(() => !!props.handoffEnabled);
// A step on its way can be taken over by Hand back, as a stuck one can; a hand back already on its way can't.
// Turned off, Hand back stays only for what may still be on ServerOS's proxy.
const takesBack = computed(
    () =>
        (handoffEnabled.value || handedOver.value || handoffRejoin.value) &&
        (handedOver.value ||
            handoffRejoin.value ||
            handoffStuck.value ||
            (handingOff.value && props.summary.handoff?.state !== 'restoring')),
);
// A move queued or running, apps moving, data copying, domains switching or apps leaving Dokploy's network,
// besides the handoff.
const movingApps = computed(
    () =>
        props.summary.moving ||
        switching.value ||
        switchLeaving.value ||
        Object.values(moves.value).some(
            (move) =>
                move.state === 'deploying' ||
                ['adopting', 'copying'].includes(move.data?.state ?? ''),
        ),
);
const moving = computed(() => movingApps.value || handingOff.value);
// Besides a handoff on its way, what still changes by itself: a hand back waiting for the machine, a step stuck past the
// check (the watchdog hands it back), and apps a hand back puts back on Dokploy's network, whose notes come later.
const handoffChanging = computed(() => {
    const state = props.summary.handoff?.state ?? '';
    return (
        state === 'awaiting' ||
        (handoffStuck.value &&
            HANDING.includes(state) &&
            state !== 'checking') ||
        !!props.summary.handoff?.rejoining
    );
});
// With the domains on ServerOS (or maybe, after a switch back that didn't run), its databases take the writes.
const switchedOver = computed(
    () =>
        props.summary.switch?.state === 'switched' ||
        !!props.summary.switch?.at,
);
// Moved apps with a domain, which Switch domains sends to ServerOS.
const switchable = computed(() => props.switchable ?? 0);
const routes = computed(() => props.routes ?? {});
// Moved apps with a domain Hand over ports would serve. Apps behind basic auth don't switch, so with only those it comes straight after moving.
const handable = computed(() => props.handable ?? 0);
// What has to be sorted out first, said where Hand over ports would be.
const handoffProblems = computed(() => props.handoffProblems ?? []);
const showHandoffProblems = computed(
    () =>
        handoffProblems.value.length > 0 &&
        !handedOver.value &&
        !handingOff.value &&
        (props.summary.switch?.state === 'switched' ||
            switchable.value === 0) &&
        props.summary.status === 'ready',
);
// What to know before handing over, such as Dokploy's own page going offline with Traefik.
const handoffWarnings = computed(() => props.handoffWarnings ?? []);
const showHandoffWarnings = computed(
    () =>
        handoffWarnings.value.length > 0 &&
        handable.value > 0 &&
        !handedOver.value &&
        !handingOff.value &&
        (props.summary.switch?.state === 'switched' ||
            switchable.value === 0) &&
        props.summary.status === 'ready',
);
// About how long the sites are down while the apps are deployed again.
const handoffMinutes = computed(() => props.handoffMinutes ?? 0);
const switchLook: Record<string, { label: string; tone: string }> = {
    preparing: {
        label: 'Getting the apps ready to switch',
        tone: 'text-fg-muted',
    },
    adopting: { label: 'Switching the domains', tone: 'text-fg-muted' },
    checking: {
        label: 'Checking the apps and Traefik’s routes',
        tone: 'text-fg-muted',
    },
    switching: { label: 'Switching the domains', tone: 'text-fg-muted' },
    settling: { label: 'Checking what’s in Traefik', tone: 'text-fg-muted' },
    switched: {
        label: 'Domains switched to ServerOS',
        tone: 'text-status-live',
    },
    failed: { label: 'The domains didn’t switch', tone: 'text-status-down' },
    reverting: { label: 'Switching the domains back', tone: 'text-fg-muted' },
    reverted: {
        label: 'Dokploy serves the domains again',
        tone: 'text-fg-muted',
    },
};
const handoffLook: Record<string, { label: string; tone: string }> = {
    checking: {
        label: 'Asking Dokploy’s Traefik what it serves',
        tone: 'text-fg-muted',
    },
    freeing: { label: 'Stopping Dokploy’s Traefik', tone: 'text-fg-muted' },
    routing: {
        label: 'Putting the domains on ServerOS’s proxy',
        tone: 'text-fg-muted',
    },
    verifying: {
        label: 'Checking each domain answers from ServerOS’s proxy',
        tone: 'text-fg-muted',
    },
    handed: {
        label: 'ServerOS’s proxy has ports 80 and 443',
        tone: 'text-status-live',
    },
    failed: { label: 'The ports didn’t hand over', tone: 'text-status-down' },
    restoring: {
        label: 'Handing the ports back to Dokploy',
        tone: 'text-fg-muted',
    },
    restored: {
        label: 'Dokploy’s Traefik has the ports again',
        tone: 'text-fg-muted',
    },
    awaiting: {
        label: 'Waiting for the machine, to hand the ports back',
        tone: 'text-status-down',
    },
};
// Databases that have moved, whose data Copy data copies.
const DATABASE_KINDS = ['postgres', 'mysql', 'mariadb', 'mongo', 'redis'];
const movedDatabases = computed(
    () =>
        (props.preview?.rows ?? []).filter(
            (row) =>
                DATABASE_KINDS.includes(row.kind) &&
                moves.value[row.key]?.state === 'done',
        ).length,
);
// What Move would start: ready services not moving or moved already.
const movable = computed(
    () =>
        (props.preview?.rows ?? []).filter(
            (row) =>
                row.state === 'ready' &&
                !['deploying', 'done'].includes(
                    moves.value[row.key]?.state ?? '',
                ),
        ).length,
);

// Reading and moving run in the background: look again until they're done. Only what changes as they run.
let timer: ReturnType<typeof setTimeout> | null = null;
function poll(): void {
    if (timer) clearTimeout(timer);
    if (
        props.summary.status !== 'reading' &&
        !moving.value &&
        !handoffChanging.value
    )
        return;
    timer = setTimeout(
        () =>
            router.reload({
                only: props.polled ?? ['summary', 'moves'],
                onFinish: poll,
            }),
        2500,
    );
}
watch(() => [props.summary.status, moving.value, handoffChanging.value], poll, {
    immediate: true,
});
onBeforeUnmount(() => timer && clearTimeout(timer));

// Worked out from what was read, which takes reading it again: asked for once a state they depend on changes.
const PLANNED = [
    'preview',
    'switchable',
    'routes',
    'handable',
    'handoffProblems',
    'handoffWarnings',
    'handoffMinutes',
];
const planKey = computed(() =>
    JSON.stringify([
        props.summary.status,
        props.summary.machine,
        props.summary.switch?.state,
        props.summary.switch?.at,
        props.summary.switch?.joined,
        props.summary.handoff?.state,
        props.summary.handoff?.at,
        props.summary.handoff?.rejoin,
        Object.entries(moves.value).map(([key, move]) => [
            key,
            move.state,
            move.data?.state,
        ]),
    ]),
);
watch(planKey, () => router.reload({ only: PLANNED }));

type Filter = 'all' | ImportRow['state'];
const filter = ref<Filter>('all');
const search = ref('');

const pills = computed(() => [
    {
        value: 'all' as Filter,
        label: trans('All'),
        count: props.preview?.rows.length ?? 0,
    },
    {
        value: 'ready' as Filter,
        label: trans('Ready'),
        count: props.preview?.counts.ready ?? 0,
    },
    {
        value: 'input' as Filter,
        label: trans('Needs something'),
        count: props.preview?.counts.input ?? 0,
    },
    {
        value: 'skip' as Filter,
        label: trans('Can’t import'),
        count: props.preview?.counts.skip ?? 0,
    },
]);

const rows = computed(() => {
    const term = search.value.trim().toLowerCase();

    return (props.preview?.rows ?? []).filter(
        (row) =>
            (filter.value === 'all' || row.state === filter.value) &&
            (term === '' ||
                [
                    row.name,
                    row.project,
                    row.environment,
                    row.target,
                    ...row.domains,
                ]
                    .join(' ')
                    .toLowerCase()
                    .includes(term)),
    );
});

const stateLook: Record<ImportRow['state'], { label: string; dot: string }> = {
    ready: { label: 'Ready', dot: 'bg-status-live' },
    input: { label: 'Needs something', dot: 'bg-status-pending' },
    skip: { label: 'Can’t import', dot: 'bg-status-down' },
};

const noteTone: Record<ImportNote['tone'], string> = {
    bad: 'text-status-down',
    input: 'text-status-pending',
    warn: 'text-fg-secondary',
    info: 'text-fg-muted',
};

const plural = (count: number, one: string, many: string): string =>
    count === 1 ? trans(one) : trans(many, { count: String(count) });

const summaryLine = computed(() => {
    const preview = props.preview;
    if (!preview) return '';

    return trans(':projects, :services, :databases and :domains', {
        projects: plural(preview.projects, '1 project', ':count projects'),
        services: plural(preview.rows.length, '1 service', ':count services'),
        databases: plural(preview.databases, '1 database', ':count databases'),
        domains: plural(preview.domains, '1 domain', ':count domains'),
    });
});

// Rows that need something open as they come to need it (a move that failed
// or has something to say included), so what to do is in view; rows opened
// or closed by hand stay so.
const open = ref<Set<string>>(new Set());
const attended = new Set<string>();
const hasNotes = (row: ImportRow): boolean =>
    row.notes.length > 0 ||
    Boolean(moves.value[row.key]?.error) ||
    !!moves.value[row.key]?.data?.note ||
    !!routes.value[row.key]?.held;
watch(
    () =>
        (props.preview?.rows ?? [])
            .filter(
                (row) =>
                    (row.state !== 'ready' && row.notes.length) ||
                    Boolean(moves.value[row.key]?.error) ||
                    moves.value[row.key]?.data?.state === 'failed',
            )
            .map((row) => row.key),
    (keys) => {
        const next = new Set(open.value);
        for (const key of keys) {
            if (!attended.has(key)) next.add(key);
            attended.add(key);
        }
        open.value = next;
    },
    { immediate: true },
);

function toggle(row: ImportRow): void {
    if (!hasNotes(row)) return;
    const next = new Set(open.value);
    if (next.has(row.key)) next.delete(row.key);
    else next.add(row.key);
    open.value = next;
}

const machineOptions = computed(() => [
    { value: 0, label: trans('Choose a machine') },
    ...props.machines.map((m) => ({ value: m.id, label: m.name })),
]);

function moveTo(machine: number): void {
    router.patch(
        onWorkspace(importRoutes.update(importArgs.value)).url,
        { machine: machine || null },
        {
            preserveScroll: true,
            onError: (errors) =>
                toast.error(
                    Object.values(errors)[0] ?? trans('Couldn’t change it.'),
                ),
        },
    );
}

const moveLook: Record<ImportMove['state'], { label: string; dot: string }> = {
    deploying: { label: 'Moving', dot: 'bg-status-deploying' },
    done: { label: 'Moved', dot: 'bg-status-live' },
    failed: { label: 'Couldn’t move', dot: 'bg-status-down' },
};

const dataLook: Record<ImportData['state'], { label: string; tone: string }> = {
    adopting: { label: 'Copying data', tone: 'text-fg-muted' },
    copying: { label: 'Copying data', tone: 'text-fg-muted' },
    copied: { label: 'Data copied', tone: 'text-status-live' },
    failed: { label: 'Data didn’t copy', tone: 'text-status-down' },
    skipped: { label: 'Not copied', tone: 'text-fg-muted' },
};

const confirmingHandoff = ref<'over' | 'back' | null>(null);
const handoffBusy = ref(false);

function handOver(): void {
    const back = confirmingHandoff.value === 'back';
    router.post(
        onWorkspace(importRoutes.handoff(importArgs.value)).url,
        { back },
        {
            preserveScroll: true,
            onStart: () => (handoffBusy.value = true),
            onSuccess: () => {
                confirmingHandoff.value = null;
                setTimeout(
                    () =>
                        router.reload({
                            only: [
                                'summary',
                                'moves',
                                'switchable',
                                'handable',
                            ],
                            onFinish: poll,
                        }),
                    1500,
                );
            },
            onError: (errors) =>
                toast.error(
                    Object.values(errors)[0] ??
                        trans('Couldn’t hand the ports over.'),
                ),
            onFinish: () => (handoffBusy.value = false),
        },
    );
}

const confirmingSwitch = ref<'switch' | 'back' | null>(null);
const switchBusy = ref(false);
// Domains Dokploy's apps didn't answer for at the last switch back, which didn't go ahead.
const switchSilent = computed(() => props.summary.switch?.silent ?? []);
// Switch back even so: asked in the dialog, and only once a switch back found Dokploy silent.
const switchAnyway = ref(false);
watch(confirmingSwitch, () => (switchAnyway.value = false));

function switchDomains(): void {
    const back = confirmingSwitch.value === 'back';
    router.post(
        onWorkspace(importRoutes.switch(importArgs.value)).url,
        { back, force: back && switchAnyway.value },
        {
            preserveScroll: true,
            onStart: () => (switchBusy.value = true),
            onSuccess: () => {
                confirmingSwitch.value = null;
                setTimeout(
                    () =>
                        router.reload({
                            only: [
                                'summary',
                                'moves',
                                'switchable',
                                'routes',
                                'handable',
                            ],
                            onFinish: poll,
                        }),
                    1500,
                );
            },
            onError: (errors) =>
                toast.error(
                    Object.values(errors)[0] ?? trans('Couldn’t switch them.'),
                ),
            onFinish: () => (switchBusy.value = false),
        },
    );
}

const confirmingCopy = ref(false);
const copyBusy = ref(false);

function copyData(): void {
    router.post(
        onWorkspace(importRoutes.data(importArgs.value)).url,
        {},
        {
            preserveScroll: true,
            onStart: () => (copyBusy.value = true),
            onSuccess: () => {
                confirmingCopy.value = false;
                toast.success(trans('Copying started.'));
                setTimeout(
                    () =>
                        router.reload({
                            only: [
                                'moves',
                                'switchable',
                                'routes',
                                'handable',
                                'handoffProblems',
                                'handoffWarnings',
                                'handoffMinutes',
                            ],
                            onFinish: poll,
                        }),
                    1500,
                );
            },
            onError: (errors) =>
                toast.error(
                    Object.values(errors)[0] ??
                        trans('Couldn’t start copying.'),
                ),
            onFinish: () => (copyBusy.value = false),
        },
    );
}

const confirmingMove = ref(false);
const moveBusy = ref(false);
const machineName = computed(
    () =>
        props.machines.find((m) => m.id === props.summary.machine)?.name ?? '',
);

function move(): void {
    router.post(
        onWorkspace(importRoutes.move(importArgs.value)).url,
        {},
        {
            preserveScroll: true,
            onStart: () => (moveBusy.value = true),
            // The page comes back saying it's moving, and looks again until it's over.
            onSuccess: () => {
                confirmingMove.value = false;
                toast.success(trans('Moving started.'));
            },
            onError: (errors) =>
                toast.error(
                    Object.values(errors)[0] ?? trans('Couldn’t start moving.'),
                ),
            onFinish: () => (moveBusy.value = false),
        },
    );
}

const readingAgain = ref(false);
const discarding = ref(false);
const discardBusy = ref(false);

function discard(): void {
    router.delete(onWorkspace(importRoutes.destroy(importArgs.value)).url, {
        onStart: () => (discardBusy.value = true),
        // Refused while a copy holds one of Dokploy's containers: it says so.
        onError: (errors) => {
            discarding.value = false;
            toast.error(
                Object.values(errors)[0] ?? trans('Couldn’t discard it.'),
            );
        },
        onFinish: () => (discardBusy.value = false),
    });
}
</script>

<template>
    <Head :title="$t('Import from Dokploy')" />

    <DashHeader
        :crumbs="[
            { label: $t('Projects'), href: projectsUrl },
            { label: $t('Import from Dokploy') },
        ]"
    >
        <template #actions>
            <DashButton
                v-if="
                    summary.status !== 'reading' &&
                    !(
                        summary.status === 'failed' &&
                        summary.errorField === 'url'
                    )
                "
                :label="$t('Read again')"
                class="max-sm:hidden"
                data-test="import-read-again"
                @click="readingAgain = true"
            />
            <DashButton :label="$t('Discard')" @click="discarding = true" />
        </template>
    </DashHeader>

    <div class="flex min-h-full flex-col">
        <div
            class="flex flex-col gap-1 border-b-[0.5px] border-edge-tabs px-5 py-4"
        >
            <p class="text-[13px]/5 text-fg-muted">
                {{
                    summary.source === 'api'
                        ? $t('Read from :address', { address: summary.label })
                        : $t('Read from the export :file', {
                              file: summary.label,
                          })
                }}
                <template v-if="summary.version">
                    · {{ $t('Dokploy :version', { version: summary.version }) }}
                </template>
                <!-- On a phone the header has room for Discard only. -->
                <template
                    v-if="
                        summary.status !== 'reading' &&
                        !(
                            summary.status === 'failed' &&
                            summary.errorField === 'url'
                        )
                    "
                >
                    <span class="sm:hidden"> · </span>
                    <button
                        type="button"
                        class="font-medium text-fg-primary underline underline-offset-2 sm:hidden"
                        data-test="import-read-again-phone"
                        @click="readingAgain = true"
                    >
                        {{ $t('Read again') }}
                    </button>
                </template>
            </p>
            <p
                v-if="summary.status === 'ready' && preview"
                class="text-[15px]/6 font-medium text-fg-primary"
                data-test="import-summary"
            >
                {{ summaryLine }}
            </p>
            <p
                v-if="
                    summary.status === 'ready' &&
                    summary.error &&
                    summary.errorField === 'move'
                "
                class="max-w-prose text-[13px]/5 text-status-down"
                data-test="import-move-error"
            >
                {{ $t('Moving stopped. :error', { error: summary.error }) }}
            </p>
            <p
                v-else-if="summary.status === 'ready' && summary.error"
                class="max-w-prose text-[13px]/5 text-status-down"
                data-test="import-read-error"
            >
                {{
                    $t(
                        'Reading it again didn’t work, so this is what it read before. :error',
                        { error: summary.error },
                    )
                }}
            </p>
            <div
                v-if="summary.switch"
                class="flex flex-col gap-0.5 pt-1"
                data-test="switch-state"
            >
                <p
                    class="text-[13px]/5 font-medium"
                    :class="switchLook[summary.switch.state].tone"
                >
                    {{ $t(switchLook[summary.switch.state].label) }}
                </p>
                <p
                    v-if="switchStuck"
                    class="text-[12.5px]/5 text-status-down"
                    data-test="switch-stuck"
                >
                    {{
                        $t(
                            'It stopped partway. Switch back, or switch the domains again.',
                        )
                    }}
                </p>
                <p
                    v-if="summary.switch.note"
                    class="max-w-prose text-[12.5px]/5 whitespace-pre-line text-fg-secondary"
                >
                    {{ summary.switch.note }}
                </p>
            </div>
            <div
                v-if="showHandoffProblems"
                class="flex flex-col gap-0.5 pt-1"
                data-test="handoff-problems"
            >
                <p class="text-[13px]/5 font-medium text-fg-muted">
                    {{ $t('Before the ports can be handed over') }}
                </p>
                <p
                    v-for="problem in handoffProblems"
                    :key="problem"
                    class="max-w-prose text-[12.5px]/5 text-fg-secondary"
                >
                    {{ problem }}
                </p>
            </div>
            <div
                v-if="showHandoffWarnings"
                class="flex flex-col gap-0.5 pt-1"
                data-test="handoff-warnings"
            >
                <p class="text-[13px]/5 font-medium text-fg-muted">
                    {{ $t('Before you hand the ports over') }}
                </p>
                <p
                    v-for="warning in handoffWarnings"
                    :key="warning"
                    class="max-w-prose text-[12.5px]/5 text-fg-secondary"
                >
                    {{ warning }}
                </p>
            </div>
            <div
                v-if="summary.handoff"
                class="flex flex-col gap-0.5 pt-1"
                data-test="handoff-state"
            >
                <p
                    class="text-[13px]/5 font-medium"
                    :class="handoffLook[summary.handoff.state].tone"
                >
                    {{ $t(handoffLook[summary.handoff.state].label) }}
                </p>
                <p
                    v-if="handoffStuck"
                    class="text-[12.5px]/5 text-status-down"
                    data-test="handoff-stuck"
                >
                    {{
                        $t(
                            'It stopped partway. Hand the ports back, or hand them over again.',
                        )
                    }}
                </p>
                <p
                    v-if="summary.handoff.note"
                    class="max-w-prose text-[12.5px]/5 whitespace-pre-line text-fg-secondary"
                >
                    {{ summary.handoff.note }}
                </p>
            </div>
        </div>

        <div
            v-if="summary.status === 'reading'"
            class="flex flex-col gap-1 px-5 py-8"
            data-test="import-reading"
        >
            <p class="text-[15px]/6 font-medium text-fg-primary">
                {{ $t('Reading Dokploy…') }}
            </p>
            <p class="text-[13px]/5 text-fg-muted">
                {{
                    summary.source === 'file'
                        ? $t(
                              'Opening an export takes a few seconds. This page updates when it’s done.',
                          )
                        : $t(
                              'ServerOS asks Dokploy for each project and service. This page updates when it’s done.',
                          )
                }}
            </p>
        </div>

        <div
            v-else-if="summary.status === 'failed'"
            class="flex flex-col items-start gap-3 px-5 py-8"
            data-test="import-failed"
        >
            <div class="flex flex-col gap-1">
                <p class="text-[15px]/6 font-medium text-fg-primary">
                    {{ $t('ServerOS couldn’t read it') }}
                </p>
                <p class="max-w-prose text-[13px]/5 text-fg-secondary">
                    {{ summary.error }}
                </p>
            </div>
            <DashButton
                variant="primary"
                :label="$t('Try again')"
                :href="retryUrl"
            />
        </div>

        <div
            v-else-if="summary.cleared"
            class="flex flex-col items-start gap-3 px-5 py-8"
            data-test="import-cleared"
        >
            <p class="max-w-prose text-[13px]/5 text-fg-secondary">
                {{
                    $t(
                        'What it read was cleared after :days days, since it holds every app’s secrets. Read it again, then move the rest.',
                        { days: '30' },
                    )
                }}
            </p>
            <DashButton
                variant="primary"
                :label="$t('Read again')"
                @click="readingAgain = true"
            />
        </div>

        <template v-else-if="preview">
            <div
                class="flex flex-col gap-3 border-b-[0.5px] border-edge-tabs px-5 py-4 sm:flex-row sm:items-center sm:justify-between"
            >
                <p class="max-w-prose text-[13px]/5 text-fg-secondary">
                    {{
                        canCopyData
                            ? $t(
                                  'Move puts each ready service on the machine next to Dokploy, without its domains, so Dokploy keeps serving. Databases start empty: Copy data brings their data over.',
                              )
                            : $t(
                                  'Move puts each ready service on the machine next to Dokploy, without its domains, so Dokploy keeps serving. Databases start empty: their data moves in a later step.',
                              )
                    }}
                </p>
                <div class="flex shrink-0 flex-wrap items-center gap-2">
                    <label class="flex shrink-0 items-center gap-2">
                        <span class="text-[13px]/5 text-fg-muted">{{
                            $t('Move to')
                        }}</span>
                        <SelectMenu
                            :model-value="summary.machine ?? 0"
                            class="ds-raised-button h-8 w-52 text-[13px]"
                            :options="machineOptions"
                            :aria-label="$t('Move to')"
                            :disabled="Object.keys(moves).length > 0"
                            @update:model-value="moveTo"
                        />
                    </label>
                    <DashButton
                        v-if="
                            summary.status === 'ready' &&
                            preview &&
                            (movable > 0 || !Object.keys(moves).length)
                        "
                        variant="primary"
                        icon="upload-fill"
                        :label="
                            movable === 1
                                ? $t('Move 1 service')
                                : $t('Move :count services', {
                                      count: String(movable),
                                  })
                        "
                        :disabled="
                            !movable || !summary.machine || summary.moving
                        "
                        data-test="move-import"
                        @click="confirmingMove = true"
                    />
                    <DashButton
                        v-if="canCopyData && movedDatabases > 0"
                        icon="database-fill"
                        :label="$t('Copy data')"
                        :disabled="
                            moving || switchedOver || switchStuck || handedOver
                        "
                        data-test="copy-data"
                        @click="confirmingCopy = true"
                    />
                    <DashButton
                        v-if="
                            switches &&
                            switchable > 0 &&
                            summary.switch?.state !== 'switched' &&
                            !handedOver
                        "
                        icon="globe-fill"
                        :label="$t('Switch domains')"
                        :disabled="moving"
                        data-test="switch-domains"
                        @click="confirmingSwitch = 'switch'"
                    />
                    <DashButton
                        v-if="
                            summary.switch &&
                            !handedOver &&
                            (switchStuck ||
                                switchJoined ||
                                ['switched', 'failed'].includes(
                                    summary.switch.state,
                                ))
                        "
                        :label="$t('Switch back')"
                        :disabled="moving"
                        data-test="switch-back"
                        @click="confirmingSwitch = 'back'"
                    />
                    <DashButton
                        v-if="
                            handoffEnabled &&
                            handable > 0 &&
                            (summary.switch?.state === 'switched' ||
                                switchable === 0) &&
                            !handedOver &&
                            (handoffStuck || !handingOff)
                        "
                        icon="globe-fill"
                        :label="$t('Hand over ports')"
                        :disabled="moving"
                        data-test="hand-over"
                        @click="confirmingHandoff = 'over'"
                    />
                    <DashButton
                        v-if="takesBack"
                        :label="$t('Hand back')"
                        :disabled="
                            movingApps ||
                            (handingOff &&
                                summary.handoff?.state === 'restoring')
                        "
                        data-test="hand-back"
                        @click="confirmingHandoff = 'back'"
                    />
                </div>
            </div>

            <div
                class="flex min-h-14 flex-wrap items-center gap-2 px-5 py-3 lg:flex-nowrap lg:py-0"
            >
                <SearchWell
                    v-model="search"
                    :placeholder="$t('Search services')"
                    :width="300"
                    class="max-sm:w-full!"
                />
                <div class="max-w-full overflow-x-auto">
                    <FilterPills
                        v-model="filter"
                        :label="$t('Show')"
                        :options="pills"
                    />
                </div>
            </div>

            <DashTable class="border-t-[0.5px] border-edge-tabs">
                <template #head>
                    <DashTh icon="layers-fill" :width="220" first>{{
                        $t('Service')
                    }}</DashTh>
                    <DashTh icon="projects-fill" :width="150">{{
                        $t('Project')
                    }}</DashTh>
                    <DashTh icon="branch-fill" :width="190">{{
                        $t('From')
                    }}</DashTh>
                    <DashTh icon="package-fill" :width="160">{{
                        $t('Becomes')
                    }}</DashTh>
                    <DashTh icon="globe-fill" :width="170">{{
                        $t('Domains')
                    }}</DashTh>
                    <DashTh icon="list-checks" fill class="border-r-0!">{{
                        $t('Status')
                    }}</DashTh>
                </template>

                <template v-for="row in rows" :key="row.key">
                    <DashTr
                        :clickable="hasNotes(row)"
                        :data-state="row.state"
                        :aria-expanded="
                            hasNotes(row) ? open.has(row.key) : undefined
                        "
                        @click="toggle(row)"
                    >
                        <DashTd first>
                            <span class="flex flex-col py-2">
                                <span
                                    class="truncate text-[13px]/5 font-medium text-fg-primary"
                                    >{{ row.name }}</span
                                >
                                <span class="text-[12px]/4 text-fg-muted">{{
                                    row.type
                                }}</span>
                            </span>
                        </DashTd>
                        <DashTd>
                            <span class="flex flex-col py-2">
                                <span class="truncate text-[13px]/5">{{
                                    row.project
                                }}</span>
                                <span class="text-[12px]/4 text-fg-muted">{{
                                    row.environment
                                }}</span>
                            </span>
                        </DashTd>
                        <DashTd>
                            <span
                                v-if="row.from"
                                class="block max-w-[170px] truncate text-[12.5px]/5 text-fg-secondary"
                                :title="row.from"
                                >{{ row.from }}</span
                            >
                            <span
                                v-else
                                class="text-[12.5px]/5 text-fg-faint"
                                >{{ $t('None') }}</span
                            >
                        </DashTd>
                        <DashTd>
                            <span class="font-ui-mono text-[12.5px]/5">{{
                                moves[row.key]?.service ?? row.target
                            }}</span>
                        </DashTd>
                        <DashTd>
                            <span class="flex flex-col py-2 text-[12.5px]/5">
                                <span
                                    v-for="domain in row.domains"
                                    :key="domain"
                                    class="truncate"
                                    >{{ domain }}</span
                                >
                                <span
                                    v-if="!row.domains.length"
                                    class="text-fg-faint"
                                    >{{ $t('None') }}</span
                                >
                            </span>
                        </DashTd>
                        <DashTd>
                            <span
                                class="flex items-center gap-2 text-[13px]/5 font-medium text-fg-primary"
                            >
                                <span
                                    class="size-1.5 shrink-0 rounded-full"
                                    :class="
                                        moves[row.key]
                                            ? moveLook[moves[row.key].state].dot
                                            : stateLook[row.state].dot
                                    "
                                    aria-hidden="true"
                                />
                                {{
                                    $t(
                                        moves[row.key]
                                            ? moveLook[moves[row.key].state]
                                                  .label
                                            : stateLook[row.state].label,
                                    )
                                }}
                                <span
                                    v-if="row.notes.length"
                                    class="font-normal text-fg-muted"
                                    >·
                                    {{
                                        plural(
                                            row.notes.length,
                                            '1 note',
                                            ':count notes',
                                        )
                                    }}</span
                                >
                                <span
                                    v-if="moves[row.key]?.data"
                                    class="font-normal"
                                    :class="
                                        dataLook[moves[row.key].data!.state]
                                            .tone
                                    "
                                    data-test="data-state"
                                    >·
                                    {{
                                        $t(
                                            dataLook[moves[row.key].data!.state]
                                                .label,
                                        )
                                    }}</span
                                >
                                <span
                                    v-if="routes[row.key]?.live"
                                    class="font-normal text-status-live"
                                    data-test="route-state"
                                    >· {{ $t('Domains on ServerOS') }}</span
                                >
                                <span
                                    v-else-if="routes[row.key]?.held"
                                    class="font-normal text-fg-muted"
                                    data-test="route-state"
                                    >· {{ $t('Stays on Dokploy') }}</span
                                >
                            </span>
                        </DashTd>
                    </DashTr>
                    <tr v-if="open.has(row.key)" :data-notes="row.key">
                        <td
                            colspan="6"
                            class="border-b-[0.5px] border-b-edge bg-surface-well px-5 py-3"
                        >
                            <ul
                                class="sticky left-5 flex w-[min(65ch,calc(100vw-2.5rem))] flex-col gap-1"
                            >
                                <li
                                    v-if="moves[row.key]?.error"
                                    class="text-[12.5px]/5 text-pretty"
                                    :class="
                                        moves[row.key].state === 'failed'
                                            ? 'text-status-down'
                                            : 'text-status-pending'
                                    "
                                    data-test="move-error"
                                >
                                    {{ moves[row.key].error }}
                                </li>
                                <li
                                    v-if="moves[row.key]?.data?.note"
                                    class="text-[12.5px]/5 text-pretty whitespace-pre-line"
                                    :class="
                                        dataLook[moves[row.key].data!.state]
                                            .tone
                                    "
                                >
                                    {{ moves[row.key].data!.note }}
                                </li>
                                <li
                                    v-if="routes[row.key]?.held"
                                    class="text-[12.5px]/5 text-pretty text-fg-secondary"
                                    data-test="route-held"
                                >
                                    {{ routes[row.key].held }}
                                </li>
                                <li
                                    v-for="(note, i) in row.notes"
                                    :key="i"
                                    class="text-[12.5px]/5 text-pretty"
                                    :class="noteTone[note.tone]"
                                >
                                    {{ note.text }}
                                </li>
                            </ul>
                        </td>
                    </tr>
                </template>
                <tr v-if="!rows.length">
                    <td
                        colspan="6"
                        class="px-5 py-10 text-center text-[13px]/5 text-fg-muted"
                    >
                        {{ $t('No services match.') }}
                    </td>
                </tr>
            </DashTable>

            <div
                v-if="preview.warnings.length"
                class="flex flex-col gap-1.5 border-t-[0.5px] border-edge-tabs px-5 py-4"
                data-test="import-warnings"
            >
                <p class="text-[13px]/5 font-medium text-fg-primary">
                    {{ $t('Also worth knowing') }}
                </p>
                <ul class="flex list-disc flex-col gap-1 pl-5">
                    <li
                        v-for="(warning, i) in preview.warnings"
                        :key="i"
                        class="max-w-prose text-[12.5px]/5 text-fg-secondary"
                    >
                        {{ warning }}
                    </li>
                </ul>
            </div>
        </template>
    </div>

    <Dialog
        :open="confirmingSwitch !== null"
        @update:open="(open: boolean) => !open && (confirmingSwitch = null)"
    >
        <DialogContent
            class="workspace-panel ds-modal gap-0 p-0 font-ui text-foreground sm:max-w-md"
        >
            <div class="flex flex-col gap-4 p-5">
                <div class="flex flex-col gap-1">
                    <DialogTitle class="text-base/6 font-semibold">{{
                        confirmingSwitch === 'back'
                            ? $t('Switch the domains back to Dokploy?')
                            : $t('Switch the domains to ServerOS?')
                    }}</DialogTitle>
                    <DialogDescription
                        class="text-[13px]/5 text-pretty text-(--ds-text-muted)"
                    >
                        {{
                            confirmingSwitch === 'back'
                                ? $t(
                                      'ServerOS checks Dokploy’s app for each domain answers, then takes its routes out of Dokploy’s Traefik, so Dokploy serves every domain again, straight away. If one doesn’t answer, nothing changes. Then the moved apps go back to the network they had. Anything written to ServerOS’s databases while the domains were switched is lost: Dokploy’s databases never got it.',
                                  )
                                : $t(
                                      'Each moved app’s domains go to ServerOS’s copy, through Dokploy’s Traefik, which keeps the certificates. ServerOS checks each copy answers before and after, and if one doesn’t, the domains stay where they were. Copy the data again first: Dokploy’s apps took writes until now. Apps Traefik does more for, like basic auth or redirects, stay on Dokploy, and their rows say why.',
                                  )
                        }}
                    </DialogDescription>
                </div>
                <label
                    v-if="
                        confirmingSwitch === 'back' && switchSilent.length > 0
                    "
                    class="flex cursor-pointer items-start gap-2.5 rounded-[8px] border border-(color:--ds-divider) p-3 text-[13px]"
                    data-test="switch-anyway"
                >
                    <input
                        v-model="switchAnyway"
                        type="checkbox"
                        class="mt-0.5 accent-(--ds-red)"
                    />
                    <span class="flex flex-col gap-0.5">
                        <span class="font-medium">{{
                            $t('Switch back anyway')
                        }}</span>
                        <span class="text-xs/4 text-(--ds-text-muted)">{{
                            $t(
                                'Dokploy didn’t answer for :domains. They stop working until those apps run in Dokploy again.',
                                { domains: switchSilent.join(', ') },
                            )
                        }}</span>
                    </span>
                </label>
                <div class="flex justify-end gap-2">
                    <DashButton
                        :label="$t('Cancel')"
                        @click="confirmingSwitch = null"
                    />
                    <DashButton
                        variant="primary"
                        :label="
                            confirmingSwitch === 'back'
                                ? switchAnyway
                                    ? $t('Switch back anyway')
                                    : $t('Switch back')
                                : $t('Switch domains')
                        "
                        :disabled="switchBusy"
                        data-test="confirm-switch"
                        @click="switchDomains"
                    />
                </div>
            </div>
        </DialogContent>
    </Dialog>

    <Dialog
        :open="confirmingHandoff !== null"
        @update:open="(open: boolean) => !open && (confirmingHandoff = null)"
    >
        <DialogContent
            class="workspace-panel ds-modal gap-0 p-0 font-ui text-foreground sm:max-w-md"
        >
            <div class="flex flex-col gap-4 p-5">
                <div class="flex flex-col gap-1">
                    <DialogTitle class="text-base/6 font-semibold">{{
                        confirmingHandoff === 'back' && cancelsCheck
                            ? $t('Stop the check?')
                            : confirmingHandoff === 'back' && handoffRejoin
                              ? $t('Put the apps back as they were?')
                              : confirmingHandoff === 'back'
                                ? $t('Hand the ports back to Dokploy?')
                                : $t('Hand ports 80 and 443 to ServerOS?')
                    }}</DialogTitle>
                    <DialogDescription
                        class="text-[13px]/5 text-pretty text-(--ds-text-muted)"
                    >
                        {{
                            confirmingHandoff === 'back' && cancelsCheck
                                ? $t(
                                      'Nothing has changed yet: Dokploy’s Traefik keeps the ports, and nothing runs on the machine.',
                                  )
                                : confirmingHandoff === 'back' && handoffRejoin
                                  ? $t(
                                        'Each app the hand back didn’t put back is deployed again: a switched app on Dokploy’s network, where Dokploy’s Traefik reaches it, and an app behind basic auth without the domains the handoff gave it.',
                                    )
                                  : confirmingHandoff === 'back'
                                    ? $t(
                                          'ServerOS’s proxy stops, and Dokploy’s Traefik starts again and restarts with the machine, as before. Switched apps go back on Dokploy’s network, where Traefik reaches them, and their domains stay on ServerOS’s apps through Traefik. Apps behind basic auth go back to their Dokploy copies.',
                                      )
                                    : $t(
                                          'Dokploy’s Traefik stops, and stays stopped when the machine restarts. Each moved app is deployed again with its domains on ServerOS’s own proxy, which gets its own certificates over ports 80 and 443. Apps behind basic auth keep their login. Then each domain is asked for from the machine: if one doesn’t answer, or an app doesn’t take its domains, Traefik gets the ports back.',
                                      )
                        }}
                    </DialogDescription>
                    <p
                        v-if="
                            confirmingHandoff === 'over' && handoffMinutes > 0
                        "
                        class="pt-1 text-[13px]/5 font-medium text-pretty"
                        data-test="handoff-minutes"
                    >
                        {{
                            $t(
                                'The sites are down for about :minutes min while the apps are deployed again.',
                                { minutes: String(handoffMinutes) },
                            )
                        }}
                    </p>
                    <p
                        v-for="warning in confirmingHandoff === 'over'
                            ? handoffWarnings
                            : []"
                        :key="warning"
                        class="pt-1 text-[13px]/5 text-pretty text-(--ds-text-muted)"
                        data-test="handoff-dialog-warning"
                    >
                        {{ warning }}
                    </p>
                </div>
                <div class="flex justify-end gap-2">
                    <DashButton
                        :label="$t('Cancel')"
                        @click="confirmingHandoff = null"
                    />
                    <DashButton
                        variant="primary"
                        :label="
                            confirmingHandoff === 'back' && cancelsCheck
                                ? $t('Stop the check')
                                : confirmingHandoff === 'back'
                                  ? $t('Hand back')
                                  : $t('Hand over ports')
                        "
                        :disabled="handoffBusy"
                        data-test="confirm-handoff"
                        @click="handOver"
                    />
                </div>
            </div>
        </DialogContent>
    </Dialog>

    <Dialog v-if="canCopyData" v-model:open="confirmingCopy">
        <DialogContent
            class="workspace-panel ds-modal gap-0 p-0 font-ui text-foreground sm:max-w-md"
        >
            <div class="flex flex-col gap-4 p-5">
                <div class="flex flex-col gap-1">
                    <DialogTitle class="text-base/6 font-semibold">{{
                        $t('Copy the databases’ data?')
                    }}</DialogTitle>
                    <DialogDescription
                        class="text-[13px]/5 text-pretty text-(--ds-text-muted)"
                    >
                        {{
                            $t(
                                'Each moved database’s copy on ServerOS is emptied and filled with Dokploy’s data. Anything written to those copies on ServerOS is lost. A database whose apps have a domain on ServerOS is skipped. The rows are then checked against the dump, as it was when it was taken, not against Dokploy’s live database: Dokploy keeps taking writes, so copy again right before switching domains.',
                            )
                        }}
                    </DialogDescription>
                </div>
                <div class="flex justify-end gap-2">
                    <DashButton
                        :label="$t('Cancel')"
                        @click="confirmingCopy = false"
                    />
                    <DashButton
                        variant="danger"
                        :label="$t('Replace their data')"
                        :disabled="copyBusy"
                        data-test="confirm-copy"
                        @click="copyData"
                    />
                </div>
            </div>
        </DialogContent>
    </Dialog>

    <Dialog v-model:open="confirmingMove">
        <DialogContent
            class="workspace-panel ds-modal gap-0 p-0 font-ui text-foreground sm:max-w-md"
        >
            <div class="flex flex-col gap-4 p-5">
                <div class="flex flex-col gap-1">
                    <DialogTitle class="text-base/6 font-semibold">{{
                        $t('Move to :machine?', { machine: machineName })
                    }}</DialogTitle>
                    <DialogDescription
                        class="text-[13px]/5 text-pretty text-(--ds-text-muted)"
                    >
                        {{
                            canCopyData
                                ? $t(
                                      'ServerOS makes the projects and deploys each ready service next to Dokploy, with its env but not its domains. Dokploy keeps serving, and nothing in Dokploy changes. Databases start empty: copy their data once they’ve moved.',
                                  )
                                : $t(
                                      'ServerOS makes the projects and deploys each ready service next to Dokploy, with its env but not its domains. Dokploy keeps serving, and nothing in Dokploy changes. Databases start empty: their data moves in a later step.',
                                  )
                        }}
                    </DialogDescription>
                </div>
                <div class="flex justify-end gap-2">
                    <DashButton
                        :label="$t('Cancel')"
                        @click="confirmingMove = false"
                    />
                    <DashButton
                        variant="primary"
                        :label="$t('Move')"
                        :disabled="moveBusy"
                        data-test="confirm-move"
                        @click="move"
                    />
                </div>
            </div>
        </DialogContent>
    </Dialog>
    <DokployReadAgainDialog
        v-model:open="readingAgain"
        :workspace-slug="workspace.slug"
        :summary="summary"
    />

    <Dialog v-model:open="discarding">
        <DialogContent
            class="workspace-panel ds-modal gap-0 p-0 font-ui text-foreground sm:max-w-md"
        >
            <div class="flex flex-col gap-4 p-5">
                <div class="flex flex-col gap-1">
                    <DialogTitle class="text-base/6 font-semibold">{{
                        $t('Discard this import?')
                    }}</DialogTitle>
                    <DialogDescription
                        class="text-[13px]/5 text-pretty text-(--ds-text-muted)"
                    >
                        {{
                            $t(
                                'ServerOS forgets what it read from Dokploy. Dokploy and your apps stay as they are.',
                            )
                        }}
                    </DialogDescription>
                </div>
                <div class="flex justify-end gap-2">
                    <DashButton
                        :label="$t('Cancel')"
                        @click="discarding = false"
                    />
                    <DashButton
                        variant="danger"
                        :label="$t('Discard')"
                        :disabled="discardBusy"
                        @click="discard"
                    />
                </div>
            </div>
        </DialogContent>
    </Dialog>
</template>
