<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('modules') && ! Schema::hasColumn('modules', 'random_answer')) {
            Schema::table('modules', function (Blueprint $table) {
                $table->boolean('random_answer')->default(false)->after('random_question')->comment('apakah opsi jawaban dalam modul diacak atau urut');
            });
        }

        if (Schema::hasTable('timetable_modules') && ! Schema::hasColumn('timetable_modules', 'random_answer')) {
            Schema::table('timetable_modules', function (Blueprint $table) {
                $table->boolean('random_answer')->default(false)->after('random_question')->comment('apakah opsi jawaban dalam modul diacak atau urut');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('modules') && Schema::hasColumn('modules', 'random_answer')) {
            Schema::table('modules', function (Blueprint $table) {
                $table->dropColumn('random_answer');
            });
        }

        if (Schema::hasTable('timetable_modules') && Schema::hasColumn('timetable_modules', 'random_answer')) {
            Schema::table('timetable_modules', function (Blueprint $table) {
                $table->dropColumn('random_answer');
            });
        }
    }
};
