<?php

namespace App\Pixelforge;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Thin wrapper over Pixelforge's authenticated API.
 *
 * It never retries on its own: callers (the submit job, reconcile) own the
 * retry policy, so every attempt is counted and capped in one place.
 */
class PixelforgeClient
{
    /**
     * POST /v1/generations. The Idempotency-Key makes retries safe: the same
     * key and params replay the existing generation instead of creating one.
     *
     * @param  array<string, mixed>  $params
     * @return array<mixed> the generation object
     *
     * @throws PixelforgeException|ConnectionException
     */
    public function createGeneration(array $params, string $idempotencyKey): array
    {
        $response = $this->request()
            ->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->post('/generations', $params);

        return $this->object($response);
    }

    /**
     * GET /v1/generations/{id}.
     *
     * @return array<mixed>
     *
     * @throws PixelforgeException|ConnectionException
     */
    public function getGeneration(string $id): array
    {
        return $this->object($this->request()->get('/generations/'.rawurlencode($id)));
    }

    /**
     * GET /v1/usage: what Pixelforge billed this API key per UTC completion
     * day, both dates inclusive (at most 92 days). Days without usage are
     * included with zeros.
     *
     * @return array<mixed>
     *
     * @throws PixelforgeException|ConnectionException
     */
    public function usage(string $startDate, string $endDate): array
    {
        return $this->object($this->request()->get('/usage', [
            'start_date' => $startDate,
            'end_date' => $endDate,
        ]));
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl((string) config('pixelforge.base_url'))
            ->withToken((string) config('pixelforge.api_key'))
            ->acceptJson()
            ->asJson()
            ->timeout(10);
    }

    /**
     * @return array<mixed>
     */
    private function object(Response $response): array
    {
        if (! $response->successful()) {
            throw PixelforgeException::fromResponse($response);
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw new PixelforgeException($response->status(), 'invalid_response', 'Pixelforge returned a body that is not a JSON object.');
        }

        return $data;
    }
}
