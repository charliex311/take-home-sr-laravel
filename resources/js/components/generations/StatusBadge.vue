<script setup lang="ts">
import { CircleCheck, CircleX, Clock, LoaderCircle } from '@lucide/vue';
import { computed } from 'vue';
import { cn } from '@/lib/utils';
import type { GenerationItem } from '@/types/generations';

const props = defineProps<{
    status: GenerationItem['status'];
    label: string;
}>();

const style = computed(
    () =>
        ({
            pending: 'bg-muted text-muted-foreground border-transparent',
            queued: 'bg-muted text-muted-foreground border-transparent',
            processing:
                'bg-blue-50 text-blue-700 border-blue-200 dark:bg-blue-950 dark:text-blue-300 dark:border-blue-900',
            succeeded:
                'bg-emerald-50 text-emerald-700 border-emerald-200 dark:bg-emerald-950 dark:text-emerald-300 dark:border-emerald-900',
            failed: 'bg-red-50 text-red-700 border-red-200 dark:bg-red-950 dark:text-red-300 dark:border-red-900',
        })[props.status],
);
</script>

<template>
    <span
        :class="
            cn(
                'inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-xs font-medium whitespace-nowrap',
                style,
            )
        "
    >
        <LoaderCircle
            v-if="status === 'processing'"
            class="size-3 animate-spin"
        />
        <Clock
            v-else-if="status === 'pending' || status === 'queued'"
            class="size-3"
        />
        <CircleCheck v-else-if="status === 'succeeded'" class="size-3" />
        <CircleX v-else class="size-3" />
        {{ label }}
    </span>
</template>
