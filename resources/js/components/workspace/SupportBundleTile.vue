<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import Tile from '@/components/workspace/Tile.vue';
import { appButtonClasses } from '@/lib/appButton';
import { SolarBug as Bug, SolarDownload as Download } from '@/lib/solarIcons';
import { onWorkspace } from '@/lib/workspaceRoute';
import { supportBundle } from '@/routes/workspace';

const page = usePage<{ workspace: { slug: string } }>();

const href = onWorkspace(supportBundle(page.props.workspace.slug)).url;
</script>

<template>
    <Tile
        id="support-bundle"
        :title="$t('Support bundle')"
        :description="
            $t(
                'Versions, health checks and recent logs, to share when you ask for help.',
            )
        "
        :icon="Bug"
    >
        <div class="flex flex-wrap items-center justify-between gap-4">
            <p class="max-w-xl text-[13px]/5 text-(--ds-text-muted)">
                {{
                    $t(
                        'Passwords, keys, tokens and cookies are removed. Look it over before you share it.',
                    )
                }}
            </p>
            <a
                :href="href"
                download
                :class="appButtonClasses('secondary', 'sm')"
                data-test="support-bundle-download"
            >
                <Download class="size-3.5" />
                {{ $t('Download') }}
            </a>
        </div>
    </Tile>
</template>
