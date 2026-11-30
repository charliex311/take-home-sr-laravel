<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('generations', function (Blueprint $table) {
            $table->id();
            // Public id used in URLs and sent to Pixelforge as metadata.app_generation_id.
            $table->uuid('uuid')->unique();
            // Money records outlive account deletion, so the admin report keeps matching /v1/usage.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // Sent as the Idempotency-Key header: every retry of the POST reuses it.
            $table->uuid('idempotency_key')->unique();
            // Pixelforge's gen_… id. Unique so two local rows can never claim one generation.
            $table->string('provider_id')->nullable()->unique();

            $table->string('status', 20);
            $table->string('failure_reason', 20)->nullable();
            $table->string('error_code', 60)->nullable();
            $table->text('error_message')->nullable();

            $table->text('prompt');
            $table->string('size', 20);
            $table->string('quality', 10);
            $table->jsonb('reference_images');

            // All money is integer nanodollars (1 USD = 1,000,000,000).
            $table->bigInteger('estimate_min_nano');
            $table->bigInteger('estimate_max_nano');
            $table->jsonb('pricing_snapshot');

            // Rates the generation is billed at, fixed by Pixelforge at creation.
            $table->jsonb('rates')->nullable();
            $table->integer('input_text_tokens')->nullable();
            $table->integer('input_image_tokens')->nullable();
            $table->integer('output_tokens')->nullable();
            $table->integer('reasoning_tokens')->nullable();
            $table->bigInteger('provider_cost_nano')->nullable();
            $table->bigInteger('charge_nano')->nullable();

            $table->text('image_url')->nullable();
            $table->timestamp('image_url_expires_at')->nullable();

            $table->unsignedSmallInteger('submit_attempts')->default(0);
            // Counted separately from 429 waits: 5xx/timeouts are capped by count, 429s by time.
            $table->unsignedSmallInteger('server_error_attempts')->default(0);
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('provider_created_at')->nullable();
            $table->timestamp('started_at')->nullable();
            // Pixelforge's completed_at: /v1/usage bills by this UTC day.
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index(['status', 'updated_at']);
            $table->index('completed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('generations');
    }
};
