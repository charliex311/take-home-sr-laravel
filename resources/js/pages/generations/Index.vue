<script setup lang="ts">
import { Head, Link, usePoll } from '@inertiajs/vue3';
import { ImagePlus } from '@lucide/vue';
import { computed, watch } from 'vue';
import GenerationCard from '@/components/generations/GenerationCard.vue';
import { Button } from '@/components/ui/button';
import { useNow } from '@/composables/useNow';
import { create, index } from '@/routes/generations';
import type { GenerationItem, Paginated } from '@/types/generations';

const props = defineProps<{
    generations: Paginated<GenerationItem>;
    hasInFlight: boolean;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'History', href: index() }],
    },
});

// Live status: while anything is queued or processing, re-fetch just the
// generations every 2.5 s (a partial reload). Stop as soon as all are done.
const { start, stop } = usePoll(
    2500,
    { only: ['generations', 'hasInFlight', 'credits'] },
    { autoStart: false },
);

watch(
    () => props.hasInFlight,
    (inFlight) => (inFlight ? start() : stop()),
    { immediate: true },
);

// Read out by screen readers as generations finish (the cards change silently).
const liveSummary = computed(() => {
    const running = props.generations.data.filter((g) => g.in_flight).length;

    return running === 0
        ? 'All images on this page have finished.'
        : `${running} image${running === 1 ? '' : 's'} in progress.`;
});

// Keeps "3 minutes ago" and image expiry current without a server round trip.
const now = useNow();
</script>

<template>
    <Head title="History" />

    <div class="mx-auto grid w-full max-w-6xl gap-6 p-4">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-xl font-semibold tracking-tight">History</h1>
                <p class="text-sm text-muted-foreground">
                    <template v-if="hasInFlight"
                        >Updating live while images are in progress.</template
                    >
                    <template v-else
                        >Images stay available for 24 hours after they
                        finish.</template
                    >
                </p>
            </div>
            <Button as-child>
                <Link :href="create()"><ImagePlus /> New image</Link>
            </Button>
        </div>
        <p class="sr-only" aria-live="polite">{{ liveSummary }}</p>

        <div
            v-if="generations.data.length === 0"
            class="flex flex-col items-center gap-3 rounded-xl border border-dashed p-12 text-center"
        >
            <ImagePlus class="size-8 text-muted-foreground" />
            <h2 class="font-medium">No images yet</h2>
            <p class="max-w-sm text-sm text-muted-foreground">
                Describe an image and see its price before you send it. Failed
                images are always free.
            </p>
            <Button as-child>
                <Link :href="create()">Generate your first image</Link>
            </Button>
        </div>

        <div v-else class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            <GenerationCard
                v-for="generation in generations.data"
                :key="generation.id"
                :generation="generation"
                :now="now"
            />
        </div>

        <nav
            v-if="generations.last_page > 1"
            class="flex items-center justify-between text-sm"
            aria-label="Pagination"
        >
            <Button
                variant="outline"
                size="sm"
                :disabled="!generations.prev_page_url"
                as-child
            >
                <Link
                    v-if="generations.prev_page_url"
                    :href="generations.prev_page_url"
                    preserve-scroll
                    >Newer</Link
                >
                <span v-else>Newer</span>
            </Button>
            <span class="text-muted-foreground"
                >Page {{ generations.current_page }} of
                {{ generations.last_page }}</span
            >
            <Button
                variant="outline"
                size="sm"
                :disabled="!generations.next_page_url"
                as-child
            >
                <Link
                    v-if="generations.next_page_url"
                    :href="generations.next_page_url"
                    preserve-scroll
                    >Older</Link
                >
                <span v-else>Older</span>
            </Button>
        </nav>
    </div>
</template>
