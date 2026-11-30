<?php

namespace App\Models;

use App\Enums\FailureReason;
use App\Enums\GenerationStatus;
use Carbon\CarbonImmutable;
use Database\Factories\GenerationFactory;
use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Attributes\RouteKey;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One image generation, from local submit to Pixelforge's final status.
 * Money columns are integer nanodollars.
 *
 * @property int $id
 * @property string $uuid
 * @property int|null $user_id
 * @property string $idempotency_key
 * @property string|null $provider_id
 * @property GenerationStatus $status
 * @property FailureReason|null $failure_reason
 * @property string|null $error_code
 * @property string|null $error_message
 * @property string $prompt
 * @property string $size
 * @property string $quality
 * @property list<string> $reference_images
 * @property int $estimate_min_nano
 * @property int $estimate_max_nano
 * @property array<string, mixed> $pricing_snapshot
 * @property array<string, string>|null $rates
 * @property int|null $input_text_tokens
 * @property int|null $input_image_tokens
 * @property int|null $output_tokens
 * @property int|null $reasoning_tokens
 * @property int|null $provider_cost_nano
 * @property int|null $charge_nano
 * @property string|null $image_url
 * @property CarbonImmutable|null $image_url_expires_at
 * @property int $submit_attempts
 * @property int $server_error_attempts
 * @property CarbonImmutable|null $submitted_at
 * @property CarbonImmutable|null $provider_created_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User|null $user
 */
#[Guarded(['id'])]
#[RouteKey('uuid')]
class Generation extends Model
{
    /** @use HasFactory<GenerationFactory> */
    use HasFactory;

    // Mirrors Pixelforge's create-generation rules.
    public const SIZES = ['1024x1024', '1536x1024', '1024x1536'];

    public const QUALITIES = ['low', 'medium', 'high'];

    public const MAX_PROMPT_CHARS = 4000;

    public const MAX_REFERENCE_IMAGES = 4;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => GenerationStatus::class,
            'failure_reason' => FailureReason::class,
            'reference_images' => 'array',
            'pricing_snapshot' => 'array',
            'rates' => 'array',
            'estimate_min_nano' => 'integer',
            'estimate_max_nano' => 'integer',
            'provider_cost_nano' => 'integer',
            'charge_nano' => 'integer',
            'image_url_expires_at' => 'datetime',
            'submitted_at' => 'datetime',
            'provider_created_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<CreditTransaction, $this>
     */
    public function creditTransactions(): HasMany
    {
        return $this->hasMany(CreditTransaction::class);
    }

    public function isTerminal(): bool
    {
        return $this->status->isTerminal();
    }

    /**
     * Pixelforge's signed image URLs stop working 24 h after completion.
     */
    public function imageIsAvailable(): bool
    {
        return $this->image_url !== null
            && $this->image_url_expires_at !== null
            && $this->image_url_expires_at->isFuture();
    }
}
