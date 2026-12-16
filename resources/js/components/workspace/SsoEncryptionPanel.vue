<script setup lang="ts">
import { workspacePath } from '@/lib/workspaceRoute';
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { SolarDownload as Download } from '@/lib/solarIcons';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import AppButton from '@/components/workspace/AppButton.vue';
import ToggleSwitch from '@/components/workspace/ToggleSwitch.vue';
import { appButtonClasses } from '@/lib/appButton';
import { shortDate } from '@/lib/timeAgo';
import type { SsoConnection, SsoOwnCertificate } from './sso';

const props = defineProps<{ connection: SsoConnection }>();
const required = defineModel<boolean>('required', { required: true });

const busy = ref(false);
const error = ref<string | null>(null);

function startRotation(): void {
    error.value = null;
    busy.value = true;
    router.post(
        workspacePath(`/settings/sso/${props.connection.uid}/rotation`),
        {},
        {
            preserveScroll: true,
            onError: (e) => (error.value = e.rotation ?? null),
            onFinish: () => (busy.value = false),
        },
    );
}

function finishRotation(): void {
    if (
        !window.confirm(
            trans(
                'Finish the rotation? Assertions encrypted to the old certificate stop working. Do this once your identity provider uses the new one.',
            ),
        )
    )
        return;
    error.value = null;
    busy.value = true;
    router.delete(
        workspacePath(`/settings/sso/${props.connection.uid}/rotation`),
        {
            preserveScroll: true,
            onError: (e) => (error.value = e.rotation ?? null),
            onFinish: () => (busy.value = false),
        },
    );
}

function download(use: 'encryption' | 'next' | 'signing'): string {
    return workspacePath(
        `/settings/sso/${props.connection.uid}/certificate?use=${use}`,
    );
}

const certificates = (): {
    key: 'encryption' | 'next';
    label: string;
    cert: SsoOwnCertificate;
}[] =>
    [
        props.connection.encryptionCertificate && {
            key: 'encryption' as const,
            label: props.connection.nextEncryptionCertificate
                ? trans('Current certificate')
                : trans('Encryption certificate'),
            cert: props.connection.encryptionCertificate,
        },
        props.connection.nextEncryptionCertificate && {
            key: 'next' as const,
            label: trans('Next certificate'),
            cert: props.connection.nextEncryptionCertificate,
        },
    ].filter((c) => !!c);
</script>

<template>
    <div class="flex flex-col gap-3">
        <div class="flex items-start justify-between gap-6">
            <div class="flex min-w-0 flex-col gap-0.5">
                <span class="text-[13px]/5 font-medium">{{
                    $t('Require encrypted assertions')
                }}</span>
                <span class="text-[12.5px]/5 text-(--ds-text-muted)">{{
                    $t(
                        'Your identity provider encrypts each sign-in to the certificate below, so only ServerOS can read it. Off, encrypted ones still work, and plain ones do too.',
                    )
                }}</span>
            </div>
            <ToggleSwitch
                v-model="required"
                :label="$t('Require encrypted assertions')"
            />
        </div>

        <div class="ds-tile ds-tile-rows flex flex-col">
            <div
                v-for="item in certificates()"
                :key="item.key"
                class="ds-tile-row flex flex-col gap-1 px-4 py-3"
            >
                <div class="flex items-center justify-between gap-3">
                    <span class="text-[13px]/5 font-medium">{{
                        item.label
                    }}</span>
                    <a
                        :href="download(item.key)"
                        :class="appButtonClasses('quiet', 'xs')"
                        download
                    >
                        <Download class="size-3.5" :stroke-width="1.75" />
                        {{ $t('Download PEM') }}
                    </a>
                </div>
                <dl
                    class="grid grid-cols-[5.5rem_minmax(0,1fr)] gap-x-3 gap-y-0.5 text-[12px]/5"
                >
                    <dt class="text-(--ds-text-muted)">SHA-256</dt>
                    <dd class="font-ui-mono text-[11.5px] break-all">
                        {{ item.cert.sha256 }}
                    </dd>
                    <dt class="text-(--ds-text-muted)">SHA-1</dt>
                    <dd class="font-ui-mono text-[11.5px] break-all">
                        {{ item.cert.sha1 }}
                    </dd>
                    <dt class="text-(--ds-text-muted)">
                        {{ $t('Expires') }}
                    </dt>
                    <dd>{{ shortDate(item.cert.expiresAt) }}</dd>
                </dl>
            </div>
            <div
                class="ds-tile-row flex flex-wrap items-center justify-between gap-3 px-4 py-3"
            >
                <span class="text-[12.5px]/5 text-(--ds-text-faint)">
                    {{
                        connection.nextEncryptionCertificate
                            ? $t(
                                  'Both certificates work while you swap. Upload the next one to your identity provider, then finish.',
                              )
                            : $t(
                                  'To change certificates, start a rotation: the new one sits next to this one in our metadata until you finish.',
                              )
                    }}
                </span>
                <AppButton
                    v-if="!connection.nextEncryptionCertificate"
                    size="xs"
                    :disabled="busy"
                    @click="startRotation"
                >
                    {{ $t('Start rotation') }}
                </AppButton>
                <AppButton
                    v-else
                    size="xs"
                    :disabled="busy"
                    @click="finishRotation"
                >
                    {{ $t('Finish rotation') }}
                </AppButton>
            </div>
        </div>
        <InputError :message="error ?? undefined" />
    </div>
</template>
