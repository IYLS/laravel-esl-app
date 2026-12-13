<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tracking', function (Blueprint $table) {
            $table->unsignedBigInteger('unit_id')->nullable()->after('exercise_id');
            $table->string('submit_action', 20)->default('check')->after('intent_number');
            $table->unsignedInteger('reset_count')->default(0)->after('submit_action');

            $table->index('unit_id');
            $table->foreign('unit_id')
                ->references('id')
                ->on('units')
                ->nullOnDelete();
        });

        $driver = DB::getDriverName();
        if ($driver === 'pgsql') {
            DB::statement(<<<'SQL'
                UPDATE tracking AS t
                SET unit_id = u.id
                FROM exercises AS e
                JOIN sections AS s ON s.id = e.section_id
                JOIN units AS u ON u.id = s.unit_id
                WHERE e.id = t.exercise_id
                  AND t.unit_id IS NULL
                SQL);
        } elseif ($driver === 'mysql') {
            DB::statement(<<<'SQL'
                UPDATE tracking AS t
                JOIN exercises AS e ON e.id = t.exercise_id
                JOIN sections AS s ON s.id = e.section_id
                JOIN units AS u ON u.id = s.unit_id
                SET t.unit_id = u.id
                WHERE t.unit_id IS NULL
                SQL);
        } else {
            DB::statement(<<<'SQL'
                UPDATE tracking
                SET unit_id = (
                    SELECT u.id
                    FROM exercises AS e
                    JOIN sections AS s ON s.id = e.section_id
                    JOIN units AS u ON u.id = s.unit_id
                    WHERE e.id = tracking.exercise_id
                )
                WHERE unit_id IS NULL
                SQL);
        }

        Schema::table('tracking_feedback_usage', function (Blueprint $table) {
            $table->unsignedInteger('time_spent_seconds')->default(0)->after('open_count');
        });
    }

    public function down(): void
    {
        Schema::table('tracking_feedback_usage', function (Blueprint $table) {
            $table->dropColumn('time_spent_seconds');
        });

        Schema::table('tracking', function (Blueprint $table) {
            if (DB::getDriverName() !== 'sqlite') {
                $table->dropForeign(['unit_id']);
            }
            $table->dropIndex(['unit_id']);
            $table->dropColumn(['unit_id', 'submit_action', 'reset_count']);
        });
    }
};
