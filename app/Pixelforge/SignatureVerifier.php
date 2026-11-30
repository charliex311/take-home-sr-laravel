<?php

namespace App\Pixelforge;

/**
 * Checks the Pixelforge-Signature header: "t=<unix>,v1=<hex>", where v1 is the
 * hex HMAC-SHA256 of "<t>.<raw body>" keyed with the API key's webhook signing secret.
 */
class SignatureVerifier
{
    /** Reject signatures more than 5 minutes old (or ahead): stops replays. */
    public const TOLERANCE_SECONDS = 300;

    public function verify(?string $header, string $rawBody, string $secret, ?int $now = null): bool
    {
        $parts = $this->parse((string) $header);

        if ($parts === null || $secret === '') {
            return false;
        }

        [$timestamp, $signatures] = $parts;

        if (abs(($now ?? time()) - $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);

        foreach ($signatures as $signature) {
            // Constant-time comparison: timing can't leak how much of a guess was right.
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{0: int, 1: list<string>}|null timestamp and every v1 signature, or null if malformed
     */
    private function parse(string $header): ?array
    {
        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');

            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && $value !== '') {
                $signatures[] = $value;
            }
        }

        return $timestamp === null || $signatures === [] ? null : [$timestamp, $signatures];
    }
}
