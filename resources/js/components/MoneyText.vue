<script setup lang="ts">
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import type { Money } from '@/types/generations';

defineProps<{ money: Money }>();
</script>

<template>
    <!-- 4 decimals on screen, the exact 9-decimal amount on hover or focus. -->
    <Tooltip>
        <TooltipTrigger as-child>
            <span
                tabindex="0"
                class="cursor-help tabular-nums underline decoration-dotted underline-offset-4"
                :aria-label="`${money.display} (exactly ${money.exact})`"
                >{{ money.display }}</span
            >
        </TooltipTrigger>
        <TooltipContent>Exactly {{ money.exact }}</TooltipContent>
    </Tooltip>
</template>
