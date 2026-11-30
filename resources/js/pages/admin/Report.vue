<script setup lang="ts">
import { Deferred, Head, router } from '@inertiajs/vue3';
import { CircleAlert, CircleCheck, CircleX } from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Skeleton } from '@/components/ui/skeleton';
import { report } from '@/routes/admin';
import type {
    Reconciliation,
    ReportDay,
    ReportRange,
    ReportTotals,
} from '@/types/admin';

const props = defineProps<{
    range: ReportRange;
    rangeErrors: Record<string, string>;
    days: ReportDay[];
    total: ReportTotals;
    reconciliation?: Reconciliation;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Admin report', href: report() }],
    },
});

const start = ref(props.range.start);
const end = ref(props.range.end);
const loading = ref(false);

function show(from: string, to: string): void {
    router.get(
        report({ query: { start: from, end: to } }).url,
        {},
        {
            preserveScroll: true,
            onStart: () => (loading.value = true),
            onFinish: () => (loading.value = false),
        },
    );
}

/** The last n UTC days, ending today (UTC), as YYYY-MM-DD. */
function lastDays(n: number): [string, string] {
    const to = new Date(`${props.range.today}T00:00:00Z`);
    const from = new Date(to.getTime() - (n - 1) * 86_400_000);

    return [from.toISOString().slice(0, 10), props.range.today];
}

const presets = [
    { label: 'Today', days: 1 },
    { label: 'Last 7 days', days: 7 },
    { label: 'Last 30 days', days: 30 },
    { label: 'Last 92 days', days: 92 },
];

const tiles = computed(() => [
    { label: 'Succeeded generations', value: String(props.total.generations) },
    { label: 'Credit spend', value: props.total.spend },
    { label: 'Provider cost', value: props.total.cost },
    { label: 'Profit', value: props.total.profit },
]);

const plural = (n: number, noun = 'generation'): string =>
    `${n} ${noun}${n === 1 ? '' : 's'}`;

const dayLabel = (date: string): string =>
    new Date(`${date}T00:00:00Z`).toLocaleDateString('en', {
        weekday: 'short',
        month: 'short',
        day: 'numeric',
        year: 'numeric',
        timeZone: 'UTC',
    });
</script>

