<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import BuyCredits from '@/components/credits/BuyCredits.vue';
import MoneyText from '@/components/MoneyText.vue';
import { Button } from '@/components/ui/button';
import { useNow } from '@/composables/useNow';
import { utcLabel } from '@/lib/time';
import { index } from '@/routes/credits';
import type { CreditTransactionItem } from '@/types/credits';
import type { Paginated } from '@/types/generations';

defineProps<{
    transactions: Paginated<CreditTransactionItem>;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Credits', href: index() }],
    },
});

const page = usePage();
const credits = computed(() => page.props.credits);

// The user's local time, but only once mounted: the server renders in its
// own time zone, which would not match the browser's first render.
const now = useNow(60_000);

const dateLabel = (iso: string): string =>
    now.value === null
        ? utcLabel(iso)
        : new Date(iso).toLocaleString('en', {
              month: 'short',
              day: 'numeric',
              hour: '2-digit',
              minute: '2-digit',
          });
</script>

<template>
    <Head title="Credits" />

    <div class="mx-auto flex w-full max-w-4xl flex-col gap-6 p-4 md:p-6">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold">Credits</h1>
            <p class="text-sm text-muted-foreground">
                Submitting a generation holds up to its estimate. When it
                finishes, the hold is released and the exact cost is charged.
                Failed generations only release the hold.
            </p>
        </header>

        <section
            v-if="credits"
            aria-label="Balance"
            class="grid gap-3 sm:grid-cols-2"
        >
            <div class="rounded-xl border bg-card p-4">
                <p class="text-xs text-muted-foreground">Available balance</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums">
                    <MoneyText :money="credits.balance" />
                </p>
            </div>
            <div class="rounded-xl border bg-card p-4">
                <p class="text-xs text-muted-foreground">
                    On hold for generations in progress
                </p>
                <p class="mt-1 text-2xl font-semibold tabular-nums">
                    <MoneyText :money="credits.held" />
                </p>
            </div>
        </section>

        <section class="space-y-2 rounded-xl border p-4">
            <h2 class="font-medium">Buy credits</h2>
            <BuyCredits />
        </section>

        <section class="space-y-2">
            <h2 class="font-medium">History</h2>
            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left text-muted-foreground">
                        <tr>
                            <th scope="col" class="px-3 py-2 font-medium">
                                When
                            </th>
                            <th scope="col" class="px-3 py-2 font-medium">
                                What
                            </th>
                            <th
                                scope="col"
                                class="px-3 py-2 text-right font-medium"
                            >
                                Amount
                            </th>
                            <th
                                scope="col"
                                class="px-3 py-2 text-right font-medium"
                            >
                                Balance after
                            </th>
                        </tr>
                    </thead>
                    <tbody class="tabular-nums">
                        <tr v-if="transactions.data.length === 0">
                            <td
                                colspan="4"
                                class="px-3 py-8 text-center text-muted-foreground"
                            >
                                Nothing yet. Buy credits to get started.
                            </td>
                        </tr>
                        <tr
                            v-for="t in transactions.data"
                            :key="t.id"
                            class="border-t"
                        >
                            <td
                                class="px-3 py-2 whitespace-nowrap text-muted-foreground"
                                :title="
                                    t.created_at ? utcLabel(t.created_at) : ''
                                "
                            >
                                {{
                                    t.created_at ? dateLabel(t.created_at) : ''
                                }}
                            </td>
                            <td class="px-3 py-2">
                                {{ t.label }}
                                <span
                                    v-if="t.generation"
                                    class="block max-w-md truncate text-xs text-muted-foreground"
                                    :title="t.generation.prompt"
                                    >{{ t.generation.prompt }}</span
                                >
                            </td>
                            <td
                                class="px-3 py-2 text-right"
                                :class="
                                    t.amount.exact.startsWith('-')
                                        ? ''
                                        : 'text-emerald-700 dark:text-emerald-400'
                                "
                            >
                                <MoneyText :money="t.amount" />
                            </td>
                            <td class="px-3 py-2 text-right">
                                <MoneyText :money="t.balance_after" />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <nav
                v-if="transactions.last_page > 1"
                class="flex justify-between"
                aria-label="Pagination"
            >
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="!transactions.prev_page_url"
                    as-child
                >
                    <Link
                        v-if="transactions.prev_page_url"
                        :href="transactions.prev_page_url"
                        preserve-scroll
                        >Newer</Link
                    >
                    <span v-else>Newer</span>
                </Button>
                <span class="text-sm text-muted-foreground"
                    >Page {{ transactions.current_page }} of
                    {{ transactions.last_page }}</span
                >
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="!transactions.next_page_url"
                    as-child
                >
                    <Link
                        v-if="transactions.next_page_url"
                        :href="transactions.next_page_url"
                        preserve-scroll
                        >Older</Link
                    >
                    <span v-else>Older</span>
                </Button>
            </nav>
        </section>
    </div>
</template>
