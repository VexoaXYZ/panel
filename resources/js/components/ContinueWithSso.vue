<script setup lang="ts">
import { useForm, usePage } from '@inertiajs/vue3';
import { KeyRound } from '@lucide/vue';
import { computed, nextTick, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import LastUsedPill from '@/components/LastUsedPill.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { appButtonClasses } from '@/lib/appButton';

defineProps<{
    lastUsed?: string | null;
}>();

const page = usePage<{
    ssoSteer?: { workspace: string; url: string } | null;
    ssoSignIn?: boolean;
}>();
const ssoSteer = computed(() => page.props.ssoSteer ?? null);
const ssoSignIn = computed(() => page.props.ssoSignIn ?? true);

const ssoOpen = ref(false);
const ssoForm = useForm({ email: '' });
const ssoError = computed(
    () => (ssoForm.errors as Record<string, string | undefined>).sso_email,
);
function findSso(): void {
    ssoForm.post('/sso/discover', { preserveScroll: true });
}
function openSso(): void {
    ssoOpen.value = true;
    const typed = (document.getElementById('email') as HTMLInputElement | null)
        ?.value;
    if (typed && !ssoForm.email) ssoForm.email = typed;
    nextTick(() => document.getElementById('sso-email')?.focus());
}
</script>

<template>
    <button
        v-if="ssoSignIn && !ssoOpen && !ssoSteer"
        type="button"
        :class="appButtonClasses('secondary', 'md', 'w-full')"
        @click="openSso"
    >
        <KeyRound class="size-4" :stroke-width="1.75" />
        {{ $t('Continue with SSO') + ' ' }}
        <LastUsedPill v-if="lastUsed === 'sso'" />
    </button>
    <form
        v-else-if="ssoOpen"
        class="flex flex-col gap-2 rounded-lg border border-(--ds-border) p-3"
        novalidate
        @submit.prevent="findSso"
    >
        <Label for="sso-email" class="text-[13px]">{{
            $t('Your work email')
        }}</Label>
        <div class="flex gap-2">
            <Input
                id="sso-email"
                v-model="ssoForm.email"
                type="email"
                autocomplete="email"
                :placeholder="$t('you@company.com')"
                :aria-invalid="!!ssoError"
            />
            <button
                type="submit"
                :class="appButtonClasses('primary', 'md', 'shrink-0')"
                :disabled="ssoForm.processing || !ssoForm.email.trim()"
            >
                <Spinner v-if="ssoForm.processing" />
                {{ $t('Continue') }}
            </button>
        </div>
        <InputError :message="ssoError" />
    </form>
</template>
