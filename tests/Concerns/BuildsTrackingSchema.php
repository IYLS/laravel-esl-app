<?php

namespace Tests\Concerns;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Varias migraciones del proyecto usan DDL exclusivo de PostgreSQL, así que las
 * pruebas de los exports arman en SQLite en memoria sólo el esquema que tocan.
 */
trait BuildsTrackingSchema
{
    protected function useInMemorySqlite(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');
    }

    /**
     * Esquema mínimo que necesita el export, con los mismos nombres de columna
     * que las migraciones del proyecto.
     */
    protected function buildTrackingSchema(): void
    {
        Schema::create('groups', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('leaderboard_enabled')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->string('title')->nullable();
            $table->string('video_name')->nullable();
            $table->string('video_copyright')->nullable();
            $table->boolean('cultural_notes_enabled')->default(false);
            $table->text('cultural_notes')->nullable();
            $table->boolean('listening_tips_enabled')->default(false);
            $table->text('listening_tips')->nullable();
            $table->boolean('transcript_enabled')->default(false);
            $table->text('transcript')->nullable();
            $table->boolean('glossary_enabled')->default(false);
            $table->text('glossary')->nullable();
            $table->boolean('translation_enabled')->default(false);
            $table->text('translation')->nullable();
            $table->boolean('dictionary_enabled')->default(false);
            $table->text('dictionary')->nullable();
            $table->integer('position')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('unit_group', function (Blueprint $table) {
            $table->id();
            $table->integer('unit_id');
            $table->integer('group_id');
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('user_id')->nullable();
            $table->string('name');
            $table->string('password');
            $table->string('role')->nullable();
            $table->string('email')->nullable();
            $table->string('age')->nullable();
            $table->string('gender')->nullable();
            $table->string('language')->nullable();
            $table->string('avatar')->nullable();
            $table->boolean('activated')->default(true);
            $table->integer('group_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('sections', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('underscore_name')->nullable();
            $table->text('instructions')->nullable();
            $table->integer('position')->nullable();
            $table->integer('unit_id');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('exercise_types', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('underscore_name')->nullable();
            $table->string('description')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('exercises', function (Blueprint $table) {
            $table->id();
            $table->string('title')->nullable();
            $table->string('heading_title')->nullable();
            $table->string('category')->nullable();
            $table->string('subtype')->nullable();
            $table->integer('position')->nullable();
            $table->integer('section_id');
            $table->integer('exercise_type_id');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('questions', function (Blueprint $table) {
            $table->id();
            $table->text('statement')->nullable();
            $table->text('answer')->nullable();
            $table->string('correct_answer')->nullable();
            $table->boolean('personal_response')->default(false);
            $table->boolean('exclusive_responses')->default(false);
            $table->integer('position')->nullable();
            $table->integer('exercise_id');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('tracking', function (Blueprint $table) {
            $table->id();
            $table->string('intent_number');
            $table->string('submit_action', 20)->default('check');
            $table->unsignedInteger('reset_count')->default(0);
            $table->integer('time_spent_in_seconds')->default(0);
            $table->string('correct_answers')->nullable();
            $table->string('wrong_answers')->nullable();
            $table->integer('exercise_id');
            $table->unsignedBigInteger('unit_id')->nullable();
            $table->integer('user_id');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('user_responses', function (Blueprint $table) {
            $table->id();
            $table->text('response');
            $table->integer('question_id');
            $table->integer('tracking_id');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('tracking_help_usage', function (Blueprint $table) {
            $table->id();
            $table->integer('tracking_id');
            $table->string('help_type');
            $table->integer('open_count')->default(0);
            $table->integer('time_spent_seconds')->default(0);
            $table->timestamps();
        });

        Schema::create('tracking_feedback_usage', function (Blueprint $table) {
            $table->id();
            $table->integer('tracking_id');
            $table->integer('question_id')->nullable();
            $table->string('feedback_type');
            $table->integer('open_count')->default(0);
            $table->unsignedInteger('time_spent_seconds')->default(0);
            $table->timestamps();
        });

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
        });

        Schema::create('comments', function (Blueprint $table) {
            $table->id();
            $table->text('title');
            $table->text('content');
            $table->integer('user_id')->nullable();
            $table->integer('group_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('keywords', function (Blueprint $table) {
            $table->id();
            $table->string('keyword');
            $table->text('description')->nullable();
            $table->integer('unit_id');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('glossed_words', function (Blueprint $table) {
            $table->id();
            $table->string('word');
            $table->text('description')->nullable();
            $table->integer('unit_id');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('alternatives', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->boolean('correct_alt')->default(false);
            $table->integer('question_id');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('feedback_types', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('short_description')->nullable();
            $table->string('level')->nullable();
            $table->boolean('text_based')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('feedback', function (Blueprint $table) {
            $table->id();
            $table->text('message')->nullable();
            $table->string('audio_name')->nullable();
            $table->string('image_name')->nullable();
            $table->integer('feedback_type_id');
            $table->integer('exercise_id')->nullable();
            $table->integer('question_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }
}
