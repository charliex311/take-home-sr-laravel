import { onMounted, onUnmounted, ref } from 'vue';
import type { Ref } from 'vue';

/**
 * The current time, ticking every `intervalMs`, or null until the page has
 * mounted in the browser.
 *
 * Starting at null keeps server rendering and the browser's first render
 * identical (no "3 minutes ago" on the server vs "4 minutes ago" in the
 * browser, no server time zone vs the user's): show something stable while
 * it is null, then switch to the live value.
 */
export function useNow(intervalMs = 30_000): Ref<number | null> {
    const now = ref<number | null>(null);
    let timer: ReturnType<typeof setInterval> | undefined;

    onMounted(() => {
        now.value = Date.now();
        timer = setInterval(() => (now.value = Date.now()), intervalMs);
    });
    onUnmounted(() => clearInterval(timer));

    return now;
}
