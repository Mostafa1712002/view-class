<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('skills') && ! Schema::hasColumn('skills', 'grade_level')) {
            Schema::table('skills', function (Blueprint $table) {
                // 1..12, same scale as question_banks.grade_level; nullable so existing skills keep working.
                $table->unsignedTinyInteger('grade_level')->nullable()->after('subject_id')->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('skills') && Schema::hasColumn('skills', 'grade_level')) {
            Schema::table('skills', fn (Blueprint $table) => $table->dropColumn('grade_level'));
        }
    }
};
