<script setup lang="ts">
import { ImagePlus, X } from '@lucide/vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';

const props = defineProps<{
    max: number;
    errors: Partial<Record<string, string>>;
}>();

const urls = defineModel<string[]>({ required: true });

const isHttpUrl = (url: string) => /^https?:\/\/\S+$/i.test(url.trim());

function rowError(url: string, index: number): string | undefined {
    if (url.trim() !== '' && !isHttpUrl(url)) {
        return 'Use a link starting with http:// or https://';
    }

    return props.errors[`reference_images.${index}`];
}

function add(): void {
    if (urls.value.length < props.max) {
        urls.value.push('');
    }
}

function remove(index: number): void {
    urls.value.splice(index, 1);
}
</script>

<template>
    <fieldset class="grid gap-2">
        <legend class="text-sm font-medium">
            Reference images
            <span class="font-normal text-muted-foreground"
                >(optional, up to {{ max }})</span
            >
        </legend>
        <p class="text-xs text-muted-foreground">
            Links that guide the style. Each one adds 765 input tokens to the
            price.
        </p>

        <div v-for="(url, index) in urls" :key="index" class="grid gap-1">
            <div class="flex gap-2">
                <input
                    v-model="urls[index]"
                    type="url"
                    inputmode="url"
                    placeholder="https://example.com/style.png"
                    :aria-label="`Reference image ${index + 1}`"
                    :aria-invalid="!!rowError(url, index)"
                    class="h-9 w-full min-w-0 rounded-md border border-input bg-transparent px-3 py-1 text-base shadow-xs outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 aria-invalid:border-destructive md:text-sm dark:bg-input/30"
                />
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    :aria-label="`Remove reference image ${index + 1}`"
                    @click="remove(index)"
                >
                    <X />
                </Button>
            </div>
            <InputError :message="rowError(url, index)" />
        </div>

        <InputError :message="errors.reference_images" />

        <div>
            <Button
                type="button"
                variant="outline"
                size="sm"
                :disabled="urls.length >= max"
                @click="add"
            >
                <ImagePlus />
                Add reference image
            </Button>
        </div>
    </fieldset>
</template>
