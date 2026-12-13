<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_interaction_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('unit_id');
            $table->unsignedBigInteger('exercise_id')->nullable();
            $table->unsignedBigInteger('question_id')->nullable();
            $table->unsignedBigInteger('tracking_id')->nullable();
            $table->unsignedInteger('attempt_number')->default(1);
            $table->string('event_category', 30);
            $table->string('event_type', 40);
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->decimal('video_time_from', 8, 2)->nullable();
            $table->decimal('video_time_to', 8, 2)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->index(['user_id', 'unit_id', 'occurred_at'], 'sie_user_unit_occurred_idx');
            $table->index(['exercise_id', 'user_id'], 'sie_exercise_user_idx');
            $table->index('tracking_id', 'sie_tracking_idx');

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('unit_id')->references('id')->on('units')->cascadeOnDelete();
            $table->foreign('exercise_id')->references('id')->on('exercises')->nullOnDelete();
            $table->foreign('question_id')->references('id')->on('questions')->nullOnDelete();
            $table->foreign('tracking_id')->references('id')->on('tracking')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_interaction_events');
    }
};
