<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An append-only credit ledger. A user's balance is the sum of their rows.
 *
 *   purchase      +amount   fake "Buy credits" ($1, $5, $20)
 *   hold          -max      on submit: the estimate's upper bound is set aside
 *   hold_release  +max      when the generation finishes, either way
 *   charge        -actual   on success only: the exact charge
 *
 * Rows are never updated or deleted, so the history explains every balance.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('generation_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 20);
            $table->bigInteger('amount_nano'); // signed
            // Purchases only: the browser's key, so a double click buys once.
            $table->uuid('idempotency_key')->nullable()->unique();
            $table->timestamps();

            // At most one hold, one release and one charge per generation, even if a
            // bug or a race tried twice. NULL generation_ids (purchases) don't collide.
            $table->unique(['generation_id', 'type']);
            $table->index(['user_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_transactions');
    }
};
