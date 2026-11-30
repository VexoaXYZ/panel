<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import AppButton from '@/components/workspace/AppButton.vue';
import Tile from '@/components/workspace/Tile.vue';
import { timeAgo } from '@/lib/timeAgo';
import { onWorkspace } from '@/lib/workspaceRoute';
import mailRoutes from '@/routes/workspace/mail';

export type MailHealthState = {
    mailer: string;
    transport: string;
    routes: { mailer: string; transport: string; host: string | null }[];
    delivers: boolean;
    from: string | null;
    lastSentAt: string | null;
    failures: { id: number; mailer: string; error: string; at: string }[];
};

const props = defineProps<{ state: MailHealthState }>();

const page = usePage<{ workspace: { slug: string } }>();

const error = ref<string | null>(null);
const busy = ref(false);

const headline = computed(() => {
    if (!props.state.delivers) {
        return trans('Email isn’t sent');
    }
    const latest = props.state.failures[0];
    if (
        latest &&
        (!props.state.lastSentAt ||
            new Date(latest.at) > new Date(props.state.lastSentAt))
    ) {
        return trans('The last email failed');
    }

    return trans('Email is set up');
});

const sendsThrough = computed(() =>
    props.state.routes
        .map((route) =>
            route.host ? `${route.mailer} (${route.host})` : route.mailer,
        )
        .join(', '),
);

const details = computed(() => {
    const lines: string[] = [];
    if (!props.state.delivers) {
        lines.push(
            trans(
                'MAIL_MAILER is :mailer, so emails are written to the log instead. Set it up as in Email in the self-hosting guide.',
                { mailer: props.state.mailer },
            ),
        );
    } else {
        lines.push(
            props.state.transport === 'failover'
                ? trans('Tries :routes, in that order.', {
                      routes: sendsThrough.value,
                  })
                : trans('Sends through :routes.', {
                      routes: sendsThrough.value,
                  }),
        );
    }
    if (props.state.from) {
        lines.push(trans('From :address.', { address: props.state.from }));
    }
    lines.push(
        props.state.lastSentAt
            ? trans('Last sent :time.', {
                  time: timeAgo(props.state.lastSentAt),
              })
            : trans('Nothing sent since the panel started tracking it.'),
    );

    return lines;
});

function sendTest(): void {
    router.post(
        onWorkspace(mailRoutes.test(page.props.workspace.slug)).url,
        {},
        {
            preserveScroll: true,
            only: ['mailHealth'],
            onStart: () => {
                busy.value = true;
                error.value = null;
            },
            onError: (errors) => (error.value = errors.mail ?? null),
            onFinish: () => (busy.value = false),
        },
    );
}
</script>

<template>
    <Tile
        id="email"
        :title="$t('Email')"
        :description="
            $t('How this install sends sign-in links, invites and alerts.')
        "
        icon="mail-fill"
    >
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div class="flex max-w-xl flex-col gap-1">
                <h3 class="text-[13px]/5 font-medium">{{ headline }}</h3>
                <p class="text-[13px]/5 text-(--ds-text-muted)">
                    {{ details.join(' ') }}
                </p>
            </div>
            <AppButton size="sm" :disabled="busy" @click="sendTest">
                {{ $t('Send test email') }}
            </AppButton>
        </div>
        <InputError :message="error ?? undefined" class="mt-3" />
        <div v-if="state.failures.length" class="mt-4">
            <h4 class="text-[13px]/5 font-medium">
                {{ $t('Recent failures') }}
            </h4>
            <table class="mt-2 w-full table-fixed text-[13px]/5">
                <tbody>
                    <tr
                        v-for="failure in state.failures"
                        :key="failure.id"
                        class="border-t border-(--ds-border) align-top"
                    >
                        <td
                            class="w-28 py-2 pr-3 whitespace-nowrap text-(--ds-text-muted)"
                            :title="failure.at"
                        >
                            {{ timeAgo(failure.at) }}
                        </td>
                        <td class="py-2 break-words">
                            <span class="text-(--ds-text-muted)"
                                >{{ failure.mailer }}:</span
                            >
                            {{ failure.error }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </Tile>
</template>
