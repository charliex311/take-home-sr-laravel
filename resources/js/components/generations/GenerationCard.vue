<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ImageOff, RefreshCw } from '@lucide/vue';
import { computed, ref } from 'vue';
import StatusBadge from '@/components/generations/StatusBadge.vue';
import MoneyText from '@/components/MoneyText.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { duration, relativeTime, utcLabel } from '@/lib/time';
import { refresh } from '@/routes/generations';
import type { GenerationItem } from '@/types/generations';

const props = defineProps<{
    generation: GenerationItem;
    now: number | null; // null until mounted (see useNow)
}>();

const aspect = computed(
    () =>
        ({
            '1024x1024': 'aspect-square',
            '1536x1024': 'aspect-[3/2]',
            '1024x1536': 'aspect-[2/3]',
        })[props.generation.size] ?? 'aspect-square',
);

// The signed URL can also expire while the page is open, or fail to load.
const imageFailed = ref(false);
const imageUrl = computed(() => {
    const { url, expires_at } = props.generation.image;

    if (!url || imageFailed.value) {
        return null;
    }

    // Before mount, trust the server: it already stops sending expired URLs.
    return props.now !== null &&
        expires_at &&
        new Date(expires_at).getTime() <= props.now
        ? null
        : url;
});
const imageExpired = computed(
    () => props.generation.status === 'succeeded' && imageUrl.value === null,
);

const refreshing = ref(false);

function refreshStatus(): void {
    router.post(
        refresh(props.generation.id).url,
        {},
        {
            preserveScroll: true,
            onStart: () => (refreshing.value = true),
            onFinish: () => (refreshing.value = false),
        },
    );
}
</script>

<template>
    <article class="flex flex-col overflow-hidden rounded-xl border bg-card">
        <div
            :class="[
                aspect,
                'relative flex max-h-80 w-full items-center justify-center overflow-hidden bg-muted',
            ]"
        >
            <a
                v-if="imageUrl"
                :href="imageUrl"
                target="_blank"
                rel="noopener"
                class="block size-full"
            >
                <img
                    :src="imageUrl"
                    :alt="generation.prompt"
                    loading="lazy"
                    class="size-full object-cover"
                    @error="imageFailed = true"
                />
            </a>
            <div
                v-else-if="imageExpired"
                class="flex flex-col items-center gap-2 p-4 text-center text-sm text-muted-foreground"
            >
                <ImageOff class="size-6" />
                Image expired
                <span class="text-xs"
                    >Pixelforge links last 24 hours after completion.</span
                >
            </div>
            <div
                v-else-if="generation.in_flight"
                class="flex flex-col items-center gap-2 p-4 text-center text-sm text-muted-foreground"
                role="status"
            >
                <Spinner class="size-6" />
                {{ generation.waiting ?? generation.status_label }}
            </div>
            <div
                v-else
                class="flex flex-col items-center gap-2 p-4 text-center text-sm text-muted-foreground"
            >
                <ImageOff class="size-6" />
                No image
            </div>
        </div>

        <div class="flex flex-1 flex-col gap-3 p-4">
            <div class="flex items-start justify-between gap-2">
                <StatusBadge
                    :status="generation.status"
                    :label="generation.status_label"
                />
                <span
                    v-if="generation.created_at"
                    class="text-xs text-muted-foreground"
                    :title="utcLabel(generation.created_at)"
                    >{{
                        now === null
                            ? utcLabel(generation.created_at)
                            : relativeTime(generation.created_at, now)
                    }}</span
                >
            </div>

            <p
                class="line-clamp-3 text-sm break-words"
                :title="generation.prompt"
            >
                {{ generation.prompt }}
            </p>

            <p class="text-xs text-muted-foreground">
                {{ generation.size.replace('x', ' × ') }} ·
                {{ generation.quality }} quality
                <template v-if="generation.reference_count > 0">
                    · {{ generation.reference_count }} reference{{
                        generation.reference_count === 1 ? '' : 's'
                    }}
                </template>
                <template
                    v-if="generation.created_at && generation.completed_at"
                >
                    · took
                    {{
                        duration(generation.created_at, generation.completed_at)
                    }}
                </template>
            </p>

            <dl class="mt-auto grid gap-1 border-t pt-3 text-sm">
                <div class="flex justify-between gap-2">
                    <dt class="text-muted-foreground">Estimated</dt>
                    <dd>
                        <MoneyText :money="generation.estimate.min" /> –
                        <MoneyText :money="generation.estimate.max" />
                    </dd>
                </div>
                <div
                    v-if="generation.cost"
                    class="flex justify-between gap-2 font-medium"
                >
                    <dt>Charged</dt>
                    <dd><MoneyText :money="generation.cost" /></dd>
                </div>
                <div
                    v-else-if="generation.status === 'failed'"
                    class="grid gap-0.5"
                >
                    <dt class="font-medium">Free · failed</dt>
                    <dd class="text-muted-foreground">
                        {{ generation.failure }}
                    </dd>
                </div>
                <div
                    v-else-if="generation.held"
                    class="flex justify-between gap-2"
                >
                    <dt class="text-muted-foreground">On hold</dt>
                    <dd class="text-muted-foreground">
                        up to <MoneyText :money="generation.estimate.max" />
                    </dd>
                </div>
                <div v-else class="flex justify-between gap-2">
                    <dt class="text-muted-foreground">Charged</dt>
                    <dd class="text-muted-foreground">When it finishes</dd>
                </div>
            </dl>

            <Button
                v-if="generation.in_flight"
                variant="outline"
                size="sm"
                :disabled="refreshing"
                @click="refreshStatus"
            >
                <RefreshCw :class="{ 'animate-spin': refreshing }" />
                Refresh status
            </Button>
        </div>
    </article>
</template>
