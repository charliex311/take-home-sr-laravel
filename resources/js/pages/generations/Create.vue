<script setup lang="ts">
import { Head, useForm, useHttp } from '@inertiajs/vue3';
import { watchDebounced } from '@vueuse/core';
import { computed, onMounted, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import EstimatePanel from '@/components/generations/EstimatePanel.vue';
import ReferenceImagesField from '@/components/generations/ReferenceImagesField.vue';
import SegmentedControl from '@/components/generations/SegmentedControl.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { create, estimate as estimateRoute, store } from '@/routes/generations';
import type { Estimate, Option } from '@/types/generations';

const props = defineProps<{
    sizes: Option[];
    qualities: Option[];
    maxPromptChars: number;
    maxReferenceImages: number;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Generate', href: create() }],
    },
});

type GenerationForm = {
    prompt: string;
    size: string;
    quality: string;
    reference_images: string[];
};

const form = useForm<GenerationForm>({
    prompt: '',
    size: '1024x1024',
    quality: 'medium',
    reference_images: [],
});

// --- Live estimate: priced by the server, so there is one source of truth. ---

const pricing = useHttp<GenerationForm, Estimate>({
    prompt: '',
    size: '1024x1024',
    quality: 'medium',
    reference_images: [],
});
const pricesUnavailable = ref(false);

async function refreshEstimate(): Promise<void> {
    pricing.cancel(); // a newer keystroke wins
    pricing.prompt = form.prompt;
    pricing.size = form.size;
    pricing.quality = form.quality;
    pricing.reference_images = filledReferences.value;

    let cancelled = false;

    try {
        await pricing.submit(estimateRoute(), {
            onCancel: () => (cancelled = true),
        });
        pricesUnavailable.value = false;
    } catch {
        // 422 means the form is mid-edit (shown on the form itself); keep the last price.
        pricesUnavailable.value = !cancelled && !pricing.hasErrors;
    }
}

onMounted(refreshEstimate);
watchDebounced(() => form.data(), refreshEstimate, {
    debounce: 300,
    deep: true,
});

// --- Client-side checks, mirroring the server's rules for instant feedback. ---

const filledReferences = computed(() =>
    form.reference_images.filter((url) => url.trim() !== ''),
);
const promptLength = computed(() => [...form.prompt].length); // code points, like mb_strlen
const promptTooLong = computed(() => promptLength.value > props.maxPromptChars);
const isHttpUrl = (url: string) => /^https?:\/\/\S+$/i.test(url.trim());
const badReference = (url: string) => url.trim() !== '' && !isHttpUrl(url);

const canSubmit = computed(
    () =>
        form.prompt.trim() !== '' &&
        !promptTooLong.value &&
        !form.reference_images.some(badReference) &&
        !form.processing,
);

function submit(): void {
    form.post(store().url, {
        preserveScroll: true,
        onSuccess: () => form.reset('prompt', 'reference_images'),
    });
}
</script>

<template>
    <Head title="Generate" />

    <div
        class="mx-auto grid w-full max-w-5xl gap-6 p-4 lg:grid-cols-[1fr_20rem] lg:items-start"
    >
        <form class="grid gap-6" novalidate @submit.prevent="submit">
            <div>
                <h1 class="text-xl font-semibold tracking-tight">
                    Generate an image
                </h1>
                <p class="text-sm text-muted-foreground">
                    Describe it, pick a size and quality, and see the price
                    before you send it.
                </p>
            </div>

            <div class="grid gap-2">
                <div class="flex items-baseline justify-between">
                    <Label for="prompt">Prompt</Label>
                    <span
                        id="prompt-count"
                        class="text-xs tabular-nums"
                        :class="
                            promptTooLong
                                ? 'font-medium text-destructive'
                                : 'text-muted-foreground'
                        "
                    >
                        {{ promptLength.toLocaleString('en-US') }} /
                        {{ maxPromptChars.toLocaleString('en-US') }}
                    </span>
                </div>
                <textarea
                    id="prompt"
                    v-model="form.prompt"
                    rows="6"
                    required
                    placeholder="A lighthouse on a cliff at dawn, oil painting"
                    aria-describedby="prompt-count prompt-tip"
                    :aria-invalid="promptTooLong || !!form.errors.prompt"
                    class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-base shadow-xs outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 aria-invalid:border-destructive md:text-sm dark:bg-input/30"
                />
                <InputError
                    :message="
                        promptTooLong
                            ? `Prompts can be at most ${maxPromptChars.toLocaleString('en-US')} characters.`
                            : form.errors.prompt
                    "
                />
                <p id="prompt-tip" class="text-xs text-muted-foreground">
                    Testing? Add <code>[succeed]</code>, <code>[fail]</code>,
                    <code>[slow]</code>, <code>[duplicate]</code>,
                    <code>[overloaded]</code> or <code>[blocked]</code> anywhere
                    in the prompt.
                </p>
            </div>

            <div class="grid gap-2">
                <Label id="size-label">Size</Label>
                <SegmentedControl
                    v-model="form.size"
                    label="Size"
                    :options="sizes"
                />
                <InputError :message="form.errors.size" />
            </div>

            <div class="grid gap-2">
                <Label id="quality-label">Quality</Label>
                <SegmentedControl
                    v-model="form.quality"
                    label="Quality"
                    :options="qualities"
                />
                <InputError :message="form.errors.quality" />
            </div>

            <ReferenceImagesField
                v-model="form.reference_images"
                :max="maxReferenceImages"
                :errors="form.errors"
            />

            <div class="flex items-center gap-3">
                <Button type="submit" :disabled="!canSubmit">
                    <Spinner v-if="form.processing" />
                    Generate
                </Button>
                <span class="text-sm text-muted-foreground">
                    Nothing is charged until the image is ready.
                </span>
            </div>
        </form>

        <aside class="lg:sticky lg:top-4">
            <EstimatePanel
                :estimate="pricing.response"
                :loading="pricing.processing"
                :unavailable="pricesUnavailable"
            />
        </aside>
    </div>
</template>
