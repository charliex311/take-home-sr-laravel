<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { Wallet } from '@lucide/vue';
import { computed, ref } from 'vue';
import BuyCredits from '@/components/credits/BuyCredits.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { index } from '@/routes/credits';

const page = usePage();
const credits = computed(() => page.props.credits);
const open = ref(false);

const onHold = computed(
    () => credits.value && credits.value.held.exact !== '$0.000000000',
);
</script>

<template>
    <div v-if="credits" class="flex items-center gap-2">
        <Link
            :href="index()"
            class="flex items-center gap-1.5 rounded-md px-2 py-1 text-sm hover:bg-accent"
            :title="
                onHold
                    ? `${credits.held.display} is on hold for generations in progress`
                    : 'Your credit balance'
            "
        >
            <Wallet class="size-4 text-muted-foreground" />
            <span class="sr-only">Balance:</span>
            <span class="font-medium tabular-nums">{{
                credits.balance.display
            }}</span>
            <span
                v-if="onHold"
                class="hidden text-xs text-muted-foreground sm:inline"
                >+ {{ credits.held.display }} on hold</span
            >
        </Link>
        <Dialog v-model:open="open">
            <DialogTrigger as-child>
                <Button
                    size="sm"
                    :variant="credits.empty ? 'default' : 'outline'"
                    >Buy credits</Button
                >
            </DialogTrigger>
            <DialogContent class="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Buy credits</DialogTitle>
                    <DialogDescription>
                        Balance: {{ credits.balance.display }}. Each generation
                        holds up to its estimate while it runs, then you pay the
                        exact cost.
                    </DialogDescription>
                </DialogHeader>
                <BuyCredits @purchased="open = false" />
            </DialogContent>
        </Dialog>
    </div>
</template>
