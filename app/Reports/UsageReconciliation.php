<?php

namespace App\Reports;

use App\Pixelforge\PixelforgeClient;
use App\Pixelforge\PixelforgeException;
use App\Support\Nano;
use Brick\Math\Exception\MathException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;

/**
 * Compares our provider cost per completion day with what Pixelforge says it
 * billed this environment's API key (GET /v1/usage, the source of truth).
 * Equal to the nanodollar is a match; anything else shows the difference.
 *
 * A difference means our records and Pixelforge's disagree: for example a
 * generation we gave up on locally that Pixelforge still completed, or a
 * webhook and poll that both never arrived.
 */
final class UsageReconciliation
{
    public function __construct(private readonly PixelforgeClient $client) {}

    /**
     * @param  array<string, Totals>  $ours  ProfitReport::perDay()
     * @return array{
     *     error: string|null,
     *     days: list<array{date: string, ours: array{generations: int, cost: string}, pixelforge: array{generations: int, cost: string}|null, match: bool, difference: string|null}>,
     *     matched: int,
     *     mismatched: int,
     * }
     */
    public function compare(array $ours, CarbonImmutable $start, CarbonImmutable $end): array
    {
        try {
            $theirs = $this->theirs($this->client->usage($start->toDateString(), $end->toDateString()));
        } catch (ConnectionException) {
            return $this->failed($ours, 'Could not reach Pixelforge. Reload to try again.');
        } catch (PixelforgeException $e) {
            return $this->failed($ours, "Pixelforge answered {$e->status} ({$e->errorCode}): {$e->getMessage()}");
        } catch (MathException|\UnexpectedValueException $e) {
            Log::error('Unexpected /v1/usage response', ['error' => $e->getMessage()]);

            return $this->failed($ours, 'Pixelforge returned usage in a format this report does not understand.');
        }

        $days = [];
        $matched = 0;

        foreach ($ours as $date => $totals) {
            $their = $theirs[$date] ?? ['generations' => 0, 'cost' => 0];
            $match = $totals->cost === $their['cost'];
            $matched += $match ? 1 : 0;

            $days[] = [
                'date' => $date,
                'ours' => ['generations' => $totals->generations, 'cost' => Nano::present($totals->cost)['exact']],
                'pixelforge' => ['generations' => $their['generations'], 'cost' => Nano::present($their['cost'])['exact']],
                'match' => $match,
                // Ours minus theirs: positive means we recorded more cost than Pixelforge billed.
                'difference' => $match ? null : Nano::present($totals->cost - $their['cost'])['exact'],
            ];
        }

        return ['error' => null, 'days' => $days, 'matched' => $matched, 'mismatched' => count($days) - $matched];
    }

    /**
     * @param  array<mixed>  $usage
     * @return array<string, array{generations: int, cost: int}>
     */
    private function theirs(array $usage): array
    {
        if (! isset($usage['data']) || ! is_array($usage['data'])) {
            throw new \UnexpectedValueException('usage.data is missing');
        }

        $perDay = [];

        foreach ($usage['data'] as $day) {
            if (! is_array($day) || ! is_string($day['date'] ?? null) || ! is_string($day['cost_usd'] ?? null) || ! is_int($day['generations'] ?? null)) {
                throw new \UnexpectedValueException('usage day has an unexpected shape');
            }

            $perDay[$day['date']] = ['generations' => $day['generations'], 'cost' => Nano::fromUsd($day['cost_usd'])];
        }

        return $perDay;
    }

    /**
     * @param  array<string, Totals>  $ours
     * @return array{error: string, days: list<array{date: string, ours: array{generations: int, cost: string}, pixelforge: null, match: false, difference: null}>, matched: int, mismatched: int}
     */
    private function failed(array $ours, string $error): array
    {
        $days = [];

        foreach ($ours as $date => $totals) {
            $days[] = [
                'date' => $date,
                'ours' => ['generations' => $totals->generations, 'cost' => Nano::present($totals->cost)['exact']],
                'pixelforge' => null,
                'match' => false,
                'difference' => null,
            ];
        }

        return ['error' => $error, 'days' => $days, 'matched' => 0, 'mismatched' => 0];
    }
}
