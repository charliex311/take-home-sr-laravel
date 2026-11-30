<?php

namespace App\Console\Commands;

use App\Enums\GenerationStatus;
use App\Generations\RefreshGeneration;
use App\Models\Generation;
use App\Pixelforge\PixelforgeException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;

/**
 * Safety net for lost webhooks and lost jobs. Runs every minute.
 *
 *  - pending, untouched for 2+ minutes: its submit job was lost → send again.
 *  - queued/processing, untouched for 2+ minutes: no webhook came → poll it.
 *
 * At most 20 API calls per run, oldest first, to stay well inside
 * Pixelforge's 60 requests/minute (shared with live traffic).
 */
#[Signature('pixelforge:reconcile')]
#[Description('Resend lost submissions and poll generations whose webhooks never arrived')]
class ReconcileGenerations extends Command
{
    public const STALE_MINUTES = 2;

    public const MAX_CALLS_PER_RUN = 20;

    public function handle(RefreshGeneration $refresh): int
    {
        $stuck = Generation::query()
            ->whereIn('status', GenerationStatus::inFlight())
            ->where('updated_at', '<', now()->subMinutes(self::STALE_MINUTES))
            ->orderBy('updated_at')
            ->limit(self::MAX_CALLS_PER_RUN)
            ->get();

        $calls = 0;

        foreach ($stuck as $generation) {
            try {
                $calls += (int) $refresh->handle($generation);
            } catch (PixelforgeException $e) {
                if ($e->status === 429) {
                    $this->warn('Pixelforge rate limit reached; stopping this run.');
                    break;
                }

                Log::warning('Reconcile could not refresh a generation.', ['generation' => $generation->uuid, 'code' => $e->errorCode]);
            } catch (ConnectionException $e) {
                Log::warning('Reconcile could not reach Pixelforge.', ['generation' => $generation->uuid]);
            }
        }

        $this->info("Checked {$stuck->count()} stuck generation(s) with {$calls} Pixelforge call(s).");

        return self::SUCCESS;
    }
}
