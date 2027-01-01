<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The yearly review: the companion reads a whole finished year, asks a few
 * questions about it and — with the answers — writes the review.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_years', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            // reading → questions → writing → ready, or failed
            $table->string('status', 20);
            // [{id, text, why, options}]
            $table->json('questions')->nullable();
            // {question id: answer}; null until the writer submits them, which
            // is also how a retry knows which of the two steps failed.
            $table->json('answers')->nullable();
            $table->json('review')->nullable();
            // Apple Health totals of the year, counted here rather than by the model.
            $table->json('health')->nullable();
            // A note to oneself, sealed until the next review.
            $table->text('capsule')->nullable();
            // Claim of the run in progress; an old one means the run died.
            $table->timestamp('claimed_at')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('model', 64)->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->timestamps();
            $table->unique(['user_id', 'year']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_years');
    }
};
