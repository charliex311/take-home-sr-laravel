<?php

namespace App\Pixelforge;

final class Backoff
{
    /**
     * Seconds to wait before retry number $attempt (1-based): base × 2^(attempt−1),
     * capped, never sooner than Pixelforge's Retry-After, plus up to 20% random
     * jitter so a burst of waiting jobs doesn't retry in lockstep.
     */
    public static function seconds(int $attempt, int $base, int $cap, ?int $retryAfter = null): int
    {
        $exponential = min($cap, $base * 2 ** (min(max($attempt, 1), 10) - 1));
        $wait = max($exponential, $retryAfter ?? 0);

        return $wait + random_int(0, intdiv($wait, 5));
    }
}
