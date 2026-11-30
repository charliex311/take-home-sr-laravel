<script setup lang="ts">
import { cn } from '@/lib/utils';
import type { Option } from '@/types/generations';

defineProps<{
    label: string;
    options: Option[];
}>();

const model = defineModel<string>({ required: true });

// Arrow keys move between options, like a native radio group.
function move(options: Option[], step: number): void {
    const index = options.findIndex((o) => o.value === model.value);
    const next = options[(index + step + options.length) % options.length];
    model.value = next.value;
}
</script>

<template>
    <div
        role="radiogroup"
        :aria-label="label"
        class="grid auto-cols-fr grid-flow-col gap-1 rounded-lg border bg-muted/40 p-1"
        @keydown.right.prevent="move(options, 1)"
        @keydown.down.prevent="move(options, 1)"
        @keydown.left.prevent="move(options, -1)"
        @keydown.up.prevent="move(options, -1)"
    >
        <button
            v-for="option in options"
            :key="option.value"
            type="button"
            role="radio"
            :aria-checked="model === option.value"
            :tabindex="model === option.value ? 0 : -1"
            :class="
                cn(
                    'flex flex-col items-center rounded-md px-3 py-2 text-sm transition-colors focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none',
                    model === option.value
                        ? 'bg-background font-medium shadow-sm'
                        : 'text-muted-foreground hover:text-foreground',
                )
            "
            @click="model = option.value"
        >
            <span>{{ option.label }}</span>
            <span class="text-xs text-muted-foreground">{{ option.hint }}</span>
        </button>
    </div>
</template>
