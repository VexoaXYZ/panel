<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import { KeyRound } from '@lucide/vue';
import { Spinner } from '@/components/ui/spinner';
import { appButtonClasses } from '@/lib/appButton';
import { logout } from '@/routes';

defineProps<{
    workspace: string;
    provider: string | null;
    email: string;
    switchUrl: string;
}>();

defineOptions({
    layout: {
        title: '',
    },
});
</script>

<template>
    <Head :title="$t('Continue with SSO')" />

    <div class="flex flex-col gap-5 text-center">
        <div class="flex flex-col gap-1.5">
            <h2 class="text-[15px]/5 font-medium text-(--ds-text)">
                {{ $t('Sign in with SSO to open :workspace', { workspace }) }}
            </h2>
            <p class="text-[13px]/5 text-(--ds-text-muted)">
                {{
                    provider
                        ? $t(
                              ':workspace asks you to sign in with your company account, through :provider.',
                              { workspace, provider },
                          )
                        : $t(
                              ':workspace asks you to sign in with your company account.',
                              { workspace },
                          )
                }}
            </p>
            <p class="text-[13px]/5 text-(--ds-text-faint)">
                {{ $t('You’re signed in as :email.', { email }) }}
            </p>
        </div>

        <Form :action="switchUrl" method="post" v-slot="{ processing }">
            <button
                type="submit"
                :class="appButtonClasses('primary', 'md', 'w-full')"
                :disabled="processing"
            >
                <Spinner v-if="processing" />
                <KeyRound v-else class="size-4" :stroke-width="1.75" />
                {{ $t('Continue with SSO') }}
            </button>
        </Form>

        <Link
            :href="logout()"
            as="button"
            class="cursor-pointer text-[13px]/4 text-(--ds-text-muted) underline-offset-4 hover:underline"
        >
            {{ $t('Sign out') }}
        </Link>
    </div>
</template>
