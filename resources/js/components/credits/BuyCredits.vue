<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { purchase } from '@/routes/credits';

withDefaults(defineProps<{ size?: 'sm' | 'default' }>(), {
    size: 'default',
});

const emit = defineEmits<{ purchased: [] }>();

const amounts = [1, 5, 20] as const;

// One key per purchase intent: a double click or a retried request sends the
// same key, and the server adds the credits only once. A new key is made
// after each completed purchase.
const key = ref(crypto.randomUUID());
const buying = ref<number | null>(null);

function buy(dollars: number): void {
    if (buying.value !== null) {
        return;
    }

    router.post(
        purchase().url,
        { dollars, idempotency_key: key.value },
        {
            preserveScroll: true,
            onStart: () => (buying.value = dollars),
            onSuccess: () => {
                key.value = crypto.randomUUID();
                emit('purchased');
            },
            onFinish: () => (buying.value = null),
        },
    );
}
</script>

<template>
    <div class="grid gap-2">
        <div class="flex flex-wrap gap-2" role="group" aria-label="Buy credits">
            <Button
                v-for="dollars in amounts"
                :key="dollars"
                type="button"
                variant="outline"
                :size="size"
                :disabled="buying !== null"
                @click="buy(dollars)"
            >
                <Spinner v-if="buying === dollars" />
                Buy ${{ dollars }}
            </Button>
        </div>
        <p class="text-xs text-muted-foreground">
            A fake purchase for this demo: credits are added instantly and
            nothing is paid.
        </p>
    </div>
</template>
