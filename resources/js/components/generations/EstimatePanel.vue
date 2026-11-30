<script setup lang="ts">
import { ChevronDown } from '@lucide/vue';
import { ref } from 'vue';
import MoneyText from '@/components/MoneyText.vue';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { Spinner } from '@/components/ui/spinner';
import type { Estimate } from '@/types/generations';

defineProps<{
    estimate: Estimate | null;
    loading: boolean;
    unavailable: boolean;
}>();

const open = ref(false);

function tokens(min: number, max: number): string {
    const format = (n: number) => n.toLocaleString('en-US');

    return min === max ? format(min) : `${format(min)}–${format(max)}`;
}
</script>

<template>
    <section
        class="rounded-xl border bg-card p-5 text-card-foreground"
        aria-live="polite"
        aria-labelledby="estimate-heading"
    >
        <div class="flex items-center justify-between gap-2">
            <h2
                id="estimate-heading"
                class="text-sm font-medium text-muted-foreground"
            >
                Estimated price
            </h2>
            <Spinner v-if="loading" class="size-4 text-muted-foreground" />
        </div>

        <p v-if="unavailable && !estimate" class="mt-3 text-sm">
            Prices are unavailable right now. You can still submit; the exact
            cost is calculated when the image finishes.
        </p>

        <template v-else-if="estimate">
            <p
                class="mt-2 text-2xl font-semibold tracking-tight transition-opacity"
                :class="{ 'opacity-60': loading }"
            >
                <MoneyText :money="estimate.min" />
                <span class="mx-1 text-muted-foreground">–</span>
                <MoneyText :money="estimate.max" />
            </p>

            <Collapsible v-model:open="open" class="mt-3">
                <CollapsibleTrigger
                    class="flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground"
                >
                    <ChevronDown
                        class="size-4 transition-transform"
                        :class="{ 'rotate-180': open }"
                    />
                    {{ open ? 'Hide' : 'Show' }} breakdown
                </CollapsibleTrigger>
                <CollapsibleContent>
                    <table class="mt-3 w-full text-sm">
                        <thead class="sr-only">
                            <tr>
                                <th>Item</th>
                                <th>Tokens</th>
                                <th>Cost</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <tr v-for="line in estimate.lines" :key="line.key">
                                <td class="py-1.5">{{ line.label }}</td>
                                <td
                                    class="py-1.5 text-right text-muted-foreground tabular-nums"
                                >
                                    {{
                                        tokens(line.tokens_min, line.tokens_max)
                                    }}
                                    tokens
                                </td>
                                <td class="py-1.5 pl-3 text-right">
                                    <template
                                        v-if="
                                            line.min.display ===
                                            line.max.display
                                        "
                                    >
                                        <MoneyText :money="line.max" />
                                    </template>
                                    <template v-else>
                                        <MoneyText
                                            :money="line.min"
                                        />–<MoneyText :money="line.max" />
                                    </template>
                                </td>
                            </tr>
                            <tr>
                                <td class="py-1.5">
                                    Service fee ({{ estimate.markup.percent }})
                                </td>
                                <td></td>
                                <td class="py-1.5 pl-3 text-right">
                                    <MoneyText
                                        :money="estimate.markup.min"
                                    />–<MoneyText
                                        :money="estimate.markup.max"
                                    />
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <p class="mt-2 text-xs text-muted-foreground">
                        Prompt text and reasoning are only known once the image
                        is made, so they are shown as a range.
                    </p>
                </CollapsibleContent>
            </Collapsible>
        </template>

        <p v-else class="mt-3 text-sm text-muted-foreground">Calculating…</p>

        <p class="mt-4 border-t pt-3 text-sm">
            <template v-if="estimate"
                >Up to <MoneyText :money="estimate.max" /> is held from your
                balance while it runs.
            </template>
            You pay the exact cost once it finishes. Failed images are free.
        </p>
    </section>
</template>
