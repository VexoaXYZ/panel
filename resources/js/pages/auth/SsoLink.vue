<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { Form, Head } from '@inertiajs/vue3';
import { usePasskeyVerify } from '@laravel/passkeys/vue';
import { ref } from 'vue';
import { SolarKeyRound as KeyRound } from '@/lib/solarIcons';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import TextLink from '@/components/TextLink.vue';
import { appButtonClasses } from '@/lib/appButton';
import { Input } from '@/components/ui/input';
import {
    InputOTP,
    InputOTPGroup,
    InputOTPSlot,
} from '@/components/ui/input-otp';
import { Label } from '@/components/ui/label';
import { Separator } from '@/components/ui/separator';
import { Spinner } from '@/components/ui/spinner';

defineProps<{
    email: string;
    workspace: string;
    connection: string;
    stage: 'password' | 'code';
}>();

defineOptions({
    layout: {
        title: trans('Link your ServerOS account'),
    },
});

const code = ref('');
const recovery = ref(false);

// A full page load, not an Inertia visit: the workspace may be on another domain.
const {
    verify,
    isLoading: passkeyLoading,
    error: passkeyError,
    isSupported: passkeySupported,
} = usePasskeyVerify({
    routes: {
        options: '/sso/link/passkey/options',
        submit: '/sso/link/passkey',
    },
    onSuccess: (response) => {
        window.location.assign(response.redirect ?? '/login');
    },
});
</script>

<template>
    <Head :title="$t('Link your ServerOS account')" />

    <div class="flex flex-col gap-5">
        <p class="text-center text-[13px]/5 text-(--ds-text-muted)">
            {{
                $t(
                    ':email already has a ServerOS account. Sign in to it once to link it to :connection at :workspace. After that, SSO signs you straight in.',
                    { email, connection, workspace },
                )
            }}
        </p>

        <template v-if="stage === 'password'">
            <div v-if="passkeySupported" class="grid gap-2">
                <button
                    type="button"
                    :class="appButtonClasses('secondary', 'md', 'w-full')"
                    :disabled="passkeyLoading"
                    @click="verify"
                >
                    <Spinner v-if="passkeyLoading" />
                    <KeyRound v-else class="h-4 w-4" />
                    {{ $t('Use a passkey') }}
                </button>
                <InputError
                    v-if="passkeyError"
                    class="text-center"
                    :message="passkeyError"
                />
                <div class="relative my-3">
                    <div class="absolute inset-0 flex items-center">
                        <Separator class="w-full" />
                    </div>
                    <div class="relative flex justify-center text-xs uppercase">
                        <span class="bg-background px-2 text-muted-foreground">
                            {{ $t('Or use your password') }}
                        </span>
                    </div>
                </div>
            </div>

            <Form
                action="/sso/link"
                method="post"
                reset-on-error
                v-slot="{ errors, processing }"
            >
                <div class="grid gap-4">
                    <div class="grid gap-2">
                        <Label for="password">{{ $t('Password') }}</Label>
                        <PasswordInput
                            id="password"
                            name="password"
                            required
                            autocomplete="current-password"
                            autofocus
                        />
                        <InputError :message="errors.password" />
                    </div>
                    <button
                        :class="appButtonClasses('primary', 'md', 'w-full')"
                        :disabled="processing"
                    >
                        <Spinner v-if="processing" />
                        {{ $t('Link account') }}
                    </button>
                </div>
            </Form>

            <p class="text-center text-[12.5px]/5 text-(--ds-text-muted)">
                {{ $t('No password yet?') + ' ' }}
                <TextLink href="/forgot-password">{{
                    $t('Set one by email')
                }}</TextLink>
            </p>
        </template>

        <Form
            v-else
            action="/sso/link/code"
            method="post"
            reset-on-error
            class="grid gap-4"
            @error="code = ''"
            v-slot="{ errors, processing }"
        >
            <template v-if="!recovery">
                <p class="text-center text-[13px]/5 text-(--ds-text)">
                    {{ $t('Enter the code from your authenticator app.') }}
                </p>
                <input type="hidden" name="code" :value="code" />
                <div class="flex justify-center">
                    <InputOTP
                        id="otp"
                        v-model="code"
                        :maxlength="6"
                        :disabled="processing"
                        autofocus
                    >
                        <InputOTPGroup>
                            <InputOTPSlot
                                v-for="index in 6"
                                :key="index"
                                :index="index - 1"
                            />
                        </InputOTPGroup>
                    </InputOTP>
                </div>
                <InputError class="text-center" :message="errors.code" />
            </template>
            <template v-else>
                <Input
                    name="recovery_code"
                    type="text"
                    :placeholder="$t('Enter recovery code')"
                    required
                />
                <InputError :message="errors.recovery_code" />
            </template>
            <button
                :class="appButtonClasses('primary', 'md', 'w-full')"
                type="submit"
                :disabled="processing"
            >
                <Spinner v-if="processing" />
                {{ $t('Link account') }}
            </button>
            <button
                type="button"
                class="text-center text-[12.5px]/5 text-(--ds-text-muted) underline underline-offset-4"
                @click="recovery = !recovery"
            >
                {{
                    recovery
                        ? $t('Use a code from your app instead')
                        : $t('Use a recovery code instead')
                }}
            </button>
        </Form>

        <p class="text-center text-[12.5px]/5 text-(--ds-text-muted)">
            {{ $t('Not your account?') + ' ' }}
            <TextLink href="/login">{{ $t('Sign in another way') }}</TextLink>
        </p>
    </div>
</template>