<template>
    <Head title="Admin report" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold">Admin report</h1>
            <p class="text-sm text-muted-foreground">
                Succeeded generations by UTC completion day (the day Pixelforge
                bills). Failed generations are free and not counted. Exact
                amounts, 9 decimals.
            </p>
        </header>

        <form
            class="flex flex-wrap items-end gap-3"
            @submit.prevent="show(start, end)"
        >
            <div class="grid gap-1.5">
                <Label for="start">From (UTC)</Label>
                <Input
                    id="start"
                    v-model="start"
                    type="date"
                    :max="range.today"
                    required
                    class="w-40"
                />
            </div>
            <div class="grid gap-1.5">
                <Label for="end">To (UTC)</Label>
                <Input
                    id="end"
                    v-model="end"
                    type="date"
                    :max="range.today"
                    required
                    class="w-40"
                />
            </div>
            <Button type="submit" :disabled="loading">Show</Button>
            <div class="flex flex-wrap gap-1">
                <Button
                    v-for="preset in presets"
                    :key="preset.days"
                    type="button"
                    variant="ghost"
                    size="sm"
                    :disabled="loading"
                    @click="show(...lastDays(preset.days))"
                >
                    {{ preset.label }}
                </Button>
            </div>
        </form>
        <div v-if="Object.keys(rangeErrors).length" class="-mt-3">
            <InputError
                v-for="(message, field) in rangeErrors"
                :key="field"
                :message="`${message} Showing the last 7 days instead.`"
            />
        </div>

        <p class="-mt-3 text-sm text-muted-foreground">
            {{ dayLabel(range.start) }} – {{ dayLabel(range.end) }} ·
            {{ range.days }} day{{ range.days === 1 ? '' : 's' }}
        </p>

        <section
            aria-label="Totals"
            class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4"
        >
            <div
                v-for="tile in tiles"
                :key="tile.label"
                class="rounded-xl border bg-card p-4"
            >
                <p class="text-xs text-muted-foreground">{{ tile.label }}</p>
                <p class="mt-1 text-lg font-semibold tabular-nums">
                    {{ tile.value }}
                </p>
            </div>
        </section>

        <section class="space-y-2">
            <h2 class="font-medium">By day and user</h2>
            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left text-muted-foreground">
                        <tr>
                            <th scope="col" class="px-3 py-2 font-medium">
                                Day (UTC)
                            </th>
                            <th scope="col" class="px-3 py-2 font-medium">
                                User
                            </th>
                            <th
                                scope="col"
                                class="px-3 py-2 text-right font-medium"
                            >
                                Generations
                            </th>
                            <th
                                scope="col"
                                class="px-3 py-2 text-right font-medium"
                            >
                                Credit spend
                            </th>
                            <th
                                scope="col"
                                class="px-3 py-2 text-right font-medium"
                            >
                                Provider cost
                            </th>
                            <th
                                scope="col"
                                class="px-3 py-2 text-right font-medium"
                            >
                                Profit
                            </th>
                        </tr>
                    </thead>
                    <tbody v-if="days.length === 0">
                        <tr>
                            <td
                                colspan="6"
                                class="px-3 py-8 text-center text-muted-foreground"
                            >
                                No succeeded generations in this range.
                            </td>
                        </tr>
                    </tbody>
                    <tbody
                        v-for="day in days"
                        :key="day.date"
                        class="border-t tabular-nums"
                    >
                        <tr v-for="(row, i) in day.users" :key="i">
                            <th
                                v-if="i === 0"
                                scope="rowgroup"
                                :rowspan="day.users.length"
                                class="px-3 py-2 text-left align-top font-medium whitespace-nowrap"
                            >
                                {{ dayLabel(day.date) }}
                            </th>
                            <td class="px-3 py-2">
                                <template v-if="row.user">
                                    {{ row.user.name }}
                                    <span
                                        class="block text-xs text-muted-foreground"
                                    >
                                        {{ row.user.email }}
                                    </span>
                                </template>
                                <span v-else class="text-muted-foreground"
                                    >Deleted user</span
                                >
                            </td>
                            <td class="px-3 py-2 text-right">
                                {{ row.generations }}
                            </td>
                            <td class="px-3 py-2 text-right">
                                {{ row.spend }}
                            </td>
                            <td class="px-3 py-2 text-right">{{ row.cost }}</td>
                            <td class="px-3 py-2 text-right">
                                {{ row.profit }}
                            </td>
                        </tr>
                        <tr class="bg-muted/30 font-medium">
                            <td class="px-3 py-2" colspan="2">
                                Subtotal {{ day.date }}
                            </td>
                            <td class="px-3 py-2 text-right">
                                {{ day.subtotal.generations }}
                            </td>
                            <td class="px-3 py-2 text-right">
                                {{ day.subtotal.spend }}
                            </td>
                            <td class="px-3 py-2 text-right">
                                {{ day.subtotal.cost }}
                            </td>
                            <td class="px-3 py-2 text-right">
                                {{ day.subtotal.profit }}
                            </td>
                        </tr>
                    </tbody>
                    <tfoot
                        class="border-t-2 bg-muted/50 font-semibold tabular-nums"
                    >
                        <tr>
                            <td class="px-3 py-2" colspan="2">Total</td>
                            <td class="px-3 py-2 text-right">
                                {{ total.generations }}
                            </td>
                            <td class="px-3 py-2 text-right">
                                {{ total.spend }}
                            </td>
                            <td class="px-3 py-2 text-right">
                                {{ total.cost }}
                            </td>
                            <td class="px-3 py-2 text-right">
                                {{ total.profit }}
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </section>

        <section class="space-y-2" aria-live="polite">
            <h2 class="font-medium">Reconciliation with Pixelforge</h2>
            <p class="text-sm text-muted-foreground">
                Our provider cost per day next to what Pixelforge billed this
                environment's API key (<code>GET /v1/usage</code>, the source of
                truth). ✓ means equal to the nanodollar.
            </p>

            <Deferred data="reconciliation">
                <template #fallback>
                    <div class="space-y-2" role="status">
                        <span class="sr-only">Asking Pixelforge…</span>
                        <Skeleton class="h-10 w-full" />
                        <Skeleton class="h-40 w-full" />
                    </div>
                </template>

                <template v-if="reconciliation">
                    <Alert v-if="reconciliation.error" variant="destructive">
                        <CircleAlert />
                        <AlertTitle>Couldn't load Pixelforge usage</AlertTitle>
                        <AlertDescription>{{
                            reconciliation.error
                        }}</AlertDescription>
                    </Alert>
                    <Alert v-else-if="reconciliation.mismatched === 0">
                        <CircleCheck class="text-emerald-600" />
                        <AlertTitle>{{
                            reconciliation.matched === 1
                                ? 'The day matches Pixelforge'
                                : `All ${reconciliation.matched} days match Pixelforge`
                        }}</AlertTitle>
                    </Alert>
                    <Alert v-else variant="destructive">
                        <CircleX />
                        <AlertTitle>
                            {{ reconciliation.mismatched }} of
                            {{ plural(reconciliation.days.length, 'day') }}
                            {{
                                reconciliation.mismatched === 1
                                    ? 'differs'
                                    : 'differ'
                            }}
                            from Pixelforge
                        </AlertTitle>
                        <AlertDescription>
                            Difference = ours − Pixelforge's. Usually a
                            generation we stopped tracking that Pixelforge still
                            completed.
                        </AlertDescription>
                    </Alert>

                    <div class="mt-2 overflow-x-auto rounded-xl border">
                        <table class="w-full text-sm tabular-nums">
                            <thead
                                class="bg-muted/50 text-left text-muted-foreground"
                            >
                                <tr>
                                    <th
                                        scope="col"
                                        class="px-3 py-2 font-medium"
                                    >
                                        Day (UTC)
                                    </th>
                                    <th
                                        scope="col"
                                        class="px-3 py-2 text-right font-medium"
                                    >
                                        Ours
                                    </th>
                                    <th
                                        scope="col"
                                        class="px-3 py-2 text-right font-medium"
                                    >
                                        Pixelforge
                                    </th>
                                    <th
                                        scope="col"
                                        class="px-3 py-2 font-medium"
                                    >
                                        Match
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="day in reconciliation.days"
                                    :key="day.date"
                                    :class="[
                                        'border-t',
                                        day.pixelforge && !day.match
                                            ? 'bg-red-50 dark:bg-red-950/40'
                                            : '',
                                    ]"
                                >
                                    <th
                                        scope="row"
                                        class="px-3 py-2 text-left font-normal whitespace-nowrap"
                                    >
                                        {{ dayLabel(day.date) }}
                                    </th>
                                    <td class="px-3 py-2 text-right">
                                        {{ day.ours.cost }}
                                        <span
                                            class="block text-xs text-muted-foreground"
                                        >
                                            {{ plural(day.ours.generations) }}
                                        </span>
                                    </td>
                                    <td class="px-3 py-2 text-right">
                                        <template v-if="day.pixelforge">
                                            {{ day.pixelforge.cost }}
                                            <span
                                                class="block text-xs text-muted-foreground"
                                            >
                                                {{
                                                    plural(
                                                        day.pixelforge
                                                            .generations,
                                                    )
                                                }}
                                            </span>
                                        </template>
                                        <span
                                            v-else
                                            class="text-muted-foreground"
                                            >—</span
                                        >
                                    </td>
                                    <td class="px-3 py-2">
                                        <span
                                            v-if="!day.pixelforge"
                                            class="text-muted-foreground"
                                            >—</span
                                        >
                                        <span
                                            v-else-if="day.match"
                                            class="inline-flex items-center gap-1 text-emerald-700 dark:text-emerald-400"
                                            >✓<span class="sr-only">
                                                matches</span
                                            ></span
                                        >
                                        <span
                                            v-else
                                            class="inline-flex items-center gap-1 text-red-700 dark:text-red-400"
                                            >✗ {{ day.difference }}</span
                                        >
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </template>
            </Deferred>
        </section>
    </div>
</template>
