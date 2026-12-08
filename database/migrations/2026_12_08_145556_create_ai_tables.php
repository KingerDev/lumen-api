<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The AI companion: a profile of the writer, a short note per analysed day
 * (with tomorrow's questions and an occasional insight) and the hypotheses the
 * questions are trying to confirm or refute.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Append-only: every rewrite or hand edit is a new row, so a bad
        // weekly rewrite can always be rolled back by reading the one before.
        Schema::create('ai_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->longText('content');
            // seed = imported, weekly = model rewrite, user = edited in the app
            $table->string('source', 20);
            $table->timestamps();
            $table->index(['user_id', 'id']);
        });

        Schema::create('ai_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The writer's local calendar day the analysis is about.
            $table->date('day');
            $table->text('note');
            // Questions for the *next* day: [{id, text, why}]
            $table->json('questions');
            $table->text('insight')->nullable();
            $table->string('model', 64);
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->timestamps();
            $table->unique(['user_id', 'day']);
        });

        Schema::create('ai_hypotheses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Short stable slug the model uses to refer back to it (e.g. "spanok-nalada").
            $table->string('key', 64);
            $table->text('statement');
            // open | confirmed | refuted | dropped
            $table->string('status', 20)->default('open');
            $table->text('evidence')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_hypotheses');
        Schema::dropIfExists('ai_days');
        Schema::dropIfExists('ai_profiles');
    }
};
