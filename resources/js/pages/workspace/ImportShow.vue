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
    machines: { id: number; name: string }[];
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

// Reading runs in the background: look again until it's done.
let timer: ReturnType<typeof setTimeout> | null = null;
function poll(): void {
    if (timer) clearTimeout(timer);
    if (props.summary.status !== 'reading') return;
    timer = setTimeout(
        () =>
            router.reload({
                only: ['summary', 'preview'],
                onFinish: poll,
            }),
        2000,
    );
}
watch(() => props.summary.status, poll, { immediate: true });
onBeforeUnmount(() => timer && clearTimeout(timer));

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

// Rows that need something start open, so what to do is in view.
const open = ref<Set<string>>(new Set());
watch(
    () => props.preview,
    (preview) =>
        (open.value = new Set(
            (preview?.rows ?? [])
                .filter((row) => row.state !== 'ready' && row.notes.length)
                .map((row) => row.key),
        )),
    { immediate: true },
);

function toggle(row: ImportRow): void {
    if (!row.notes.length) return;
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

const readingAgain = ref(false);
const discarding = ref(false);
const discardBusy = ref(false);

function discard(): void {
    router.delete(onWorkspace(importRoutes.destroy(importArgs.value)).url, {
        onStart: () => (discardBusy.value = true),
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
            </p>
            <p
                v-if="summary.status === 'ready' && preview"
                class="text-[15px]/6 font-medium text-fg-primary"
                data-test="import-summary"
            >
                {{ summaryLine }}
            </p>
            <p
                v-if="summary.status === 'ready' && summary.error"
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

        <template v-else-if="preview">
            <div
                class="flex flex-col gap-3 border-b-[0.5px] border-edge-tabs px-5 py-4 sm:flex-row sm:items-center sm:justify-between"
            >
                <p class="max-w-prose text-[13px]/5 text-fg-secondary">
                    {{
                        $t(
                            'This is what would move. Moving apps, their data and their domains comes next; for now nothing on your machines changes.',
                        )
                    }}
                </p>
                <label class="flex shrink-0 items-center gap-2">
                    <span class="text-[13px]/5 text-fg-muted">{{
                        $t('Move to')
                    }}</span>
                    <SelectMenu
                        :model-value="summary.machine ?? 0"
                        class="ds-raised-button h-8 w-52 text-[13px]"
                        :options="machineOptions"
                        :aria-label="$t('Move to')"
                        @update:model-value="moveTo"
                    />
                </label>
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
                    <DashTh icon="projects-fill" :width="180">{{
                        $t('Project')
                    }}</DashTh>
                    <DashTh icon="branch-fill" :width="220">{{
                        $t('From')
                    }}</DashTh>
                    <DashTh icon="package-fill" :width="160">{{
                        $t('Becomes')
                    }}</DashTh>
                    <DashTh icon="globe-fill" :width="180">{{
                        $t('Domains')
                    }}</DashTh>
                    <DashTh icon="list-checks" fill class="border-r-0!">{{
                        $t('Status')
                    }}</DashTh>
                </template>

                <template v-for="row in rows" :key="row.key">
                    <DashTr
                        :clickable="row.notes.length > 0"
                        :data-state="row.state"
                        :aria-expanded="
                            row.notes.length ? open.has(row.key) : undefined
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
                                class="block max-w-[220px] truncate text-[12.5px]/5 text-fg-secondary"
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
                                row.target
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
                                    :class="stateLook[row.state].dot"
                                    aria-hidden="true"
                                />
                                {{ $t(stateLook[row.state].label) }}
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
