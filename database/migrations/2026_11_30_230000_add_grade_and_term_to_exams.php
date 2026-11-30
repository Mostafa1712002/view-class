<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Exams get a grade (1–12, same scale as question banks) and a term (academic_terms).
// academic_year_id stays and is now derived from the chosen term.
return new class extends Migration {
    public function up(): void
    {
        Schema::table('exams', function (Blueprint $table) {
            if (! Schema::hasColumn('exams', 'grade_level')) {
                $table->unsignedTinyInteger('grade_level')->nullable()->after('class_id');
            }
            if (! Schema::hasColumn('exams', 'semester_id')) {
                $table->unsignedBigInteger('semester_id')->nullable()->index()->after('academic_year_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('exams', function (Blueprint $table) {
            $table->dropIndex(['semester_id']);
            $table->dropColumn(['grade_level', 'semester_id']);
        });
    }
};
