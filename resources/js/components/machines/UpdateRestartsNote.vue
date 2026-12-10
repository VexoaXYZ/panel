<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { listUnits } from '@/lib/updateRestarts';
import type { MayRestart } from '@/lib/updateRestarts';

const props = defineProps<{ restarts: MayRestart[] }>();

// Only what's running now: a stopped service has nothing to interrupt.
const running = computed(() => props.restarts.filter((r) => r.running));
const certain = computed(() =>
    running.value.filter((r) => r.certain).map((r) => r.unit),
);
const maybe = computed(() =>
    running.value.filter((r) => !r.certain).map((r) => r.unit),
);
const callouts = computed(() =>
    running.value
        .filter((r) => r.kind !== null)
        .map((r) => ({
            unit: r.unit,
            text:
                r.kind === 'database'
                    ? trans(
                          ':unit is a database. Its connections drop while it restarts.',
                          { unit: r.unit },
                      )
                    : r.kind === 'containers'
                      ? trans(
                            'Restarting :unit restarts every container it runs.',
                            { unit: r.unit },
                        )
                      : trans(':unit is SSH. Open sessions may drop.', {
                            unit: r.unit,
                        }),
        })),
);
const and = computed(() => trans('and'));
</script>

<template>
    <div
        v-if="running.length"
        class="flex flex-col gap-1 rounded-[10px] border border-(--ds-border) px-3.5 py-3 text-[13px]/5"
    >
        <p v-if="certain.length" class="font-medium">
            {{
                $t('This will restart :units.', {
                    units: listUnits(certain, and),
                })
            }}
        </p>
        <p
            v-if="maybe.length"
            :class="certain.length ? 'text-(--ds-text-muted)' : 'font-medium'"
        >
            {{
                certain.length
                    ? $t('It may also restart :units.', {
                          units: listUnits(maybe, and),
                      })
                    : $t('This may restart :units.', {
                          units: listUnits(maybe, and),
                      })
            }}
        </p>
        <p
            v-for="callout in callouts"
            :key="callout.unit"
            class="text-(--ds-amber)"
        >
            {{ callout.text }}
        </p>
    </div>
</template>
