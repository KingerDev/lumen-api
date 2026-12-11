<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Daily Apple Health summaries, sent by the app for the AI companion only.
 * One row per user and day; the app re-sends the last week, so a day keeps
 * filling in (sleep arrives the next morning) and the row is overwritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('health_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->json('data');
            $table->timestamps();

            $table->unique(['user_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('health_days');
    }
};
