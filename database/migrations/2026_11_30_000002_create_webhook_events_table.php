<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            // Pixelforge's evt_… id. The unique index is what makes duplicate deliveries a no-op.
            $table->string('event_id')->unique();
            $table->string('type', 40);
            $table->string('provider_generation_id')->nullable()->index();
            $table->unsignedSmallInteger('delivery_attempt')->nullable();
            $table->jsonb('payload');
            // Null when the event matched none of our generations.
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
    }
};
